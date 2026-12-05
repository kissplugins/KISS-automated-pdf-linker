<?php
/**
 * PHPUnit Bootstrap File
 *
 * Defines WordPress constants before loading the PSR-4 autoloader and provides
 * faithful WordPress + Plugin Update Checker test seams backed by shared state.
 *
 * @package KissPlugins\AutomatedPdfLinker\Tests
 * @since 3.0.0
 */

if ( ! defined( 'KAPL_TESTING' ) ) {
    define( 'KAPL_TESTING', true );
}

// Define WordPress constants BEFORE loading src/autoloader.php (which exits if ABSPATH is undefined).
if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', sys_get_temp_dir() . '/kapl-wp-' . getmypid() . '/' );
}
if ( ! defined( 'WP_CONTENT_DIR' ) ) {
    define( 'WP_CONTENT_DIR', rtrim( ABSPATH, '/\\' ) . '/wp-content' );
}
if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
    define( 'WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins' );
}
if ( ! defined( 'WPMU_PLUGIN_DIR' ) ) {
    define( 'WPMU_PLUGIN_DIR', WP_CONTENT_DIR . '/mu-plugins' );
}
if ( ! defined( 'WP_DEBUG' ) ) {
    define( 'WP_DEBUG', false );
}

// Isolated temp plugin & upload directories outside the git checkout.
$kapl_test_temp_root = sys_get_temp_dir() . '/kapl-phpunit-' . getmypid();
$kapl_test_plugin_dir = $kapl_test_temp_root . '/plugin/';
$kapl_test_uploads_dir = $kapl_test_temp_root . '/uploads';

if ( ! is_dir( $kapl_test_plugin_dir ) ) {
    mkdir( $kapl_test_plugin_dir, 0755, true );
}
if ( ! is_dir( $kapl_test_uploads_dir ) ) {
    mkdir( $kapl_test_uploads_dir, 0755, true );
}

if ( ! defined( 'KAPL_PLUGIN_DIR' ) ) {
    define( 'KAPL_PLUGIN_DIR', $kapl_test_plugin_dir );
}

$GLOBALS['kapl_test_default_uploads_dir'] = $kapl_test_uploads_dir;

if ( ! function_exists( 'kapl_test_reset_state' ) ) {
    function kapl_test_reset_state(): void {
        $GLOBALS['kapl_test_options']                  = [];
        $GLOBALS['kapl_test_site_options']             = [];
        $GLOBALS['kapl_test_fail_update_options']      = [];
        $GLOBALS['kapl_test_fail_delete_options']      = [];
        $GLOBALS['kapl_test_fail_update_site_options'] = [];
        $GLOBALS['kapl_test_is_multisite']             = false;
        $GLOBALS['kapl_test_is_admin']                 = false;
        $GLOBALS['kapl_test_actions']                  = [];
        $GLOBALS['kapl_test_filters']                  = [];
        $GLOBALS['kapl_test_shortcodes']               = [];
        $GLOBALS['kapl_test_activation_hooks']         = [];
        $GLOBALS['kapl_test_deactivation_hooks']       = [];
        $GLOBALS['kapl_test_upload_dir']               = [
            'path'    => $GLOBALS['kapl_test_default_uploads_dir'],
            'url'     => 'http://example.com/wp-content/uploads',
            'subdir'  => '',
            'basedir' => $GLOBALS['kapl_test_default_uploads_dir'],
            'baseurl' => 'http://example.com/wp-content/uploads',
            'error'   => false,
        ];
        $GLOBALS['wpdb'] = (object) [ 'last_error' => '' ];
    }
}

kapl_test_reset_state();

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private $code;
        private $message;
        private $data;

        public function __construct( $code = '', $message = '', $data = '' ) {
            $this->code    = (string) $code;
            $this->message = (string) $message;
            $this->data    = $data;
        }

        public function get_error_code(): string {
            return $this->code;
        }

        public function get_error_message(): string {
            return $this->message;
        }

        public function get_error_data() {
            return $this->data;
        }
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $thing ): bool {
        return $thing instanceof WP_Error;
    }
}

if ( ! function_exists( 'trailingslashit' ) ) {
    function trailingslashit( $value ): string {
        return rtrim( (string) $value, '/\\' ) . '/';
    }
}

if ( ! function_exists( 'untrailingslashit' ) ) {
    function untrailingslashit( $value ): string {
        return rtrim( (string) $value, '/\\' );
    }
}

