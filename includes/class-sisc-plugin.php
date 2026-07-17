<?php
/**
 * Main WordPress integration.
 *
 * @package Secure_Image_Sequence_Captcha
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SISC_Plugin {
	/** @var SISC_Plugin|null */
	private static $instance;

	/** @var array<string,mixed> */
	private $options;

	/** @var SISC_Security */
	private $security;

	/** @var SISC_Challenge_Service */
	private $challenges;

	/** @var bool */
	private $login_failure_recorded = false;

	/**
	 * @return SISC_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$stored        = get_option( SISC_OPTIONS_NAME, array() );
		$this->options = wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
		$this->security   = new SISC_Security( $this->options );
		$this->challenges = new SISC_Challenge_Service( $this->options, $this->security );

		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'init', array( $this, 'register_taxonomy' ) );
		add_action( 'init', array( $this, 'maybe_start_session' ), 1 );
		add_action( 'init', array( $this, 'block_locked_xmlrpc' ), 2 );
		add_action( SISC_CLEANUP_HOOK, array( $this, 'cleanup_security_records' ) );

		add_action( 'wp_ajax_nopriv_sisc_image', array( $this->challenges, 'serve_image' ) );
		add_action( 'wp_ajax_sisc_image', array( $this->challenges, 'serve_image' ) );

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_front_assets' ) );
		add_action( 'login_enqueue_scripts', array( $this, 'enqueue_login_assets' ) );

		if ( ! empty( $this->options['enable_comments'] ) ) {
			add_action( 'comment_form_after_fields', array( $this, 'render_comment_captcha' ) );
			add_action( 'comment_form_logged_in_after', array( $this, 'render_comment_captcha' ) );
			add_filter( 'preprocess_comment', array( $this, 'validate_comment' ) );
			add_filter( 'rest_pre_insert_comment', array( $this, 'block_anonymous_rest_comments' ), 10, 2 );
			add_filter( 'xmlrpc_methods', array( $this, 'filter_xmlrpc_comment_method' ) );
		}
		if ( ! empty( $this->options['enable_login'] ) ) {
			add_action( 'login_form', array( $this, 'render_login_captcha' ) );
			add_filter( 'authenticate', array( $this, 'validate_login' ), 30, 3 );
		}
		if ( ! empty( $this->options['enable_register'] ) ) {
			add_action( 'register_form', array( $this, 'render_register_captcha' ) );
			add_filter( 'registration_errors', array( $this, 'validate_registration' ), 10, 3 );
		}
		if ( ! empty( $this->options['enable_login_lockdown'] ) ) {
			add_filter( 'authenticate', array( $this, 'check_login_lockdown' ), 5, 1 );
			add_action( 'wp_login_failed', array( $this, 'record_login_failure' ) );
			add_action( 'xmlrpc_login_error', array( $this, 'record_xmlrpc_login_failure' ) );
			add_action( 'wp_login', array( $this, 'clear_login_failures' ), 10, 2 );
		}

		if ( is_admin() ) {
			add_action( 'admin_menu', array( $this, 'admin_menu' ) );
			add_action( 'admin_init', array( $this, 'register_settings' ) );
			add_filter( 'plugin_action_links_' . SISC_PLUGIN_BASENAME, array( $this, 'settings_link' ) );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		return array(
			'enable_comments'         => 0,
			'enable_login'            => 0,
			'enable_register'         => 0,
			'image_source'            => 'predefined',
			'enable_login_lockdown'   => 0,
			'login_lockdown_attempts' => 10,
			'login_lockdown_duration' => 15,
			'proxy_header'            => 'none',
			'trusted_proxy_cidrs'     => '',
		);
	}

	/** @return void */
	public function load_textdomain() {
		$domain = 'secure-image-sequence-captcha';
		load_plugin_textdomain( $domain, false, dirname( SISC_PLUGIN_BASENAME ) . '/languages' );

		// Reuse the bundled base translation for regional variants such as
		// es_MX, de_AT or fr_CA when no exact catalogue is installed.
		if ( ! is_textdomain_loaded( $domain ) ) {
			$locale    = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
			$language  = strtolower( substr( (string) $locale, 0, 2 ) );
			$fallbacks = array( 'es' => 'es_ES', 'de' => 'de_DE', 'fr' => 'fr_FR' );
			if ( isset( $fallbacks[ $language ] ) ) {
				$file = SISC_PLUGIN_DIR . 'languages/' . $domain . '-' . $fallbacks[ $language ] . '.mo';
				if ( is_readable( $file ) ) {
					load_textdomain( $domain, $file );
				}
			}
		}
	}

	/** @return void */
	public function maybe_start_session() {
		if ( $this->is_any_protection_enabled() && ! is_admin() ) {
			$this->security->ensure_session();
		}
	}

	/**
	 * @return bool
	 */
	private function is_any_protection_enabled() {
		return ! empty( $this->options['enable_comments'] ) || ! empty( $this->options['enable_login'] ) || ! empty( $this->options['enable_register'] );
	}

	/** @return void */
	public function register_taxonomy() {
		register_taxonomy(
			SISC_TAXONOMY,
			array( 'attachment' ),
			array(
				'labels' => array(
					'name'          => __( 'CAPTCHA Categories', 'secure-image-sequence-captcha' ),
					'singular_name' => __( 'CAPTCHA Category', 'secure-image-sequence-captcha' ),
					'menu_name'     => __( 'CAPTCHA Categories', 'secure-image-sequence-captcha' ),
					'add_new_item'  => __( 'Add CAPTCHA Category', 'secure-image-sequence-captcha' ),
					'edit_item'     => __( 'Edit CAPTCHA Category', 'secure-image-sequence-captcha' ),
				),
				'hierarchical'      => true,
				'public'            => false,
				'publicly_queryable' => false,
				'show_ui'            => true,
				'show_admin_column'  => true,
				'show_in_rest'       => false,
				'query_var'          => false,
				'rewrite'            => false,
				'capabilities'       => array(
					'manage_terms' => 'manage_options',
					'edit_terms'   => 'manage_options',
					'delete_terms' => 'manage_options',
					'assign_terms' => 'manage_options',
				),
			)
		);
	}

	/** @return void */
	public function enqueue_front_assets() {
		if ( ! empty( $this->options['enable_comments'] ) && is_singular() ) {
			$this->enqueue_assets();
		}
	}

	/** @return void */
	public function enqueue_login_assets() {
		if ( ! empty( $this->options['enable_login'] ) || ! empty( $this->options['enable_register'] ) ) {
			$this->enqueue_assets();
		}
	}

	/** @return void */
	private function enqueue_assets() {
		wp_enqueue_style( 'sisc-captcha', SISC_PLUGIN_URL . 'assets/css/sisc-captcha.css', array(), SISC_VERSION );
		wp_enqueue_script( 'sisc-captcha', SISC_PLUGIN_URL . 'assets/js/sisc-captcha.js', array(), SISC_VERSION, true );
		wp_localize_script(
			'sisc-captcha',
			'SISCCaptchaI18n',
			array(
				'complete' => __( 'Selection complete.', 'secure-image-sequence-captcha' ),
				'progress' => __( '%1$d of %2$d selected.', 'secure-image-sequence-captcha' ),
			)
		);
	}

	/** @return void */
	public function render_comment_captcha() {
		$show_logged_in = (bool) apply_filters( 'sisc_show_for_logged_in_users_comments', false );
		if ( is_user_logged_in() && ! $show_logged_in ) {
			return;
		}
		$this->render_for_context( SISC_Challenge_Service::CONTEXT_COMMENTS, (int) get_the_ID() );
	}

	/** @return void */
	public function render_login_captcha() {
		if ( $this->is_ip_locked() ) {
			$this->render_error( __( 'Too many failed login attempts. Your IP is temporarily blocked.', 'secure-image-sequence-captcha' ) );
			return;
		}
		$this->render_for_context( SISC_Challenge_Service::CONTEXT_LOGIN, 0 );
	}

	/** @return void */
	public function render_register_captcha() {
		$this->render_for_context( SISC_Challenge_Service::CONTEXT_REGISTER, 0 );
	}

	/**
	 * @param string $context   Context.
	 * @param int    $object_id Object ID.
	 * @return void
	 */
	private function render_for_context( $context, $object_id ) {
		$challenge = $this->challenges->create( $context, $object_id );
		if ( is_wp_error( $challenge ) ) {
			$this->render_error( $challenge->get_error_message() );
			echo '<input type="hidden" name="sisc_key" value="generation_failed">';
			return;
		}

		$container_id = 'sisc-' . $challenge['key'];
		?>
		<fieldset class="sisc-captcha" id="<?php echo esc_attr( $container_id ); ?>" data-sisc-length="<?php echo esc_attr( SISC_SEQUENCE_LENGTH ); ?>">
			<legend class="sisc-question"><?php echo esc_html( $challenge['question'] ); ?></legend>
			<p class="sisc-instructions"><?php esc_html_e( 'Choose each image once. The numbered badge shows your selected order.', 'secure-image-sequence-captcha' ); ?></p>
			<div class="sisc-grid" role="group" aria-label="<?php esc_attr_e( 'CAPTCHA image choices', 'secure-image-sequence-captcha' ); ?>">
				<?php foreach ( $challenge['images'] as $image ) : ?>
					<button type="button" class="sisc-choice" data-sisc-id="<?php echo esc_attr( $image['id'] ); ?>" aria-pressed="false" aria-label="<?php echo esc_attr( $image['alt'] ); ?>">
						<img src="<?php echo esc_url( $image['url'] ); ?>" alt="" width="104" height="104" loading="eager" decoding="async">
						<span class="sisc-order" aria-hidden="true"></span>
					</button>
				<?php endforeach; ?>
			</div>
			<p class="sisc-status" aria-live="polite"></p>
			<button type="button" class="sisc-reset"><?php esc_html_e( 'Reset selection', 'secure-image-sequence-captcha' ); ?></button>
			<input type="hidden" name="sisc_key" value="<?php echo esc_attr( $challenge['key'] ); ?>">
			<input type="hidden" name="sisc_token" value="<?php echo esc_attr( $challenge['token'] ); ?>">
			<input type="hidden" name="sisc_sequence" value="">
			<div class="sisc-honeypot" aria-hidden="true">
				<label><?php esc_html_e( 'Leave this field empty', 'secure-image-sequence-captcha' ); ?>
					<input type="text" name="sisc_website" value="" tabindex="-1" autocomplete="off">
				</label>
			</div>
			<noscript><p class="sisc-error"><?php esc_html_e( 'JavaScript is required to solve this CAPTCHA.', 'secure-image-sequence-captcha' ); ?></p></noscript>
		</fieldset>
		<?php
	}

	/**
	 * @param string $message Error message.
	 * @return void
	 */
	private function render_error( $message ) {
		echo '<p class="sisc-error"><strong>' . esc_html__( 'CAPTCHA error:', 'secure-image-sequence-captcha' ) . '</strong> ' . esc_html( $message ) . '</p>';
	}

	/**
	 * @return array<string,mixed>
	 */
	private function submitted_captcha() {
		return array(
			'key'      => isset( $_POST['sisc_key'] ) ? wp_unslash( $_POST['sisc_key'] ) : '',
			'token'    => isset( $_POST['sisc_token'] ) ? wp_unslash( $_POST['sisc_token'] ) : '',
			'sequence' => isset( $_POST['sisc_sequence'] ) ? wp_unslash( $_POST['sisc_sequence'] ) : '',
			'website'  => isset( $_POST['sisc_website'] ) ? wp_unslash( $_POST['sisc_website'] ) : '',
		);
	}

	/**
	 * @param array<string,mixed> $commentdata Comment data.
	 * @return array<string,mixed>
	 */
	public function validate_comment( $commentdata ) {
		$show_logged_in = (bool) apply_filters( 'sisc_show_for_logged_in_users_comments', false );
		if ( is_user_logged_in() && ! $show_logged_in ) {
			return $commentdata;
		}
		if ( $this->security->rate_limit_reached_ip( 'failed_comments', 12 ) ) {
			wp_die(
				esc_html__( 'Too many failed CAPTCHA attempts. Please wait and try again.', 'secure-image-sequence-captcha' ),
				esc_html__( 'Comment blocked', 'secure-image-sequence-captcha' ),
				array( 'response' => 429, 'back_link' => true )
			);
		}
		$post_id = isset( $commentdata['comment_post_ID'] ) ? (int) $commentdata['comment_post_ID'] : 0;
		$result  = $this->challenges->validate( SISC_Challenge_Service::CONTEXT_COMMENTS, $post_id, $this->submitted_captcha() );
		if ( is_wp_error( $result ) ) {
			$this->security->rate_limited_ip( 'failed_comments', 12, 15 * MINUTE_IN_SECONDS );
			wp_die(
				'<strong>' . esc_html__( 'CAPTCHA validation failed:', 'secure-image-sequence-captcha' ) . '</strong> ' . esc_html( $result->get_error_message() ),
				esc_html__( 'Comment blocked', 'secure-image-sequence-captcha' ),
				array( 'response' => 403, 'back_link' => true )
			);
		}
		return $commentdata;
	}

	/**
	 * Prevents CAPTCHA bypass through anonymous REST comment creation.
	 *
	 * @param array|WP_Error  $prepared Prepared comment.
	 * @param WP_REST_Request $request  Request.
	 * @return array|WP_Error
	 */
	public function block_anonymous_rest_comments( $prepared, $request ) {
		if ( is_user_logged_in() || ! apply_filters( 'sisc_block_anonymous_rest_comments', true ) ) {
			return $prepared;
		}
		return new WP_Error( 'sisc_rest_comments_blocked', __( 'Anonymous REST comments are disabled while CAPTCHA protection is active.', 'secure-image-sequence-captcha' ), array( 'status' => 403 ) );
	}

	/**
	 * @param array<string,callable> $methods XML-RPC methods.
	 * @return array<string,callable>
	 */
	public function filter_xmlrpc_comment_method( $methods ) {
		if ( apply_filters( 'sisc_block_xmlrpc_comments', true ) ) {
			unset( $methods['wp.newComment'] );
		}
		return $methods;
	}

	/**
	 * @param WP_User|WP_Error|null $user     Current result.
	 * @param string                $username Username.
	 * @param string                $password Password.
	 * @return WP_User|WP_Error|null
	 */
	public function validate_login( $user, $username, $password ) {
		if ( ! isset( $_POST['log'], $_POST['pwd'] ) ) {
			return $user;
		}
		$result = $this->challenges->validate( SISC_Challenge_Service::CONTEXT_LOGIN, 0, $this->submitted_captcha() );
		if ( is_wp_error( $result ) ) {
			$this->record_login_failure_once();
			return new WP_Error( $result->get_error_code(), $result->get_error_message() );
		}
		return $user;
	}

	/**
	 * @param WP_Error $errors Errors.
	 * @param string   $sanitized_user_login Login.
	 * @param string   $user_email Email.
	 * @return WP_Error
	 */
	public function validate_registration( $errors, $sanitized_user_login, $user_email ) {
		$result = $this->challenges->validate( SISC_Challenge_Service::CONTEXT_REGISTER, 0, $this->submitted_captcha() );
		if ( is_wp_error( $result ) ) {
			$errors->add( $result->get_error_code(), $result->get_error_message() );
		}
		return $errors;
	}

	/**
	 * @param WP_User|WP_Error|null $user Current authentication result.
	 * @return WP_User|WP_Error|null
	 */
	public function check_login_lockdown( $user ) {
		if ( $this->is_ip_locked() ) {
			return new WP_Error( 'sisc_ip_locked', __( 'Too many failed login attempts. Try again later.', 'secure-image-sequence-captcha' ) );
		}
		return $user;
	}

	/**
	 * @param string $username Username.
	 * @return void
	 */
	public function record_login_failure( $username = '' ) {
		if ( $this->login_failure_recorded ) {
			return;
		}
		$this->record_login_failure_once();
	}

	/** @return void */
	public function record_xmlrpc_login_failure() {
		$this->record_login_failure_once();
	}

	/** @return void */
	private function record_login_failure_once() {
		if ( empty( $this->options['enable_login_lockdown'] ) || $this->login_failure_recorded ) {
			return;
		}
		$ip = $this->security->client_ip();
		if ( '' === $ip ) {
			return;
		}
		$this->login_failure_recorded = true;
		$count_key = 'sisc_login_count_' . md5( $ip );
		$lock_key  = 'sisc_login_lock_' . md5( $ip );
		$count     = (int) get_transient( $count_key ) + 1;
		$limit     = max( 2, (int) $this->options['login_lockdown_attempts'] );
		$duration  = max( 1, (int) $this->options['login_lockdown_duration'] ) * MINUTE_IN_SECONDS;
		if ( $count >= $limit ) {
			set_transient( $lock_key, 1, $duration );
			delete_transient( $count_key );
		} else {
			set_transient( $count_key, $count, $duration );
		}
	}

	/**
	 * @param string  $user_login Login.
	 * @param WP_User $user       User.
	 * @return void
	 */
	public function clear_login_failures( $user_login, $user ) {
		$ip = $this->security->client_ip();
		if ( '' !== $ip ) {
			delete_transient( 'sisc_login_count_' . md5( $ip ) );
			delete_transient( 'sisc_login_lock_' . md5( $ip ) );
		}
	}

	/**
	 * @return bool
	 */
	private function is_ip_locked() {
		if ( empty( $this->options['enable_login_lockdown'] ) ) {
			return false;
		}
		$ip = $this->security->client_ip();
		return '' !== $ip && (bool) get_transient( 'sisc_login_lock_' . md5( $ip ) );
	}

	/** @return void */
	public function block_locked_xmlrpc() {
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST && $this->is_ip_locked() ) {
			status_header( 403 );
			wp_die( esc_html__( 'This IP is temporarily blocked.', 'secure-image-sequence-captcha' ), '', array( 'response' => 403 ) );
		}
	}

	/** @return void */
	public function admin_menu() {
		add_options_page(
			__( 'Secure Image CAPTCHA', 'secure-image-sequence-captcha' ),
			__( 'Image Sequence CAPTCHA', 'secure-image-sequence-captcha' ),
			'manage_options',
			'sisc-settings',
			array( $this, 'settings_page' )
		);
	}

	/** @return void */
	public function register_settings() {
		register_setting( 'sisc_settings_group', SISC_OPTIONS_NAME, array( $this, 'sanitize_options' ) );
	}

	/**
	 * @param mixed $input Raw input.
	 * @return array<string,mixed>
	 */
	public function sanitize_options( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = self::defaults();
		foreach ( array( 'enable_comments', 'enable_login', 'enable_register', 'enable_login_lockdown' ) as $checkbox ) {
			$out[ $checkbox ] = isset( $input[ $checkbox ] ) && '1' === (string) $input[ $checkbox ] ? 1 : 0;
		}
		$out['image_source'] = isset( $input['image_source'] ) && in_array( $input['image_source'], array( 'predefined', 'custom' ), true ) ? $input['image_source'] : 'predefined';
		$out['login_lockdown_attempts'] = min( 100, max( 2, isset( $input['login_lockdown_attempts'] ) ? absint( $input['login_lockdown_attempts'] ) : 10 ) );
		$out['login_lockdown_duration'] = min( 1440, max( 1, isset( $input['login_lockdown_duration'] ) ? absint( $input['login_lockdown_duration'] ) : 15 ) );
		$allowed_headers = array( 'none', 'cf_connecting_ip', 'x_forwarded_for', 'x_real_ip' );
		$out['proxy_header'] = isset( $input['proxy_header'] ) && in_array( $input['proxy_header'], $allowed_headers, true ) ? $input['proxy_header'] : 'none';
		$cidrs = isset( $input['trusted_proxy_cidrs'] ) ? sanitize_textarea_field( $input['trusted_proxy_cidrs'] ) : '';
		$out['trusted_proxy_cidrs'] = implode( "\n", $this->security->parse_cidrs( $cidrs ) );
		return $out;
	}

	/** @return void */
	public function settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$o = $this->options;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Secure Image Sequence CAPTCHA', 'secure-image-sequence-captcha' ); ?></h1>
			<p><?php esc_html_e( 'Version 1.6 uses one-time challenges, opaque image endpoints, trusted-proxy validation and separate login/comment controls.', 'secure-image-sequence-captcha' ); ?></p>
			<form method="post" action="options.php">
				<?php settings_fields( 'sisc_settings_group' ); ?>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><?php esc_html_e( 'Protected forms', 'secure-image-sequence-captcha' ); ?></th><td>
						<label><input type="checkbox" name="<?php echo esc_attr( SISC_OPTIONS_NAME ); ?>[enable_comments]" value="1" <?php checked( $o['enable_comments'], 1 ); ?>> <?php esc_html_e( 'Comments', 'secure-image-sequence-captcha' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( SISC_OPTIONS_NAME ); ?>[enable_login]" value="1" <?php checked( $o['enable_login'], 1 ); ?>> <?php esc_html_e( 'Login', 'secure-image-sequence-captcha' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( SISC_OPTIONS_NAME ); ?>[enable_register]" value="1" <?php checked( $o['enable_register'], 1 ); ?>> <?php esc_html_e( 'Registration', 'secure-image-sequence-captcha' ); ?></label>
					</td></tr>
					<tr><th scope="row"><label for="sisc-image-source"><?php esc_html_e( 'Image source', 'secure-image-sequence-captcha' ); ?></label></th><td>
						<select id="sisc-image-source" name="<?php echo esc_attr( SISC_OPTIONS_NAME ); ?>[image_source]">
							<option value="predefined" <?php selected( $o['image_source'], 'predefined' ); ?>><?php esc_html_e( 'Bundled image sets', 'secure-image-sequence-captcha' ); ?></option>
							<option value="custom" <?php selected( $o['image_source'], 'custom' ); ?>><?php esc_html_e( 'Media Library CAPTCHA categories', 'secure-image-sequence-captcha' ); ?></option>
						</select>
						<p class="description"><?php echo esc_html( sprintf( __( 'Custom categories need at least %d valid images. If unavailable, bundled sets are used securely.', 'secure-image-sequence-captcha' ), SISC_TOTAL_IMAGES ) ); ?></p>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Login lockdown', 'secure-image-sequence-captcha' ); ?></th><td>
						<label><input type="checkbox" name="<?php echo esc_attr( SISC_OPTIONS_NAME ); ?>[enable_login_lockdown]" value="1" <?php checked( $o['enable_login_lockdown'], 1 ); ?>> <?php esc_html_e( 'Enable IP-based login lockdown', 'secure-image-sequence-captcha' ); ?></label><br>
						<label><?php esc_html_e( 'Attempts', 'secure-image-sequence-captcha' ); ?> <input type="number" min="2" max="100" name="<?php echo esc_attr( SISC_OPTIONS_NAME ); ?>[login_lockdown_attempts]" value="<?php echo esc_attr( $o['login_lockdown_attempts'] ); ?>"></label>
						<label><?php esc_html_e( 'Block minutes', 'secure-image-sequence-captcha' ); ?> <input type="number" min="1" max="1440" name="<?php echo esc_attr( SISC_OPTIONS_NAME ); ?>[login_lockdown_duration]" value="<?php echo esc_attr( $o['login_lockdown_duration'] ); ?>"></label>
						<p class="description"><?php esc_html_e( 'Comment CAPTCHA failures never feed this login counter.', 'secure-image-sequence-captcha' ); ?></p>
					</td></tr>
					<tr><th scope="row"><label for="sisc-proxy-header"><?php esc_html_e( 'Trusted proxy header', 'secure-image-sequence-captcha' ); ?></label></th><td>
						<select id="sisc-proxy-header" name="<?php echo esc_attr( SISC_OPTIONS_NAME ); ?>[proxy_header]">
							<option value="none" <?php selected( $o['proxy_header'], 'none' ); ?>>REMOTE_ADDR only</option>
							<option value="cf_connecting_ip" <?php selected( $o['proxy_header'], 'cf_connecting_ip' ); ?>>CF-Connecting-IP</option>
							<option value="x_forwarded_for" <?php selected( $o['proxy_header'], 'x_forwarded_for' ); ?>>X-Forwarded-For</option>
							<option value="x_real_ip" <?php selected( $o['proxy_header'], 'x_real_ip' ); ?>>X-Real-IP</option>
						</select>
						<p class="description"><?php esc_html_e( 'A proxy header is ignored unless REMOTE_ADDR matches a trusted CIDR below.', 'secure-image-sequence-captcha' ); ?></p>
					</td></tr>
					<tr><th scope="row"><label for="sisc-trusted-cidrs"><?php esc_html_e( 'Trusted proxy CIDRs', 'secure-image-sequence-captcha' ); ?></label></th><td>
						<textarea id="sisc-trusted-cidrs" rows="7" cols="50" name="<?php echo esc_attr( SISC_OPTIONS_NAME ); ?>[trusted_proxy_cidrs]" placeholder="192.0.2.0/24&#10;2001:db8::/32"><?php echo esc_textarea( $o['trusted_proxy_cidrs'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Enter only networks operated by your reverse proxy or CDN. Never enter 0.0.0.0/0 or ::/0.', 'secure-image-sequence-captcha' ); ?></p>
					</td></tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * @param array<int,string> $links Links.
	 * @return array<int,string>
	 */
	public function settings_link( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=sisc-settings' ) ) . '">' . esc_html__( 'Settings', 'secure-image-sequence-captcha' ) . '</a>' );
		return $links;
	}

	/** @return void */
	public function cleanup_security_records() {
		global $wpdb;
		$cutoff = time() - ( 10 * MINUTE_IN_SECONDS );
		$like   = $wpdb->esc_like( 'sisc_used_' ) . '%';
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 5000", $like ) );
		foreach ( (array) $rows as $row ) {
			if ( (int) $row->option_value < $cutoff ) {
				delete_option( $row->option_name );
			}
		}
	}

	/** @return void */
	public static function activate() {
		$current = get_option( SISC_OPTIONS_NAME, array() );
		update_option( SISC_OPTIONS_NAME, wp_parse_args( is_array( $current ) ? $current : array(), self::defaults() ) );
		if ( ! wp_next_scheduled( SISC_CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', SISC_CLEANUP_HOOK );
		}
	}

	/** @return void */
	public static function deactivate() {
		$timestamp = wp_next_scheduled( SISC_CLEANUP_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, SISC_CLEANUP_HOOK );
		}
	}
}
