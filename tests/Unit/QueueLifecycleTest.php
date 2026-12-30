<?php
/**
 * Unit tests for queue and ZIP lifecycle: cleanup after install, protected folder,
 * abandoned ZIPs, and requires_php taken from the server-side queue.
 *
 * @package BulkPluginInstaller
 */

namespace BPI\Tests\Unit;

use BPIBatchRollbackManager;
use BPILogManager;
use BPIPluginProcessor;
use BPIQueueManager;
use BPIRollbackManager;
use BPISettingsManager;
use PHPUnit\Framework\TestCase;

/**
 * Processor whose upgrader result is scripted per slug.
 */
class LifecycleTestableProcessor extends BPIPluginProcessor {

    /** @var array<string, true|\WP_Error> */
    public array $outcomes = array();

    /** @var callable|null Runs during the upgrade, e.g. to simulate a concurrent upload. */
    public $onUpgrade = null;

    protected function runUpgrader( string $action, string $file_path, string $plugin_file ): true|\WP_Error {
        if ( null !== $this->onUpgrade ) {
            ( $this->onUpgrade )();
        }
        if ( ! is_file( $file_path ) ) {
            return new \WP_Error( 'missing_zip', 'Could not access the package.' );
        }
        $slug = explode( '/', $plugin_file )[0];
        return $this->outcomes[ $slug ] ?? true;
    }

    protected function getPluginDir( string $slug ): string {
        return sys_get_temp_dir() . '/bpi_lifecycle_test/' . $slug;
    }

    protected function isPluginActive( string $plugin_file ): bool {
        return false;
    }

    protected function wpActivatePlugin( string $plugin_file, bool $network_wide = false ): \WP_Error|null {
        return null;
    }
}

/**
 * Tests for the queue and ZIP lifecycle.
 */
class QueueLifecycleTest extends TestCase {

    private BPIQueueManager $queue;

    private string $tmpDir;

    protected function setUp(): void {
        global $bpi_test_options, $bpi_test_nonce_valid, $bpi_test_user_can, $bpi_test_json_responses,
            $bpi_test_transients, $bpi_test_current_user_id, $wpdb;
        $bpi_test_options         = array( 'bpi_auto_activate' => false, 'bpi_auto_rollback' => true );
        $bpi_test_nonce_valid     = true;
        $bpi_test_user_can        = true;
        $bpi_test_json_responses  = array();
        $bpi_test_transients      = array();
        $bpi_test_current_user_id = 1;
        $wpdb->reset_bpi_log();
        unset( $_POST['_wpnonce'], $_POST['selected_plugins'], $_POST['dry_run'] );

        $this->tmpDir = BPIQueueManager::ensureProtectedTempDir();
        foreach ( (array) glob( $this->tmpDir . '*.zip' ) as $file ) {
            wp_delete_file( $file );
        }
        $this->queue = new BPIQueueManager();
    }

    protected function tearDown(): void {
        global $bpi_test_set_transient_fails, $bpi_test_db_locks, $bpi_test_cache, $bpi_test_ext_object_cache;
        $bpi_test_ext_object_cache    = false;
        $bpi_test_set_transient_fails = false;
        $bpi_test_db_locks            = array();
        $bpi_test_cache               = array();
        foreach ( (array) glob( $this->tmpDir . '*.zip' ) as $file ) {
            wp_delete_file( $file );
        }
        unset( $_POST['_wpnonce'], $_POST['selected_plugins'], $_POST['dry_run'] );
    }

    private function makeZip( string $name ): string {
        $path = $this->tmpDir . $name;
        file_put_contents( $path, 'zip' );
        return $path;
    }

    private function enqueue( string $slug, string $path, array $extra = array() ): void {
        $this->queue->add( $path, array_merge( array( 'slug' => $slug, 'plugin_name' => $slug ), $extra ) );
    }

    private function processor( array $outcomes = array() ): LifecycleTestableProcessor {
        $processor           = new LifecycleTestableProcessor( new BPIRollbackManager(), new BPILogManager(), new BPISettingsManager() );
        $processor->outcomes = $outcomes;
        $processor->setBatchRollbackManager(
            new BPIBatchRollbackManager( new BPIRollbackManager(), new BPISettingsManager(), new BPILogManager() )
        );
        return $processor;
    }

