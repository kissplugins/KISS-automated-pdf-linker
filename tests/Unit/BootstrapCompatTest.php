<?php
/**
 * Bootstrap & Plugin Basename Upgrade Compatibility Tests
 *
 * Uses physically staged plugin directories (never symlinks, so PHP __FILE__ and
 * plugin_basename() preserve the exact installed folder name) and isolated PHP
 * subprocesses per simulated request with bundled Plugin Update Checker intact.
 *
 * @package KissPlugins\AutomatedPdfLinker\Tests\Unit
 */

namespace KissPlugins\AutomatedPdfLinker\Tests\Unit;

use PHPUnit\Framework\TestCase;

class BootstrapCompatTest extends TestCase {

    /**
     * Repository root directory.
     *
     * @var string
     */
    private $repo_root;

    /**
     * Per-test temporary staging directory.
     *
     * @var string
     */
    private $stage_root;

    protected function setUp(): void {
        $this->repo_root  = realpath( dirname( __DIR__, 2 ) );
        $this->stage_root = sys_get_temp_dir() . '/kapl-boot-test-' . getmypid() . '-' . str_replace( '.', '', uniqid( '', true ) );
        mkdir( $this->stage_root . '/wp-content/plugins', 0755, true );
        mkdir( $this->stage_root . '/wp-content/mu-plugins', 0755, true );
        mkdir( $this->stage_root . '/wp-content/uploads', 0755, true );
    }

    protected function tearDown(): void {
        $this->remove_dir_recursive( $this->stage_root );
    }

    private function remove_dir_recursive( string $dir ): void {
        if ( ! is_dir( $dir ) ) {
            return;
        }
        foreach ( scandir( $dir ) as $entry ) {
            if ( '.' === $entry || '..' === $entry ) {
                continue;
            }
            $path = $dir . '/' . $entry;
            if ( is_dir( $path ) && ! is_link( $path ) ) {
                $this->remove_dir_recursive( $path );
            } else {
                @unlink( $path );
            }
        }
        @rmdir( $dir );
    }

    private function copy_dir_recursive( string $src, string $dst ): void {
        mkdir( $dst, 0755, true );
        foreach ( scandir( $src ) as $entry ) {
            if ( '.' === $entry || '..' === $entry ) {
                continue;
            }
            $src_path = $src . '/' . $entry;
            $dst_path = $dst . '/' . $entry;
            if ( is_dir( $src_path ) ) {
                $this->copy_dir_recursive( $src_path, $dst_path );
            } else {
                copy( $src_path, $dst_path );
            }
        }
    }

    /**
     * Physically stage the plugin into <stage_root>/wp-content/plugins/<folder_name>.
     *
     * @param string $folder_name Installed plugin directory name.
     * @return string Absolute path to staged plugin directory.
     */
    private function stage_plugin( string $folder_name ): string {
        $target = $this->stage_root . '/wp-content/plugins/' . $folder_name;
        mkdir( $target, 0755, true );

        copy( $this->repo_root . '/kiss-automated-pdf-linker.php', $target . '/kiss-automated-pdf-linker.php' );
        copy( $this->repo_root . '/kiss-automated-pdf-linker-v3.php', $target . '/kiss-automated-pdf-linker-v3.php' );
        $this->copy_dir_recursive( $this->repo_root . '/src', $target . '/src' );
        $this->copy_dir_recursive( $this->repo_root . '/lib', $target . '/lib' );

        return $target;
    }

