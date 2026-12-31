<?php
/**
 * Plugin Processor for Bulk Plugin Installer.
 *
 * Orchestrates installation/update of each plugin using WordPress
 * Plugin_Upgrader, with rollback support, activation management,
 * and operation logging.
 *
 * @package BulkPluginInstaller
 */

// Abort if this file is called directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Processes plugin installs and updates in batch.
 *
 * Iterates selected plugins sequentially, calling Plugin_Upgrader
 * for each. Supports backup/rollback for updates, partial install
 * cleanup for failed new installs, and per-plugin activation control.
 *
 * @since 1.0.0
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassLength")
 */
class BPIPluginProcessor {

    /**
     * Rollback manager instance.
     *
     * @var BPIRollbackManager
     */
    private BPIRollbackManager $rollback;

    /**
     * Log manager instance.
     *
     * @var BPILogManager
     */
    private BPILogManager $logger;

    /**
     * Settings manager instance.
     *
     * @var BPISettingsManager
     */
    private BPISettingsManager $settings;

    /**
     * Notification manager instance (optional, set via setter).
     *
     * @var BPINotificationManager|null
     */
    private ?BPINotificationManager $notificationManager = null;

    /**
     * Batch rollback manager instance (optional, set via setter).
     *
     * @var BPIBatchRollbackManager|null
     */
    private ?BPIBatchRollbackManager $batchRollbackManager = null;

    /**
     * Queue manager instance (optional, created on first use).
     *
     * @var BPIQueueManager|null
     */
    private ?BPIQueueManager $queueManager = null;

    /**
     * Whether the running batch will be recorded as a rollback manifest.
     *
     * Only then is the backup of a successful update kept; otherwise nothing
     * could ever restore or clean it up.
     *
     * @var bool
     */
    private bool $recordingBatch = false;

    /**
     * Results from the current batch.
     *
     * @var array
     */
    private array $results = array();

    /**
     * Current batch ID.
     *
     * @var string
     */
    private string $batchId = '';

    /**
     * Constructor.
     *
     * @param BPIRollbackManager $rollback Rollback manager.
     * @param BPILogManager      $logger   Log manager.
     * @param BPISettingsManager $settings Settings manager.
     *
     * @since 1.0.0
     */
    public function __construct(
        BPIRollbackManager $rollback,
        BPILogManager $logger,
        BPISettingsManager $settings
    ) {
        $this->rollback = $rollback;
        $this->logger   = $logger;
        $this->settings = $settings;
    }

    /**
     * Set the notification manager for post-batch notifications.
     *
     * @param BPINotificationManager $notificationManager Notification manager instance.
     *
     * @since 1.0.0
     */
    public function setNotificationManager( BPINotificationManager $notificationManager ): void {
        $this->notificationManager = $notificationManager;
    }

    /**
     * Set the batch rollback manager for recording batch manifests.
     *
     * @param BPIBatchRollbackManager $batchRollbackManager Batch rollback manager instance.
     *
     * @since 1.0.0
     */
    public function setBatchRollbackManager( BPIBatchRollbackManager $batchRollbackManager ): void {
        $this->batchRollbackManager = $batchRollbackManager;
    }

    /**
     * Set the queue manager used to read and clear queue entries.
     *
     * @param BPIQueueManager $queueManager Queue manager instance.
     *
     * @since 1.0.7
     */
    public function setQueueManager( BPIQueueManager $queueManager ): void {
        $this->queueManager = $queueManager;
    }

    /**
     * Get the queue manager, creating one when none was injected.
     *
     * @return BPIQueueManager Queue manager.
     */
    private function getQueueManager(): BPIQueueManager {
        if ( null === $this->queueManager ) {
            $this->queueManager = new BPIQueueManager();
        }
        return $this->queueManager;
    }

    /**
     * Process a batch of selected plugins.
     *
     * Generates a unique batch ID, iterates through plugins sequentially,
     * and tracks results. Continues processing even if individual plugins fail.
     *
     * @param array $selected_plugins Array of plugin data arrays.
     * @param bool  $dry_run          Whether to simulate without making changes.
     * @return array Array of per-plugin result arrays.
     *
     * @since 1.0.0
     */
    public function processBatch( array $selected_plugins, bool $dry_run = false ): array {
        $this->results  = array();
        $this->batchId = 'bpi_' . wp_generate_uuid4();

        do_action( 'bpi_before_process_batch', $selected_plugins, $dry_run );

        foreach ( $selected_plugins as $plugin_data ) {
            $result          = $this->processPlugin( $plugin_data, $dry_run );
            $this->results[] = $result;
        }

        do_action( 'bpi_after_process_batch', $this->results, $dry_run );

        return $this->results;
    }

