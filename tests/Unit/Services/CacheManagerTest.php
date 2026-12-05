<?php
/**
 * Cache Manager Unit Tests
 *
 * @package KissPlugins\AutomatedPdfLinker\Tests\Unit\Services
 * @since 3.0.0
 */

namespace KissPlugins\AutomatedPdfLinker\Tests\Unit\Services;

use KissPlugins\AutomatedPdfLinker\Services\CacheManager;
use KissPlugins\AutomatedPdfLinker\Utils\Logger;
use PHPUnit\Framework\TestCase;

/**
 * Cache Manager Test Class
 *
 * @since 3.0.0
 */
class CacheManagerTest extends TestCase {

    /**
     * Cache manager instance.
     *
     * @var CacheManager
     */
    private $cache_manager;

    /**
     * Logger mock.
     *
     * @var Logger
     */
    private $logger_mock;

    /**
     * Temporary directory created per test.
     *
     * @var string
     */
    private $temp_dir;

    /**
     * Set up test environment.
     *
     * @return void
     */
    protected function setUp(): void {
        kapl_test_reset_state();
        $this->temp_dir = sys_get_temp_dir() . '/kapl-cm-test-' . getmypid() . '-' . str_replace( '.', '', uniqid( '', true ) );
        mkdir( $this->temp_dir . '/uploads', 0755, true );
        $GLOBALS['kapl_test_upload_dir'] = [
            'path'    => $this->temp_dir . '/uploads',
            'url'     => 'http://example.com/wp-content/uploads',
            'subdir'  => '',
            'basedir' => $this->temp_dir . '/uploads',
            'baseurl' => 'http://example.com/wp-content/uploads',
            'error'   => false,
        ];

        $this->logger_mock   = $this->createMock( Logger::class );
        $this->cache_manager = new CacheManager( $this->logger_mock );
    }

    /**
     * Clean up after tests.
     *
     * @return void
     */
    protected function tearDown(): void {
        // Restore permissions before cleanup if a test made a directory read-only.
        if ( is_dir( $this->temp_dir . '/uploads' ) ) {
            @chmod( $this->temp_dir . '/uploads', 0755 );
        }
        if ( $this->cache_manager ) {
            $this->cache_manager->clear_index();
        }
        $this->remove_dir_recursive( $this->temp_dir );
        kapl_test_reset_state();
    }

    /**
     * Recursively remove a temporary directory.
     *
     * @param string $dir Directory path.
     * @return void
     */
    private function remove_dir_recursive( string $dir ): void {
        if ( ! is_dir( $dir ) ) {
            return;
        }
        foreach ( scandir( $dir ) as $entry ) {
            if ( '.' === $entry || '..' === $entry ) {
                continue;
            }
            $path = $dir . '/' . $entry;
            if ( is_dir( $path ) ) {
                @chmod( $path, 0755 );
                $this->remove_dir_recursive( $path );
            } else {
                @chmod( $path, 0644 );
                @unlink( $path );
            }
        }
        @rmdir( $dir );
    }

    public function test_cache_manager_initialization(): void {
        $this->assertInstanceOf( CacheManager::class, $this->cache_manager );
    }

    public function test_update_and_get_index_small_dataset(): void {
        $test_data = [
            'test1.pdf' => [
                'path'            => 'coas/test1.pdf',
                'filename'        => 'test1.pdf',
                'normalized_name' => 'test1',
                'size'            => 1024,
            ],
            'test2.pdf' => [
                'path'            => 'coas/test2.pdf',
                'filename'        => 'test2.pdf',
                'normalized_name' => 'test2',
                'size'            => 2048,
            ],
        ];

        $this->assertTrue( $this->cache_manager->update_index( $test_data ) );
        $retrieved_data = $this->cache_manager->get_index();
        $this->assertSame( $test_data, $retrieved_data );
    }