    /**
     * Run a simulated WordPress request in an isolated PHP subprocess.
     *
     * @param array $config Request configuration passed via JSON file.
     * @return array Decoded JSON output from subprocess.
     */
    private function run_request_subprocess( array $config ): array {
        $config_file = $this->stage_root . '/req-' . str_replace( '.', '', uniqid( '', true ) ) . '.json';
        $runner_file = $this->stage_root . '/runner-' . str_replace( '.', '', uniqid( '', true ) ) . '.php';
        $log_file    = $this->stage_root . '/err-' . str_replace( '.', '', uniqid( '', true ) ) . '.log';

        $config['stage_root'] = $this->stage_root;
        $config['bootstrap']  = $this->repo_root . '/tests/bootstrap.php';
        $config['log_file']   = $log_file;
        file_put_contents( $config_file, json_encode( $config ) );

        $runner_code = <<<'PHP'
<?php
$cfg = json_decode(file_get_contents($argv[1]), true);
ini_set('error_log', $cfg['log_file']);

define('ABSPATH', $cfg['stage_root'] . '/');
define('WP_CONTENT_DIR', $cfg['stage_root'] . '/wp-content');
define('WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins');
define('WPMU_PLUGIN_DIR', WP_CONTENT_DIR . '/mu-plugins');
define('WP_DEBUG', false);
define('KAPL_TEST_SKIP_AUTOLOADER', true);

require_once $cfg['bootstrap'];

$GLOBALS['kapl_test_is_multisite'] = !empty($cfg['is_multisite']);
$GLOBALS['kapl_test_options']      = $cfg['options'] ?? [];
$GLOBALS['kapl_test_site_options'] = $cfg['site_options'] ?? [];
$GLOBALS['kapl_test_fail_update_options']      = $cfg['fail_update_options'] ?? [];
$GLOBALS['kapl_test_fail_update_site_options'] = $cfg['fail_update_site_options'] ?? [];
$GLOBALS['kapl_test_upload_dir'] = [
    'path'    => WP_CONTENT_DIR . '/uploads',
    'url'     => 'http://example.com/wp-content/uploads',
    'subdir'  => '',
    'basedir' => WP_CONTENT_DIR . '/uploads',
    'baseurl' => 'http://example.com/wp-content/uploads',
    'error'   => false,
];

// Faithful WordPress core header scan (get_file_data regex) and validate_active_plugins() / validate_plugin()
// mirroring wp-admin/includes/plugin.php:1069-1120.
$get_plugins = static function (): array {
    $found = [];
    foreach (glob(WP_PLUGIN_DIR . '/*/*.php') ?: [] as $file) {
        $data = file_get_contents($file, false, null, 0, 8192);
        if (preg_match('/^[ \t\/*#@]*Plugin Name:(.*)$/mi', $data, $m) && trim($m[1]) !== '') {
            $rel = ltrim(str_replace(WP_PLUGIN_DIR, '', $file), '/');
            $found[$rel] = ['Name' => trim($m[1])];
        }
    }
    return $found;
};

$validate_active_plugins = static function () use ($get_plugins): array {
    $installed = $get_plugins();
    $invalid   = [];
    $active    = get_option('active_plugins', []);
    if (is_array($active)) {
        $kept = [];
        foreach ($active as $plugin) {
            if (!isset($installed[$plugin])) {
                $invalid[$plugin] = 'plugin_not_found';
            } else {
                $kept[] = $plugin;
            }
        }
        if ($kept !== $active) {
            $GLOBALS['kapl_test_options']['active_plugins'] = array_values($kept);
        }
    }
    if (is_multisite()) {
        $network = get_site_option('active_sitewide_plugins', []);
        if (is_array($network)) {
            foreach (array_keys($network) as $plugin) {
                if (!isset($installed[$plugin])) {
                    $invalid[$plugin] = 'plugin_not_found';
                    unset($network[$plugin]);
                }
            }
            $GLOBALS['kapl_test_site_options']['active_sitewide_plugins'] = $network;
        }
    }
    return $invalid;
};

foreach ($cfg['includes'] as $inc) {
    $full = WP_PLUGIN_DIR . '/' . $inc['file'];
    if (($inc['mode'] ?? 'require_once') === 'include') {
        include $full;
    } else {
        require_once $full;
    }
}

$invalid = !empty($cfg['run_validate']) ? $validate_active_plugins() : [];

if (!empty($cfg['fire_plugins_loaded'])) {
    kapl_test_do_action('plugins_loaded');
}

$shortcode_output = null;
if (!empty($cfg['shortcode_name']) && isset($GLOBALS['kapl_test_shortcodes']['kiss_pdf'])) {
    $shortcode_output = call_user_func(
        $GLOBALS['kapl_test_shortcodes']['kiss_pdf'],
        ['name' => $cfg['shortcode_name']],
        null,
        'kiss_pdf'
    );
}

$capture_notices = static function (string $hook): string {
    ob_start();
    kapl_test_do_action($hook);
    return (string) ob_get_clean();
};

$kapl_plugins_loaded_count = 0;
foreach ($GLOBALS['kapl_test_actions']['plugins_loaded'] ?? [] as $entry) {
    if ($entry['callback'] === 'kapl_init_plugin') {
        $kapl_plugins_loaded_count++;
    }
}

echo json_encode([
    'active_plugins'          => get_option('active_plugins', []),
    'active_sitewide_plugins' => get_site_option('active_sitewide_plugins', []),
    'invalid_plugins'         => $invalid,
    'kapl_init_hooks'         => $kapl_plugins_loaded_count,
    'activation_hooks'        => count(array_filter($GLOBALS['kapl_test_activation_hooks'], static fn($h) => $h['callback'] === 'kapl_activate_plugin')),
    'deactivation_hooks'      => count(array_filter($GLOBALS['kapl_test_deactivation_hooks'], static fn($h) => $h['callback'] === 'kapl_deactivate_plugin')),
    'shortcodes'              => array_keys($GLOBALS['kapl_test_shortcodes']),
    'shortcode_output'        => $shortcode_output,
    'admin_notices_html'      => $capture_notices('admin_notices'),
    'network_notices_html'    => $capture_notices('network_admin_notices'),
    'error_log'               => file_exists($cfg['log_file']) ? file_get_contents($cfg['log_file']) : '',
    'kapl_plugin_file'        => defined('KAPL_PLUGIN_FILE') ? KAPL_PLUGIN_FILE : null,
]);
PHP;
        file_put_contents( $runner_file, $runner_code );

        $cmd = sprintf( '%s %s %s 2>&1', escapeshellarg( PHP_BINARY ), escapeshellarg( $runner_file ), escapeshellarg( $config_file ) );
        $out = [];
        $rc  = 0;
        exec( $cmd, $out, $rc );
        $raw = implode( "\n", $out );

        $this->assertSame( 0, $rc, "Subprocess exited with {$rc}. Output:\n{$raw}" );
        $decoded = json_decode( $raw, true );
        $this->assertIsArray( $decoded, "Subprocess did not return valid JSON:\n{$raw}" );

        return $decoded;
    }

