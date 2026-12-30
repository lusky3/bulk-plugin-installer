<?php
/**
 * Queue Manager for Bulk Plugin Installer.
 *
 * Manages the upload queue stored in a WordPress transient, keyed per user.
 * Provides methods to add, remove, query, and clear queued plugin items.
 *
 * @package BulkPluginInstaller
 */

// Abort if this file is called directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Manages the plugin upload queue using WordPress transients.
 *
 * Each user gets their own queue stored as a transient keyed by
 * `bpi_queue_{user_id}`. The queue holds validated plugin data
 * ready for preview and processing.
 *
 * @since 1.0.0
 */
class BPIQueueManager {

    /**
     * Transient expiration in seconds (1 hour).
     *
     * @var int
     */
    private const TRANSIENT_EXPIRATION = 3600;

    /**
     * Age in seconds after which an unreferenced ZIP in `bpi-tmp` counts as abandoned.
     *
     * Deliberately much longer than the queue lifetime: a live queue touches its
     * ZIPs at every renewal, so only files nobody renewed for a day are removed.
     * That also covers ZIPs left by queues created before this cleanup existed.
     *
     * @var int
     */
    private const ABANDONED_ZIP_AGE = 86400;

    /**
     * Request-local cache for the queue to avoid redundant getAll() calls.
     *
     * @var array|null
     */
    private ?array $cache = null;

    /**
     * User ID associated with the current cache.
     *
     * @var int
     */
    private int $cacheUserId = 0;

    /**
     * Get the transient key for the current user's queue.
     *
     * @return string Transient key.
     */
    private function getTransientKey(): string {
        return 'bpi_queue_' . get_current_user_id();
    }

    /**
     * Lock polling: number of attempts and pause between them in microseconds.
     *
     * Many files can be uploaded in parallel and wait for each other, so the
     * total wait is about ten seconds.
     *
     * @var int[]
     */
    private array $lockWait = array( 50, 200000 );

    /**
     * Change how long acquireLock() waits (used by tests).
     *
     * @since 1.0.7
     *
     * @param int $tries  Number of attempts after the first.
     * @param int $micros Pause between attempts in microseconds.
     */
    public function setLockWait( int $tries, int $micros ): void {
        $this->lockWait = array( $tries, $micros );
    }

    /**
     * Name of the database lock for the current user's queue.
     *
     * @return string Lock name.
     */
    private function getLockName(): string {
        return 'bpi_queue_' . get_current_user_id();
    }