if ( ! function_exists( 'wp_normalize_path' ) ) {
    function wp_normalize_path( $path ): string {
        $path = str_replace( '\\', '/', (string) $path );
        return preg_replace( '|/+|', '/', $path );
    }
}

if ( ! function_exists( 'wp_parse_url' ) ) {
    function wp_parse_url( $url, $component = -1 ) {
        return parse_url( (string) $url, $component );
    }
}

if ( ! function_exists( 'plugin_dir_path' ) ) {
    function plugin_dir_path( $file ): string {
        return trailingslashit( dirname( (string) $file ) );
    }
}

if ( ! function_exists( 'plugin_dir_url' ) ) {
    function plugin_dir_url( $file ): string {
        return 'http://example.com/wp-content/plugins/' . basename( dirname( (string) $file ) ) . '/';
    }
}

if ( ! function_exists( 'plugin_basename' ) ) {
    function plugin_basename( $file ): string {
        $file       = wp_normalize_path( $file );
        $plugin_dir = wp_normalize_path( WP_PLUGIN_DIR );
        $mu_dir     = wp_normalize_path( WPMU_PLUGIN_DIR );

        $file = preg_replace( '#^' . preg_quote( $plugin_dir, '#' ) . '/|^' . preg_quote( $mu_dir, '#' ) . '/#', '', $file );
        return trim( $file, '/' );
    }
}

if ( ! function_exists( 'is_multisite' ) ) {
    function is_multisite(): bool {
        return ! empty( $GLOBALS['kapl_test_is_multisite'] );
    }
}

if ( ! function_exists( 'is_admin' ) ) {
    function is_admin(): bool {
        return ! empty( $GLOBALS['kapl_test_is_admin'] );
    }
}

if ( ! function_exists( 'get_option' ) ) {
    function get_option( $option, $default = false ) {
        return array_key_exists( $option, $GLOBALS['kapl_test_options'] )
            ? $GLOBALS['kapl_test_options'][ $option ]
            : $default;
    }
}

if ( ! function_exists( 'update_option' ) ) {
    function update_option( $option, $value, $autoload = null ): bool {
        if ( ! empty( $GLOBALS['kapl_test_fail_update_options'][ $option ] ) ) {
            return false;
        }
        // Faithful WordPress semantics: unchanged value returns false without DB error.
        if ( array_key_exists( $option, $GLOBALS['kapl_test_options'] ) && $GLOBALS['kapl_test_options'][ $option ] === $value ) {
            return false;
        }
        $GLOBALS['kapl_test_options'][ $option ] = $value;
        return true;
    }
}

if ( ! function_exists( 'delete_option' ) ) {
    function delete_option( $option ): bool {
        if ( ! empty( $GLOBALS['kapl_test_fail_delete_options'][ $option ] ) ) {
            return false;
        }
        if ( ! array_key_exists( $option, $GLOBALS['kapl_test_options'] ) ) {
            return false;
        }
        unset( $GLOBALS['kapl_test_options'][ $option ] );
        return true;
    }
}

if ( ! function_exists( 'get_site_option' ) ) {
    function get_site_option( $option, $default = false ) {
        return array_key_exists( $option, $GLOBALS['kapl_test_site_options'] )
            ? $GLOBALS['kapl_test_site_options'][ $option ]
            : $default;
    }
}

if ( ! function_exists( 'update_site_option' ) ) {
    function update_site_option( $option, $value ): bool {
        if ( ! empty( $GLOBALS['kapl_test_fail_update_site_options'][ $option ] ) ) {
            return false;
        }
        if ( array_key_exists( $option, $GLOBALS['kapl_test_site_options'] ) && $GLOBALS['kapl_test_site_options'][ $option ] === $value ) {
            return false;
        }
        $GLOBALS['kapl_test_site_options'][ $option ] = $value;
        return true;
    }
}

if ( ! function_exists( 'wp_upload_dir' ) ) {
    function wp_upload_dir( $time = null, $create_dir = true, $refresh_cache = false ): array {
        return $GLOBALS['kapl_test_upload_dir'];
    }
}

if ( ! function_exists( 'wp_get_upload_dir' ) ) {
    function wp_get_upload_dir(): array {
        return wp_upload_dir( null, false );
    }
}

if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( $data, $options = 0, $depth = 512 ) {
        return json_encode( $data, $options, $depth );
    }
}

if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = 'default' ): string {
        return (string) $text;
    }
}

if ( ! function_exists( 'esc_html' ) ) {
    function esc_html( $text ): string {
        return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
    }
}

