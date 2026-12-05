<?php
/**
 * Cache Manager Service
 *
 * @package KissPlugins\AutomatedPdfLinker
 * @since 3.0.0
 */

namespace KissPlugins\AutomatedPdfLinker\Services;

use KissPlugins\AutomatedPdfLinker\Utils\Logger;

/**
 * Cache Manager Class
 *
 * Handles PDF index caching with multiple storage strategies.
 *
 * @since 3.0.0
 */
class CacheManager {

    /**
     * Index option name.
     */
    const INDEX_OPTION_NAME = 'kapl_pdf_index';

    /**
     * Legacy plugin-root index filename (read/cleanup compatibility only).
     */
    const INDEX_FILE_PATH = 'pdf-index.json';

    /**
     * Uploads directory fallback index filename.
     */
    const UPLOADS_INDEX_FILENAME = 'kapl-pdf-index.json';

    /**
     * Index version option name.
     */
    const INDEX_VERSION_OPTION_NAME = 'kapl_pdf_index_version';

    /**
     * Current index version.
     */
    const CURRENT_INDEX_VERSION = '3.1.0';

    /**
     * Logger instance.
     *
     * @var Logger
     */
    private $logger;

    /**
     * Plugin directory path.
     *
     * @var string
     */
    private $plugin_dir;

    /**
     * Constructor.
     *
     * @param Logger $logger Logger instance.
     */
    public function __construct( Logger $logger ) {
        $this->logger = $logger;

        // Set plugin directory with fallback.
        if ( function_exists( 'plugin_dir_path' ) ) {
            if ( defined( 'KAPL_PLUGIN_DIR' ) ) {
                $this->plugin_dir = KAPL_PLUGIN_DIR;
            } else {
                $this->plugin_dir = \plugin_dir_path( dirname( dirname( __DIR__ ) ) . '/kiss-automated-pdf-linker.php' );
            }
        } elseif ( defined( 'KAPL_PLUGIN_DIR' ) ) {
            $this->plugin_dir = KAPL_PLUGIN_DIR;
        } else {
            $this->plugin_dir = dirname( dirname( __DIR__ ) ) . '/';
        }

        $this->logger->debug( 'CacheManager initialized with plugin_dir: ' . $this->plugin_dir );
    }

    /**
     * Get PDF index from cache.
     *
     * @return array|null PDF index data or null if not found.
     */
    public function get_index(): ?array {
        // If WordPress functions aren't available, use file storage.
        if ( ! function_exists( 'get_option' ) ) {
            $this->logger->debug( 'WordPress functions not available, using file storage.' );
            return $this->load_index_from_file();
        }

        // Check if we're using file-based storage.
        $is_file_storage = (bool) \get_option( self::INDEX_OPTION_NAME . '_file_storage', false );

        if ( $is_file_storage ) {
            $this->logger->debug( 'Using file-based storage for PDF index.' );
            $file_index = $this->load_index_from_file();
            if ( null !== $file_index ) {
                return $file_index;
            }

            // Warm fallback-only upgrade resilience: if the fallback file was wiped
            // (e.g. during plugin directory replacement), fall through to any existing DB copy.
            $this->logger->warn( 'File storage flag is enabled, but fallback index file is missing or unreadable; checking database option.' );
        }

        $index_json = \get_option( self::INDEX_OPTION_NAME, null );
        if ( null === $index_json || false === $index_json || ! is_string( $index_json ) ) {
            return null;
        }

        // Self-describing payload decode: raw JSON always starts with '[' or '{';
        // compressed payloads are unprefixed base64_encode( gzcompress( ... ) ).
        $trimmed    = ltrim( $index_json );
        $first_char = '' !== $trimmed ? $trimmed[0] : '';

        if ( '[' === $first_char || '{' === $first_char ) {
            return $this->decode_index( $index_json );
        }

        return $this->decompress_index( $index_json );
    }

    /**
     * Check if index needs migration to include new metadata fields.
     *
     * @return bool True if index needs migration, false otherwise.
     */
    public function needs_index_migration(): bool {
        if ( ! function_exists( 'get_option' ) ) {
            return false;
        }

        $index_version   = \get_option( self::INDEX_VERSION_OPTION_NAME, '3.0.0' );
        $needs_migration = version_compare( $index_version, self::CURRENT_INDEX_VERSION, '<' );

        if ( $needs_migration ) {
            $this->logger->info( "Index migration needed: current version {$index_version}, target version " . self::CURRENT_INDEX_VERSION );
        }

        return $needs_migration;
    }