    public function test_clear_index(): void {
        $test_data = [
            'clear_test.pdf' => [
                'path'            => 'coas/clear_test.pdf',
                'filename'        => 'clear_test.pdf',
                'normalized_name' => 'clear-test',
                'size'            => 512,
            ],
        ];

        $this->assertTrue( $this->cache_manager->update_index( $test_data ) );
        $this->assertNotEmpty( $this->cache_manager->get_index() );

        $this->assertTrue( $this->cache_manager->clear_index() );
        $this->assertNull( $this->cache_manager->get_index() );
    }

    public function test_empty_index_handling(): void {
        $this->cache_manager->clear_index();
        $this->assertNull( $this->cache_manager->get_index() );
    }

    public function test_update_with_empty_data(): void {
        $this->assertTrue( $this->cache_manager->update_index( [] ) );
        $this->assertSame( [], $this->cache_manager->get_index() );
    }

    public function test_data_integrity_special_characters(): void {
        $test_data = [
            'special-chars.pdf' => [
                'path'            => 'coas/special chars & symbols.pdf',
                'filename'        => 'special chars & symbols.pdf',
                'normalized_name' => 'special-chars-symbols',
                'size'            => 1536,
                'metadata'        => [
                    'title'       => 'Test with "quotes" and \'apostrophes\'',
                    'description' => 'Unicode: café, naïve, résumé',
                ],
            ],
        ];

        $this->assertTrue( $this->cache_manager->update_index( $test_data ) );
        $this->assertSame( $test_data, $this->cache_manager->get_index() );
    }

    public function test_unchanged_uncompressed_save_stays_in_database(): void {
        $data = [
            [ 'path' => 'coas/unchanged.pdf', 'filename' => 'unchanged.pdf', 'normalized_name' => 'unchanged' ],
        ];

        $this->assertTrue( $this->cache_manager->update_index( $data ) );
        // Second save with identical payload (WP update_option returns false for unchanged values).
        $this->assertTrue( $this->cache_manager->update_index( $data ) );

        $this->assertFalse( (bool) get_option( CacheManager::INDEX_OPTION_NAME . '_file_storage', false ) );
        $this->assertFileDoesNotExist( $this->temp_dir . '/uploads/' . CacheManager::UPLOADS_INDEX_FILENAME );
        $this->assertFileDoesNotExist( rtrim( KAPL_PLUGIN_DIR, '/\\' ) . '/' . CacheManager::INDEX_FILE_PATH );
        $this->assertSame( $data, $this->cache_manager->get_index() );
    }

    public function test_unchanged_compressed_save_stays_in_db_and_is_rollback_compatible(): void {
        // Generate > 1,000,000 bytes of JSON so compression path is exercised.
        $large_data = [
            [
                'path'            => 'coas/large-coa.pdf',
                'filename'        => 'large-coa.pdf',
                'normalized_name' => 'large coa',
                'padding'         => str_repeat( 'A', 1000500 ),
            ],
        ];
        $this->assertGreaterThan( 1000000, strlen( json_encode( $large_data ) ) );

        $this->assertTrue( $this->cache_manager->update_index( $large_data ) );
        $this->assertTrue( $this->cache_manager->update_index( $large_data ) );

        $this->assertFalse( (bool) get_option( CacheManager::INDEX_OPTION_NAME . '_file_storage', false ) );
        $this->assertTrue( (bool) get_option( CacheManager::INDEX_OPTION_NAME . '_compressed', false ) );
        $this->assertFileDoesNotExist( $this->temp_dir . '/uploads/' . CacheManager::UPLOADS_INDEX_FILENAME );

        // Verify unprefixed base64 gzcompress format decodes directly under 7e47ed9's decoder.
        $raw_stored = get_option( CacheManager::INDEX_OPTION_NAME );
        $this->assertIsString( $raw_stored );
        $this->assertStringStartsNotWith( 'gz:', $raw_stored );
        $decoded_by_old_reader = json_decode( gzuncompress( base64_decode( $raw_stored ) ), true );
        $this->assertSame( $large_data, $decoded_by_old_reader );

        // Verify candidate reader works even if _compressed flag is missing or skewed.
        delete_option( CacheManager::INDEX_OPTION_NAME . '_compressed' );
        $this->assertSame( $large_data, $this->cache_manager->get_index() );
    }