    /**
     * Process a single plugin install or update.
     *
     * Determines the action (install/update), handles backup for updates,
     * performs the operation, and manages rollback/cleanup on failure.
     *
     * @param array $plugin_data Plugin data with slug, action, file_path, etc.
     * @param bool  $dry_run     Whether to simulate without making changes.
     * @return array Result array with status, messages, etc.
     *
     * @since 1.0.0
     */
    public function processPlugin( array $plugin_data, bool $dry_run = false ): array {
        $slug        = $plugin_data['slug'] ?? '';
        $action      = $plugin_data['action'] ?? 'install';
        $plugin_name = $plugin_data['plugin_name'] ?? $slug;
        $new_version = $plugin_data['plugin_version'] ?? '';
        $old_version = $plugin_data['installed_version'] ?? '';

        // Early validation: slug is required.
        if ( '' === $slug ) {
            return array(
                'slug'        => '',
                'plugin_name' => $plugin_name,
                'action'      => $action,
                'status'      => 'failed',
                'messages'    => array( __( 'Plugin slug is missing.', 'bulk-plugin-installer' ) ),
                'activated'   => false,
                'rolled_back' => false,
            );
        }

        if ( ! $this->isSafeSlug( $slug ) ) {
            return array(
                'slug'        => $slug,
                'plugin_name' => $plugin_name,
                'action'      => $action,
                'status'      => 'failed',
                'messages'    => array(
                    sprintf(
                        /* translators: %s: plugin slug. */
                        __( 'Invalid plugin slug "%s".', 'bulk-plugin-installer' ),
                        $slug
                    ),
                ),
                'activated'   => false,
                'rolled_back' => false,
            );
        }

        if ( ! $dry_run && empty( $plugin_data['file_path'] ) ) {
            return array(
                'slug'        => $slug,
                'plugin_name' => $plugin_name,
                'action'      => $action,
                'status'      => 'failed',
                'messages'    => array(
                    sprintf(
                        /* translators: %s: plugin name. */
                        __( 'File path missing for "%s".', 'bulk-plugin-installer' ),
                        $plugin_name
                    ),
                ),
                'activated'   => false,
                'rolled_back' => false,
            );
        }

        $log_ctx = array(
            'action' => $action, 'slug' => $slug, 'plugin_name' => $plugin_name,
            'old_version' => $old_version, 'new_version' => $new_version,
        );

        $result = array(
            'slug'        => $slug,
            'plugin_name' => $plugin_name,
            'action'      => $action,
            'status'      => 'pending',
            'messages'    => array(),
            'activated'   => false,
            'rolled_back' => false,
        );

        if ( $dry_run ) {
            $result = $this->simulateDryRun( $plugin_data, $result, $log_ctx );
        } else {
            $result = $this->executePluginOperation( $plugin_data, $result, $log_ctx );
        }

        $result = apply_filters( 'bpi_process_plugin_result', $result, $plugin_data, $dry_run );

        return $result;
    }


    /**
     * Get the batch summary with counts.
     *
     * @return array Summary with total, installed, updated, failed, rolled_back counts.
     *
     * @since 1.0.0
     */
    public function getBatchSummary(): array {
        $summary = array(
            'total'        => count( $this->results ),
            'installed'    => 0,
            'updated'      => 0,
            'failed'       => 0,
            'rolled_back'  => 0,
            'incompatible' => 0,
        );

        foreach ( $this->results as $result ) {
            if ( 'failed' === $result['status'] ) {
                $summary['failed']++;
                if ( ! empty( $result['rolled_back'] ) ) {
                    $summary['rolled_back']++;
                }
            } elseif ( 'incompatible' === $result['status'] ) {
                $summary['incompatible']++;
            } elseif ( 'success' === $result['status'] ) {
                if ( 'update' === $result['action'] ) {
                    $summary['updated']++;
                } else {
                    $summary['installed']++;
                }
            }
        }

        return $summary;
    }

    /**
     * Register the AJAX handlers for processing and dry run.
     *
     * @since 1.0.0
     */
    public function registerAjaxHandler(): void {
        add_action( 'wp_ajax_bpi_process', array( $this, 'handleAjaxProcess' ) );
        add_action( 'wp_ajax_bpi_dry_run', array( $this, 'handleAjaxDryRun' ) );
    }

