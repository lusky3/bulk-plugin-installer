<?php
/**
 * Regression tests for the install/update pipeline (GitHub issue #24).
 *
 * Unlike most processor tests these do NOT override runUpgrader(), so the
 * real method runs against stubs that mirror core return values: install()
 * returns null on failure with the reason in the skin, and upgrade() ignores
 * a `package` argument.
 *
 * @package BulkPluginInstaller
 */

namespace BPI\Tests\Unit;

use BPIPluginProcessor;
use BPIRollbackManager;
use BPILogManager;
use BPISettingsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Processor with only filesystem/WordPress touch points overridden.
 */
class PipelineProcessor extends BPIPluginProcessor {

    public string $base = '';
    public array $activePlugins = array();
    public array $activated = array();

    protected function getPluginDir( string $slug ): string {
        return $this->base . '/' . $slug;
    }

    protected function isPluginActive( string $plugin_file ): bool {
        return $this->activePlugins[ $plugin_file ] ?? false;
    }

    protected function wpActivatePlugin( string $plugin_file, bool $network_wide = false ): \WP_Error|null {
        $this->activated[] = $plugin_file;
        return null;
    }

    public function callRunUpgrader( string $action, string $file, string $plugin_file = '' ): true|\WP_Error {
        return $this->runUpgrader( $action, $file, $plugin_file );
    }

    public function callNormalize( string|\WP_Error $source, string $remote, string $slug ): string|\WP_Error {
        return $this->normalizeUpgraderSource( $source, $remote, $slug );
    }

    public function callSelect( string $slug, string $fallback ): string {
        return $this->resolveInstalledPluginFile( $slug, $fallback );
    }
}

/**
 * Minimal local-disk stand-in for WP_Filesystem_Base.
 */
class PipelineFilesystem {

    public bool $fail_mkdir = false;
    public int $fail_move_after = -1;
    public int $moves = 0;

    public function dirlist( string $path ) {
        $out = array();
        foreach ( scandir( $path ) as $entry ) {
            if ( '.' !== $entry && '..' !== $entry ) {
                $out[ $entry ] = array( 'name' => $entry );
            }
        }
        return $out;
    }

    public function mkdir( string $path ): bool {
        return ! $this->fail_mkdir && mkdir( $path, 0777, true );
    }

    public function move( string $from, string $to, bool $overwrite = false ): bool {
        if ( $this->fail_move_after >= 0 && $this->moves >= $this->fail_move_after ) {
            return false;
        }
        ++$this->moves;
        return rename( $from, $to );
    }

    public function delete( string $path, bool $recursive = false ): bool {
        if ( is_dir( $path ) ) {
            foreach ( scandir( $path ) as $entry ) {
                if ( '.' !== $entry && '..' !== $entry ) {
                    $this->delete( $path . '/' . $entry, true );
                }
            }
            return rmdir( $path );
        }
        return unlink( $path );
    }
}

/**
 * Rollback manager that records removals instead of touching disk.
 */
class RecordingRollbackManager extends BPIRollbackManager {

    public array $removed = array();
    public array $restored = array();

    public function createBackup( string $plugin_dir ): string|\WP_Error {
        return '/tmp/bpi-fake-backup';
    }

    public function restoreBackup( string $backup_path, string $plugin_dir ): bool|\WP_Error {
        $this->restored[] = $plugin_dir;
        return true;
    }

    public array $cleaned = array();

    public function cleanupBackup( string $backup_path ): void {
        $this->cleaned[] = $backup_path;
    }

    public function removePartialInstall( string $plugin_dir ): void {
        $this->removed[] = $plugin_dir;
    }
}

class PluginProcessorPipelineTest extends TestCase {

    private PipelineProcessor $processor;
    private RecordingRollbackManager $rollback;
    private string $base;

    protected function setUp(): void {
        global $bpi_test_options, $bpi_test_installed_plugins, $wpdb;
        $bpi_test_options           = array( 'bpi_auto_activate' => false );
        $bpi_test_installed_plugins = array();
        \Plugin_Upgrader::reset();

        $this->base = sys_get_temp_dir() . '/bpi_pipeline_' . uniqid();
        mkdir( $this->base, 0777, true );

        $this->rollback  = new RecordingRollbackManager();
        $this->processor = new PipelineProcessor( $this->rollback, new BPILogManager(), new BPISettingsManager() );
        $this->processor->base = $this->base;
    }

