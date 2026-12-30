<?php
/**
 * Rollback Manager for Bulk Plugin Installer.
 *
 * Handles per-plugin backup and restore for updates, and cleanup
 * of partially installed files for failed new installs. All file
 * operations go through protected methods that use WP_Filesystem
 * in production and can be overridden for testing.
 *
 * @package BulkPluginInstaller
 */

// Abort if this file is called directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Manages plugin directory backup, restore, and cleanup operations.
 *
 * Before an update, the existing plugin directory is copied to a
 * backup location under `wp-content/bpi-backups/`. On failure the
 * backup is restored; on success it is cleaned up.
 *
 * @since 1.0.0
 */
class BPIRollbackManager {

    /**
     * Create a backup of a plugin directory.
     *
     * Copies the entire plugin directory to `wp-content/bpi-backups/`
     * with a unique timestamped name.
     *
     * @param string $plugin_dir Absolute path to the plugin directory.
     * @return string|\WP_Error Backup directory path on success, WP_Error on failure.
     *
     * @since 1.0.0
     */
    public function createBackup( string $plugin_dir ): string|\WP_Error {
        $plugin_dir = rtrim( $plugin_dir, '/\\' );

        if ( ! $this->dirExists( $plugin_dir ) ) {
            return new \WP_Error(
                'backup_source_missing',
                sprintf(
                    /* translators: %s: plugin directory path */
                    __( 'Cannot create backup: source directory "%s" does not exist.', 'bulk-plugin-installer' ),
                    $plugin_dir
                )
            );
        }

        $backup_base = $this->getBackupBaseDir();

        if ( ! $this->dirExists( $backup_base ) && ! $this->mkdir( $backup_base ) ) {
            return new \WP_Error(
                'backup_dir_failed',
                __( 'Cannot create backup directory.', 'bulk-plugin-installer' )
            );
        }

        return $this->performBackupCopy( $plugin_dir, $backup_base );
    }

    /**
     * Perform the actual backup copy operation.
     *
     * @param string $plugin_dir  Source plugin directory.
     * @param string $backup_base Base backup directory.
     * @return string|\WP_Error Backup path on success, WP_Error on failure.
     */
    private function performBackupCopy( string $plugin_dir, string $backup_base ): string|\WP_Error {
        $dir_name    = basename( $plugin_dir );
        $backup_path = trailingslashit( $backup_base ) . $dir_name . '_' . time() . '_' . wp_generate_password( 6, false );

        $copied = $this->copyDir( $plugin_dir, $backup_path );

        if ( ! $copied ) {
            return new \WP_Error(
                'backup_copy_failed',
                sprintf(
                    /* translators: %s: plugin directory name */
                    __( 'Failed to create backup of "%s".', 'bulk-plugin-installer' ),
                    $dir_name
                )
            );
        }

        return $backup_path;
    }

    /**
     * Restore a plugin directory from a backup.
     *
     * Copies the backup next to the plugin directory and swaps it in,
     * so the current plugin stays in place if the copy fails.
     *
     * @param string $backup_path Absolute path to the backup directory.
     * @param string $plugin_dir  Absolute path to the plugin directory.
     * @return bool|\WP_Error True on success, WP_Error on failure.
     *
     * @since 1.0.0
     */
    public function restoreBackup( string $backup_path, string $plugin_dir ): bool|\WP_Error {
        $backup_path = rtrim( $backup_path, '/\\' );
        $plugin_dir  = rtrim( $plugin_dir, '/\\' );

        if ( ! $this->dirExists( $backup_path ) ) {
            return new \WP_Error(
                'restore_backup_missing',
                sprintf(
                    /* translators: %s: backup path */
                    __( 'Cannot restore: backup directory "%s" does not exist.', 'bulk-plugin-installer' ),
                    $backup_path
                )
            );
        }

        return $this->performRestore( $backup_path, $plugin_dir );
    }