    public function test_sticky_file_storage_flag_is_cleared_on_changed_and_unchanged_db_saves(): void {
        $stale_data = [ [ 'path' => 'coas/stale.pdf', 'filename' => 'stale.pdf', 'normalized_name' => 'stale' ] ];
        $fresh_data = [ [ 'path' => 'coas/fresh.pdf', 'filename' => 'fresh.pdf', 'normalized_name' => 'fresh' ] ];
        $upload_file = $this->temp_dir . '/uploads/' . CacheManager::UPLOADS_INDEX_FILENAME;

        // Seed sticky WP truthy string '1' + stale upload file + existing DB value.
        update_option( CacheManager::INDEX_OPTION_NAME, json_encode( $fresh_data ) );
        update_option( CacheManager::INDEX_OPTION_NAME . '_file_storage', '1' );
        file_put_contents( $upload_file, json_encode( $stale_data ) );

        // Before recovery, reader serves stale file because flag is set.
        $this->assertSame( $stale_data, $this->cache_manager->get_index() );

        // Unchanged DB save clears sticky _file_storage and serves fresh DB data.
        $this->assertTrue( $this->cache_manager->update_index( $fresh_data ) );
        $this->assertFalse( (bool) get_option( CacheManager::INDEX_OPTION_NAME . '_file_storage', false ) );
        $this->assertSame( $fresh_data, $this->cache_manager->get_index() );

        // Changed DB save also clears sticky _file_storage.
        $newer_data = [ [ 'path' => 'coas/newer.pdf', 'filename' => 'newer.pdf', 'normalized_name' => 'newer' ] ];
        update_option( CacheManager::INDEX_OPTION_NAME . '_file_storage', '1' );
        $this->assertTrue( $this->cache_manager->update_index( $newer_data ) );
        $this->assertFalse( (bool) get_option( CacheManager::INDEX_OPTION_NAME . '_file_storage', false ) );
        $this->assertSame( $newer_data, $this->cache_manager->get_index() );

        // Explicit clear_index() removes the upload fallback file.
        $this->assertTrue( $this->cache_manager->clear_index() );
        $this->assertFileDoesNotExist( $upload_file );
    }

    public function test_failed_file_storage_flag_delete_preserves_fallback_and_routes_to_file(): void {
        $old_data = [ [ 'path' => 'coas/old.pdf', 'filename' => 'old.pdf', 'normalized_name' => 'old' ] ];
        $new_data = [ [ 'path' => 'coas/new.pdf', 'filename' => 'new.pdf', 'normalized_name' => 'new' ] ];
        $upload_file = $this->temp_dir . '/uploads/' . CacheManager::UPLOADS_INDEX_FILENAME;

        update_option( CacheManager::INDEX_OPTION_NAME . '_file_storage', '1' );
        file_put_contents( $upload_file, json_encode( $old_data ) );
        $GLOBALS['kapl_test_fail_delete_options'][ CacheManager::INDEX_OPTION_NAME . '_file_storage' ] = true;
        $GLOBALS['wpdb']->last_error = 'Lock wait timeout exceeded';

        // DB flag delete fails -> falls back to updating the still-flagged upload file cleanly.
        $this->assertTrue( $this->cache_manager->update_index( $new_data ) );
        $this->assertTrue( (bool) get_option( CacheManager::INDEX_OPTION_NAME . '_file_storage', false ) );
        $this->assertFileExists( $upload_file );
        $this->assertSame( $new_data, $this->cache_manager->get_index() );
    }