    public function test_only_canonical_entrypoint_carries_plugin_name_header(): void {
        $top_level = glob( $this->repo_root . '/*.php' ) ?: [];
        $headers   = [];

        foreach ( $top_level as $file ) {
            $data = file_get_contents( $file, false, null, 0, 8192 );
            if ( preg_match( '/^[ \t\/*#@]*Plugin Name:(.*)$/mi', $data, $m ) && trim( $m[1] ) !== '' ) {
                $headers[ basename( $file ) ] = trim( $m[1] );
            }
        }

        $this->assertSame( [ 'kiss-automated-pdf-linker.php' ], array_keys( $headers ) );
        $this->assertStringNotContainsString( 'Plugin Name:', file_get_contents( $this->repo_root . '/kiss-automated-pdf-linker-v3.php' ) );
    }

    public function test_validator_negative_control_rejects_unmigrated_headerless_v3_basename(): void {
        $this->stage_plugin( 'KISS-automated-pdf-linker' );

        // Do NOT include the shim -> simulate validate_active_plugins() encountering unmigrated -v3.php.
        $res = $this->run_request_subprocess( [
            'options'      => [
                'active_plugins' => [ 'KISS-automated-pdf-linker/kiss-automated-pdf-linker-v3.php' ],
            ],
            'includes'     => [],
            'run_validate' => true,
        ] );

        $this->assertArrayHasKey( 'KISS-automated-pdf-linker/kiss-automated-pdf-linker-v3.php', $res['invalid_plugins'] );
        $this->assertSame( [], $res['active_plugins'] );
    }

