<?php
/**
 * Security primitives for Secure Image Sequence CAPTCHA.
 *
 * @package Secure_Image_Sequence_Captcha
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SISC_Security {
	const SESSION_COOKIE = 'sisc_session';
	const SESSION_BYTES  = 32;

	/** @var array<string,mixed> */
	private $options;

	/**
	 * @param array<string,mixed> $options Plugin options.
	 */
	public function __construct( array $options ) {
		$this->options = $options;
	}

	/**
	 * Creates an anonymous, HttpOnly session cookie before output starts.
	 *
	 * @return string Raw hexadecimal session identifier, or an empty string on failure.
	 */
	public function ensure_session() {
		$current = $this->read_session_cookie();
		if ( '' !== $current ) {
			return $current;
		}

		try {
			$session = bin2hex( random_bytes( self::SESSION_BYTES ) );
		} catch ( Exception $exception ) {
			return '';
		}

		if ( headers_sent() ) {
			return '';
		}

		$secure = is_ssl();
		$path   = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
		$domain = defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '';

		$cookie_set = setcookie(
			self::SESSION_COOKIE,
			$session,
			array(
				'expires'  => time() + DAY_IN_SECONDS,
				'path'     => $path,
				'domain'   => $domain,
				'secure'   => $secure,
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		if ( ! $cookie_set ) {
			return '';
		}

		$_COOKIE[ self::SESSION_COOKIE ] = $session;
		return $session;
	}

	/**
	 * @return string
	 */
	public function read_session_cookie() {
		if ( empty( $_COOKIE[ self::SESSION_COOKIE ] ) ) {
			return '';
		}

		$value = sanitize_text_field( wp_unslash( $_COOKIE[ self::SESSION_COOKIE ] ) );
		return preg_match( '/^[a-f0-9]{64}$/', $value ) ? $value : '';
	}

	/**
	 * Returns a non-reversible session binding.
	 *
	 * @return string
	 */
	public function session_hash() {
		$session = $this->read_session_cookie();
		if ( '' === $session ) {
			$session = $this->ensure_session();
		}
		if ( '' === $session ) {
			return '';
		}

		return hash_hmac( 'sha256', $session, wp_salt( 'auth' ) );
	}

	/**
	 * Produces a challenge token bound to context, object and anonymous session.
	 *
	 * @param string $key          Challenge key.
	 * @param string $session_hash Session binding.
	 * @param int    $created_at   Creation timestamp.
	 * @param string $context      Form context.
	 * @param int    $object_id    Post/object ID.
	 * @return string
	 */
	public function challenge_token( $key, $session_hash, $created_at, $context, $object_id ) {
		$message = implode( '|', array( $key, $session_hash, (int) $created_at, $context, (int) $object_id ) );
		return hash_hmac( 'sha256', $message, wp_salt( 'nonce' ) );
	}

	/**
	 * @param string $provided     User token.
	 * @param string $key          Challenge key.
	 * @param string $session_hash Session binding.
	 * @param int    $created_at   Creation timestamp.
	 * @param string $context      Form context.
	 * @param int    $object_id    Post/object ID.
	 * @return bool
	 */
	public function verify_challenge_token( $provided, $key, $session_hash, $created_at, $context, $object_id ) {
		if ( ! is_string( $provided ) || ! preg_match( '/^[a-f0-9]{64}$/', $provided ) ) {
			return false;
		}
		$expected = $this->challenge_token( $key, $session_hash, $created_at, $context, $object_id );
		return hash_equals( $expected, $provided );
	}

	/**
	 * HMAC for the selected sequence. This is fast to verify and keyed by server secrets.
	 *
	 * @param string $key      Challenge key.
	 * @param string $sequence Comma separated IDs.
	 * @return string
	 */
	public function solution_hmac( $key, $sequence ) {
		return hash_hmac( 'sha256', $key . '|' . $sequence, wp_salt( 'secure_auth' ) );
	}

	/**
	 * @param string $provided Stored HMAC.
	 * @param string $key      Challenge key.
	 * @param string $sequence Submitted sequence.
	 * @return bool
	 */
	public function verify_solution_hmac( $provided, $key, $sequence ) {
		if ( ! is_string( $provided ) || ! preg_match( '/^[a-f0-9]{64}$/', $provided ) ) {
			return false;
		}
		return hash_equals( $provided, $this->solution_hmac( $key, $sequence ) );
	}

	/**
	 * Returns the client IP. Proxy headers are accepted only when REMOTE_ADDR is
	 * contained in an administrator-provided trusted proxy CIDR.
	 *
	 * @return string
	 */
	public function client_ip() {
		$remote = $this->validated_server_ip( 'REMOTE_ADDR' );
		if ( '' === $remote ) {
			return '';
		}

		$header_option = isset( $this->options['proxy_header'] ) ? (string) $this->options['proxy_header'] : 'none';
		$header_map    = array(
			'cf_connecting_ip' => 'HTTP_CF_CONNECTING_IP',
			'x_forwarded_for'  => 'HTTP_X_FORWARDED_FOR',
			'x_real_ip'        => 'HTTP_X_REAL_IP',
		);

		if ( 'none' === $header_option || ! isset( $header_map[ $header_option ] ) ) {
			return $this->filtered_client_ip( $remote, $remote );
		}

		$trusted_cidrs = isset( $this->options['trusted_proxy_cidrs'] ) ? (string) $this->options['trusted_proxy_cidrs'] : '';
		$trusted       = $this->parse_cidrs( $trusted_cidrs );
		if ( ! $this->ip_matches_any_cidr( $remote, $trusted ) ) {
			return $this->filtered_client_ip( $remote, $remote );
		}

		if ( 'x_forwarded_for' === $header_option ) {
			$forwarded = $this->resolve_x_forwarded_for( $header_map[ $header_option ], $remote, $trusted );
		} else {
			$forwarded = $this->single_valid_ip_from_header( $header_map[ $header_option ] );
		}
		$resolved = '' !== $forwarded ? $forwarded : $remote;
		return $this->filtered_client_ip( $resolved, $remote );
	}

	/**
	 * Applies the public IP filter without allowing invalid values to poison
	 * security counters or trusted-proxy decisions.
	 *
	 * @param string $resolved Resolved client address.
	 * @param string $remote   Direct peer address.
	 * @return string
	 */
	private function filtered_client_ip( $resolved, $remote ) {
		$filtered = (string) apply_filters( 'sisc_client_ip', $resolved, $remote, $this->options );
		return filter_var( $filtered, FILTER_VALIDATE_IP ) ? $filtered : $resolved;
	}

	/**
	 * @param string $server_key Server key.
	 * @return string
	 */
	private function validated_server_ip( $server_key ) {
		if ( empty( $_SERVER[ $server_key ] ) ) {
			return '';
		}
		$value = trim( sanitize_text_field( wp_unslash( $_SERVER[ $server_key ] ) ) );
		return filter_var( $value, FILTER_VALIDATE_IP ) ? $value : '';
	}

	/**
	 * Resolves X-Forwarded-For from right to left. Trusted proxies are removed
	 * from the end of the chain and the first untrusted hop is the client. This
	 * prevents an attacker from prepending a spoofed address.
	 *
	 * @param string            $server_key Header server key.
	 * @param string            $remote     Direct peer address.
	 * @param array<int,string> $trusted    Trusted proxy CIDRs.
	 * @return string
	 */
	private function resolve_x_forwarded_for( $server_key, $remote, array $trusted ) {
		if ( empty( $_SERVER[ $server_key ] ) ) {
			return '';
		}
		$raw   = sanitize_text_field( wp_unslash( $_SERVER[ $server_key ] ) );
		$chain = array();
		foreach ( explode( ',', $raw ) as $candidate ) {
			$candidate = trim( $candidate );
			if ( filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				$chain[] = $candidate;
			}
		}
		$chain[] = $remote;
		for ( $i = count( $chain ) - 1; $i >= 0; $i-- ) {
			if ( ! $this->ip_matches_any_cidr( $chain[ $i ], $trusted ) ) {
				return $chain[ $i ];
			}
		}
		return ! empty( $chain[0] ) ? $chain[0] : '';
	}

	/**
	 * @param string $server_key Header server key.
	 * @return string
	 */
	private function single_valid_ip_from_header( $server_key ) {
		if ( empty( $_SERVER[ $server_key ] ) ) {
			return '';
		}
		$raw = trim( sanitize_text_field( wp_unslash( $_SERVER[ $server_key ] ) ) );
		return false === strpos( $raw, ',' ) && filter_var( $raw, FILTER_VALIDATE_IP ) ? $raw : '';
	}

	/**
	 * @param string $raw Newline/comma separated CIDRs.
	 * @return array<int,string>
	 */
	public function parse_cidrs( $raw ) {
		$items = preg_split( '/[\s,]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY );
		$out   = array();
		foreach ( $items as $item ) {
			$item = trim( $item );
			if ( false === strpos( $item, '/' ) && filter_var( $item, FILTER_VALIDATE_IP ) ) {
				$item .= false !== strpos( $item, ':' ) ? '/128' : '/32';
			}
			if ( $this->is_valid_cidr( $item ) ) {
				$out[] = $item;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * @param string $cidr CIDR.
	 * @return bool
	 */
	private function is_valid_cidr( $cidr ) {
		$parts = explode( '/', $cidr, 2 );
		if ( 2 !== count( $parts ) || ! filter_var( $parts[0], FILTER_VALIDATE_IP ) || ! ctype_digit( $parts[1] ) ) {
			return false;
		}
		$max    = false !== strpos( $parts[0], ':' ) ? 128 : 32;
		$prefix = (int) $parts[1];
		// A catch-all trusted network would make every spoofed forwarding header trusted.
		return $prefix > 0 && $prefix <= $max;
	}

	/**
	 * @param string            $ip    IP address.
	 * @param array<int,string> $cidrs CIDRs.
	 * @return bool
	 */
	public function ip_matches_any_cidr( $ip, array $cidrs ) {
		foreach ( $cidrs as $cidr ) {
			if ( $this->ip_in_cidr( $ip, $cidr ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * IPv4/IPv6 CIDR match.
	 *
	 * @param string $ip   IP address.
	 * @param string $cidr CIDR.
	 * @return bool
	 */
	public function ip_in_cidr( $ip, $cidr ) {
		$parts = explode( '/', $cidr, 2 );
		if ( 2 !== count( $parts ) ) {
			return false;
		}
		$ip_bin      = @inet_pton( $ip );
		$network_bin = @inet_pton( $parts[0] );
		if ( false === $ip_bin || false === $network_bin || strlen( $ip_bin ) !== strlen( $network_bin ) ) {
			return false;
		}
		$prefix = (int) $parts[1];
		$bytes  = intdiv( $prefix, 8 );
		$bits   = $prefix % 8;
		if ( $bytes > 0 && substr( $ip_bin, 0, $bytes ) !== substr( $network_bin, 0, $bytes ) ) {
			return false;
		}
		if ( 0 === $bits ) {
			return true;
		}
		$mask = ( 0xFF << ( 8 - $bits ) ) & 0xFF;
		return ( ord( $ip_bin[ $bytes ] ) & $mask ) === ( ord( $network_bin[ $bytes ] ) & $mask );
	}

	/**
	 * Fixed-window rate limiter scoped to session and IP.
	 *
	 * @param string $bucket Bucket name.
	 * @param int    $limit  Request limit.
	 * @param int    $window Window seconds.
	 * @return bool True when blocked.
	 */
	public function rate_limited( $bucket, $limit, $window ) {
		$scope = 'session|' . $this->session_hash() . '|ip|' . $this->client_ip();
		return $this->rate_limited_for_scope( $bucket, $limit, $window, $scope );
	}

	/**
	 * Rate limiter keyed only to the validated client IP. This outer limit cannot
	 * be bypassed by rotating the anonymous CAPTCHA cookie.
	 *
	 * @param string $bucket Bucket name.
	 * @param int    $limit  Request limit.
	 * @param int    $window Window seconds.
	 * @return bool True when blocked.
	 */
	public function rate_limited_ip( $bucket, $limit, $window ) {
		return $this->rate_limited_for_scope( $bucket, $limit, $window, $this->ip_rate_limit_scope() );
	}

	/**
	 * Checks an IP counter without incrementing it.
	 *
	 * @param string $bucket Bucket name.
	 * @param int    $limit  Request limit.
	 * @return bool
	 */
	public function rate_limit_reached_ip( $bucket, $limit ) {
		$key = $this->rate_limit_key( $bucket, $this->ip_rate_limit_scope() );
		return (int) get_transient( $key ) >= max( 1, (int) $limit );
	}

	/**
	 * @param string $bucket Bucket name.
	 * @param int    $limit  Request limit.
	 * @param int    $window Window seconds.
	 * @param string $scope  Stable counter scope.
	 * @return bool
	 */
	private function rate_limited_for_scope( $bucket, $limit, $window, $scope ) {
		$limit  = max( 1, (int) $limit );
		$window = max( 1, (int) $window );
		$key    = $this->rate_limit_key( $bucket, $scope );
		$count  = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return true;
		}
		set_transient( $key, $count + 1, $window );
		return false;
	}

	/**
	 * @return string
	 */
	private function ip_rate_limit_scope() {
		$ip = $this->client_ip();
		return 'ip|' . ( '' !== $ip ? $ip : 'unknown' );
	}

	/**
	 * Uses a keyed digest so raw IP addresses are not recoverable from option names.
	 *
	 * @param string $bucket Bucket name.
	 * @param string $scope  Counter scope.
	 * @return string
	 */
	private function rate_limit_key( $bucket, $scope ) {
		return 'sisc_rl_' . hash_hmac( 'sha256', sanitize_key( $bucket ) . '|' . $scope, wp_salt( 'nonce' ) );
	}

	/**
	 * Atomically marks a challenge as consumed using the unique options index.
	 *
	 * @param string $challenge_key Challenge key.
	 * @return bool True only for the first consumer.
	 */
	public function consume_once( $challenge_key ) {
		if ( ! preg_match( '/^[a-f0-9]{48}$/', $challenge_key ) ) {
			return false;
		}
		return add_option( 'sisc_used_' . $challenge_key, time(), '', false );
	}
}