    /**
     * Update PDF index in cache.
     *
     * @param array $index_data PDF index data.
     * @return bool True on success, false on failure.
     */
    public function update_index( array $index_data ): bool {
        $this->logger->debug( 'Updating PDF index with ' . count( $index_data ) . ' items.' );

        if ( function_exists( 'wp_json_encode' ) ) {
            $index_json = \wp_json_encode( $index_data );
        } else {
            $index_json = \json_encode( $index_data );
        }

        if ( false === $index_json ) {
            $this->logger->error( 'Failed to encode PDF index to JSON.', true );
            return false;
        }

        $json_size = strlen( $index_json );
        $this->logger->debug( "JSON data size: {$json_size} bytes (" . round( $json_size / 1024, 2 ) . ' KB)' );

        // If WordPress functions aren't available, always use file storage.
        if ( ! function_exists( 'update_option' ) ) {
            $this->logger->debug( 'WordPress functions not available, using file storage.' );
            return $this->save_index_to_file( $index_data );
        }

        \update_option( self::INDEX_VERSION_OPTION_NAME, self::CURRENT_INDEX_VERSION, 'no' );

        // Check if the JSON is too large (WordPress typically has issues with options > 1MB).
        if ( $json_size > 1000000 ) {
            return $this->save_compressed_index( $index_json, $index_data );
        }

        return $this->save_uncompressed_index( $index_json, $index_data );
    }

    /**
     * Clear PDF index from cache.
     *
     * @return bool True on success, false on failure.
     */
    public function clear_index(): bool {
        $upload_path = $this->get_uploads_index_file_path();

        return $this->with_file_storage_lock(
            $upload_path,
            function () use ( $upload_path ): bool {
                $result = true;

                if ( function_exists( 'delete_option' ) ) {
                    $had_db_option = function_exists( 'get_option' ) && null !== \get_option( self::INDEX_OPTION_NAME, null );
                    $deleted_main  = \delete_option( self::INDEX_OPTION_NAME );
                    if ( $had_db_option && ! $deleted_main ) {
                        $still_exists = function_exists( 'get_option' ) && null !== \get_option( self::INDEX_OPTION_NAME, null );
                        if ( $still_exists ) {
                            $result = false;
                        }
                    }
                    \delete_option( self::INDEX_OPTION_NAME . '_compressed' );
                    \delete_option( self::INDEX_OPTION_NAME . '_file_storage' );
                }

                if ( null !== $upload_path && file_exists( $upload_path ) ) {
                    $file_result = @unlink( $upload_path );
                    $result      = $result && $file_result;
                }

                if ( $this->can_use_legacy_plugin_file() ) {
                    $legacy_path = $this->get_legacy_index_file_path();
                    if ( $legacy_path !== $upload_path && file_exists( $legacy_path ) ) {
                        $legacy_result = @unlink( $legacy_path );
                        $result        = $result && $legacy_result;
                    }
                }

                $this->logger->info( 'PDF index cleared from cache.' );
                return $result;
            }
        );
    }

    /**
     * Decompress index data.
     *
     * @param string $compressed_data Base64 encoded compressed data.
     * @return array|null Decompressed index data or null on failure.
     */
    private function decompress_index( string $compressed_data ): ?array {
        $this->logger->debug( 'Loading compressed PDF index.' );

        $decoded_data = base64_decode( $compressed_data, true );
        if ( false === $decoded_data ) {
            $this->logger->error( 'Failed to base64 decode compressed index.' );
            return null;
        }

        $index_json = @gzuncompress( $decoded_data );
        if ( false === $index_json ) {
            $this->logger->error( 'Failed to decompress PDF index.' );
            return null;
        }

        $this->logger->debug( 'Successfully decompressed PDF index.' );
        return $this->decode_index( $index_json );
    }

