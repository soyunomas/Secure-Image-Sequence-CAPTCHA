<?php
require __DIR__ . '/bootstrap.php';

function assert_true( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

echo "Running SISC security unit tests...\n";
$_COOKIE['sisc_session'] = str_repeat( 'a', 64 );
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
$security = new SISC_Security( array( 'proxy_header' => 'none', 'trusted_proxy_cidrs' => '' ) );
assert_true( 64 === strlen( $security->session_hash() ), 'session hash length' );

$key = str_repeat( 'b', 48 );
$token = $security->challenge_token( $key, $security->session_hash(), 1700000000, 'comments', 42 );
assert_true( $security->verify_challenge_token( $token, $key, $security->session_hash(), 1700000000, 'comments', 42 ), 'valid challenge token' );
assert_true( ! $security->verify_challenge_token( $token, $key, $security->session_hash(), 1700000000, 'comments', 43 ), 'token object binding' );

$sequence = implode( ',', array( str_repeat( '1', 32 ), str_repeat( '2', 32 ), str_repeat( '3', 32 ), str_repeat( '4', 32 ) ) );
$hmac = $security->solution_hmac( $key, $sequence );
assert_true( $security->verify_solution_hmac( $hmac, $key, $sequence ), 'valid solution HMAC' );
assert_true( ! $security->verify_solution_hmac( $hmac, $key, $sequence . ',x' ), 'invalid solution HMAC' );

assert_true( $security->ip_in_cidr( '192.0.2.25', '192.0.2.0/24' ), 'IPv4 CIDR positive' );
assert_true( ! $security->ip_in_cidr( '192.0.3.25', '192.0.2.0/24' ), 'IPv4 CIDR negative' );
assert_true( $security->ip_in_cidr( '2001:db8::10', '2001:db8::/32' ), 'IPv6 CIDR positive' );

$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.77';
$untrusted = new SISC_Security( array( 'proxy_header' => 'x_forwarded_for', 'trusted_proxy_cidrs' => '192.0.2.0/24' ) );
assert_true( '198.51.100.7' === $untrusted->client_ip(), 'untrusted proxy header ignored' );
$trusted = new SISC_Security( array( 'proxy_header' => 'x_forwarded_for', 'trusted_proxy_cidrs' => '198.51.100.0/24' ) );
assert_true( '203.0.113.77' === $trusted->client_ip(), 'trusted proxy header accepted' );
$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 203.0.113.77';
assert_true( '203.0.113.77' === $trusted->client_ip(), 'prepended spoof in XFF ignored' );
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.77, 198.51.100.8';
assert_true( '203.0.113.77' === $trusted->client_ip(), 'trusted proxy chain walked right to left' );
$single_header = new SISC_Security( array( 'proxy_header' => 'x_real_ip', 'trusted_proxy_cidrs' => '198.51.100.0/24' ) );
$_SERVER['HTTP_X_REAL_IP'] = '192.0.2.10, 203.0.113.10';
assert_true( '198.51.100.7' === $single_header->client_ip(), 'multi-value single-IP header rejected' );

assert_true( $security->consume_once( $key ), 'first challenge consumption' );
assert_true( ! $security->consume_once( $key ), 'replay rejected' );

for ( $i = 0; $i < 3; $i++ ) {
	assert_true( ! $security->rate_limited( 'unit', 3, 60 ), 'rate limit permits request ' . ( $i + 1 ) );
}
assert_true( $security->rate_limited( 'unit', 3, 60 ), 'rate limit blocks fourth request' );

for ( $i = 0; $i < 3; $i++ ) {
	$_COOKIE['sisc_session'] = str_repeat( (string) ( $i + 1 ), 64 );
	assert_true( ! $security->rate_limited_ip( 'rotating-cookie', 3, 60 ), 'IP rate limit permits request ' . ( $i + 1 ) );
}
$_COOKIE['sisc_session'] = str_repeat( '9', 64 );
assert_true( $security->rate_limited_ip( 'rotating-cookie', 3, 60 ), 'rotating cookie cannot bypass IP rate limit' );
assert_true( $security->rate_limit_reached_ip( 'rotating-cookie', 3 ), 'IP rate limit can be checked without incrementing' );

echo "PASS: all security unit tests\n";