    public function test_failed_file_storage_flag_set_on_fallback_returns_false(): void {
        $existing_db = [ [ 'path' => 'coas/existing.pdf', 'filename' => 'existing.pdf', 'normalized_name' => 'existing' ] ];
        $new_data    = [ [ 'path' => 'coas/failed-flag.pdf', 'filename' => 'failed-flag.pdf', 'normalized_name' => 'failed flag' ] ];

        update_option( CacheManager::INDEX_OPTION_NAME, json_encode( $existing_db ) );
        $GLOBALS['kapl_test_fail_update_options'][ CacheManager::INDEX_OPTION_NAME ]                   = true;
        $GLOBALS['kapl_test_fail_update_options'][ CacheManager::INDEX_OPTION_NAME . '_file_storage' ] = true;
        $GLOBALS['wpdb']->last_error = 'Read-only options table';

        $this->assertFalse( $this->cache_manager->update_index( $new_data ) );
        $this->assertFalse( (bool) get_option( CacheManager::INDEX_OPTION_NAME . '_file_storage', false ) );
    }

    public function test_discovery_reads_unwritable_uploads_dir_but_refuses_write_into_plugin_dir(): void {
        $saved_data  = [ [ 'path' => 'coas/ro-read.pdf', 'filename' => 'ro-read.pdf', 'normalized_name' => 'ro read' ] ];
        $upload_dir  = $this->temp_dir . '/uploads';
        $upload_file = $upload_dir . '/' . CacheManager::UPLOADS_INDEX_FILENAME;
        $legacy_file = rtrim( KAPL_PLUGIN_DIR, '/\\' ) . '/' . CacheManager::INDEX_FILE_PATH;

        file_put_contents( $upload_file, json_encode( $saved_data ) );
        update_option( CacheManager::INDEX_OPTION_NAME . '_file_storage', '1' );

        // Make uploads basedir read-only (readable, non-writable).
        chmod( $upload_dir, 0555 );
        try {
            // Read path MUST succeed even when uploads basedir is not writable.
            $this->assertSame( $saved_data, $this->cache_manager->get_index() );

            // Fresh fallback write MUST fail explicitly rather than writing into shared plugin dir.
            $GLOBALS['kapl_test_fail_update_options'][ CacheManager::INDEX_OPTION_NAME ] = true;
            $GLOBALS['wpdb']->last_error = 'max_allowed_packet exceeded';
            $this->assertFalse( $this->cache_manager->update_index( [ [ 'path' => 'coas/new.pdf', 'filename' => 'new.pdf', 'normalized_name' => 'new' ] ] ) );
            $this->assertFileDoesNotExist( $legacy_file );
        } finally {
            chmod( $upload_dir, 0755 );
        }
    }

    public function test_multisite_clear_index_preserves_shared_legacy_plugin_file(): void {
        $GLOBALS['kapl_test_is_multisite'] = true;
        $legacy_file = rtrim( KAPL_PLUGIN_DIR, '/\\' ) . '/' . CacheManager::INDEX_FILE_PATH;
        $upload_file = $this->temp_dir . '/uploads/' . CacheManager::UPLOADS_INDEX_FILENAME;

        file_put_contents( $legacy_file, json_encode( [ [ 'path' => 'coas/site-b.pdf' ] ] ) );
        file_put_contents( $upload_file, json_encode( [ [ 'path' => 'coas/site-a.pdf' ] ] ) );

        try {
            $this->assertTrue( $this->cache_manager->clear_index() );
            $this->assertFileDoesNotExist( $upload_file );
            $this->assertFileExists( $legacy_file );
        } finally {
            @unlink( $legacy_file );
        }
    }

    public function test_warm_fallback_upgrade_missing_file_falls_through_to_db_copy(): void {
        $db_data = [ [ 'path' => 'coas/db-copy.pdf', 'filename' => 'db-copy.pdf', 'normalized_name' => 'db copy' ] ];
        update_option( CacheManager::INDEX_OPTION_NAME, json_encode( $db_data ) );
        update_option( CacheManager::INDEX_OPTION_NAME . '_file_storage', '1' );

        // No fallback file on disk -> falls through to existing DB option.
        $this->assertSame( $db_data, $this->cache_manager->get_index() );

        // Neither file nor DB exists -> returns null cleanly.
        delete_option( CacheManager::INDEX_OPTION_NAME );
        $this->assertNull( $this->cache_manager->get_index() );
    }