    public function test_warm_v2_upgrade_boot_passes_validation_and_renders_shortcode(): void {
        $this->stage_plugin( 'automated-pdf-linker' );
        $index = [ [ 'path' => 'coas/sample-coa.pdf', 'filename' => 'sample-coa.pdf', 'normalized_name' => 'sample coa' ] ];

        $res = $this->run_request_subprocess( [
            'options'             => [
                'active_plugins' => [ 'automated-pdf-linker/kiss-automated-pdf-linker.php' ],
                'kapl_pdf_index' => json_encode( $index ),
            ],
            'includes'            => [
                [ 'file' => 'automated-pdf-linker/kiss-automated-pdf-linker.php' ],
            ],
            'run_validate'        => true,
            'fire_plugins_loaded' => true,
            'shortcode_name'      => 'sample coa',
        ] );

        $this->assertSame( [], $res['invalid_plugins'] );
        $this->assertSame( [ 'automated-pdf-linker/kiss-automated-pdf-linker.php' ], $res['active_plugins'] );
        $this->assertSame( 1, $res['kapl_init_hooks'] );
        $this->assertSame( 1, $res['activation_hooks'] );
        $this->assertSame( 1, $res['deactivation_hooks'] );
        $this->assertContains( 'kiss_pdf', $res['shortcodes'] );
        $this->assertStringContainsString( 'href="http://example.com/wp-content/uploads/coas/sample-coa.pdf"', (string) $res['shortcode_output'] );
    }

    public function test_warm_v3_upgrade_migrates_exact_installed_key_and_boots_second_request(): void {
        $this->stage_plugin( 'KISS-automated-pdf-linker' );
        $index = [ [ 'path' => 'coas/v3-coa.pdf', 'filename' => 'v3-coa.pdf', 'normalized_name' => 'v3 coa' ] ];

        // Request 1: active_plugins has legacy -v3.php; shim migrates to exact installed folder canonical key.
        $req1 = $this->run_request_subprocess( [
            'options'             => [
                'active_plugins' => [ 'KISS-automated-pdf-linker/kiss-automated-pdf-linker-v3.php' ],
                'kapl_pdf_index' => json_encode( $index ),
            ],
            'includes'            => [
                [ 'file' => 'KISS-automated-pdf-linker/kiss-automated-pdf-linker-v3.php' ],
            ],
            'run_validate'        => true,
            'fire_plugins_loaded' => true,
            'shortcode_name'      => 'v3 coa',
        ] );

        $expected_key = 'KISS-automated-pdf-linker/kiss-automated-pdf-linker.php';
        $this->assertSame( [], $req1['invalid_plugins'] );
        $this->assertSame( [ $expected_key ], $req1['active_plugins'] );
        $this->assertSame( 1, $req1['kapl_init_hooks'] );
        $this->assertStringContainsString( 'href="http://example.com/wp-content/uploads/coas/v3-coa.pdf"', (string) $req1['shortcode_output'] );

        // Request 2: fresh subprocess boots directly from persisted canonical key.
        $req2 = $this->run_request_subprocess( [
            'options'             => [
                'active_plugins' => $req1['active_plugins'],
                'kapl_pdf_index' => json_encode( $index ),
            ],
            'includes'            => [
                [ 'file' => $req1['active_plugins'][0] ],
            ],
            'run_validate'        => true,
            'fire_plugins_loaded' => true,
            'shortcode_name'      => 'v3 coa',
        ] );

        $this->assertSame( [], $req2['invalid_plugins'] );
        $this->assertSame( [ $expected_key ], $req2['active_plugins'] );
        $this->assertSame( 1, $req2['kapl_init_hooks'] );
        $this->assertStringContainsString( 'href="http://example.com/wp-content/uploads/coas/v3-coa.pdf"', (string) $req2['shortcode_output'] );
    }

    public function test_both_inclusion_orders_and_plain_double_include_are_idempotent(): void {
        $this->stage_plugin( 'KISS-automated-pdf-linker' );
        $canon = 'KISS-automated-pdf-linker/kiss-automated-pdf-linker.php';
        $shim  = 'KISS-automated-pdf-linker/kiss-automated-pdf-linker-v3.php';

        // Order A: canonical then shim, plus plain repeated include of canonical.
        $res_a = $this->run_request_subprocess( [
            'options'      => [ 'active_plugins' => [ $canon, $shim ] ],
            'includes'     => [
                [ 'file' => $canon, 'mode' => 'include' ],
                [ 'file' => $canon, 'mode' => 'include' ],
                [ 'file' => $shim, 'mode' => 'include' ],
            ],
            'run_validate' => true,
        ] );
        $this->assertSame( [], $res_a['invalid_plugins'] );
        $this->assertSame( [ $canon ], $res_a['active_plugins'] );
        $this->assertSame( 1, $res_a['kapl_init_hooks'] );
        $this->assertSame( 1, $res_a['activation_hooks'] );

        // Order B: shim then canonical.
        $res_b = $this->run_request_subprocess( [
            'options'      => [ 'active_plugins' => [ $shim, $canon ] ],
            'includes'     => [
                [ 'file' => $shim, 'mode' => 'include' ],
                [ 'file' => $canon, 'mode' => 'include' ],
            ],
            'run_validate' => true,
        ] );
        $this->assertSame( [], $res_b['invalid_plugins'] );
        $this->assertSame( [ $canon ], $res_b['active_plugins'] );
        $this->assertSame( 1, $res_b['kapl_init_hooks'] );
        $this->assertSame( 1, $res_b['activation_hooks'] );
    }