    private function selection( array $slugs, array $paths ): array {
        $selected = array();
        foreach ( $slugs as $slug ) {
            $selected[] = array(
                'slug' => $slug, 'action' => 'install', 'plugin_name' => $slug,
                'file_path' => $paths[ $slug ], 'plugin_file' => $slug . '/' . $slug . '.php',
                'plugin_version' => '1.0.0', 'installed_version' => '',
            );
        }
        return $selected;
    }

    // -- Queue manager: ZIP deletion ---------------------------------

    public function test_remove_deletes_the_queued_zip(): void {
        $zip = $this->makeZip( 'a-1.zip' );
        $this->enqueue( 'a', $zip );

        $this->assertTrue( $this->queue->remove( 'a' ) );
        $this->assertFileDoesNotExist( $zip );
    }

    public function test_replacing_an_entry_deletes_the_old_zip_and_keeps_the_new_one(): void {
        $old = $this->makeZip( 'a-old.zip' );
        $new = $this->makeZip( 'a-new.zip' );
        $this->enqueue( 'a', $old );
        $this->enqueue( 'a', $new );

        $this->assertFileDoesNotExist( $old );
        $this->assertFileExists( $new );
        $this->assertSame( 1, $this->queue->getCount() );
    }

    public function test_clear_deletes_all_queued_zips(): void {
        $a = $this->makeZip( 'a-1.zip' );
        $b = $this->makeZip( 'b-1.zip' );
        $this->enqueue( 'a', $a );
        $this->enqueue( 'b', $b );

        $this->queue->clear();

        $this->assertFileDoesNotExist( $a );
        $this->assertFileDoesNotExist( $b );
    }

    public function test_files_outside_bpi_tmp_are_never_deleted(): void {
        $outside = tempnam( sys_get_temp_dir(), 'bpi-outside' );
        $this->enqueue( 'a', $outside );

        $this->assertFalse( BPIQueueManager::deleteQueuedZip( $outside ) );
        $this->queue->remove( 'a' );
        $this->assertFileExists( $outside );

        // A traversal path that resolves outside the folder is refused as well.
        $this->assertFalse( BPIQueueManager::deleteQueuedZip( $this->tmpDir . '../' . basename( $outside ) ) );
        $this->assertFileExists( $outside );
        wp_delete_file( $outside );
    }

    // -- Protected folder and abandoned ZIPs -------------------------

    public function test_temp_dir_is_protected(): void {
        $dir = BPIQueueManager::ensureProtectedTempDir();

        $this->assertFileExists( $dir . 'index.php' );
        $this->assertFileExists( $dir . '.htaccess' );
        $this->assertFileExists( $dir . 'web.config' );
        $this->assertStringContainsString( 'denied', (string) file_get_contents( $dir . '.htaccess' ) );
    }

    public function test_purge_removes_only_zips_untouched_for_a_day(): void {
        $old   = $this->makeZip( 'old-1.zip' );
        $fresh = $this->makeZip( 'fresh-1.zip' );
        touch( $old, time() - 2 * 86400 );

        $this->assertSame( 1, BPIQueueManager::purgeAbandonedZips() );
        $this->assertFileDoesNotExist( $old );
        $this->assertFileExists( $fresh );
        $this->assertFileExists( $this->tmpDir . 'index.php' );
    }

    // -- Processor: cleanup after a batch ----------------------------

    public function test_successful_plugin_leaves_the_queue_and_its_zip_is_deleted(): void {
        global $bpi_test_json_responses;
        $zip = $this->makeZip( 'good-1.zip' );
        $this->enqueue( 'good', $zip );

        $_POST['_wpnonce']         = 'valid';
        $_POST['selected_plugins'] = $this->selection( array( 'good' ), array( 'good' => $zip ) );
        $this->processor()->handleAjaxProcess();

        $this->assertSame( 'success', $bpi_test_json_responses[0]['data']['results'][0]['status'] );
        $this->assertFalse( $this->queue->hasDuplicate( 'good' ) );
        $this->assertFileDoesNotExist( $zip );
    }

