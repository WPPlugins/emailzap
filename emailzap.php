<?php
/**
 * Plugin Name:     EmailZap
 * Description:     A simple SMTP mail plugin for WordPress. Configure your SMTP server securely and send emails reliably.
 * Version:         1.0.2
 * Author:          grooveline
 * Author URI:      https://inexio.jp
 * Text Domain:     emailzap
 * Domain Path:     /languages
 * Requires at least: 6.2
 * Tested up to:    7.2
 * Requires PHP:    7.4
 * License:         GPL-2.0+
 * License URI:     https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EMAILZAP_VERSION', '1.0.2' );

/**
 * Encrypts and decrypts the stored SMTP password.
 *
 * Current format: "ez2:" + base64( 12-byte IV . 16-byte GCM tag . ciphertext ),
 * AES-256-GCM with a random IV and a key derived from AUTH_SALT.
 *
 * Legacy format (1.0.0 - 1.0.1): base64( openssl_encrypt( AES-256-CBC ) . '::' . fixed IV ).
 * Versions up to 1.0.1 put the stored value back into the form, so saving the settings
 * again encrypted the already-encrypted value. decrypt() unwraps those extra layers.
 */
class EmailZap_Crypto {

	const PREFIX       = 'ez2:';
	const CIPHER       = 'aes-256-gcm';
	const IV_LENGTH    = 12;
	const TAG_LENGTH   = 16;
	const LEGACY_DEPTH = 10;

	/**
	 * @param string $plain Plain password.
	 * @return string Encrypted value, or '' on failure.
	 */
	public static function encrypt( $plain ) {
		try {
			$iv = random_bytes( self::IV_LENGTH );
		} catch ( Exception $e ) {
			return '';
		}
		$tag = '';
		$ct  = openssl_encrypt( $plain, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LENGTH );
		if ( false === $ct ) {
			return '';
		}
		return self::PREFIX . base64_encode( $iv . $tag . $ct ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext storage, not obfuscation.
	}

	/**
	 * @param string $stored Stored value (current or legacy format).
	 * @return string|null Plain password, '' when nothing is stored, null when it cannot be decrypted.
	 */
	public static function decrypt( $stored ) {
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}
		if ( self::is_current( $stored ) ) {
			return self::decrypt_current( $stored );
		}

		$value = self::decrypt_legacy( $stored );
		for ( $i = 0; null !== $value && $i < self::LEGACY_DEPTH && self::is_legacy( $value ); $i++ ) {
			$value = self::decrypt_legacy( $value );
		}
		return $value;
	}

	public static function is_current( $stored ) {
		return is_string( $stored ) && 0 === strpos( $stored, self::PREFIX );
	}

	private static function decrypt_current( $stored ) {
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary ciphertext storage, not obfuscation.
		if ( false === $raw || strlen( $raw ) < self::IV_LENGTH + self::TAG_LENGTH ) {
			return null;
		}
		$iv    = substr( $raw, 0, self::IV_LENGTH );
		$tag   = substr( $raw, self::IV_LENGTH, self::TAG_LENGTH );
		$ct    = substr( $raw, self::IV_LENGTH + self::TAG_LENGTH );
		$plain = openssl_decrypt( $ct, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag );
		return false === $plain ? null : $plain;
	}

	private static function legacy_parts( $value ) {
		$decoded = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reading the legacy storage format.
		if ( false === $decoded ) {
			return null;
		}
		$parts = explode( '::', $decoded, 2 );
		if ( 2 !== count( $parts ) || 16 !== strlen( $parts[1] ) ) {
			return null;
		}
		return $parts;
	}

	private static function is_legacy( $value ) {
		$parts = self::legacy_parts( $value );
		return null !== $parts && hash_equals( self::legacy_iv(), $parts[1] );
	}

	private static function decrypt_legacy( $value ) {
		$parts = self::legacy_parts( $value );
		if ( null === $parts ) {
			return null;
		}
		$plain = openssl_decrypt( $parts[0], 'AES-256-CBC', self::salt(), 0, $parts[1] );
		return false === $plain ? null : $plain;
	}

	private static function legacy_iv() {
		return substr( hash( 'sha256', self::salt() ), 0, 16 );
	}

	private static function key() {
		return hash_hmac( 'sha256', 'emailzap-smtp-password', self::salt(), true );
	}

	private static function salt() {
		return defined( 'AUTH_SALT' ) ? AUTH_SALT : wp_salt( 'auth' );
	}
}

class EmailZap {

	const OPTION = 'emailzap_options';