    public function test_multisite_network_migration_preserves_canonical_timestamp_and_validates(): void {
        $this->stage_plugin( 'KISS-automated-pdf-linker' );
        $canon = 'KISS-automated-pdf-linker/kiss-automated-pdf-linker.php';
        $shim  = 'KISS-automated-pdf-linker/kiss-automated-pdf-linker-v3.php';

        // Case 1: Only legacy key present -> copies timestamp to canonical key.
        $res1 = $this->run_request_subprocess( [
            'is_multisite' => true,
            'site_options' => [ 'active_sitewide_plugins' => [ $shim => 1700000111 ] ],
            'includes'     => [ [ 'file' => $shim ] ],
            'run_validate' => true,
        ] );
        $this->assertSame( [], $res1['invalid_plugins'] );
        $this->assertSame( [ $canon => 1700000111 ], $res1['active_sitewide_plugins'] );

        // Case 2: Both keys present -> preserves existing canonical timestamp.
        $res2 = $this->run_request_subprocess( [
            'is_multisite' => true,
            'site_options' => [ 'active_sitewide_plugins' => [ $canon => 1600000000, $shim => 1700000999 ] ],
            'includes'     => [ [ 'file' => $shim ] ],
            'run_validate' => true,
        ] );
        $this->assertSame( [], $res2['invalid_plugins'] );
        $this->assertSame( [ $canon => 1600000000 ], $res2['active_sitewide_plugins'] );

        // Negative control on multisite: unmigrated headerless -v3.php in active_sitewide_plugins is rejected.
        $neg = $this->run_request_subprocess( [
            'is_multisite' => true,
            'site_options' => [ 'active_sitewide_plugins' => [ $shim => 1700000111 ] ],
            'includes'     => [],
            'run_validate' => true,
        ] );
        $this->assertArrayHasKey( $shim, $neg['invalid_plugins'] );
        $this->assertSame( [], $neg['active_sitewide_plugins'] );
    }

    public function test_failed_migration_writes_hook_scope_appropriate_admin_notices(): void {
        $this->stage_plugin( 'KISS-automated-pdf-linker' );
        $shim = 'KISS-automated-pdf-linker/kiss-automated-pdf-linker-v3.php';

        // 1. Site-scope failure -> admin_notices ONLY (not network_admin_notices).
        $site_fail = $this->run_request_subprocess( [
            'is_multisite'        => false,
            'options'             => [ 'active_plugins' => [ $shim ] ],
            'fail_update_options' => [ 'active_plugins' => true ],
            'includes'            => [ [ 'file' => $shim ] ],
        ] );
        $this->assertStringContainsString( 'Failed to migrate active basename', $site_fail['error_log'] );
        $this->assertStringContainsString( 'Automatic plugin activation migration', $site_fail['admin_notices_html'] );
        $this->assertSame( '', $site_fail['network_notices_html'] );

        // 2. Network-scope failure -> network_admin_notices ONLY (not site-only admin_notices).
        $net_fail = $this->run_request_subprocess( [
            'is_multisite'             => true,
            'site_options'             => [ 'active_sitewide_plugins' => [ $shim => 1700000222 ] ],
            'fail_update_site_options' => [ 'active_sitewide_plugins' => true ],
            'includes'                 => [ [ 'file' => $shim ] ],
        ] );
        $this->assertStringContainsString( 'Failed to migrate network-active basename', $net_fail['error_log'] );
        $this->assertStringContainsString( 'Network Admin', $net_fail['network_notices_html'] );
        $this->assertSame( '', $net_fail['admin_notices_html'] );
    }
}
