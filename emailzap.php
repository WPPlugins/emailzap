<?php
/**
 * Plugin Name:     EmailZap
 * Description:     A simple SMTP mail plugin for WordPress. Configure your SMTP server securely and send emails reliably.
 * Version:         1.0.1
 * Author:          grooveline
 * Author URI:      https://inexio.jp
 * Text Domain:     emailzap
 * Requires at least: 6.2
 * Tested up to:    7.1
 * Requires PHP:    7.4
 * License:         GPL-2.0+
 * License URI:     https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class EmailZap {

    private $options;

    public function __construct() {
        add_action( 'admin_menu',    [ $this, 'add_admin_menu' ] );
        add_action( 'admin_init',    [ $this, 'register_settings' ] );
        add_action( 'phpmailer_init', [ $this, 'setup_phpmailer' ] );
    }

    public static function activate() {
        if ( false === get_option( 'emailzap_options' ) ) {
            add_option(
                'emailzap_options',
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

    public function add_admin_menu() {
        add_options_page(
            __( 'EmailZap SMTP Settings', 'emailzap' ),
            __( 'EmailZap SMTP', 'emailzap' ),
            'manage_options',
            'emailzap',
            [ $this, 'settings_page' ]
        );
    }

    public function register_settings() {
        register_setting( 'emailzap_group', 'emailzap_options', [ $this, 'sanitize' ] );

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

    public function sanitize( $input ) {
        $new_input = [];
        $new_input['host']   = isset( $input['host'] ) ? sanitize_text_field( $input['host'] ) : '';
        $new_input['port']   = isset( $input['port'] ) ? absint( $input['port'] ) : '';
        $new_input['secure'] = ( isset( $input['secure'] ) && in_array( $input['secure'], [ '', 'ssl', 'tls' ], true ) ) ? $input['secure'] : '';
        $new_input['auth']   = ( isset( $input['auth'] ) && in_array( $input['auth'], [ 'yes', 'no' ], true ) ) ? $input['auth'] : 'no';
        $new_input['username'] = isset( $input['username'] ) ? sanitize_text_field( $input['username'] ) : '';
        if ( isset( $input['password'] ) && $input['password'] !== '' ) {
            $salt = defined( 'AUTH_SALT' ) ? AUTH_SALT : wp_salt( 'auth' );
            $iv   = substr( hash( 'sha256', $salt ), 0, 16 );
            $encrypted = openssl_encrypt( $input['password'], 'AES-256-CBC', $salt, 0, $iv );
            $new_input['password'] = base64_encode( $encrypted . '::' . $iv );
        } else {
            $existing = get_option( 'emailzap_options', [] );
            $new_input['password'] = $existing['password'] ?? '';
        }
        return $new_input;
    }

    public function field_callback( $args ) {
        $this->options = get_option( 'emailzap_options', [] );
        $key   = $args['label_for'];
        $value = isset( $this->options[ $key ] ) ? $this->options[ $key ] : '';

        if ( 'secure' === $key ) {
            echo '<select id="secure" name="emailzap_options[secure]">';
            echo '<option value=""'  . selected( $value, '', false )  . '>' . esc_html__( 'None', 'emailzap' ) . '</option>';
            echo '<option value="ssl"' . selected( $value, 'ssl', false ) . '>' . esc_html__( 'SSL', 'emailzap' ) . '</option>';
            echo '<option value="tls"' . selected( $value, 'tls', false ) . '>' . esc_html__( 'TLS', 'emailzap' ) . '</option>';
            echo '</select>';
            return;
        }

        if ( 'auth' === $key ) {
            echo '<select id="auth" name="emailzap_options[auth]">';
            echo '<option value="yes"' . selected( $value, 'yes', false ) . '>' . esc_html__( 'Enabled', 'emailzap' ) . '</option>';
            echo '<option value="no"'  . selected( $value, 'no', false )  . '>' . esc_html__( 'Disabled', 'emailzap' ) . '</option>';
            echo '</select>';
            return;
        }

        $type = ( 'password' === $key ) ? 'password' : 'text';
        printf(
            '<input type="%1$s" id="%2$s" name="emailzap_options[%2$s]" value="%3$s" class="regular-text" />',
            esc_attr( $type ),
            esc_attr( $key ),
            esc_attr( $value )
        );
    }

    public function settings_page() {
        ?>
        <div class="wrap">
            <h1><?php esc_html__( 'EmailZap SMTP Settings', 'emailzap' ); ?></h1>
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

    public function setup_phpmailer( $phpmailer ) {
        $options = get_option( 'emailzap_options', [] );
        if ( empty( $options['host'] ) ) {
            return;
        }
        $phpmailer->isSMTP();
        $phpmailer->Host       = $options['host'];
        if ( ! empty( $options['port'] ) ) {
            $phpmailer->Port   = $options['port'];
        }
        $phpmailer->SMTPSecure = $options['secure'];
        $phpmailer->SMTPAuth   = ( 'yes' === $options['auth'] );
        if ( $phpmailer->SMTPAuth ) {
            $phpmailer->Username = $options['username'];
            $salt_and_iv = base64_decode( $options['password'] );
            list( $encrypted, $iv ) = explode( '::', $salt_and_iv );
            $salt = defined( 'AUTH_SALT' ) ? AUTH_SALT : wp_salt( 'auth' );
            $phpmailer->Password = openssl_decrypt( $encrypted, 'AES-256-CBC', $salt, 0, $iv );
        }
    }
}

register_activation_hook( __FILE__, [ 'EmailZap', 'activate' ] );
new EmailZap();