    /**
     * Perform the actual restore operation.
     *
     * The backup is copied to a temporary sibling folder first and then
     * swapped in, so a failed copy never leaves the site without the plugin.
     *
     * @param string $backup_path Backup directory path.
     * @param string $plugin_dir  Target plugin directory path.
     * @return bool|\WP_Error True on success, WP_Error on failure.
     */
    private function performRestore( string $backup_path, string $plugin_dir ): bool|\WP_Error {
        // A folder that cannot be emptied cannot be swapped out cleanly: fail before touching anything.
        if ( $this->dirExists( $plugin_dir ) && ! $this->isWritableDir( $plugin_dir ) ) {
            return $this->removeCurrentFailedError( $plugin_dir );
        }

        $suffix = wp_generate_password( 6, false );
        $temp   = $plugin_dir . '.bpi-restore-' . $suffix;

        if ( ! $this->copyDir( $backup_path, $temp ) ) {
            $this->discardDir( $temp );
            return new \WP_Error(
                'restore_copy_failed',
                __( 'Failed to restore plugin from backup.', 'bulk-plugin-installer' )
            );
        }

        $old = '';
        if ( $this->dirExists( $plugin_dir ) ) {
            $old = $plugin_dir . '.bpi-old-' . $suffix;
            if ( ! $this->renameDir( $plugin_dir, $old ) ) {
                $this->discardDir( $temp );
                return $this->removeCurrentFailedError( $plugin_dir );
            }
        }

        if ( ! $this->renameDir( $temp, $plugin_dir ) ) {
            if ( '' !== $old ) {
                $this->renameDir( $old, $plugin_dir );
            }
            $this->discardDir( $temp );
            return new \WP_Error(
                'restore_copy_failed',
                __( 'Failed to restore plugin from backup.', 'bulk-plugin-installer' )
            );
        }

        $this->discardDir( $old );

        return true;
    }

    /**
     * Error for a plugin folder that could not be moved out of the way.
     *
     * @param string $plugin_dir Plugin directory path.
     * @return \WP_Error The error.
     */
    private function removeCurrentFailedError( string $plugin_dir ): \WP_Error {
        return new \WP_Error(
            'restore_delete_failed',
            sprintf(
                /* translators: %s: plugin directory path */
                __( 'Failed to remove current plugin directory "%s" during restore.', 'bulk-plugin-installer' ),
                $plugin_dir
            )
        );
    }

    /**
     * Delete a directory if it exists. An empty path is ignored.
     *
     * @param string $path Directory path.
     */
    private function discardDir( string $path ): void {
        if ( '' !== $path && $this->dirExists( $path ) ) {
            $this->deleteDir( $path );
        }
    }

    /**
     * Remove a backup directory after a successful operation.
     *
     * @param string $backup_path Absolute path to the backup directory.
     *
     * @since 1.0.0
     */
    public function cleanupBackup( string $backup_path ): void {
        $backup_path = rtrim( $backup_path, '/\\' );

        if ( $this->dirExists( $backup_path ) ) {
            $this->deleteDir( $backup_path );
        }
    }

    /**
     * Delete backup folders older than a maximum age.
     *
     * Only direct children of the backup folder are considered. A child is
     * deleted when it is a real directory (not a symlink), its name ends in
     * `_<unix time>_<6 chars>`, that time is older than the maximum age, and
     * its path is not in the keep list. A folder that cannot be deleted is
     * retried on the next run.
     *
     * @param int      $max_age Maximum age in seconds.
     * @param string[] $keep    Backup paths that must not be deleted.
     */
    public function cleanupOldBackups( int $max_age, array $keep = array() ): void {
        $base = rtrim( $this->getBackupBaseDir(), '/\\' );
        if ( ! is_dir( $base ) ) {
            return;
        }

        $entries = scandir( $base );
        if ( false === $entries ) {
            return;
        }

        $keep_real = $this->resolveKeepPaths( $keep );

        foreach ( $entries as $entry ) {
            $path = $base . '/' . $entry;
            if ( $this->isExpiredBackup( $path, $entry, $max_age, $keep_real ) ) {
                $this->deleteDir( $path );
            }
        }
    }

    /**
     * Resolve the keep list to real paths where possible.
     *
     * @param string[] $keep Backup paths that must not be deleted.
     * @return string[] Resolved paths.
     */
    private function resolveKeepPaths( array $keep ): array {
        $resolved = array();
        foreach ( $keep as $path ) {
            $real       = realpath( (string) $path );
            $resolved[] = false !== $real ? $real : rtrim( (string) $path, '/\\' );
        }
        return $resolved;
    }