	public function __construct() {
		add_action( 'init', [ $this, 'register_option' ] );
		add_action( 'admin_menu', [ $this, 'add_admin_menu' ] );
		add_action( 'admin_init', [ $this, 'register_settings' ] );
		add_action( 'admin_init', [ $this, 'maybe_upgrade' ] );
		add_action( 'phpmailer_init', [ $this, 'setup_phpmailer' ] );
	}

	public static function activate() {
		if ( false === get_option( self::OPTION ) ) {
			add_option(
				self::OPTION,
				[
					'host'     => '',
					'port'     => '',
					'secure'   => '',
					'auth'     => 'no',
					'username' => '',
					'password' => '',
				],
				'',
				'no'
			);
		}
	}

	private static function get_options() {
		$options = get_option( self::OPTION, [] );
		return is_array( $options ) ? $options : [];
	}

	private static function stored_password( array $options ) {
		return ( isset( $options['password'] ) && is_string( $options['password'] ) ) ? $options['password'] : '';
	}

	/**
	 * Converts a password saved by 1.0.0 - 1.0.1 to the current format, once.
	 */
	public function maybe_upgrade() {
		if ( get_option( 'emailzap_version' ) === EMAILZAP_VERSION || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$options = self::get_options();
		$stored  = self::stored_password( $options );
		if ( '' !== $stored && ! EmailZap_Crypto::is_current( $stored ) ) {
			$plain = EmailZap_Crypto::decrypt( $stored );
			if ( null !== $plain ) {
				$encrypted = EmailZap_Crypto::encrypt( $plain );
				if ( '' !== $encrypted ) {
					$options['password'] = $encrypted;
					update_option( self::OPTION, $options );
				}
			}
		}
		update_option( 'emailzap_version', EMAILZAP_VERSION );
	}

	public function add_admin_menu() {
		add_options_page(
			__( 'EmailZap SMTP Settings', 'emailzap' ),
			__( 'EmailZap SMTP', 'emailzap' ),
			'manage_options',
			'emailzap',
			[ $this, 'settings_page' ]
		);
	}

	/**
	 * Registered on init (not admin_init) so sanitize() also runs for update_option() from WP-CLI or other code.
	 */
	public function register_option() {
		register_setting( 'emailzap_group', self::OPTION, [ 'sanitize_callback' => [ $this, 'sanitize' ] ] );
	}

	public function register_settings() {
		add_settings_section(
			'emailzap_section',
			__( 'SMTP Server Settings', 'emailzap' ),
			null,
			'emailzap'
		);

		$fields = [
			'host'     => __( 'SMTP Host', 'emailzap' ),
			'port'     => __( 'SMTP Port', 'emailzap' ),
			'secure'   => __( 'Encryption Method', 'emailzap' ),
			'auth'     => __( 'Enable Authentication', 'emailzap' ),
			'username' => __( 'Username', 'emailzap' ),
			'password' => __( 'Password', 'emailzap' ),
		];

		foreach ( $fields as $key => $label ) {
			add_settings_field(
				$key,
				$label,
				[ $this, 'field_callback' ],
				'emailzap',
				'emailzap_section',
				[ 'label_for' => $key ]
			);
		}
	}

	/**
	 * The form sends a new password as "password_new". The stored "password" is only accepted
	 * when it is already in the current encrypted format (programmatic updates), so an encrypted
	 * value is never encrypted again.
	 *
	 * @param mixed $input Submitted values.
	 * @return array
	 */
	public function sanitize( $input ) {
		$input = is_array( $input ) ? $input : [];

		$port = isset( $input['port'] ) ? absint( $input['port'] ) : 0;

		$new_input = [
			'host'     => isset( $input['host'] ) ? sanitize_text_field( $input['host'] ) : '',
			'port'     => ( $port >= 1 && $port <= 65535 ) ? $port : '',
			'secure'   => ( isset( $input['secure'] ) && in_array( $input['secure'], [ '', 'ssl', 'tls' ], true ) ) ? $input['secure'] : '',
			'auth'     => ( isset( $input['auth'] ) && in_array( $input['auth'], [ 'yes', 'no' ], true ) ) ? $input['auth'] : 'no',
			'username' => isset( $input['username'] ) ? sanitize_text_field( $input['username'] ) : '',
			'password' => $this->sanitize_password( $input ),
		];

		return $new_input;
	}

	private function sanitize_password( array $input ) {
		$current = self::stored_password( self::get_options() );

		if ( ! empty( $input['password_clear'] ) ) {
			return '';
		}

		// Programmatic update_option() with 'password' => '' clears it (the form always sends password_new).
		if ( ! array_key_exists( 'password_new', $input ) && isset( $input['password'] ) && '' === $input['password'] ) {
			return '';
		}

		if ( isset( $input['password_new'] ) && is_string( $input['password_new'] ) && '' !== $input['password_new'] ) {
			$encrypted = EmailZap_Crypto::encrypt( $input['password_new'] );
			if ( '' === $encrypted ) {
				add_settings_error( self::OPTION, 'emailzap_encrypt_failed', __( 'The password could not be encrypted, so it was not changed.', 'emailzap' ) );
				return $current;
			}
			return $encrypted;
		}

		if ( isset( $input['password'] ) && EmailZap_Crypto::is_current( $input['password'] ) ) {
			return $input['password'];
		}

		return $current;
	}

	public function field_callback( $args ) {
		$options = self::get_options();
		$key     = $args['label_for'];
		$value   = isset( $options[ $key ] ) ? $options[ $key ] : '';

		if ( 'secure' === $key ) {
			echo '<select id="secure" name="emailzap_options[secure]">';
			echo '<option value=""' . selected( $value, '', false ) . '>' . esc_html__( 'None', 'emailzap' ) . '</option>';
			echo '<option value="ssl"' . selected( $value, 'ssl', false ) . '>' . esc_html__( 'SSL', 'emailzap' ) . '</option>';
			echo '<option value="tls"' . selected( $value, 'tls', false ) . '>' . esc_html__( 'TLS', 'emailzap' ) . '</option>';
			echo '</select>';
			return;
		}

		if ( 'auth' === $key ) {
			echo '<select id="auth" name="emailzap_options[auth]">';
			echo '<option value="yes"' . selected( $value, 'yes', false ) . '>' . esc_html__( 'Enabled', 'emailzap' ) . '</option>';
			echo '<option value="no"' . selected( $value, 'no', false ) . '>' . esc_html__( 'Disabled', 'emailzap' ) . '</option>';
			echo '</select>';
			return;
		}

		if ( 'password' === $key ) {
			$this->password_field( self::stored_password( $options ) );
			return;
		}

		printf(
			'<input type="text" id="%1$s" name="emailzap_options[%1$s]" value="%2$s" class="regular-text" />',
			esc_attr( $key ),
			esc_attr( $value )
		);
	}

	private function password_field( $stored ) {
		echo '<input type="password" id="password" name="emailzap_options[password_new]" value="" class="regular-text" autocomplete="new-password" />';

		if ( '' === $stored ) {
			echo '<p class="description">' . esc_html__( 'No password is saved.', 'emailzap' ) . '</p>';
			return;
		}

		echo '<p class="description">' . esc_html__( 'A password is saved. Leave this field blank to keep it.', 'emailzap' ) . '</p>';
		echo '<p><label><input type="checkbox" name="emailzap_options[password_clear]" value="1" /> ' . esc_html__( 'Delete the saved password', 'emailzap' ) . '</label></p>';
	}

	public function settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'EmailZap SMTP Settings', 'emailzap' ); ?></h1>
			<?php $this->password_notice(); ?>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'emailzap_group' );
				do_settings_sections( 'emailzap' );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	private function password_notice() {
		$options = self::get_options();
		if ( empty( $options['password'] ) || null !== EmailZap_Crypto::decrypt( $options['password'] ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'The saved SMTP password could not be decrypted. This happens when the security keys in wp-config.php (AUTH_SALT) have changed. Please enter the password again.', 'emailzap' ) . '</p></div>';
	}

	public function setup_phpmailer( $phpmailer ) {
		$options = self::get_options();
		if ( empty( $options['host'] ) ) {
			return;
		}
		$phpmailer->isSMTP();
		$phpmailer->Host = $options['host'];
		if ( ! empty( $options['port'] ) ) {
			$phpmailer->Port = (int) $options['port'];
		}
		$phpmailer->SMTPSecure = isset( $options['secure'] ) ? $options['secure'] : '';
		$phpmailer->SMTPAuth   = ( isset( $options['auth'] ) && 'yes' === $options['auth'] );
		if ( $phpmailer->SMTPAuth ) {
			$phpmailer->Username = isset( $options['username'] ) ? $options['username'] : '';
			$password            = EmailZap_Crypto::decrypt( isset( $options['password'] ) ? $options['password'] : '' );
			$phpmailer->Password = is_string( $password ) ? $password : '';
		}
	}
}

register_activation_hook( __FILE__, [ 'EmailZap', 'activate' ] );
new EmailZap();