    /**
     * Acquire a lock for queue changes that holds across requests.
     *
     * Uses core's database-backed upgrader lock, so it works without a persistent
     * object cache. Once held, cached copies of the queue transient are dropped so
     * the read that follows sees what other requests saved.
     *
     * @return bool True if the lock was acquired, false on timeout.
     */
    private function acquireLock(): bool {
        if ( ! class_exists( 'WP_Upgrader' ) ) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php'; // phpcs:ignore PHPMD -- WordPress core file, no namespace available.
        }
        list( $tries, $micros ) = $this->lockWait;
        for ( $i = 0; $i <= $tries; $i++ ) {
            if ( \WP_Upgrader::create_lock( $this->getLockName(), 15 ) ) {
                $this->dropCachedQueue();
                return true;
            }
            if ( $i < $tries ) {
                usleep( $micros );
            }
        }
        return false;
    }

    /**
     * Drop the cached copy of the queue transient.
     *
     * Without a persistent object cache WordPress keeps option values in the
     * request cache, so a queue read earlier in this request (for example by
     * hasDuplicate()) can be stale once the lock is held.
     */
    private function dropCachedQueue(): void {
        $this->cache = null;
        if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
            return;
        }
        $key  = $this->getTransientKey();
        $keys = array( '_transient_' . $key, '_transient_timeout_' . $key );
        foreach ( $keys as $option ) {
            wp_cache_delete( $option, 'options' );
        }
        $notoptions = wp_cache_get( 'notoptions', 'options' );
        if ( is_array( $notoptions ) ) {
            foreach ( $keys as $option ) {
                unset( $notoptions[ $option ] );
            }
            wp_cache_set( 'notoptions', $notoptions, 'options' );
        }
    }

    /**
     * Release the queue lock.
     */
    private function releaseLock(): void {
        \WP_Upgrader::release_lock( $this->getLockName() );
    }

    /**
     * Get the absolute path of the private queue folder (`uploads/bpi-tmp/`).
     *
     * @since 1.0.7
     *
     * @return string Folder path with a trailing slash.
     */
    public static function getTempDir(): string {
        $upload_dir = wp_upload_dir();
        return trailingslashit( $upload_dir['basedir'] ) . 'bpi-tmp/';
    }

    /**
     * Create the queue folder if needed and make sure it is not web-readable.
     *
     * Writes an `index.php`, an Apache `.htaccess` deny rule and an IIS
     * `web.config` deny rule, each only when missing.
     *
     * @since 1.0.7
     *
     * @return string Folder path with a trailing slash.
     */
    public static function ensureProtectedTempDir(): string {
        $dir = self::getTempDir();
        wp_mkdir_p( $dir );

        $guards = array(
            'index.php'  => "<?php\n// Silence is golden.\n",
            '.htaccess'  => "# Queued plugin ZIPs are private.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
            'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
        );
        foreach ( $guards as $name => $contents ) {
            if ( ! file_exists( $dir . $name ) ) {
                file_put_contents( $dir . $name, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            }
        }

        return $dir;
    }

    /**
     * Build an unguessable path for a new queued ZIP.
     *
     * The slug is capped so the file name stays well under the 255 byte limit.
     *
     * @since 1.0.7
     *
     * @param string $slug Plugin slug.
     * @return string Absolute path inside `bpi-tmp`.
     */
    public static function newZipPath( string $slug ): string {
        $name = sanitize_file_name( substr( $slug, 0, 64 ) . '-' . bin2hex( random_bytes( 16 ) ) . '.zip' );
        return self::getTempDir() . $name;
    }

    /**
     * Resolve a path to a ZIP that lives directly inside the queue folder.
     *
     * @since 1.0.7
     *
     * @param string $file_path Path to check.
     * @return string Real path, or empty string when missing or outside `bpi-tmp`.
     */
    public static function resolveQueuedZip( string $file_path ): string {
        if ( '' === $file_path ) {
            return '';
        }
        $real_file = realpath( $file_path );
        $real_tmp  = realpath( self::getTempDir() );
        if ( false === $real_file || false === $real_tmp || ! is_file( $real_file ) ) {
            return '';
        }
        $prefix = rtrim( $real_tmp, '/\\' ) . DIRECTORY_SEPARATOR;
        return 0 === strpos( $real_file, $prefix ) ? $real_file : '';
    }

    /**
     * Delete a queued ZIP, but only when it resolves inside `bpi-tmp`.
     *
     * @since 1.0.7
     *
     * @param string $file_path Path to the ZIP.
     * @return bool True if a file was deleted.
     */
    public static function deleteQueuedZip( string $file_path ): bool {
        $real = self::resolveQueuedZip( $file_path );
        if ( '' === $real ) {
            return false;
        }
        wp_delete_file( $real );
        return ! file_exists( $real );
    }

    /**
     * Refresh the modification time of every ZIP still named by the queue.
     *
     * Each add or remove restarts the queue's expiry, so the ZIPs age from the same moment.
     *
     * @since 1.0.7
     *
     * @param array $queue Queue items that remain.
     */
    private static function touchQueuedZips( array $queue ): void {
        foreach ( $queue as $item ) {
            $real = self::resolveQueuedZip( (string) ( $item['file_path'] ?? '' ) );
            if ( '' !== $real ) {
                touch( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- No WP_Filesystem equivalent; refreshes the age of a file this plugin owns.
            }
        }
    }

    /**
     * Delete ZIPs in `bpi-tmp` that nothing has touched for a day.
     *
     * A live queue refreshes the age of its ZIPs whenever its expiry restarts,
     * so only abandoned files reach the cutoff. Other users' queues are not scanned.
     *
     * @since 1.0.7
     *
     * @return int Number of files deleted.
     */
    public static function purgeAbandonedZips(): int {
        $dir = self::getTempDir();
        if ( ! is_dir( $dir ) ) {
            return 0;
        }
        $deleted = 0;
        $cutoff  = time() - self::ABANDONED_ZIP_AGE;
        foreach ( (array) glob( $dir . '*.zip' ) as $file ) {
            if ( is_file( $file ) && filemtime( $file ) < $cutoff && self::deleteQueuedZip( $file ) ) {
                ++$deleted;
            }
        }
        return $deleted;
    }

    /**
     * Add a validated plugin file to the queue.
     *
     * If a plugin with the same slug already exists in the queue,
     * the existing entry is replaced with the new one (deduplication).
     *
     * @since 1.0.0
     *
     * @param string $file_path   Path to the uploaded ZIP file.
     * @param array  $plugin_data Plugin metadata extracted from the ZIP.
     * @return bool True on success, false on failure.
     */
    public function add( string $file_path, array $plugin_data ): bool {
        if ( ! $this->acquireLock() ) {
            return false;
        }

        $this->cache = null;
        $queue = $this->getAll();
        $slug  = $plugin_data['slug'] ?? '';

        if ( '' === $slug ) {
            $this->releaseLock();
            return false;
        }

        $item = array(
            'slug'               => $slug,
            'file_path'          => $file_path,
            'file_name'          => $plugin_data['file_name'] ?? basename( $file_path ),
            'file_size'          => (int) ( $plugin_data['file_size'] ?? 0 ),
            'plugin_name'        => $plugin_data['plugin_name'] ?? '',
            'plugin_version'     => $plugin_data['plugin_version'] ?? '',
            'plugin_author'      => $plugin_data['plugin_author'] ?? '',
            'plugin_description' => $plugin_data['plugin_description'] ?? '',
            'requires_php'       => $plugin_data['requires_php'] ?? '',
            'requires_wp'        => $plugin_data['requires_wp'] ?? '',
            'action'             => $plugin_data['action'] ?? 'install',
            'installed_version'  => $plugin_data['installed_version'] ?? null,
            'compatibility_issues' => $plugin_data['compatibility_issues'] ?? array(),
            'changelog'          => $plugin_data['changelog'] ?? array(),
            'added_at'           => gmdate( 'c' ),
        );

        // Deduplicate: remove existing entry with the same slug and remember its ZIP.
        $replaced_files = array();
        foreach ( $queue as $existing ) {
            if ( $existing['slug'] === $slug && ( $existing['file_path'] ?? '' ) !== $file_path ) {
                $replaced_files[] = (string) ( $existing['file_path'] ?? '' );
            }
        }
        $queue = array_filter( $queue, function ( $existing ) use ( $slug ) {
            return $existing['slug'] !== $slug;
        } );

        // Re-index and append.
        $queue   = array_values( $queue );
        $queue[] = $item;

        $result = set_transient( $this->getTransientKey(), $queue, self::TRANSIENT_EXPIRATION );
        if ( $result ) {
            self::touchQueuedZips( $queue );
            foreach ( $replaced_files as $replaced_file ) {
                self::deleteQueuedZip( $replaced_file );
            }
        }
        $this->cache = null;
        $this->releaseLock();

        return $result;
    }

    /**
     * Compare two file paths by their real location.
     *
     * @param string $a First path.
     * @param string $b Second path.
     * @return bool True if both name the same file.
     */
    private static function isSamePath( string $a, string $b ): bool {
        $real_a = realpath( $a );
        $real_b = realpath( $b );
        if ( false === $real_a || false === $real_b ) {
            return $a === $b;
        }
        return $real_a === $real_b;
    }

    /**
     * Split a queue into the entries to keep and the ZIP paths of the entries to remove.
     *
     * @param array  $queue    Queue items.
     * @param string $slug     Slug to remove.
     * @param string $only_zip Optional ZIP the entry must still name.
     * @return array Two lists: kept items, then removed ZIP paths.
     */
    private static function partitionQueue( array $queue, string $slug, string $only_zip ): array {
        $kept    = array();
        $removed = array();
        foreach ( $queue as $item ) {
            $file     = (string) ( $item['file_path'] ?? '' );
            $is_match = $item['slug'] === $slug && ( '' === $only_zip || self::isSamePath( $file, $only_zip ) );
            if ( $is_match ) {
                $removed[] = $file;
            } else {
                $kept[] = $item;
            }
        }
        return array( $kept, $removed );
    }

    /**
     * Check whether the current user's queue still names a ZIP.
     *
     * @param string $file_path Path to the ZIP.
     * @return bool True if a queue entry points at it.
     */
    private function queueNamesZip( string $file_path ): bool {
        $this->cache = null;
        foreach ( $this->getAll() as $item ) {
            if ( self::isSamePath( (string) ( $item['file_path'] ?? '' ), $file_path ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Remove a plugin from the queue by slug.
     *
     * The entry's ZIP is deleted too, when it lives inside `bpi-tmp`, and only
     * after the queue change was saved.
     *
     * @since 1.0.0
     *
     * @param string $slug     Plugin slug to remove.
     * @param string $only_zip Optional. Remove the entry only if it still names this ZIP.
     *                         A newer upload of the same slug is kept.
     * @return bool True if the item was found and removed, false otherwise.
     */
    public function remove( string $slug, string $only_zip = '' ): bool {
        if ( ! $this->acquireLock() ) {
            return false;
        }

        $this->cache = null;
        $queue    = $this->getAll();
        $original = count( $queue );

        list( $kept, $removed_files ) = self::partitionQueue( $queue, $slug, $only_zip );

        if ( count( $kept ) === $original ) {
            $this->releaseLock();
            return false;
        }

        $saved = empty( $kept )
            ? delete_transient( $this->getTransientKey() )
            : set_transient( $this->getTransientKey(), $kept, self::TRANSIENT_EXPIRATION );

        if ( $saved ) {
            self::touchQueuedZips( $kept );
            foreach ( $removed_files as $removed_file ) {
                self::deleteQueuedZip( $removed_file );
            }
        }

        $this->cache = null;
        $this->releaseLock();
        return (bool) $saved;
    }

    /**
     * Remove the entry and ZIP of every plugin that was processed successfully.
     *
     * Failed plugins stay queued so the user can retry. Does nothing on a dry run.
     *
     * @since 1.0.7
     *
     * @param array $selected Sanitized selection that was processed.
     * @param array $results  Per-plugin results of the batch.
     * @param bool  $dry_run  Whether the batch was a dry run.
     */
    public function removeProcessed( array $selected, array $results, bool $dry_run ): void {
        if ( $dry_run ) {
            return;
        }
        $files = array_column( $selected, 'file_path', 'slug' );
        foreach ( $results as $result ) {
            $slug = (string) ( $result['slug'] ?? '' );
            if ( 'success' === ( $result['status'] ?? '' ) && '' !== $slug ) {
                $this->removeProcessedEntry( $slug, (string) ( $files[ $slug ] ?? '' ) );
            }
        }
    }

    /**
     * Drop one processed plugin's entry and ZIP, without ever deleting a ZIP the queue still names.
     *
     * @param string $slug Plugin slug.
     * @param string $file Processed ZIP path.
     */
    private function removeProcessedEntry( string $slug, string $file ): void {
        // Drops the entry only if it still names the processed ZIP; a newer upload stays queued.
        if ( $this->remove( $slug, $file ) ) {
            return;
        }
        if ( '' !== $file && ! $this->queueNamesZip( $file ) ) {
            self::deleteQueuedZip( $file );
        }
    }

    /**
     * Get all queued items for the current user.
     *
     * @since 1.0.0
     *
     * @return array Array of queue items.
     */
    public function getAll(): array {
        $user_id = get_current_user_id();
        if ( null !== $this->cache && $this->cacheUserId === $user_id ) {
            return $this->cache;
        }
        $queue = get_transient( $this->getTransientKey() );
        $this->cache = is_array( $queue ) ? $queue : array();
        $this->cacheUserId = $user_id;
        return $this->cache;
    }

    /**
     * Clear the entire queue for the current user.
     *
     * @since 1.0.0
     */
    public function clear(): void {
        if ( ! $this->acquireLock() ) {
            return;
        }
        $files = array();
        foreach ( $this->getAll() as $item ) {
            $files[] = (string) ( $item['file_path'] ?? '' );
        }
        $deleted = delete_transient( $this->getTransientKey() );
        $this->cache = null;
        // Only delete the ZIPs once the queue no longer names them.
        if ( $deleted || array() === $files ) {
            foreach ( $files as $file ) {
                self::deleteQueuedZip( $file );
            }
        }
        $this->releaseLock();
    }

    /**
     * Get the number of items in the queue.
     *
     * @since 1.0.0
     *
     * @return int Number of queued items.
     */
    public function getCount(): int {
        return count( $this->getAll() );
    }

    /**
     * Get the combined file size of all queued items in bytes.
     *
     * @since 1.0.0
     *
     * @return int Total file size in bytes.
     */
    public function getTotalSize(): int {
        $total = 0;
        foreach ( $this->getAll() as $item ) {
            $total += (int) ( $item['file_size'] ?? 0 );
        }
        return $total;
    }

    /**
     * Check if a plugin slug already exists in the queue.
     *
     * @since 1.0.0
     *
     * @param string $slug Plugin slug to check.
     * @return bool True if the slug is already queued.
     */
    public function hasDuplicate( string $slug ): bool {
        foreach ( $this->getAll() as $item ) {
            if ( $item['slug'] === $slug ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Verify nonce and capability for an AJAX request.
     *
     * @param string $nonce_action Nonce action name.
     * @return bool True if verified, false if error response was sent.
     */
    private function verifyAjaxRequest( string $nonce_action ): bool {
        if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wp_unslash( $_POST['_wpnonce'] ), $nonce_action ) ) {
            wp_send_json_error(
                array( 'message' => __( 'Security verification failed. Please refresh the page and try again.', 'bulk-plugin-installer' ) ),
                403
            );
            return false;
        }

        $required_cap = 'install_plugins';
        if ( function_exists( 'is_multisite' ) && is_multisite()
            && function_exists( 'is_network_admin' ) && is_network_admin() ) {
            $required_cap = 'manage_network_plugins';
        }

        if ( ! current_user_can( $required_cap ) ) {
            wp_send_json_error(
                array( 'message' => __( 'You do not have permission to install plugins.', 'bulk-plugin-installer' ) ),
                403
            );
            return false;
        }

        return true;
    }

    /**
     * AJAX handler for removing a plugin from the queue.
     *
     * Verifies nonce and capability before removing the specified slug.
     * Registered on `wp_ajax_bpi_queue_remove`.
     *
     * @since 1.0.0
     */
    public function handleQueueRemove(): void {
        if ( ! $this->verifyAjaxRequest( 'bpi_queue_remove' ) ) {
            return;
        }

        // Get slug to remove.
        $slug = isset( $_POST['slug'] ) ? sanitize_text_field( wp_unslash( $_POST['slug'] ) ) : '';

        if ( '' === $slug ) {
            wp_send_json_error(
                array( 'message' => __( 'No plugin slug specified.', 'bulk-plugin-installer' ) ),
                400
            );
            return;
        }

        $removed = $this->remove( $slug );

        if ( ! $removed ) {
            wp_send_json_error(
                array( 'message' => __( 'Plugin not found in queue.', 'bulk-plugin-installer' ) ),
                404
            );
            return;
        }

        wp_send_json_success(
            array(
                'message' => sprintf(
                    /* translators: %s: plugin slug */
                    __( "Plugin '%s' removed from queue.", 'bulk-plugin-installer' ),
                    $slug
                ),
                'queue'   => $this->getAll(),
                'count'   => $this->getCount(),
                'size'    => $this->getTotalSize(),
            )
        );
    }
}
