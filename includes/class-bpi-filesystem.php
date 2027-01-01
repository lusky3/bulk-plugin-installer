<?php
/**
 * Filesystem helper for Bulk Plugin Installer.
 *
 * @package BulkPluginInstaller
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Wraps core's direct filesystem class.
 *
 * `WP_Filesystem()` can select FTP and then ask for credentials, which would
 * break undo, the hourly cleanup, WP-CLI and uninstall. The direct class runs
 * the same PHP calls without that step, so this plugin uses it on its own
 * folders (`bpi-tmp` and `bpi-backups`).
 *
 * @since 1.0.8
 */
class BPIFilesystem {

    /**
     * Deepest folder level that a tree delete will descend into.
     */
    private const MAX_DEPTH = 50;

    /**
     * The direct filesystem object, created on first use.
     *
     * @var \WP_Filesystem_Direct|null
     */
    private ?\WP_Filesystem_Direct $direct = null;

    /**
     * Get core's direct filesystem object.
     *
     * Loads the core classes and the permission constants when they are
     * missing, which is the case on uninstall and in WP-CLI.
     *
     * @since 1.0.8
     *
     * @return \WP_Filesystem_Direct Direct filesystem object.
     */
    public function direct(): \WP_Filesystem_Direct {
        if ( null === $this->direct ) {
            $this->loadCore();
            $this->direct = new \WP_Filesystem_Direct( null );
        }

        return $this->direct;
    }

    /**
     * Delete a folder and everything in it, children first.
     *
     * Links are never followed: a link is deleted itself and what it points to
     * is left alone. Stops at the first failure.
     *
     * @since 1.0.8
     *
     * @param string $path Folder path.
     * @return bool True when the folder is gone, false on the first failure.
     */
    public function deleteTree( string $path ): bool {
        if ( is_link( $path ) ) {
            return $this->deleteFile( $path );
        }
        if ( ! is_dir( $path ) ) {
            return false;
        }

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            $iterator->setMaxDepth( self::MAX_DEPTH );

            foreach ( $iterator as $item ) {
                if ( ! $this->deleteItem( $item ) ) {
                    return false;
                }
            }
        } catch ( \UnexpectedValueException $e ) {
            // An unreadable folder cannot be emptied.
            return false;
        }

        return $this->direct()->rmdir( $path, false );
    }

    /**
     * Delete one file or link, and confirm it is gone.
     *
     * `wp_delete_file()` returns nothing before WordPress 6.7, so the result is
     * read from the disk.
     *
     * @since 1.0.8
     *
     * @param string $path File or link path.
     * @return bool True when nothing is left at the path.
     */
    protected function deleteFile( string $path ): bool {
        wp_delete_file( $path );

        return ! file_exists( $path ) && ! is_link( $path );
    }

    /**
     * Delete one entry found by the tree walk.
     *
     * @param \SplFileInfo $item Entry to delete.
     * @return bool True on success.
     */
    private function deleteItem( \SplFileInfo $item ): bool {
        if ( $item->isLink() || ! $item->isDir() ) {
            return $this->deleteFile( $item->getPathname() );
        }

        return $this->direct()->rmdir( $item->getPathname(), false );
    }

    /**
     * Load core's filesystem classes and define the permission constants.
     */
    private function loadCore(): void {
        if ( ! class_exists( 'WP_Filesystem_Base', false ) ) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        }
        if ( ! class_exists( 'WP_Filesystem_Direct', false ) ) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        }
        if ( ! defined( 'FS_CHMOD_DIR' ) ) {
            define( 'FS_CHMOD_DIR', ( is_dir( ABSPATH ) ? fileperms( ABSPATH ) & 0777 : 0 ) | 0755 );
        }
        if ( ! defined( 'FS_CHMOD_FILE' ) ) {
            define( 'FS_CHMOD_FILE', ( is_file( ABSPATH . 'index.php' ) ? fileperms( ABSPATH . 'index.php' ) & 0777 : 0 ) | 0644 );
        }
    }
}