    public function test_failed_plugin_stays_queued_with_its_zip(): void {
        global $bpi_test_json_responses;
        $good = $this->makeZip( 'good-1.zip' );
        $bad  = $this->makeZip( 'bad-1.zip' );
        $this->enqueue( 'good', $good );
        $this->enqueue( 'bad', $bad );

        $_POST['_wpnonce']         = 'valid';
        $_POST['selected_plugins'] = $this->selection( array( 'good', 'bad' ), array( 'good' => $good, 'bad' => $bad ) );
        $this->processor( array( 'bad' => new \WP_Error( 'install_failed', 'boom' ) ) )->handleAjaxProcess();

        $statuses = array_column( $bpi_test_json_responses[0]['data']['results'], 'status', 'slug' );
        $this->assertSame( 'success', $statuses['good'] );
        $this->assertSame( 'failed', $statuses['bad'] );
        $this->assertFalse( $this->queue->hasDuplicate( 'good' ) );
        $this->assertTrue( $this->queue->hasDuplicate( 'bad' ) );
        $this->assertFileDoesNotExist( $good );
        $this->assertFileExists( $bad );
    }

    public function test_dry_run_keeps_queue_and_zip(): void {
        $zip = $this->makeZip( 'dry-1.zip' );
        $this->enqueue( 'dry', $zip );

        $_POST['_wpnonce']         = 'valid';
        $_POST['dry_run']          = '1';
        $_POST['selected_plugins'] = $this->selection( array( 'dry' ), array( 'dry' => $zip ) );
        $this->processor()->handleAjaxProcess();

        $this->assertTrue( $this->queue->hasDuplicate( 'dry' ) );
        $this->assertFileExists( $zip );
    }

    public function test_dedicated_dry_run_endpoint_keeps_queue_and_zip(): void {
        $zip = $this->makeZip( 'dry-2.zip' );
        $this->enqueue( 'dry', $zip );

        $_POST['_wpnonce']         = 'valid';
        $_POST['selected_plugins'] = $this->selection( array( 'dry' ), array( 'dry' => $zip ) );
        $this->processor()->handleAjaxDryRun();

        $this->assertTrue( $this->queue->hasDuplicate( 'dry' ) );
        $this->assertFileExists( $zip );
    }

    // -- Processor: requires_php from the queue ----------------------

    public function test_dry_run_uses_requires_php_from_the_queue_entry(): void {
        global $bpi_test_json_responses;
        $zip = $this->makeZip( 'php-1.zip' );
        $this->enqueue( 'php', $zip, array( 'requires_php' => '99.0' ) );

        // The browser does not send requires_php, and a forged value is ignored.
        $_POST['_wpnonce']         = 'valid';
        $_POST['selected_plugins'] = $this->selection( array( 'php' ), array( 'php' => $zip ) );
        $_POST['selected_plugins'][0]['requires_php'] = '5.0';
        $this->processor()->handleAjaxDryRun();

        $result = $bpi_test_json_responses[0]['data']['results'][0];
        $this->assertSame( 'incompatible', $result['status'] );
        $this->assertStringContainsString( '99.0', $result['compatibility_issues'][0] );
    }

    public function test_dry_run_without_requires_php_in_queue_is_compatible(): void {
        global $bpi_test_json_responses;
        $zip = $this->makeZip( 'php-2.zip' );
        $this->enqueue( 'php', $zip );

        $_POST['_wpnonce']         = 'valid';
        $_POST['selected_plugins'] = $this->selection( array( 'php' ), array( 'php' => $zip ) );
        $this->processor()->handleAjaxDryRun();

        $this->assertSame( 'success', $bpi_test_json_responses[0]['data']['results'][0]['status'] );
    }

    public function test_adding_a_plugin_keeps_older_queued_zips_from_being_purged(): void {
        $a = $this->makeZip( 'a-1.zip' );
        $this->enqueue( 'a', $a );
        touch( $a, time() - 2700 ); // Queued 45 minutes ago.

        $b = $this->makeZip( 'b-1.zip' );
        $this->enqueue( 'b', $b ); // Restarts the queue expiry and ages A with it.

        // Not purged now, and still safe 16 minutes later (61 minutes after A was added).
        $this->assertSame( 0, BPIQueueManager::purgeAbandonedZips() );
        touch( $a, time() - 960 );
        $this->assertSame( 0, BPIQueueManager::purgeAbandonedZips() );
        $this->assertFileExists( $a );
        $this->assertFileExists( $b );
    }