if ( ! function_exists( 'esc_html__' ) ) {
    function esc_html__( $text, $domain = 'default' ): string {
        return esc_html( $text );
    }
}

if ( ! function_exists( 'esc_url' ) ) {
    function esc_url( $url ): string {
        return (string) filter_var( (string) $url, FILTER_SANITIZE_URL );
    }
}

if ( ! function_exists( 'wp_kses_post' ) ) {
    function wp_kses_post( $data ): string {
        return (string) $data;
    }
}

if ( ! function_exists( 'shortcode_atts' ) ) {
    function shortcode_atts( $pairs, $atts, $shortcode = '' ): array {
        $atts = (array) $atts;
        $out  = [];
        foreach ( $pairs as $name => $default ) {
            $out[ $name ] = array_key_exists( $name, $atts ) ? $atts[ $name ] : $default;
        }
        return $out;
    }
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $str ): string {
        return trim( strip_tags( (string) $str ) );
    }
}

if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $key ): string {
        return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
    }
}

if ( ! function_exists( 'admin_url' ) ) {
    function admin_url( $path = '', $scheme = 'admin' ): string {
        return 'http://example.com/wp-admin/' . ltrim( (string) $path, '/' );
    }
}

if ( ! function_exists( 'current_time' ) ) {
    function current_time( $type, $gmt = 0 ): string {
        if ( 'mysql' === $type ) {
            return gmdate( 'Y-m-d H:i:s' );
        }
        return gmdate( (string) $type );
    }
}

if ( ! function_exists( 'load_plugin_textdomain' ) ) {
    function load_plugin_textdomain( $domain, $deprecated = false, $plugin_rel_path = false ): bool {
        return true;
    }
}

if ( ! function_exists( 'add_action' ) ) {
    function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
        $GLOBALS['kapl_test_actions'][ $hook ][] = [
            'callback'      => $callback,
            'priority'      => $priority,
            'accepted_args' => $accepted_args,
        ];
        return true;
    }
}

if ( ! function_exists( 'add_filter' ) ) {
    function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
        $GLOBALS['kapl_test_filters'][ $hook ][] = [
            'callback'      => $callback,
            'priority'      => $priority,
            'accepted_args' => $accepted_args,
        ];
        return true;
    }
}

if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( $hook, $value, ...$args ) {
        return $value;
    }
}

if ( ! function_exists( 'did_action' ) ) {
    function did_action( $hook ): int {
        return 0;
    }
}

if ( ! function_exists( 'add_shortcode' ) ) {
    function add_shortcode( $tag, $callback ): bool {
        $GLOBALS['kapl_test_shortcodes'][ $tag ] = $callback;
        return true;
    }
}

if ( ! function_exists( 'register_activation_hook' ) ) {
    function register_activation_hook( $file, $callback ): void {
        $GLOBALS['kapl_test_activation_hooks'][] = [
            'file'     => $file,
            'callback' => $callback,
        ];
    }
}

if ( ! function_exists( 'register_deactivation_hook' ) ) {
    function register_deactivation_hook( $file, $callback ): void {
        $GLOBALS['kapl_test_deactivation_hooks'][] = [
            'file'     => $file,
            'callback' => $callback,
        ];
    }
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
    function wp_next_scheduled( $hook, $args = [] ) {
        return false;
    }
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
    function wp_schedule_event( $timestamp, $recurrence, $hook, $args = [] ): bool {
        return true;
    }
}

if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
    function wp_clear_scheduled_hook( $hook, $args = [] ): int {
        return 0;
    }
}

if ( ! function_exists( 'wp_get_schedules' ) ) {
    function wp_get_schedules(): array {
        return [
            'twicedaily' => [ 'interval' => 43200, 'display' => 'Twice Daily' ],
        ];
    }
}

if ( ! function_exists( 'kapl_test_do_action' ) ) {
    function kapl_test_do_action( string $hook, ...$args ): void {
        foreach ( $GLOBALS['kapl_test_actions'][ $hook ] ?? [] as $entry ) {
            if ( is_callable( $entry['callback'] ) ) {
                call_user_func_array( $entry['callback'], $args );
            }
        }
    }
}

// Include the PSR-4 autoloader AFTER WordPress constants and seams are ready
// (unless a warm-boot subprocess explicitly loads the staged plugin's own autoloader).
if ( ! defined( 'KAPL_TEST_SKIP_AUTOLOADER' ) || ! KAPL_TEST_SKIP_AUTOLOADER ) {
    require_once __DIR__ . '/../src/autoloader.php';
}