    /**
     * Unix time encoded in a backup folder name, or null for any other entry.
     *
     * Only real directories (not symlinks) named `..._<unix time>_<6 chars>` qualify.
     *
     * @param string $path  Full path of the entry.
     * @param string $entry Entry name.
     * @return int|null Backup creation time, null if the entry is not a backup folder.
     */
    private function backupTimestamp( string $path, string $entry ): ?int {
        if ( '.' === $entry || '..' === $entry || is_link( $path ) || ! is_dir( $path ) ) {
            return null;
        }
        if ( 1 !== preg_match( '/_(\d{10,})_[A-Za-z0-9]{6}$/', $entry, $m ) ) {
            return null;
        }
        return (int) $m[1];
    }

    /**
     * Whether a backup folder is older than the maximum age and not on the keep list.
     *
     * @param string   $path      Full path of the entry.
     * @param string   $entry     Entry name.
     * @param int      $max_age   Maximum age in seconds.
     * @param string[] $keep_real Resolved paths that must not be deleted.
     * @return bool True if it should be deleted.
     */
    private function isExpiredBackup( string $path, string $entry, int $max_age, array $keep_real ): bool {
        $created = $this->backupTimestamp( $path, $entry );
        if ( null === $created || time() - $created <= $max_age ) {
            return false;
        }
        return ! in_array( $path, $keep_real, true ) && ! in_array( realpath( $path ), $keep_real, true );
    }

    /**
     * Remove a partially installed plugin directory.
     *
     * Used to clean up after a failed new install.
     *
     * @param string $plugin_dir Absolute path to the plugin directory.
     *
     * @since 1.0.0
     */
    public function removePartialInstall( string $plugin_dir ): void {
        $plugin_dir = rtrim( $plugin_dir, '/\\' );

        if ( $this->dirExists( $plugin_dir ) ) {
            $this->deactivateFolderPlugins( basename( $plugin_dir ) );
            $this->deleteDir( $plugin_dir );
        }
    }

    /**
     * Deactivate every active plugin file that lives in a plugin folder.
     *
     * Covers site-active and network-active entries, so removing the folder
     * does not leave a stale `active_plugins` entry behind.
     *
     * @param string $slug Plugin folder name.
     *
     * @since 1.0.7
     */
    protected function deactivateFolderPlugins( string $slug ): void {
        $files = $this->activeFolderFiles( $slug . '/' );
        if ( array() !== $files ) {
            $this->callDeactivatePlugins( $files );
        }
    }

    /**
     * Active plugin files (site-active and network-active) whose path starts with a prefix.
     *
     * @param string $prefix Folder prefix, such as `my-plugin/`.
     * @return string[] Plugin files relative to the plugins directory.
     *
     * @since 1.0.7
     */
    private function activeFolderFiles( string $prefix ): array {
        $files = $this->filterByPrefix( (array) get_option( 'active_plugins', array() ), $prefix );

        if ( function_exists( 'is_multisite' ) && is_multisite() ) {
            $network = (array) get_site_option( 'active_sitewide_plugins', array() );
            $files   = array_merge( $files, $this->filterByPrefix( array_keys( $network ), $prefix ) );
        }

        return array_values( array_unique( $files ) );
    }

    /**
     * Keep the string entries that start with a prefix.
     *
     * @param array  $entries Candidate plugin files.
     * @param string $prefix  Required prefix.
     * @return string[] Matching entries.
     *
     * @since 1.0.7
     */
    private function filterByPrefix( array $entries, string $prefix ): array {
        return array_values(
            array_filter(
                $entries,
                static fn( $entry ): bool => is_string( $entry ) && 0 === strpos( $entry, $prefix )
            )
        );
    }