    public function test_removing_a_plugin_refreshes_the_remaining_zips(): void {
        $a = $this->makeZip( 'a-1.zip' );
        $b = $this->makeZip( 'b-1.zip' );
        $this->enqueue( 'a', $a );
        $this->enqueue( 'b', $b );
        touch( $a, time() - 3000 );

        $this->queue->remove( 'b' );

        $this->assertGreaterThan( time() - 60, filemtime( $a ) );
    }

    public function test_cli_error_before_halt_does_not_exit_early(): void {
        global $bpi_test_cli_log, $bpi_test_cli_halt_code;
        $bpi_test_cli_log       = array();
        $bpi_test_cli_halt_code = null;

        // An exiting error ends the process with code 1; a following halt( 2 ) never runs.
        \WP_CLI::error( 'boom' );
        \WP_CLI::halt( 2 );
        $this->assertSame( 1, $bpi_test_cli_halt_code );

        $bpi_test_cli_log       = array();
        $bpi_test_cli_halt_code = null;
        \WP_CLI::error( 'boom', false );
        \WP_CLI::halt( 2 );
        $this->assertSame( 2, $bpi_test_cli_halt_code );
    }

    public function test_purge_keeps_a_zip_older_than_the_queue_lifetime_but_under_a_day(): void {
        $zip = $this->makeZip( 'mid-1.zip' );
        touch( $zip, time() - 7200 ); // Two hours: queue expired, but not abandoned yet.

        $this->assertSame( 0, BPIQueueManager::purgeAbandonedZips() );
        $this->assertFileExists( $zip );
    }

    public function test_renewed_queue_keeps_an_old_zip_through_purge(): void {
        $a = $this->makeZip( 'a-1.zip' );
        $this->enqueue( 'a', $a );
        touch( $a, time() - 3 * 86400 ); // Stale file, as from a queue made before the upgrade.

        $this->enqueue( 'b', $this->makeZip( 'b-1.zip' ) ); // Renewal touches A.

        $this->assertSame( 0, BPIQueueManager::purgeAbandonedZips() );
        $this->assertFileExists( $a );
    }

    public function test_zip_replaced_during_a_batch_fails_that_plugin_and_keeps_the_new_upload(): void {
        global $bpi_test_json_responses;
        $old = $this->makeZip( 'same-old.zip' );
        $new = $this->makeZip( 'same-new.zip' );
        $this->enqueue( 'same', $old );

        $_POST['_wpnonce']         = 'valid';
        $_POST['selected_plugins'] = $this->selection( array( 'same' ), array( 'same' => $old ) );
        $processor = $this->processor();
        // The user re-uploads the same plugin while the batch is running.
        $processor->onUpgrade = function () use ( $new ) {
            $this->enqueue( 'same', $new );
        };
        $processor->handleAjaxProcess();

        // The batch no longer has its ZIP: it fails cleanly and the newer upload stays queued for a retry.
        $this->assertSame( 'failed', $bpi_test_json_responses[0]['data']['results'][0]['status'] );
        $this->assertTrue( $this->queue->hasDuplicate( 'same' ) );
        $this->assertFileExists( $new );
        $this->assertFileDoesNotExist( $old );
    }

    public function test_failed_queue_write_keeps_entry_and_zip(): void {
        global $bpi_test_set_transient_fails;
        $zip = $this->makeZip( 'keep-1.zip' );
        $this->enqueue( 'keep', $zip );
        $this->enqueue( 'other', $this->makeZip( 'other-1.zip' ) );

        $bpi_test_set_transient_fails = true;
        $removed = $this->queue->remove( 'keep' );
        $bpi_test_set_transient_fails = false;

        $this->assertFalse( $removed );
        $this->assertFileExists( $zip );
        $this->assertTrue( $this->queue->hasDuplicate( 'keep' ) );
    }