    public function test_real_db_failure_logs_once_under_default_and_debug_modes_and_falls_back(): void {
        $log_file = $this->temp_dir . '/kapl-error.log';
        $prev_log = ini_set( 'error_log', $log_file );
        try {
            $real_logger = new Logger();
            $cm          = new CacheManager( $real_logger );
            $data_1      = [ [ 'path' => 'coas/err1.pdf', 'filename' => 'err1.pdf', 'normalized_name' => 'err1' ] ];
            $data_2      = [ [ 'path' => 'coas/err2.pdf', 'filename' => 'err2.pdf', 'normalized_name' => 'err2' ] ];

            $GLOBALS['kapl_test_fail_update_options'][ CacheManager::INDEX_OPTION_NAME ] = true;
            $GLOBALS['wpdb']->last_error = 'Got a packet bigger than max_allowed_packet bytes';

            // 1. Default debug_logging = false: MUST still log the DB error ONCE.
            update_option( Logger::SETTINGS_OPTION_NAME, [ 'debug_logging' => false ] );
            $this->assertTrue( $cm->update_index( $data_1 ) );
            $this->assertFileExists( $this->temp_dir . '/uploads/' . CacheManager::UPLOADS_INDEX_FILENAME );
            $this->assertSame( $data_1, $cm->get_index() );

            $log_contents = file_get_contents( $log_file );
            $this->assertSame( 1, substr_count( $log_contents, 'Got a packet bigger than max_allowed_packet bytes' ) );

            // 2. debug_logging = true: MUST also log the DB error ONCE (no duplicate emissions).
            file_put_contents( $log_file, '' );
            update_option( Logger::SETTINGS_OPTION_NAME, [ 'debug_logging' => true ] );
            $this->assertTrue( $cm->update_index( $data_2 ) );
            $log_contents_debug = file_get_contents( $log_file );
            $this->assertSame( 1, substr_count( $log_contents_debug, 'Got a packet bigger than max_allowed_packet bytes' ) );
        } finally {
            ini_set( 'error_log', (string) $prev_log );
        }
    }

    public function test_update_option_false_with_empty_wpdb_error_distinguishes_match_vs_mismatch(): void {
        $initial = [ [ 'path' => 'coas/init.pdf', 'filename' => 'init.pdf', 'normalized_name' => 'init' ] ];
        $other   = [ [ 'path' => 'coas/other.pdf', 'filename' => 'other.pdf', 'normalized_name' => 'other' ] ];

        $this->assertTrue( $this->cache_manager->update_index( $initial ) );

        // Case A: update_option returns false with empty last_error, AND stored payload does NOT match -> fallback.
        $GLOBALS['kapl_test_fail_update_options'][ CacheManager::INDEX_OPTION_NAME ] = true;
        $GLOBALS['wpdb']->last_error = '';
        $this->assertTrue( $this->cache_manager->update_index( $other ) );
        $this->assertTrue( (bool) get_option( CacheManager::INDEX_OPTION_NAME . '_file_storage', false ) );
        $this->assertSame( $other, $this->cache_manager->get_index() );

        // Case B: stored DB payload matches -> treated as DB success and clears _file_storage.
        unset( $GLOBALS['kapl_test_fail_update_options'][ CacheManager::INDEX_OPTION_NAME ] );
        $this->assertTrue( $this->cache_manager->update_index( $initial ) );
        $this->assertFalse( (bool) get_option( CacheManager::INDEX_OPTION_NAME . '_file_storage', false ) );
        $this->assertSame( $initial, $this->cache_manager->get_index() );
    }
}