    /**
     * Decode JSON index data.
     *
     * @param string $index_json JSON encoded index data.
     * @return array|null Decoded index data or null on failure.
     */
    private function decode_index( string $index_json ): ?array {
        $index_data = json_decode( $index_json, true );

        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $index_data ) ) {
            $this->logger->error( 'Error decoding PDF index JSON - ' . json_last_error_msg() );
            return null;
        }

        return $index_data;
    }

    /**
     * Save compressed index data.
     *
     * @param string $index_json JSON encoded index data.
     * @param array  $index_data Original index data for file fallback.
     * @return bool True on success, false on failure.
     */
    private function save_compressed_index( string $index_json, array $index_data ): bool {
        $this->logger->debug( 'JSON data too large, attempting to compress.' );

        $compressed_data = gzcompress( $index_json, 6 );
        if ( false === $compressed_data ) {
            $this->logger->error( 'Failed to compress PDF index data.', true );
            return $this->save_index_to_file( $index_data );
        }

        $compressed_size = strlen( $compressed_data );
        $this->logger->debug( "Compressed size: {$compressed_size} bytes (" . round( $compressed_size / 1024, 2 ) . ' KB)' );

        if ( function_exists( 'update_option' ) ) {
            $payload = base64_encode( $compressed_data );
            if ( $this->save_index_to_database( $payload, true ) ) {
                return true;
            }
        }

        return $this->save_index_to_file( $index_data );
    }

    /**
     * Save uncompressed index data.
     *
     * @param string $index_json JSON encoded index data.
     * @param array  $index_data Original index data for file fallback.
     * @return bool True on success, false on failure.
     */
    private function save_uncompressed_index( string $index_json, array $index_data ): bool {
        if ( function_exists( 'update_option' ) ) {
            if ( $this->save_index_to_database( $index_json, false ) ) {
                return true;
            }
        }

        return $this->save_index_to_file( $index_data );
    }

    /**
     * Persist index payload to the WordPress options table, treating unchanged values
     * as success and clearing any sticky file-storage flag without racing file unlinks.
     *
     * @param string $payload       Encoded payload (raw JSON or unprefixed base64 gzcompress).
     * @param bool   $is_compressed Whether the payload is compressed.
     * @return bool True on DB persistence + flag transition success, false on genuine failure.
     */
    private function save_index_to_database( string $payload, bool $is_compressed ): bool {
        $current_value  = function_exists( 'get_option' ) ? \get_option( self::INDEX_OPTION_NAME, null ) : null;
        $payload_stored = false;

        if ( $current_value === $payload ) {
            $payload_stored = true;
            $this->logger->debug( 'PDF index payload is unchanged in database; skipping redundant write.' );
        } else {
            $updated = \update_option( self::INDEX_OPTION_NAME, $payload, 'no' );
            if ( $updated ) {
                $payload_stored = true;
            } else {
                $db_error = $this->get_wpdb_last_error();
                if ( '' === $db_error && function_exists( 'get_option' ) && \get_option( self::INDEX_OPTION_NAME, null ) === $payload ) {
                    $payload_stored = true;
                } else {
                    $label      = $is_compressed ? 'compressed PDF index' : 'PDF index';
                    $err_detail = '' !== $db_error
                        ? " DB error: {$db_error}"
                        : ' (wpdb->last_error empty; stored value did not match payload).';
                    $this->logger->error(
                        "Failed to save {$label} to database (payload size: " . strlen( $payload ) . " bytes).{$err_detail}",
                        true
                    );
                    return false;
                }
            }
        }

        if ( ! $payload_stored ) {
            return false;
        }

        // Maintain _compressed metadata as a compatibility hint for older readers.
        if ( $is_compressed ) {
            if ( ! function_exists( 'get_option' ) || ! (bool) \get_option( self::INDEX_OPTION_NAME . '_compressed', false ) ) {
                \update_option( self::INDEX_OPTION_NAME . '_compressed', true, 'no' );
            }
        } else {
            if ( function_exists( 'delete_option' ) && ( ! function_exists( 'get_option' ) || (bool) \get_option( self::INDEX_OPTION_NAME . '_compressed', false ) ) ) {
                \delete_option( self::INDEX_OPTION_NAME . '_compressed' );
            }
        }

        // Clear any sticky _file_storage flag. Do NOT unlink fallback files here: once the flag
        // is cleared, get_index() reads strictly from DB, eliminating the late-unlink race window.
        if ( ! $this->clear_file_storage_flag() ) {
            return false;
        }

        $this->logger->info(
            $is_compressed
                ? 'Successfully saved compressed PDF index.'
                : 'Successfully saved PDF index.'
        );
        return true;
    }

    /**
     * Clear the sticky file-storage flag when transitioning back to database storage.
     *
     * @return bool True if flag is absent or successfully deleted, false if deletion failed.
     */
    private function clear_file_storage_flag(): bool {
        if ( ! function_exists( 'get_option' ) || ! (bool) \get_option( self::INDEX_OPTION_NAME . '_file_storage', false ) ) {
            return true;
        }

        if ( ! function_exists( 'delete_option' ) || ! \delete_option( self::INDEX_OPTION_NAME . '_file_storage' ) ) {
            if ( ! (bool) \get_option( self::INDEX_OPTION_NAME . '_file_storage', false ) ) {
                return true;
            }

            $db_error   = $this->get_wpdb_last_error();
            $err_detail = '' !== $db_error ? " DB error: {$db_error}" : '';
            $this->logger->error( "Failed to clear file storage flag after database save.{$err_detail}", true );
            return false;
        }

        return true;
    }

    /**
     * Save index to file as fallback using atomic temp-file + rename publication.
     *
     * @param array $index_data Index data to save.
     * @return bool True on success, false on failure.
     */
    private function save_index_to_file( array $index_data ): bool {
        $this->logger->debug( 'Attempting file-based storage as fallback.' );

        if ( function_exists( 'wp_json_encode' ) ) {
            $json_data = \wp_json_encode( $index_data );
        } else {
            $json_data = \json_encode( $index_data );
        }

        if ( false === $json_data ) {
            $this->logger->error( 'Failed to encode index data for file storage.', true );
            return false;
        }

        $file_path = $this->get_writable_index_file_path();
        if ( null === $file_path ) {
            return false;
        }

        return $this->with_file_storage_lock(
            $file_path,
            function () use ( $file_path, $json_data ): bool {
                $tmp_path      = $file_path . '.tmp.' . getmypid() . '.' . str_replace( '.', '', uniqid( '', true ) );
                $bytes_written = @file_put_contents( $tmp_path, $json_data, LOCK_EX );
                if ( false === $bytes_written ) {
                    @unlink( $tmp_path );
                    $this->logger->error( "Failed to write temporary index file: {$tmp_path}", true );
                    return false;
                }

                if ( ! @rename( $tmp_path, $file_path ) ) {
                    @unlink( $tmp_path );
                    $this->logger->error( "Failed to atomically publish index file to: {$file_path}", true );
                    return false;
                }

                $this->logger->info( "Wrote {$bytes_written} bytes to index file: {$file_path}" );

                // Persist file-storage flag if WordPress options are available.
                if ( function_exists( 'update_option' ) ) {
                    $already_flagged = function_exists( 'get_option' ) && (bool) \get_option( self::INDEX_OPTION_NAME . '_file_storage', false );
                    if ( ! $already_flagged ) {
                        $flag_ok = \update_option( self::INDEX_OPTION_NAME . '_file_storage', true, 'no' );
                        if ( ! $flag_ok && ! ( function_exists( 'get_option' ) && (bool) \get_option( self::INDEX_OPTION_NAME . '_file_storage', false ) ) ) {
                            $db_error   = $this->get_wpdb_last_error();
                            $err_detail = '' !== $db_error ? " DB error: {$db_error}" : '';
                            $this->logger->error( "Wrote fallback index file, but failed to persist file storage flag.{$err_detail}", true );
                            return false;
                        }
                    }
                }

                return true;
            }
        );
    }

    /**
     * Coordinate fallback file-storage writes and explicit clears with an advisory lock
     * on a sibling lockfile so concurrent clear_index() and save_index_to_file() calls
     * cannot leave a truthy file-storage flag with a missing fallback file.
     *
     * @param string|null $target_file_path Target fallback index file path, if available.
     * @param callable    $callback         Critical section returning bool.
     * @return bool Result returned by $callback.
     */
    private function with_file_storage_lock( ?string $target_file_path, callable $callback ): bool {
        $lock_handle = null;

        if ( null !== $target_file_path ) {
            $lock_dir = dirname( $target_file_path );
            if ( is_dir( $lock_dir ) && is_writable( $lock_dir ) ) {
                $lock_path   = $lock_dir . '/' . self::UPLOADS_INDEX_FILENAME . '.lock';
                $lock_handle = @fopen( $lock_path, 'c' );
                if ( ! is_resource( $lock_handle ) ) {
                    $this->logger->error( "Failed to open file-storage lockfile: {$lock_path}", true );
                    return false;
                }
                if ( ! @flock( $lock_handle, LOCK_EX ) ) {
                    @fclose( $lock_handle );
                    $this->logger->error( "Failed to acquire exclusive file-storage lock: {$lock_path}", true );
                    return false;
                }
            }
        }

        try {
            return (bool) $callback();
        } finally {
            if ( is_resource( $lock_handle ) ) {
                @flock( $lock_handle, LOCK_UN );
                @fclose( $lock_handle );
            }
        }
    }

    /**
     * Load index from file (checks uploads fallback first, then single-site legacy fallback).
     *
     * @return array|null Index data or null on failure.
     */
    private function load_index_from_file(): ?array {
        $candidates  = [];
        $upload_path = $this->get_uploads_index_file_path();

        if ( null !== $upload_path ) {
            $candidates[] = $upload_path;
        }

        if ( $this->can_use_legacy_plugin_file() ) {
            $legacy_path = $this->get_legacy_index_file_path();
            if ( $legacy_path !== $upload_path ) {
                $candidates[] = $legacy_path;
            }
        }

        foreach ( $candidates as $file_path ) {
            if ( ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
                $this->logger->debug( "Index file does not exist or is not readable: {$file_path}" );
                continue;
            }

            $json_data = @file_get_contents( $file_path );
            if ( false === $json_data ) {
                $this->logger->error( "Failed to read index file: {$file_path}" );
                continue;
            }

            $index_data = json_decode( $json_data, true );
            if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $index_data ) ) {
                $this->logger->error( 'Failed to decode JSON from index file: ' . json_last_error_msg() );
                continue;
            }

            $this->logger->debug( 'Successfully loaded ' . count( $index_data ) . " items from index file: {$file_path}" );
            return $index_data;
        }

        return null;
    }

    /**
     * Check whether WordPress uploads directory API is available.
     *
     * @return bool
     */
    private function is_wordpress_uploads_available(): bool {
        return function_exists( 'wp_get_upload_dir' ) || function_exists( 'wp_upload_dir' );
    }

    /**
     * Discover the per-site uploads fallback index path without creating directories
     * or requiring write permissions (safe for reads and cleanup).
     *
     * @return string|null Full path to uploads/kapl-pdf-index.json or null if unavailable.
     */
    private function get_uploads_index_file_path(): ?string {
        if ( ! $this->is_wordpress_uploads_available() ) {
            return null;
        }

        $upload_dir = function_exists( 'wp_get_upload_dir' )
            ? \wp_get_upload_dir()
            : \wp_upload_dir( null, false );

        if ( ! is_array( $upload_dir ) || empty( $upload_dir['basedir'] ) || ! is_string( $upload_dir['basedir'] ) ) {
            return null;
        }

        $basedir = rtrim( $upload_dir['basedir'], '/\\' );
        if ( '' === $basedir || ! is_dir( $basedir ) ) {
            return null;
        }

        return $basedir . '/' . self::UPLOADS_INDEX_FILENAME;
    }

    /**
     * Get the legacy plugin-root index file path.
     *
     * @return string
     */
    private function get_legacy_index_file_path(): string {
        return rtrim( $this->plugin_dir, '/\\' ) . '/' . self::INDEX_FILE_PATH;
    }

    /**
     * Whether legacy plugin-root fallback reads/deletions are safe (disabled on multisite
     * to prevent cross-site reads or deletions in the shared plugin directory).
     *
     * @return bool
     */
    private function can_use_legacy_plugin_file(): bool {
        return ! ( function_exists( 'is_multisite' ) && \is_multisite() );
    }

    /**
     * Resolve a writable fallback index file path for new writes.
     * When WordPress uploads API is present, never falls back into the shared plugin directory.
     *
     * @return string|null Writable file path or null on failure.
     */
    private function get_writable_index_file_path(): ?string {
        if ( $this->is_wordpress_uploads_available() ) {
            $upload_path = $this->get_uploads_index_file_path();
            if ( null === $upload_path ) {
                $this->logger->error( 'Uploads base directory is unavailable for fallback index storage.', true );
                return null;
            }

            $parent_dir = dirname( $upload_path );
            if ( ! is_writable( $parent_dir ) || ( file_exists( $upload_path ) && ! is_writable( $upload_path ) ) ) {
                $this->logger->error( "Uploads fallback index path is not writable: {$upload_path}", true );
                return null;
            }

            return $upload_path;
        }

        $legacy_path = $this->get_legacy_index_file_path();
        $parent_dir  = dirname( $legacy_path );
        if ( ! is_dir( $parent_dir ) || ! is_writable( $parent_dir ) || ( file_exists( $legacy_path ) && ! is_writable( $legacy_path ) ) ) {
            $this->logger->error( "Fallback index path is not writable: {$legacy_path}", true );
            return null;
        }

        return $legacy_path;
    }

    /**
     * Retrieve the last database error from global $wpdb if present.
     *
     * @return string
     */
    private function get_wpdb_last_error(): string {
        global $wpdb;

        if ( is_object( $wpdb ) && isset( $wpdb->last_error ) && is_string( $wpdb->last_error ) ) {
            return trim( $wpdb->last_error );
        }

        return '';
    }
}