    public function test_processed_zip_is_kept_when_the_queue_write_fails(): void {
        global $bpi_test_set_transient_fails;
        $zip = $this->makeZip( 'good-1.zip' );
        $this->enqueue( 'good', $zip );
        $this->enqueue( 'other', $this->makeZip( 'other-1.zip' ) );

        $_POST['_wpnonce']         = 'valid';
        $_POST['selected_plugins'] = $this->selection( array( 'good' ), array( 'good' => $zip ) );
        $bpi_test_set_transient_fails = true;
        $this->processor()->handleAjaxProcess();
        $bpi_test_set_transient_fails = false;

        $this->assertTrue( $this->queue->hasDuplicate( 'good' ) );
        $this->assertFileExists( $zip );
    }

    public function test_processed_zip_is_kept_when_the_queue_lock_times_out(): void {
        global $bpi_test_db_locks;
        $zip = $this->makeZip( 'lock-1.zip' );
        $this->enqueue( 'lock', $zip );

        $_POST['_wpnonce']         = 'valid';
        $_POST['selected_plugins'] = $this->selection( array( 'lock' ), array( 'lock' => $zip ) );
        $processor = $this->processor();
        $queue     = new BPIQueueManager();
        $queue->setLockWait( 1, 1000 );
        $processor->setQueueManager( $queue );
        $bpi_test_db_locks['bpi_queue_1'] = true; // Another request holds the lock.
        $processor->handleAjaxProcess();
        unset( $bpi_test_db_locks['bpi_queue_1'] );

        $this->assertTrue( $this->queue->hasDuplicate( 'lock' ) );
        $this->assertFileExists( $zip );
    }

    public function test_held_lock_blocks_a_second_queue_manager(): void {
        global $bpi_test_db_locks;
        $zip = $this->makeZip( 'held-1.zip' );
        $bpi_test_db_locks['bpi_queue_1'] = true;

        $other = new BPIQueueManager();
        $other->setLockWait( 1, 1000 );

        $this->assertFalse( $other->add( $zip, array( 'slug' => 'held' ) ) );
        $this->assertFalse( $other->remove( 'held' ) );
        $this->assertSame( 0, $this->queue->getCount() );

        unset( $bpi_test_db_locks['bpi_queue_1'] );
        $this->assertTrue( $other->add( $zip, array( 'slug' => 'held' ) ) );
        $this->assertArrayNotHasKey( 'bpi_queue_1', $bpi_test_db_locks, 'The lock is released after add().' );
    }

    public function test_cached_queue_is_dropped_once_the_lock_is_held(): void {
        global $bpi_test_cache;
        $key = '_transient_bpi_queue_1';
        $bpi_test_cache = array(
            'options:' . $key                       => 'stale',
            'options:_transient_timeout_bpi_queue_1' => 'stale',
            'options:notoptions'                    => array( $key => true, 'other' => true ),
        );

        $this->enqueue( 'fresh', $this->makeZip( 'fresh-1.zip' ) );

        $this->assertArrayNotHasKey( 'options:' . $key, $bpi_test_cache );
        $this->assertArrayNotHasKey( 'options:_transient_timeout_bpi_queue_1', $bpi_test_cache );
        $this->assertSame( array( 'other' => true ), $bpi_test_cache['options:notoptions'] );
    }

    public function test_clear_takes_and_releases_the_lock(): void {
        global $bpi_test_db_locks;
        $zip = $this->makeZip( 'clr-1.zip' );
        $this->enqueue( 'clr', $zip );

        $bpi_test_db_locks['bpi_queue_1'] = true;
        $this->queue->setLockWait( 1, 1000 );
        $this->queue->clear();
        $this->assertFileExists( $zip, 'A held lock stops clear().' );

        unset( $bpi_test_db_locks['bpi_queue_1'] );
        $this->queue->clear();
        $this->assertFileDoesNotExist( $zip );
        $this->assertArrayNotHasKey( 'bpi_queue_1', $bpi_test_db_locks );
    }

    public function test_repeated_slugs_in_a_selection_keep_only_the_first(): void {
        global $bpi_test_json_responses;
        $a = $this->makeZip( 'dup-a.zip' );
        $b = $this->makeZip( 'dup-b.zip' );
        $this->enqueue( 'dup', $a );

        $_POST['_wpnonce']         = 'valid';
        $_POST['dry_run']          = '1';
        $_POST['selected_plugins'] = array_merge(
            $this->selection( array( 'dup' ), array( 'dup' => $a ) ),
            $this->selection( array( 'dup' ), array( 'dup' => $b ) )
        );
        $this->processor()->handleAjaxProcess();

        $this->assertCount( 1, $bpi_test_json_responses[0]['data']['results'] );
    }