    /**
     * Load the plugin API if needed and deactivate plugin files, site and network.
     *
     * @param string[] $files Plugin files relative to the plugins directory.
     *
     * @since 1.0.7
     */
    private function callDeactivatePlugins( array $files ): void {
        if ( ! function_exists( 'deactivate_plugins' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if ( function_exists( 'deactivate_plugins' ) ) {
            // Silent: do not run the plugin's own deactivation code. Null covers both site and network.
            deactivate_plugins( $files, true, null );
        }
    }

    // ------------------------------------------------------------------
    // Protected filesystem methods (overridable for testing)
    // ------------------------------------------------------------------

    /**
     * Get the base directory for backups.
     *
     * @return string Absolute path to the backups directory.
     */
    protected function getBackupBaseDir(): string {
        return WP_CONTENT_DIR . '/bpi-backups';
    }

    /**
     * Check if a directory exists.
     *
     * @param string $path Directory path.
     * @return bool True if the directory exists.
     */
    protected function dirExists( string $path ): bool {
        return is_dir( $path );
    }

    /**
     * Create a directory.
     *
     * @param string $path Directory path.
     * @return bool True on success.
     */
    protected function mkdir( string $path ): bool {
        return wp_mkdir_p( $path );
    }

    /**
     * Recursively copy a directory.
     *
     * @param string $source      Source directory path.
     * @param string $destination Destination directory path.
     * @return bool True on success.
     */
    protected function copyDir( string $source, string $destination ): bool {
        return $this->recursiveCopy( $source, $destination );
    }

    /**
     * Check whether a directory can be modified.
     *
     * @param string $path Directory path.
     * @return bool True if writable.
     *
     * @since 1.0.7
     */
    protected function isWritableDir( string $path ): bool {
        return is_writable( $path );
    }

    /**
     * Rename (move) a directory.
     *
     * @param string $from Current path.
     * @param string $to   New path.
     * @return bool True on success.
     *
     * @since 1.0.7
     */
    protected function renameDir( string $from, string $to ): bool {
        return rename( $from, $to );
    }

    /**
     * Recursively delete a directory.
     *
     * @param string $path Directory path.
     * @return bool True on success.
     */
    protected function deleteDir( string $path ): bool {
        return $this->recursiveDelete( $path );
    }

    // ------------------------------------------------------------------
    // Private helpers
    // ------------------------------------------------------------------

    /**
     * Recursively copy a directory tree.
     *
     * @param string $source      Source path.
     * @param string $destination Destination path.
     * @return bool True on success.
     */
    private function recursiveCopy( string $source, string $destination ): bool {
        if ( ! is_dir( $source ) ) {
            return false;
        }

        if ( ! is_dir( $destination ) && ! wp_mkdir_p( $destination ) ) {
            return false;
        }

        return $this->copyDirectoryContents( $source, $destination );
    }

    /**
     * Copy all contents from source to destination directory.
     *
     * @param string $source      Source directory path.
     * @param string $destination Destination directory path.
     * @return bool True on success.
     */
    private function copyDirectoryContents( string $source, string $destination ): bool {
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator( $source, \RecursiveDirectoryIterator::SKIP_DOTS ),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            $iterator->setMaxDepth( 50 );

            foreach ( $iterator as $item ) {
                $target = $destination . DIRECTORY_SEPARATOR . $iterator->getSubPathname();

                if ( $item->isDir() ) {
                    if ( ! is_dir( $target ) && ! wp_mkdir_p( $target ) ) {
                        return false;
                    }
                } elseif ( ! copy( $item->getPathname(), $target ) ) {
                    return false;
                }
            }
        } catch ( \UnexpectedValueException $e ) {
            // An unreadable subfolder: report a failed copy so the caller cleans up.
            return false;
        }

        return true;
    }

    /**
     * Recursively delete a directory tree.
     *
     * @param string $path Directory path.
     * @return bool True on success.
     */
    private function recursiveDelete( string $path ): bool {
        if ( ! is_dir( $path ) ) {
            return false;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator( $path, \RecursiveDirectoryIterator::SKIP_DOTS ),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        $iterator->setMaxDepth( 50 );

        foreach ( $iterator as $item ) {
            $success = $item->isDir()
                ? rmdir( $item->getPathname() )
                : unlink( $item->getPathname() );

            if ( ! $success ) {
                return false;
            }
        }

        return rmdir( $path );
    }
}