    /**
     * AJAX handler for wp_ajax_bpi_process.
     *
     * Verifies nonce and capability, then processes the batch.
     * In Network Admin context, checks `manage_network_plugins`.
     *
     * @since 1.0.0
     */
    public function handleAjaxProcess(): void {
        if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wp_unslash( $_POST['_wpnonce'] ), 'bpi_process' ) ) {
            wp_send_json_error(
                array( 'message' => __( 'Security verification failed. Please refresh the page and try again.', 'bulk-plugin-installer' ) ),
                403
            );
            return;
        }

        $required_cap = $this->getRequiredCapability();
        if ( ! current_user_can( $required_cap ) ) {
            wp_send_json_error(
                array( 'message' => __( 'You do not have permission to install plugins.', 'bulk-plugin-installer' ) ),
                403
            );
            return;
        }

        $selected = isset( $_POST['selected_plugins'] ) ? wp_unslash( $_POST['selected_plugins'] ) : array();
        $dry_run  = isset( $_POST['dry_run'] ) && wp_validate_boolean( wp_unslash( $_POST['dry_run'] ) );

        if ( ! is_array( $selected ) || empty( $selected ) ) {
            wp_send_json_error(
                array( 'message' => __( 'No plugins selected for processing.', 'bulk-plugin-installer' ) ),
                400
            );
            return;
        }

        // Sanitize and validate each plugin entry.
        $selected = $this->sanitizeSelectedPlugins( $selected );

        $this->recordingBatch = ! $dry_run && null !== $this->batchRollbackManager;
        try {
            $results = $this->processBatch( $selected, $dry_run );
        } finally {
            $this->recordingBatch = false;
        }
        $summary = $this->getBatchSummary();

        // Successful plugins leave the queue and their ZIPs are deleted (never on a dry run).
        $this->getQueueManager()->removeProcessed( $selected, $results, $dry_run );

        // Record batch manifest for rollback (skip for dry runs).
        if ( ! $dry_run && null !== $this->batchRollbackManager ) {
            $this->batchRollbackManager->recordBatch( $this->batchId, array(
                'batch_id'  => $this->batchId,
                'user_id'   => get_current_user_id(),
                'timestamp' => current_time( 'mysql' ),
                'plugins'   => $results,
                'summary'   => $summary,
            ) );
        }

        // Send notification email after batch completion (skip for dry runs).
        if ( ! $dry_run && null !== $this->notificationManager ) {
            $this->notificationManager->sendBatchEmail( array(
                'timestamp' => current_time( 'mysql' ),
                'user_id'   => get_current_user_id(),
                'plugins'   => $results,
                'summary'   => $summary,
            ) );
            $this->notificationManager->queueAdminNotice(
                sprintf(
                    /* translators: %1$d: total count, %2$d: success count, %3$d: failure count */
                    __( 'Bulk operation complete: %1$d plugins processed (%2$d succeeded, %3$d failed).', 'bulk-plugin-installer' ),
                    $summary['total'] ?? 0,
                    ( $summary['installed'] ?? 0 ) + ( $summary['updated'] ?? 0 ),
                    $summary['failed'] ?? 0
                ),
                ( $summary['failed'] ?? 0 ) > 0 ? 'warning' : 'success'
            );
        }

        wp_send_json_success(
            array(
                'results'  => array_map(
                    static function ( $r ) {
                        unset( $r['backup_path'] );
                        return $r;
                    },
                    $results
                ),
                'summary'  => $summary,
                'batch_id' => $this->batchId,
            )
        );
    }

    /**
     * AJAX handler for wp_ajax_bpi_dry_run.
     *
     * Dedicated dry run endpoint. Verifies nonce and capability,
     * then processes the batch in dry run mode. The queue remains
     * intact so the user can proceed to actual installation.
     * In Network Admin context, checks `manage_network_plugins`.
     *
     * @since 1.0.0
     */
    public function handleAjaxDryRun(): void {
        if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wp_unslash( $_POST['_wpnonce'] ), 'bpi_process' ) ) {
            wp_send_json_error(
                array( 'message' => __( 'Security verification failed. Please refresh the page and try again.', 'bulk-plugin-installer' ) ),
                403
            );
            return;
        }

        $required_cap = $this->getRequiredCapability();
        if ( ! current_user_can( $required_cap ) ) {
            wp_send_json_error(
                array( 'message' => __( 'You do not have permission to install plugins.', 'bulk-plugin-installer' ) ),
                403
            );
            return;
        }

        $selected = isset( $_POST['selected_plugins'] ) ? wp_unslash( $_POST['selected_plugins'] ) : array();

        if ( ! is_array( $selected ) || empty( $selected ) ) {
            wp_send_json_error(
                array( 'message' => __( 'No plugins selected for dry run.', 'bulk-plugin-installer' ) ),
                400
            );
            return;
        }

        // Sanitize and validate each plugin entry.
        $selected = $this->sanitizeSelectedPlugins( $selected );

        $results = $this->processBatch( $selected, true );
        $summary = $this->getBatchSummary();

        wp_send_json_success(
            array(
                'results'    => $results,
                'summary'    => $summary,
                'batch_id'   => $this->batchId,
                'is_dry_run' => true,
                'message'    => __( 'Dry run complete. No changes were made to your WordPress installation.', 'bulk-plugin-installer' ),
            )
        );
    }

    // ------------------------------------------------------------------
    // Protected methods (overridable for testing)
    // ------------------------------------------------------------------

    /**
     * Run the Plugin_Upgrader for install or update.
     *
     * Both actions go through Plugin_Upgrader::install(). For updates the
     * `overwrite_package` argument makes core replace the existing folder with
     * the uploaded ZIP. Plugin_Upgrader::upgrade() is deliberately not used: it
     * ignores a `package` argument and installs whatever wordpress.org offers.
     *
     * Core install() returns true on success and null (or false) on failure,
     * with the real reason held by the skin, so only an exact true is success.
     *
     * @param string $action      'install' or 'update'.
     * @param string $file_path   Path to the ZIP file.
     * @param string $plugin_file Plugin file path used to determine the target slug.
     * @return true|\WP_Error True on success, WP_Error on failure.
     */
    protected function runUpgrader( string $action, string $file_path, string $plugin_file ): true|\WP_Error {
        $this->loadUpgraderDependencies();

        $skin          = new \WP_Ajax_Upgrader_Skin();
        $upgrader      = new \Plugin_Upgrader( $skin );
        $expected_slug = $this->extractSlugFromPluginFile( $plugin_file );
        $source_filter = null;

        if ( '' !== $expected_slug ) {
            $source_filter = function ( $source, $remote_source, $hook_upgrader ) use ( $upgrader, $expected_slug ) {
                if ( $hook_upgrader !== $upgrader ) {
                    return $source;
                }
                return $this->normalizeUpgraderSource( $source, (string) $remote_source, $expected_slug );
            };
            add_filter( 'upgrader_source_selection', $source_filter, 20, 3 );
        }

        try {
            $result = $upgrader->install(
                $file_path,
                array( 'overwrite_package' => 'update' === $action )
            );
        } finally {
            if ( null !== $source_filter ) {
                remove_filter( 'upgrader_source_selection', $source_filter, 20 );
            }
        }

        if ( true === $result ) {
            return true;
        }

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        $skin_errors = $skin->get_errors();
        if ( array() !== $skin_errors->get_error_messages() ) {
            return $skin_errors;
        }

        return new \WP_Error(
            'install_failed',
            __( 'Plugin installation returned an unexpected result.', 'bulk-plugin-installer' )
        );
    }

    /**
     * Extract a validated plugin slug from a plugin file path.
     *
     * @param string $plugin_file Plugin file relative to WP_PLUGIN_DIR (e.g. `slug/main.php`).
     * @return string Validated slug, or empty string if none can be derived.
     */
    protected function extractSlugFromPluginFile( string $plugin_file ): string {
        $slash_pos = strpos( $plugin_file, '/' );
        if ( false === $slash_pos ) {
            return '';
        }

        $candidate = substr( $plugin_file, 0, $slash_pos );
        return $this->isSafeSlug( $candidate ) ? $candidate : '';
    }

    /**
     * Ensure the extracted package directory matches the expected plugin slug.
     *
     * Flat ZIP archives (with plugin files at the root and no top-level folder)
     * unpack directly into a temporary working directory named after the ZIP
     * file. Moving their contents into a subdirectory named after the slug makes
     * WordPress install into the expected plugin folder so activation and later
     * updates work consistently.
     *
     * @param string|\WP_Error $source        Extracted source directory or error.
     * @param string           $remote_source Working extraction root directory.
     * @param string           $expected_slug Validated plugin slug.
     * @return string|\WP_Error Normalized source path with trailing slash, or WP_Error.
     */
    protected function normalizeUpgraderSource( string|\WP_Error $source, string $remote_source, string $expected_slug ): string|\WP_Error {
        if ( is_wp_error( $source ) || '' === $source ) {
            return $source;
        }

        $normalized_source = untrailingslashit( $source );
        if ( basename( $normalized_source ) === $expected_slug ) {
            return $source;
        }

        /**
         * WordPress filesystem instance initialized by WP_Upgrader.
         *
         * @var \WP_Filesystem_Base|null $wp_filesystem
         */
        global $wp_filesystem;
        if ( null === $wp_filesystem ) {
            return new \WP_Error(
                'filesystem_unavailable',
                __( 'WordPress filesystem is unavailable to normalize the plugin directory.', 'bulk-plugin-installer' )
            );
        }

        $remote_root = trailingslashit( untrailingslashit( $remote_source ) );
        $target_dir  = $remote_root . $expected_slug;

        if ( $normalized_source === untrailingslashit( $remote_source ) ) {
            return $this->wrapFlatPackageSource( $wp_filesystem, $source, $remote_root, $target_dir );
        }

        if ( ! $wp_filesystem->move( $normalized_source, $target_dir ) ) {
            return new \WP_Error(
                'source_rename_failed',
                __( 'Could not rename the extracted plugin directory.', 'bulk-plugin-installer' )
            );
        }

        return trailingslashit( $target_dir );
    }

    /**
     * Move files unpacked at the root of a flat ZIP into a slug-named directory.
     *
     * Uses a temporary staging subdirectory inside `$remote_root` so even a flat
     * ZIP containing a subfolder matching the slug can be wrapped cleanly.
     *
     * @param \WP_Filesystem_Base $wp_filesystem Filesystem abstraction.
     * @param string              $source        Extracted flat package directory.
     * @param string              $remote_root   Extraction root with trailing slash.
     * @param string              $target_dir    Desired destination directory path.
     * @return string|\WP_Error Target directory with trailing slash, or WP_Error.
     */
    private function wrapFlatPackageSource( $wp_filesystem, string $source, string $remote_root, string $target_dir ): string|\WP_Error {
        $dirlist = $wp_filesystem->dirlist( $source );
        if ( ! is_array( $dirlist ) || array() === $dirlist ) {
            return new \WP_Error(
                'empty_package',
                __( 'The extracted plugin package is empty.', 'bulk-plugin-installer' )
            );
        }

        $staging_dir = $remote_root . '.bpi-stage-' . wp_generate_password( 8, false );
        if ( ! $wp_filesystem->mkdir( $staging_dir ) ) {
            return new \WP_Error(
                'source_rename_failed',
                __( 'Could not prepare the plugin directory for installation.', 'bulk-plugin-installer' )
            );
        }

        $source_root  = trailingslashit( $source );
        $staging_root = trailingslashit( $staging_dir );
        foreach ( array_keys( $dirlist ) as $entry ) {
            if ( ! $wp_filesystem->move( $source_root . $entry, $staging_root . $entry, true ) ) {
                $wp_filesystem->delete( $staging_dir, true );
                return new \WP_Error(
                    'source_rename_failed',
                    __( 'Could not prepare the plugin directory for installation.', 'bulk-plugin-installer' )
                );
            }
        }

        if ( ! $wp_filesystem->move( $staging_dir, $target_dir ) ) {
            $wp_filesystem->delete( $staging_dir, true );
            return new \WP_Error(
                'source_rename_failed',
                __( 'Could not rename the extracted plugin directory.', 'bulk-plugin-installer' )
            );
        }

        return trailingslashit( $target_dir );
    }

    /**
     * Load the WordPress plugin API file when get_plugins() is not yet available.
     */
    protected function loadPluginApi(): void {
        if ( ! function_exists( 'get_plugins' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
    }

    /**
     * Load the WordPress admin classes and functions the upgrader needs.
     *
     * Neither admin-ajax.php nor WP-CLI loads class-wp-upgrader.php, so it has
     * to be required on demand. Skipped when the classes already exist.
     */
    protected function loadUpgraderDependencies(): void {
        $this->loadPluginApi();
        if ( ! function_exists( 'request_filesystem_credentials' ) && file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if ( ! class_exists( 'Plugin_Upgrader', false ) && file_exists( ABSPATH . 'wp-admin/includes/class-wp-upgrader.php' ) ) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        }
    }

    /**
     * Resolve the real main plugin file of an installed plugin directory.
     *
     * Keeps a known plugin file when it is still present in the installed folder,
     * otherwise picks `slug.php` if present or the first discovered plugin header.
     *
     * @param string $slug     Plugin directory name.
     * @param string $fallback Known plugin file or fallback when nothing can be resolved.
     * @return string Plugin file relative to the plugins directory.
     */
    protected function resolveInstalledPluginFile( string $slug, string $fallback = '' ): string {
        if ( function_exists( 'wp_clean_plugins_cache' ) ) {
            wp_clean_plugins_cache( false );
        }

        $found = $this->listFolderPluginFiles( $slug );
        if ( array() === $found ) {
            return '' !== $fallback ? $fallback : $slug . '/' . $slug . '.php';
        }

        return $this->selectPluginFileFromList( $slug, $found, $fallback );
    }

    /**
     * Pick the main plugin file from a non-empty list of discovered plugin files.
     *
     * @param string   $slug     Plugin directory name.
     * @param string[] $found    Filenames relative to the plugin directory.
     * @param string   $fallback Known plugin file (relative to WP_PLUGIN_DIR).
     * @return string Selected plugin file relative to WP_PLUGIN_DIR.
     */
    private function selectPluginFileFromList( string $slug, array $found, string $fallback ): string {
        $prefix = $slug . '/';
        if ( '' !== $fallback && str_starts_with( $fallback, $prefix ) ) {
            $known = substr( $fallback, strlen( $prefix ) );
            if ( in_array( $known, $found, true ) ) {
                return $fallback;
            }
        }

        $preferred = $slug . '.php';
        $file      = in_array( $preferred, $found, true ) ? $preferred : $found[0];

        return $prefix . $file;
    }

    /**
     * Plugin files directly in the slug folder that are currently active.
     *
     * @param string $slug Plugin slug.
     * @return string[] Filenames relative to the plugin folder.
     */
    private function activeFolderPluginFiles( string $slug ): array {
        $active = array();
        foreach ( $this->listFolderPluginFiles( $slug ) as $file ) {
            if ( $this->isPluginActive( $slug . '/' . $file ) ) {
                $active[] = $file;
            }
        }
        return $active;
    }

    /**
     * Check whether a plugin directory exists on disk.
     *
     * @param string $slug Plugin slug.
     * @return bool True when the directory exists.
     */
    protected function pluginDirExists( string $slug ): bool {
        return is_dir( $this->getPluginDir( $slug ) );
    }

    /**
     * Check whether a slug is currently installed as a WordPress plugin.
     *
     * A folder without a plugin header is not a plugin, so it is not
     * treated as an update target.
     *
     * @param string $slug Plugin slug.
     * @return bool True when WordPress lists a plugin in that folder.
     */
    protected function isPluginInstalled( string $slug ): bool {
        $this->loadPluginApi();
        if ( function_exists( 'wp_clean_plugins_cache' ) ) {
            wp_clean_plugins_cache( false );
        }
        return array() !== $this->listFolderPluginFiles( $slug );
    }

    /**
     * List plugin files that sit directly in a plugin folder.
     *
     * Core `get_plugins()` also scans one subfolder level, but WordPress only
     * treats `<slug>/*.php` as that folder's plugins, so nested files are ignored.
     *
     * @param string $slug Plugin slug.
     * @return string[] Filenames relative to the plugin folder.
     */
    private function listFolderPluginFiles( string $slug ): array {
        if ( ! function_exists( 'get_plugins' ) ) {
            return array();
        }
        $files = array();
        foreach ( array_keys( get_plugins( '/' . $slug ) ) as $file ) {
            if ( ! str_contains( (string) $file, '/' ) ) {
                $files[] = (string) $file;
            }
        }
        return $files;
    }

    /**
     * Whether a slug is a single, safe directory name.
     *
     * Slugs are used to build paths that may be deleted, so anything that is
     * not one plain path segment is rejected.
     *
     * @param string $slug Plugin slug.
     * @return bool True if safe.
     */
    protected function isSafeSlug( string $slug ): bool {
        if ( '' === $slug || '.' === $slug || '..' === $slug ) {
            return false;
        }
        return 1 === preg_match( '/^[A-Za-z0-9._-]+$/', $slug );
    }

    /**
     * Get the plugin directory path.
     *
     * @param string $slug Plugin slug.
     * @return string Absolute path to the plugin directory.
     */
    protected function getPluginDir( string $slug ): string {
        $plugins_dir = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : WP_CONTENT_DIR . '/plugins';
        return trailingslashit( $plugins_dir ) . basename( $slug );
    }

    /**
     * Check if a plugin is currently active.
     *
     * @param string $plugin_file Plugin file path.
     * @return bool True if active.
     */
    protected function isPluginActive( string $plugin_file ): bool {
        return is_plugin_active( $plugin_file );
    }

    /**
     * Activate a plugin via WordPress API.
     *
     * Supports network-wide activation when the `network_wide` flag
     * is set in the plugin data context.
     *
     * @param string $plugin_file  Plugin file path.
     * @param bool   $network_wide Whether to activate network-wide.
     * @return \WP_Error|null WP_Error on failure, null on success.
     */
    protected function wpActivatePlugin( string $plugin_file, bool $network_wide = false ): \WP_Error|null {
        return activate_plugin( $plugin_file, '', $network_wide );
    }

    // ------------------------------------------------------------------
    // Private helpers
    // ------------------------------------------------------------------

    /**
     * Determine if a plugin should be activated after install.
     *
     * Per-plugin toggle overrides the global bpi_auto_activate setting.
     *
     * @param array $plugin_data Plugin data array.
     * @return bool True if the plugin should be activated.
     */
    private function shouldActivate( array $plugin_data ): bool {
        // Per-plugin toggle takes precedence if set.
        if ( isset( $plugin_data['activate'] ) ) {
            return wp_validate_boolean( $plugin_data['activate'] );
        }

        // Fall back to global setting.
        return (bool) $this->settings->getOption( 'bpi_auto_activate' );
    }

    /**
     * Execute the actual install/update operation for a plugin.
     *
     * @param array $plugin_data Plugin data array.
     * @param array $result      Result array to populate.
     * @param array $log_ctx     Logging context.
     * @return array Populated result array.
     */
    private function executePluginOperation( array $plugin_data, array $result, array $log_ctx ): array {
        $action            = $plugin_data['action'] ?? 'install';
        $slug              = $plugin_data['slug'] ?? '';
        $plugin_name       = $plugin_data['plugin_name'] ?? $slug;
        $file_path         = $plugin_data['file_path'] ?? '';
        $known_plugin_file = ! empty( $plugin_data['plugin_file'] ) && str_starts_with( $plugin_data['plugin_file'], $slug . '/' )
            ? $plugin_data['plugin_file']
            : '';
        $plugin_file       = '' !== $known_plugin_file ? $known_plugin_file : $slug . '/' . $slug . '.php';

        $result['status'] = 'installing';
        $backup_path      = '';

        // Never delete a folder that existed before this operation started.
        $dir_existed_before = $this->pluginDirExists( $slug );

        // For updates: create a backup before proceeding.
        if ( 'update' === $action ) {
            $backup_path = $this->rollback->createBackup( $this->getPluginDir( $slug ) );

            if ( is_wp_error( $backup_path ) ) {
                $result['status']     = 'failed';
                $result['messages'][] = sprintf(
                    /* translators: %1$s: plugin name, %2$s: error message. */
                    __( 'Failed to create backup for "%1$s": %2$s', 'bulk-plugin-installer' ),
                    $plugin_name,
                    $backup_path->get_error_message()
                );
                $this->logOperation( $log_ctx + array( 'status' => 'failed', 'messages' => $result['messages'] ) );
                return $result;
            }
        }

        $previously_active = 'update' === $action ? $this->activeFolderPluginFiles( $slug ) : array();

        // Perform the install or update.
        $install_result = $this->runUpgrader( $action, $file_path, $plugin_file );

        if ( is_wp_error( $install_result ) || true !== $install_result ) {
            return $this->handleInstallFailure( $install_result, $result, $backup_path, $log_ctx, $dir_existed_before );
        }

        // Success: keep the backup of an update so a batch rollback can restore it.
        // It is removed when the rollback completes or the manifest expires. Without
        // a batch manifest nothing could ever use it, so clean it up right away.
        if ( 'update' === $action && '' !== $backup_path ) {
            if ( $this->recordingBatch ) {
                $result['backup_path'] = $backup_path;
            } else {
                $this->rollback->cleanupBackup( $backup_path );
            }
        }

        $result['status']     = 'success';
        $result['messages'][] = sprintf(
            /* translators: %1$s: action performed (updated or installed), %2$s: plugin name. */
            __( 'Successfully %1$s "%2$s".', 'bulk-plugin-installer' ),
            'update' === $action ? 'updated' : 'installed',
            $plugin_name
        );

        $plugin_file = $this->resolveInstalledPluginFile( $slug, $known_plugin_file );

        $this->handleActivation( $plugin_data, $plugin_file, $result, $previously_active );

        $this->logOperation( $log_ctx + array( 'status' => 'success', 'messages' => $result['messages'] ) );
        return $result;
    }

    /**
     * Simulate a dry run for a plugin.
     *
     * @param array $plugin_data Plugin data array.
     * @param array $result      Result array to populate.
     * @param array $log_ctx     Logging context.
     * @return array Populated result array.
     */
    private function simulateDryRun( array $plugin_data, array $result, array $log_ctx ): array {
        $action      = $plugin_data['action'] ?? 'install';
        $plugin_name = $plugin_data['plugin_name'] ?? ( $plugin_data['slug'] ?? '' );

        // Check compatibility during dry run.
        $requires_php = $plugin_data['requires_php'] ?? '';
        if ( '' !== $requires_php && version_compare( PHP_VERSION, $requires_php, '<' ) ) {
            $result['status']     = 'incompatible';
            $result['is_dry_run'] = true;
            $result['compatibility_issues'] = array(
                sprintf(
                    /* translators: %1$s: required PHP version, %2$s: current PHP version. */
                    __( 'Requires PHP %1$s (current: %2$s).', 'bulk-plugin-installer' ),
                    $requires_php,
                    PHP_VERSION
                ),
            );
            $result['messages'][] = sprintf(
                /* translators: %s: plugin name. */
                __( 'Skipped "%s" due to compatibility issues.', 'bulk-plugin-installer' ),
                $plugin_name
            );
            $result['messages'][] = __( 'No changes were made.', 'bulk-plugin-installer' );
            $this->logOperation( $log_ctx + array( 'status' => 'incompatible', 'messages' => $result['messages'], 'is_dry_run' => true ) );
            return $result;
        }

        $result['status']     = 'success';
        $result['is_dry_run'] = true;
        $result['messages'][] = sprintf(
            /* translators: %1$s: action (update or install), %2$s: plugin name. */
            __( 'Dry run: would %1$s "%2$s".', 'bulk-plugin-installer' ),
            'update' === $action ? 'update' : 'install',
            $plugin_name
        );

        if ( $this->shouldActivate( $plugin_data ) ) {
            $result['messages'][] = sprintf(
                /* translators: %s: plugin name. */
                __( 'Would activate "%s" after installation.', 'bulk-plugin-installer' ),
                $plugin_name
            );
        }

        $result['messages'][] = __( 'No changes were made.', 'bulk-plugin-installer' );

        $this->logOperation( $log_ctx + array( 'status' => 'success', 'messages' => $result['messages'], 'is_dry_run' => true ) );
        return $result;
    }

    /**
     * Handle a failed install/update operation.
     *
     * @param mixed  $install_result The failed result from runUpgrader.
     * @param array  $result         Result array to populate.
     * @param string $backup_path    Backup path for rollback (empty for installs).
     * @param array  $log_ctx        Logging context.
     * @param bool   $dir_existed    Whether the plugin folder existed before the operation.
     * @return array Populated result array.
     */
    private function handleInstallFailure( mixed $install_result, array $result, string $backup_path, array $log_ctx, bool $dir_existed = false ): array {
        $error_message = is_wp_error( $install_result )
            ? $install_result->get_error_message()
            : __( 'Plugin installation returned an unexpected result.', 'bulk-plugin-installer' );

        $result['status']     = 'failed';
        $result['messages'][] = sprintf(
            /* translators: %1$s: action (install or update), %2$s: plugin name, %3$s: error message. */
            __( 'Failed to %1$s "%2$s": %3$s', 'bulk-plugin-installer' ),
            $result['action'] ?? 'install',
            $result['plugin_name'] ?? '',
            $error_message
        );

        $slug = $result['slug'] ?? '';
        $plugin_dir = $this->getPluginDir( $slug );

        // Attempt rollback for updates, cleanup for new installs.
        if ( '' !== $backup_path ) {
            $restore_result = $this->rollback->restoreBackup( $backup_path, $plugin_dir );
            $result['rolled_back'] = ! is_wp_error( $restore_result );
            if ( $result['rolled_back'] ) {
                // The plugin is back in place, so the backup copy is no longer needed.
                // A failed restore keeps it so the files can be recovered by hand.
                $this->rollback->cleanupBackup( $backup_path );
            }
        } elseif ( ! $dir_existed && ! $this->isFolderExistsError( $install_result ) ) {
            // Only remove what this operation created. A folder that was
            // already there (including one created concurrently) must stay intact.
            $this->rollback->removePartialInstall( $plugin_dir );
        }

        $this->logOperation( $log_ctx + array( 'status' => 'failed', 'messages' => $result['messages'] ) );
        return $result;
    }

    /**
     * Check whether an installation failure indicates the destination already existed.
     *
     * @param mixed $install_result Failed result returned by runUpgrader.
     * @return bool True if the error contains the core `folder_exists` code.
     */
    private function isFolderExistsError( mixed $install_result ): bool {
        if ( ! is_wp_error( $install_result ) ) {
            return false;
        }
        return in_array( 'folder_exists', $install_result->get_error_codes(), true );
    }

    /**
     * Handle plugin activation after successful install/update.
     *
     * @param array    $plugin_data       Plugin data array.
     * @param string   $plugin_file       Plugin file path.
     * @param array    &$result           Result array (modified by reference).
     * @param string[] $previously_active Files in the folder that were active before an update.
     */
    private function handleActivation( array $plugin_data, string $plugin_file, array &$result, array $previously_active = array() ): void {
        // For updates: if the plugin is already active, report it as activated
        // without calling wpActivatePlugin again.
        $action = $plugin_data['action'] ?? 'install';
        if ( 'update' === $action && $this->isPluginActive( $plugin_file ) ) {
            $result['activated'] = true;
            return;
        }

        // An update never activates a different plugin in a folder that already had an
        // active one, unless every previously active file is gone (renamed main file).
        if ( 'update' === $action && array() !== array_intersect( $previously_active, $this->listFolderPluginFiles( (string) dirname( $plugin_file ) ) ) ) {
            return;
        }

        // The renamed main file replaces one that is already loaded in this request. Activating
        // it here includes the new file next to the old one, which stops PHP with a fatal error
        // when both declare the same function or class. Leave activation to the user.
        if ( 'update' === $action && array() !== $previously_active ) {
            $notice = sprintf(
                /* translators: %s: plugin name */
                __( '"%s" was updated and its main file was renamed. Activate it from the Plugins screen.', 'bulk-plugin-installer' ),
                $result['plugin_name'] ?? ''
            );
            $result['messages'][]              = $notice;
            $result['manual_activation_notice'] = $notice;
            return;
        }

        if ( ! $this->shouldActivate( $plugin_data ) ) {
            return;
        }

        $network_wide = wp_validate_boolean( $plugin_data['network_activate'] ?? false );
        $activate_result = $this->wpActivatePlugin( $plugin_file, $network_wide );

        if ( is_wp_error( $activate_result ) ) {
            $result['messages'][] = sprintf(
                /* translators: %1$s: plugin name, %2$s: error message. */
                __( '"%1$s" could not be activated: %2$s', 'bulk-plugin-installer' ),
                $result['plugin_name'] ?? '',
                $activate_result->get_error_message()
            );
        } else {
            $result['activated']  = true;
            $result['messages'][] = sprintf(
                /* translators: %s: plugin name. */
                __( 'Activated "%s".', 'bulk-plugin-installer' ),
                $result['plugin_name'] ?? ''
            );
        }
    }



    /**
     * Log an operation via the Log_Manager.
     *
     * @param array $context {
     *     Operation context.
     *
     *     @type string $action      Action type.
     *     @type string $slug        Plugin slug.
     *     @type string $plugin_name Plugin display name.
     *     @type string $old_version Previous version.
     *     @type string $new_version New version.
     *     @type string $status      Outcome status.
     *     @type array  $messages    Messages array.
     *     @type bool   $is_dry_run  Whether this is a dry run operation.
     * }
     */
    private function logOperation( array $context ): void {
        $this->logger->log(
            $context['action'] ?? '',
            array(
                'batch_id'     => $this->batchId,
                'plugin_slug'  => $context['slug'] ?? '',
                'plugin_name'  => $context['plugin_name'] ?? '',
                'from_version' => $context['old_version'] ?? '',
                'to_version'   => $context['new_version'] ?? '',
                'status'       => $context['status'] ?? '',
                'message'      => implode( ' ', $context['messages'] ?? array() ),
                'is_dry_run'   => $context['is_dry_run'] ?? false,
            )
        );
    }

    /**
     * Sanitize and validate an array of selected plugin data from user input.
     *
     * @param array $selected Raw plugin data from $_POST.
     * @return array Sanitized plugin data.
     */
    private function sanitizeSelectedPlugins( array $selected ): array {
        $upload_dir = wp_upload_dir();
        $bpi_tmp    = trailingslashit( $upload_dir['basedir'] ) . 'bpi-tmp/';

        // The browser does not send requires_php; take it from the server-side queue entry.
        $requires_php = array();
        foreach ( $this->getQueueManager()->getAll() as $queued ) {
            $requires_php[ $queued['slug'] ?? '' ] = (string) ( $queued['requires_php'] ?? '' );
        }

        $clean = array();
        $seen  = array();
        foreach ( $selected as $p ) {
            $p = is_array( $p ) ? $p : array();
            $sanitized = array(
                'slug'              => sanitize_text_field( $p['slug'] ?? '' ),
                'plugin_name'       => sanitize_text_field( $p['plugin_name'] ?? '' ),
                'plugin_version'    => sanitize_text_field( $p['plugin_version'] ?? '' ),
                'action'            => 'install',
                'installed_version' => sanitize_text_field( $p['installed_version'] ?? '' ),
                'plugin_file'       => sanitize_text_field( $p['plugin_file'] ?? '' ),
                'activate'          => wp_validate_boolean( $p['activate'] ?? false ),
                'network_activate'  => wp_validate_boolean( $p['network_activate'] ?? false ),
            );
            $sanitized['requires_php'] = sanitize_text_field( $requires_php[ $sanitized['slug'] ] ?? '' );
            // Do not trust the client for the action: derive it from what is installed.
            if ( $this->isSafeSlug( $sanitized['slug'] ) && $this->isPluginInstalled( $sanitized['slug'] ) ) {
                $sanitized['action'] = 'update';
            }

            $file_path = $p['file_path'] ?? '';
            if ( '' !== $file_path ) {
                $real_path = realpath( $file_path );
                $real_tmp  = realpath( $bpi_tmp );
                if ( false !== $real_path && false !== $real_tmp && str_starts_with( $real_path, rtrim( $real_tmp, '/\\' ) . DIRECTORY_SEPARATOR ) ) {
                    $sanitized['file_path'] = $real_path;
                } else {
                    $sanitized['file_path'] = '';
                }
            } else {
                $sanitized['file_path'] = '';
            }

            // Validate plugin_file matches slug prefix.
            $slug        = $sanitized['slug'];
            $plugin_file = $sanitized['plugin_file'];
            if ( '' !== $plugin_file && '' !== $slug && ! str_starts_with( $plugin_file, $slug . '/' ) ) {
                $sanitized['plugin_file'] = $slug . '/' . $slug . '.php';
            }

            // One entry per slug: a repeated slug would collapse the selection-to-result match.
            if ( '' !== $slug && isset( $seen[ $slug ] ) ) {
                continue;
            }
            $seen[ $slug ] = true;
            $clean[]       = $sanitized;
        }

        return $clean;
    }

    /**
     * Determine the required capability for the current context.
     *
     * In Network Admin context (multisite), requires `manage_network_plugins`.
     * On single sites or individual sites within multisite, requires `install_plugins`.
     *
     * @return string The required capability name.
     */
    private function getRequiredCapability(): string {
        if ( function_exists( 'is_multisite' ) && is_multisite()
            && function_exists( 'is_network_admin' ) && is_network_admin() ) {
            return 'manage_network_plugins';
        }
        return 'install_plugins';
    }
}