    protected function tearDown(): void {
        global $wp_filesystem, $bpi_test_hooks;
        $wp_filesystem  = null;
        $bpi_test_hooks = array();
        \Plugin_Upgrader::reset();
        $this->removeDir( $this->base );
    }

    private function removeDir( string $dir ): void {
        if ( ! is_dir( $dir ) ) {
            return;
        }
        foreach ( scandir( $dir ) as $entry ) {
            if ( '.' === $entry || '..' === $entry ) {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir( $path ) ? $this->removeDir( $path ) : unlink( $path );
        }
        rmdir( $dir );
    }

    private function item( array $over = array() ): array {
        return $over + array(
            'slug'        => 'demo',
            'plugin_name' => 'Demo',
            'action'      => 'install',
            'file_path'   => '/tmp/demo.zip',
            'plugin_file' => '',
            'activate'    => false,
        );
    }

    // --- runUpgrader -------------------------------------------------

    public function test_install_true_is_success(): void {
        $this->assertTrue( $this->processor->callRunUpgrader( 'install', '/tmp/a.zip' ) );
    }

    public function test_null_result_is_failure_not_success(): void {
        \Plugin_Upgrader::$force         = true;
        \Plugin_Upgrader::$forced_result = null;
        $result = $this->processor->callRunUpgrader( 'install', '/tmp/a.zip' );
        $this->assertInstanceOf( \WP_Error::class, $result );
    }

    public function test_false_result_is_failure(): void {
        \Plugin_Upgrader::$force         = true;
        \Plugin_Upgrader::$forced_result = false;
        $this->assertInstanceOf( \WP_Error::class, $this->processor->callRunUpgrader( 'install', '/tmp/a.zip' ) );
    }

    public function test_wp_error_result_is_returned_as_is(): void {
        $error = new \WP_Error( 'boom', 'Boom' );
        \Plugin_Upgrader::$force         = true;
        \Plugin_Upgrader::$forced_result = $error;
        \Plugin_Upgrader::$forced_errors = new \WP_Error( 'skin', 'Skin message' );
        $this->assertSame( $error, $this->processor->callRunUpgrader( 'install', '/tmp/a.zip' ) );
    }

    public function test_skin_errors_are_reported_when_result_is_null(): void {
        \Plugin_Upgrader::$force         = true;
        \Plugin_Upgrader::$forced_result = null;
        \Plugin_Upgrader::$forced_errors = new \WP_Error( 'folder_exists', 'Destination folder already exists.' );
        $result = $this->processor->callRunUpgrader( 'install', '/tmp/a.zip' );
        $this->assertInstanceOf( \WP_Error::class, $result );
        $this->assertSame( 'Destination folder already exists.', $result->get_error_message() );
    }

    public function test_update_uses_install_with_overwrite_and_never_upgrade(): void {
        $this->assertTrue( $this->processor->callRunUpgrader( 'update', '/tmp/a.zip' ) );
        $this->assertSame( 0, \Plugin_Upgrader::$upgrade_calls );
        $this->assertSame( '/tmp/a.zip', \Plugin_Upgrader::$last_install['package'] );
        $this->assertTrue( \Plugin_Upgrader::$last_install['args']['overwrite_package'] );
    }

    public function test_install_does_not_overwrite(): void {
        $this->processor->callRunUpgrader( 'install', '/tmp/a.zip' );
        $this->assertFalse( \Plugin_Upgrader::$last_install['args']['overwrite_package'] );
    }

    // --- false success ----------------------------------------------

    public function test_null_from_upgrader_reports_failed_status(): void {
        \Plugin_Upgrader::$force         = true;
        \Plugin_Upgrader::$forced_result = null;
        \Plugin_Upgrader::$forced_errors = new \WP_Error( 'incompatible_archive', 'Corrupt ZIP' );
        $result = $this->processor->processPlugin( $this->item() );
        $this->assertSame( 'failed', $result['status'] );
        $this->assertStringContainsString( 'Corrupt ZIP', implode( ' ', $result['messages'] ) );
    }

    // --- data loss trap ---------------------------------------------

    public function test_preexisting_folder_is_not_removed_when_install_fails(): void {
        mkdir( $this->base . '/demo' );
        \Plugin_Upgrader::$force         = true;
        \Plugin_Upgrader::$forced_result = null;
        \Plugin_Upgrader::$forced_errors = new \WP_Error( 'folder_exists', 'Destination folder already exists.' );

        $result = $this->processor->processPlugin( $this->item() );

        $this->assertSame( 'failed', $result['status'] );
        $this->assertSame( array(), $this->rollback->removed );
        $this->assertDirectoryExists( $this->base . '/demo' );
    }

    public function test_folder_created_by_failed_install_is_removed(): void {
        \Plugin_Upgrader::$force         = true;
        \Plugin_Upgrader::$forced_result = null;
        $result = $this->processor->processPlugin( $this->item() );
        $this->assertSame( 'failed', $result['status'] );
        $this->assertSame( array( $this->base . '/demo' ), $this->rollback->removed );
    }

    public function test_failed_update_restores_backup(): void {
        mkdir( $this->base . '/demo' );
        \Plugin_Upgrader::$force         = true;
        \Plugin_Upgrader::$forced_result = null;
        $result = $this->processor->processPlugin( $this->item( array( 'action' => 'update' ) ) );
        $this->assertSame( 'failed', $result['status'] );
        $this->assertTrue( $result['rolled_back'] );
        $this->assertSame( array(), $this->rollback->removed );
        $this->assertSame( array( '/tmp/bpi-fake-backup' ), $this->rollback->cleaned );
    }

    // --- activation / main file -------------------------------------

    public function test_activation_uses_resolved_main_file_not_client_value(): void {
        global $bpi_test_installed_plugins;
        $bpi_test_installed_plugins = array( 'demo/main-loader.php' => array( 'Name' => 'Demo', 'Version' => '1.0.0' ) );

        $result = $this->processor->processPlugin( $this->item( array( 'activate' => true, 'plugin_file' => '' ) ) );

        $this->assertSame( 'success', $result['status'] );
        $this->assertTrue( $result['activated'] );
        $this->assertSame( array( 'demo/main-loader.php' ), $this->processor->activated );
    }

    public function test_activation_never_receives_empty_plugin_file(): void {
        $this->processor->processPlugin( $this->item( array( 'activate' => true, 'plugin_file' => '' ) ) );
        $this->assertSame( array( 'demo/demo.php' ), $this->processor->activated );
    }

    public function test_update_of_active_plugin_stays_active(): void {
        global $bpi_test_installed_plugins;
        $bpi_test_installed_plugins = array( 'demo/main-loader.php' => array( 'Name' => 'Demo', 'Version' => '2.0.0' ) );
        $this->processor->activePlugins = array( 'demo/main-loader.php' => true );
        mkdir( $this->base . '/demo' );

        $result = $this->processor->processPlugin( $this->item( array( 'action' => 'update', 'activate' => false ) ) );

        $this->assertSame( 'success', $result['status'] );
        $this->assertTrue( $result['activated'] );
        $this->assertSame( array(), $this->processor->activated );
    }

    // --- slug validation --------------------------------------------

    #[DataProvider( 'unsafeSlugs' )]
    public function test_unsafe_slugs_are_rejected( string $slug ): void {
        $result = $this->processor->processPlugin( $this->item( array( 'slug' => $slug ) ) );
        $this->assertSame( 'failed', $result['status'] );
        $this->assertSame( array(), $this->rollback->removed );
        $this->assertSame( array(), \Plugin_Upgrader::$last_install );
    }

    public static function unsafeSlugs(): array {
        return array(
            'dotdot'    => array( '..' ),
            'dot'       => array( '.' ),
            'slash'     => array( 'a/b' ),
            'traversal' => array( '../evil' ),
            'backslash' => array( 'a\\b' ),
            'nul'       => array( "a\0b" ),
        );
    }

    public function test_folder_without_plugin_header_is_not_an_update_target(): void {
        global $bpi_test_nonce_valid, $bpi_test_user_can, $bpi_test_json_responses;
        $bpi_test_nonce_valid    = true;
        $bpi_test_user_can       = true;
        $bpi_test_json_responses = array();
        mkdir( $this->base . '/demo' );

        $_POST = array(
            '_wpnonce'         => 'x',
            'selected_plugins' => array(
                array( 'slug' => 'demo', 'plugin_name' => 'Demo', 'action' => 'update', 'file_path' => '' ),
            ),
        );
        $this->processor->handleAjaxProcess();
        $_POST = array();

        $this->assertSame( 'install', $bpi_test_json_responses[0]['data']['results'][0]['action'] );
    }

    // --- client-supplied action -------------------------------------

    public function test_ajax_action_is_derived_from_installed_state(): void {
        global $bpi_test_nonce_valid, $bpi_test_user_can, $bpi_test_json_responses;
        $bpi_test_nonce_valid   = true;
        $bpi_test_user_can      = true;
        $bpi_test_json_responses = array();
        global $bpi_test_installed_plugins;
        $bpi_test_installed_plugins = array( 'demo/demo.php' => array( 'Name' => 'Demo', 'Version' => '1.0.0' ) );

        $_POST = array(
            '_wpnonce'         => 'x',
            'selected_plugins' => array(
                array( 'slug' => 'demo', 'plugin_name' => 'Demo', 'action' => 'install', 'file_path' => '' ),
                array( 'slug' => 'fresh', 'plugin_name' => 'Fresh', 'action' => 'update', 'file_path' => '' ),
            ),
        );
        $this->processor->handleAjaxProcess();
        $_POST = array();

        $results = $bpi_test_json_responses[0]['data']['results'] ?? array();
        $this->assertSame( 'update', $results[0]['action'] );
        $this->assertSame( 'install', $results[1]['action'] );
    }

    // --- boolean parsing (jQuery posts the text "false") --------------

    public function test_string_false_activate_does_not_activate(): void {
        $this->processor->processPlugin( $this->item( array( 'activate' => 'false' ) ) );
        $this->assertSame( array(), $this->processor->activated );
    }

    public function test_string_true_activate_activates(): void {
        $this->processor->processPlugin( $this->item( array( 'activate' => 'true' ) ) );
        $this->assertSame( array( 'demo/demo.php' ), $this->processor->activated );
    }

    public function test_sanitize_parses_string_booleans(): void {
        $m   = new \ReflectionMethod( BPIPluginProcessor::class, 'sanitizeSelectedPlugins' );
        $out = $m->invoke(
            $this->processor,
            array(
                array( 'slug' => 'a', 'activate' => 'false', 'network_activate' => 'false' ),
                array( 'slug' => 'b', 'activate' => 'true', 'network_activate' => 'true' ),
                array( 'slug' => 'c' ),
            )
        );
        $this->assertFalse( $out[0]['activate'] );
        $this->assertFalse( $out[0]['network_activate'] );
        $this->assertTrue( $out[1]['activate'] );
        $this->assertTrue( $out[1]['network_activate'] );
        $this->assertFalse( $out[2]['activate'] );
    }

    // --- plugin_file selection ----------------------------------------

    public function test_known_plugin_file_is_kept_when_present(): void {
        global $bpi_test_installed_plugins;
        $bpi_test_installed_plugins = array(
            'demo/demo.php'   => array( 'Name' => 'Demo', 'Version' => '1' ),
            'demo/loader.php' => array( 'Name' => 'Loader', 'Version' => '1' ),
        );
        $this->assertSame( 'demo/loader.php', $this->processor->callSelect( 'demo', 'demo/loader.php' ) );
    }

    public function test_stale_known_plugin_file_falls_back_to_slug_file(): void {
        global $bpi_test_installed_plugins;
        $bpi_test_installed_plugins = array(
            'demo/other.php' => array( 'Name' => 'O', 'Version' => '1' ),
            'demo/demo.php'  => array( 'Name' => 'Demo', 'Version' => '1' ),
        );
        $this->assertSame( 'demo/demo.php', $this->processor->callSelect( 'demo', 'demo/gone.php' ) );
    }

    public function test_first_header_file_used_when_no_slug_file(): void {
        global $bpi_test_installed_plugins;
        $bpi_test_installed_plugins = array( 'demo/main.php' => array( 'Name' => 'M', 'Version' => '1' ) );
        $this->assertSame( 'demo/main.php', $this->processor->callSelect( 'demo', '' ) );
    }

    public function test_plugin_dir_uses_plugin_dir_constant(): void {
        $p = new BPIPluginProcessor( $this->rollback, new BPILogManager(), new BPISettingsManager() );
        $m = new \ReflectionMethod( $p, 'getPluginDir' );
        $this->assertSame( rtrim( WP_PLUGIN_DIR, '/' ) . '/demo', $m->invoke( $p, 'demo' ) );
        $this->assertSame( rtrim( WP_PLUGIN_DIR, '/' ) . '/evil', $m->invoke( $p, '../evil' ) );
    }

    // --- flat ZIP normalisation ---------------------------------------

    private function flatPackage(): array {
        global $wp_filesystem;
        $wp_filesystem = new PipelineFilesystem();
        $remote        = $this->base . '/work';
        mkdir( $remote );
        file_put_contents( $remote . '/demo.php', '<?php' );
        mkdir( $remote . '/inc' );
        file_put_contents( $remote . '/inc/a.php', '<?php' );
        return array( $remote, $wp_filesystem );
    }

    public function test_flat_package_is_wrapped_in_slug_directory(): void {
        list( $remote ) = $this->flatPackage();

        $out = $this->processor->callNormalize( $remote . '/', $remote . '/', 'demo' );

        $this->assertSame( $remote . '/demo/', $out );
        $this->assertFileExists( $remote . '/demo/demo.php' );
        $this->assertFileExists( $remote . '/demo/inc/a.php' );
        $this->assertFileDoesNotExist( $remote . '/demo.php' );
        $this->assertSame( array( 'demo' ), array_values( array_diff( scandir( $remote ), array( '.', '..' ) ) ) );
    }

    public function test_misnamed_top_level_folder_is_renamed(): void {
        global $wp_filesystem;
        $wp_filesystem = new PipelineFilesystem();
        $remote        = $this->base . '/work';
        mkdir( $remote . '/other-1.0', 0777, true );
        file_put_contents( $remote . '/other-1.0/demo.php', '<?php' );

        $out = $this->processor->callNormalize( $remote . '/other-1.0/', $remote . '/', 'demo' );

        $this->assertSame( $remote . '/demo/', $out );
        $this->assertFileExists( $remote . '/demo/demo.php' );
    }

    public function test_correctly_named_folder_is_untouched(): void {
        $remote = $this->base . '/work';
        mkdir( $remote . '/demo', 0777, true );

        $this->assertSame( $remote . '/demo/', $this->processor->callNormalize( $remote . '/demo/', $remote . '/', 'demo' ) );
    }

    public function test_wp_error_source_is_passed_through(): void {
        $err = new \WP_Error( 'x', 'bad' );
        $this->assertSame( $err, $this->processor->callNormalize( $err, '/tmp', 'demo' ) );
    }

    public function test_missing_filesystem_returns_error(): void {
        global $wp_filesystem;
        $wp_filesystem = null;
        $remote        = $this->base . '/work';
        mkdir( $remote . '/other', 0777, true );

        $out = $this->processor->callNormalize( $remote . '/other/', $remote . '/', 'demo' );

        $this->assertInstanceOf( \WP_Error::class, $out );
        $this->assertSame( 'filesystem_unavailable', $out->get_error_code() );
    }

    public function test_empty_flat_package_returns_error(): void {
        global $wp_filesystem;
        $wp_filesystem = new PipelineFilesystem();
        $remote        = $this->base . '/work';
        mkdir( $remote );

        $out = $this->processor->callNormalize( $remote . '/', $remote . '/', 'demo' );

        $this->assertInstanceOf( \WP_Error::class, $out );
        $this->assertSame( 'empty_package', $out->get_error_code() );
    }

    public function test_failed_rename_returns_error(): void {
        global $wp_filesystem;
        $wp_filesystem                  = new PipelineFilesystem();
        $wp_filesystem->fail_move_after = 0;
        $remote                         = $this->base . '/work';
        mkdir( $remote . '/other', 0777, true );

        $out = $this->processor->callNormalize( $remote . '/other/', $remote . '/', 'demo' );

        $this->assertInstanceOf( \WP_Error::class, $out );
        $this->assertSame( 'source_rename_failed', $out->get_error_code() );
    }

    public function test_failed_mkdir_for_flat_package_returns_error(): void {
        list( $remote, $fs ) = $this->flatPackage();
        $fs->fail_mkdir      = true;

        $out = $this->processor->callNormalize( $remote . '/', $remote . '/', 'demo' );

        $this->assertSame( 'source_rename_failed', $out->get_error_code() );
        $this->assertFileExists( $remote . '/demo.php' );
    }

    public function test_failed_entry_move_cleans_staging_directory(): void {
        list( $remote, $fs ) = $this->flatPackage();
        $fs->fail_move_after = 1;

        $out = $this->processor->callNormalize( $remote . '/', $remote . '/', 'demo' );

        $this->assertSame( 'source_rename_failed', $out->get_error_code() );
        foreach ( scandir( $remote ) as $entry ) {
            $this->assertStringStartsNotWith( '.bpi-stage-', $entry );
        }
    }

    public function test_failed_final_move_cleans_staging_directory(): void {
        list( $remote, $fs ) = $this->flatPackage();
        $fs->fail_move_after = 2; // Both entries move, the staging rename fails.

        $out = $this->processor->callNormalize( $remote . '/', $remote . '/', 'demo' );

        $this->assertSame( 'source_rename_failed', $out->get_error_code() );
        foreach ( scandir( $remote ) as $entry ) {
            $this->assertStringStartsNotWith( '.bpi-stage-', $entry );
        }
    }

    // --- upgrader_source_selection filter lifecycle -------------------

    private function filterCount(): int {
        global $bpi_test_hooks;
        return count( array_filter( $bpi_test_hooks ?? array(), fn( $h ) => 'upgrader_source_selection' === ( $h['hook'] ?? '' ) ) );
    }

    public function test_source_filter_is_registered_during_install_and_removed_after(): void {
        $seen                          = null;
        \Plugin_Upgrader::$on_install = function () use ( &$seen ) {
            $seen = $this->filterCount();
            return true;
        };

        $this->assertTrue( $this->processor->callRunUpgrader( 'install', '/tmp/x.zip', 'demo/demo.php' ) );
        $this->assertSame( 1, $seen );
        $this->assertSame( 0, $this->filterCount() );
    }

    public function test_source_filter_is_removed_when_install_throws(): void {
        \Plugin_Upgrader::$on_install = function () {
            throw new \RuntimeException( 'boom' );
        };

        try {
            $this->processor->callRunUpgrader( 'install', '/tmp/x.zip', 'demo/demo.php' );
            $this->fail( 'Expected exception' );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( 0, $this->filterCount() );
        }
    }

    public function test_source_filter_only_acts_for_its_own_upgrader(): void {
        $out                           = null;
        \Plugin_Upgrader::$on_install = function () use ( &$out ) {
            $out = apply_filters( 'upgrader_source_selection', '/tmp/other/', '/tmp/', new \stdClass() );
            return true;
        };

        $this->processor->callRunUpgrader( 'install', '/tmp/x.zip', 'demo/demo.php' );

        $this->assertSame( '/tmp/other/', $out );
    }

    public function test_no_source_filter_without_plugin_file(): void {
        $seen                          = null;
        \Plugin_Upgrader::$on_install = function () use ( &$seen ) {
            $seen = $this->filterCount();
            return true;
        };

        $this->processor->callRunUpgrader( 'install', '/tmp/x.zip', '' );
        $this->assertSame( 0, $seen );
    }

    public function test_folder_exists_failure_never_removes_directory(): void {
        \Plugin_Upgrader::$on_install = function () {
            return new \WP_Error( 'folder_exists', 'Destination folder already exists.' );
        };

        $result = $this->processor->processPlugin( $this->item() );

        $this->assertSame( 'failed', $result['status'] );
        $this->assertSame( array(), $this->rollback->removed );
    }

    // --- QA blockers on PR #29 ---------------------------------------

    public function test_nested_only_plugin_does_not_count_as_installed(): void {
        global $bpi_test_installed_plugins;
        $bpi_test_installed_plugins = array( 'demo/sub/inner.php' => array( 'Name' => 'Inner', 'Version' => '1.0.0' ) );
        mkdir( $this->base . '/demo' );

        $result = $this->processor->processPlugin( $this->item( array( 'action' => 'install' ) ) );

        $this->assertSame( 'install', $result['action'] );
        $this->assertSame( 'demo/demo.php', $this->processor->callSelect( 'demo', '' ) );
    }

    public function test_update_does_not_activate_other_plugin_in_active_folder(): void {
        global $bpi_test_installed_plugins;
        $bpi_test_installed_plugins = array(
            'demo/demo.php'      => array( 'Name' => 'Alpha', 'Version' => '2.0.0' ),
            'demo/secondary.php' => array( 'Name' => 'Zeta', 'Version' => '2.0.0' ),
        );
        // Active before the update, but reported as not active for the resolved file.
        $this->processor->activePlugins = array( 'demo/demo.php' => true );
        mkdir( $this->base . '/demo' );

        $result = $this->processor->processPlugin(
            $this->item( array( 'action' => 'update', 'activate' => true, 'plugin_file' => 'demo/secondary.php' ) )
        );

        $this->assertSame( 'success', $result['status'] );
        $this->assertNotContains( 'demo/secondary.php', $this->processor->activated );
    }

    public function test_update_in_a_recorded_batch_keeps_backup_path(): void {
        global $bpi_test_installed_plugins;
        $bpi_test_installed_plugins = array( 'demo/demo.php' => array( 'Name' => 'Demo', 'Version' => '2.0.0' ) );
        mkdir( $this->base . '/demo' );
        $this->processor->setBatchRollbackManager(
            new \BPIBatchRollbackManager( $this->rollback, new BPISettingsManager(), new BPILogManager() )
        );
        // handleAjaxProcess() sets this flag only while a manifest will be recorded.
        $flag = new \ReflectionProperty( BPIPluginProcessor::class, 'recordingBatch' );
        $flag->setValue( $this->processor, true );

        $result = $this->processor->processPlugin( $this->item( array( 'action' => 'update' ) ) );

        $this->assertSame( 'success', $result['status'] );
        $this->assertSame( '/tmp/bpi-fake-backup', $result['backup_path'] );
    }

    public function test_cli_style_update_with_batch_manager_but_no_manifest_leaves_no_backup(): void {
        $this->processor->setBatchRollbackManager(
            new \BPIBatchRollbackManager( $this->rollback, new BPISettingsManager(), new BPILogManager() )
        );
        global $bpi_test_installed_plugins;
        $bpi_test_installed_plugins = array( 'demo/demo.php' => array( 'Name' => 'Demo', 'Version' => '2.0.0' ) );
        mkdir( $this->base . '/demo' );

        $result = $this->processor->processPlugin( $this->item( array( 'action' => 'update' ) ) );

        $this->assertSame( 'success', $result['status'] );
        $this->assertArrayNotHasKey( 'backup_path', $result );
    }

    public function test_update_that_renames_active_main_file_is_left_for_the_user_to_activate(): void {
        global $bpi_test_installed_plugins;
        $bpi_test_installed_plugins = array( 'demo/old.php' => array( 'Name' => 'Old', 'Version' => '1.0.0' ) );
        $this->processor->activePlugins = array( 'demo/old.php' => true );
        mkdir( $this->base . '/demo' );
        \Plugin_Upgrader::$on_install = function () {
            global $bpi_test_installed_plugins;
            $bpi_test_installed_plugins = array( 'demo/main.php' => array( 'Name' => 'Main', 'Version' => '2.0.0' ) );
            return true;
        };

        $result = $this->processor->processPlugin( $this->item( array( 'action' => 'update', 'activate' => true ) ) );

        $this->assertSame( 'success', $result['status'] );
        $this->assertFalse( $result['activated'] ?? false );
        $this->assertSame( array(), $this->processor->activated );
        $this->assertStringContainsString( 'Activate it from the Plugins screen', implode( ' ', $result['messages'] ) );
        $this->assertStringContainsString( 'Activate it from the Plugins screen', $result['manual_activation_notice'] );
    }

    public function test_update_without_batch_manager_does_not_keep_backup_path(): void {
        global $bpi_test_installed_plugins;
        $bpi_test_installed_plugins = array( 'demo/demo.php' => array( 'Name' => 'Demo', 'Version' => '2.0.0' ) );
        mkdir( $this->base . '/demo' );

        $result = $this->processor->processPlugin( $this->item( array( 'action' => 'update' ) ) );

        $this->assertArrayNotHasKey( 'backup_path', $result );
    }
}