    public function test_queue_path_through_a_symlink_still_matches_the_processed_zip(): void {
        $zip  = $this->makeZip( 'link-1.zip' );
        $link = sys_get_temp_dir() . '/bpi-link-' . uniqid();
        symlink( rtrim( $this->tmpDir, '/' ), $link );
        $this->enqueue( 'link', $link . '/link-1.zip' ); // Raw path through the symlink.

        $_POST['_wpnonce']         = 'valid';
        $_POST['selected_plugins'] = $this->selection( array( 'link' ), array( 'link' => $zip ) ); // realpath form.
        $this->processor()->handleAjaxProcess();
        wp_delete_file( $link );

        $this->assertFalse( $this->queue->hasDuplicate( 'link' ) );
        $this->assertFileDoesNotExist( $zip );
    }

    public function test_long_slug_gives_a_short_enough_zip_name(): void {
        $slug = str_repeat( 'a', 230 );
        $path = BPIQueueManager::newZipPath( $slug );

        $this->assertLessThanOrEqual( 255, strlen( basename( $path ) ) );
        $this->assertMatchesRegularExpression( '/-[0-9a-f]{32}\\.zip$/', $path );
        $this->assertStringStartsWith( $this->tmpDir, $path );
    }

    public function test_external_object_cache_does_not_hide_an_entry_saved_by_another_request(): void {
        global $bpi_test_ext_object_cache, $bpi_test_cache, $bpi_test_transients;
        $bpi_test_ext_object_cache = true;
        $a = $this->makeZip( 'ext-a.zip' );
        $this->enqueue( 'a', $a );

        // This request reads the queue early (as hasDuplicate() does)...
        $this->assertFalse( $this->queue->hasDuplicate( 'b' ) );
        // ...then another request saves entry B to the shared cache.
        $fresh = $bpi_test_transients['bpi_queue_1']['value'];
        $fresh[] = array( 'slug' => 'b', 'file_path' => $this->makeZip( 'ext-b.zip' ), 'added_at' => 'x' );
        $bpi_test_cache['transient:bpi_queue_1'] = $fresh;

        $this->queue->add( $this->makeZip( 'ext-c.zip' ), array( 'slug' => 'c' ) );
        $bpi_test_ext_object_cache = false;

        $slugs = array_column( $bpi_test_transients['bpi_queue_1']['value'], 'slug' );
        sort( $slugs );
        $this->assertSame( array( 'a', 'b', 'c' ), $slugs );
    }

    public function test_remove_under_an_external_cache_works_from_the_fresh_queue(): void {
        global $bpi_test_ext_object_cache, $bpi_test_cache, $bpi_test_transients;
        $bpi_test_ext_object_cache = true;
        $a = $this->makeZip( 'ext2-a.zip' );
        $b = $this->makeZip( 'ext2-b.zip' );
        $this->enqueue( 'a', $a );
        $this->queue->hasDuplicate( 'a' );
        $fresh = $bpi_test_transients['bpi_queue_1']['value'];
        $fresh[] = array( 'slug' => 'b', 'file_path' => $b, 'added_at' => 'x' );
        $bpi_test_cache['transient:bpi_queue_1'] = $fresh;

        $this->assertTrue( $this->queue->remove( 'a' ) );
        $bpi_test_ext_object_cache = false;

        $this->assertSame( array( 'b' ), array_column( $bpi_test_transients['bpi_queue_1']['value'], 'slug' ) );
        $this->assertFileExists( $b );
        $this->assertFileDoesNotExist( $a );
    }

    public function test_foreign_zip_is_not_deleted_by_a_batch(): void {
        $mine    = $this->makeZip( 'mine-1.zip' );
        $foreign = $this->makeZip( 'foreign-1.zip' ); // Not named by this user's queue.
        $this->enqueue( 'mine', $mine );

        $_POST['_wpnonce']         = 'valid';
        $_POST['selected_plugins'] = $this->selection( array( 'foreign' ), array( 'foreign' => $foreign ) );
        $this->processor()->handleAjaxProcess();

        $this->assertFileExists( $foreign );
        $this->assertFileExists( $mine );
    }
}
