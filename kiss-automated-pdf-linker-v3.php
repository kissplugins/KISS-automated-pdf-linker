<?php
/**
 * Legacy v3 Entrypoint Compatibility Shim.
 *
 * Intentionally carries no WordPress plugin header so WP Admin -> Plugins lists
 * only the canonical kiss-automated-pdf-linker.php entry. Sites that upgraded from
 * an earlier v3.x install with the suffixed basename active automatically migrate
 * their active plugin option(s) to the canonical basename before loading it.
 *
 * @package KissPlugins\AutomatedPdfLinker
 * @since 3.1.13
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'kapl_migrate_legacy_v3_basename' ) ) {
    /**
     * Migrate legacy suffixed v3 basename entries to the canonical plugin basename
     * across both multisite network activation and single-site activation options.
     *
     * @param string $legacy_file    Absolute path to kiss-automated-pdf-linker-v3.php.
     * @param string $canonical_file Absolute path to kiss-automated-pdf-linker.php.
     * @return bool True if no migration was needed or all needed migrations succeeded; false if a write failed.
     */
    function kapl_migrate_legacy_v3_basename( string $legacy_file, string $canonical_file ): bool {
        if ( ! function_exists( 'plugin_basename' ) ) {
            return false;
        }

        $old_basename = plugin_basename( $legacy_file );
        $new_basename = plugin_basename( $canonical_file );

        if ( '' === $old_basename || '' === $new_basename || $old_basename === $new_basename ) {
            return true;
        }

        $escape = static function ( string $value ): string {
            return function_exists( 'esc_html' )
                ? esc_html( $value )
                : htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
        };

        $all_ok = true;

        // 1. Multisite network-activated plugins (active_sitewide_plugins).
        if (
            function_exists( 'is_multisite' ) &&
            is_multisite() &&
            function_exists( 'get_site_option' ) &&
            function_exists( 'update_site_option' )
        ) {
            $network_plugins = get_site_option( 'active_sitewide_plugins', [] );
            if ( is_array( $network_plugins ) && array_key_exists( $old_basename, $network_plugins ) ) {
                $updated_network = $network_plugins;
                if ( ! array_key_exists( $new_basename, $updated_network ) ) {
                    $updated_network[ $new_basename ] = $updated_network[ $old_basename ];
                }
                unset( $updated_network[ $old_basename ] );

                $saved = update_site_option( 'active_sitewide_plugins', $updated_network );
                if ( ! $saved ) {
                    $after = get_site_option( 'active_sitewide_plugins', [] );
                    if ( is_array( $after ) && array_key_exists( $old_basename, $after ) ) {
                        $all_ok = false;
                        error_log(
                            sprintf(
                                'KAPL: Failed to migrate network-active basename "%s" to "%s" in active_sitewide_plugins. Please reactivate KISS Automated PDF Linker in Network Admin -> Plugins.',
                                $old_basename,
                                $new_basename
                            )
                        );
                        if ( function_exists( 'add_action' ) ) {
                            add_action(
                                'network_admin_notices',
                                static function () use ( $old_basename, $new_basename, $escape ): void {
                                    echo '<div class="notice notice-warning"><p>';
                                    echo '<strong>KISS Automated PDF Linker:</strong> ';
                                    echo 'Automatic network activation migration from <code>' . $escape( $old_basename ) . '</code> to <code>' . $escape( $new_basename ) . '</code> failed. ';
                                    echo 'Please open <strong>Network Admin &rarr; Plugins</strong> and reactivate <strong>KISS Automated PDF Linker</strong> to prevent deactivation.';
                                    echo '</p></div>';
                                }
                            );
                        }
                    }
                }
            }
        }

        // 2. Site-level active plugins (active_plugins).
        if ( function_exists( 'get_option' ) && function_exists( 'update_option' ) ) {
            $active_plugins = get_option( 'active_plugins', [] );
            if ( is_array( $active_plugins ) && in_array( $old_basename, $active_plugins, true ) ) {
                $updated_active = [];
                foreach ( $active_plugins as $plugin_file ) {
                    $updated_active[] = ( $plugin_file === $old_basename ) ? $new_basename : $plugin_file;
                }
                $updated_active = array_values( array_unique( $updated_active ) );
                sort( $updated_active );

                $saved = update_option( 'active_plugins', $updated_active );
                if ( ! $saved ) {
                    $after = get_option( 'active_plugins', [] );
                    if ( is_array( $after ) && in_array( $old_basename, $after, true ) ) {
                        $all_ok = false;
                        error_log(
                            sprintf(
                                'KAPL: Failed to migrate active basename "%s" to "%s" in active_plugins. Please reactivate KISS Automated PDF Linker in Plugins.',
                                $old_basename,
                                $new_basename
                            )
                        );
                        if ( function_exists( 'add_action' ) ) {
                            add_action(
                                'admin_notices',
                                static function () use ( $old_basename, $new_basename, $escape ): void {
                                    echo '<div class="notice notice-warning"><p>';
                                    echo '<strong>KISS Automated PDF Linker:</strong> ';
                                    echo 'Automatic plugin activation migration from <code>' . $escape( $old_basename ) . '</code> to <code>' . $escape( $new_basename ) . '</code> failed. ';
                                    echo 'Please open <strong>Plugins</strong> and reactivate <strong>KISS Automated PDF Linker</strong> to prevent deactivation.';
                                    echo '</p></div>';
                                }
                            );
                        }
                    }
                }
            }
        }

        return $all_ok;
    }
}

$kapl_canonical_file = __DIR__ . '/kiss-automated-pdf-linker.php';
kapl_migrate_legacy_v3_basename( __FILE__, $kapl_canonical_file );

if ( file_exists( $kapl_canonical_file ) ) {
    require_once $kapl_canonical_file;
}
