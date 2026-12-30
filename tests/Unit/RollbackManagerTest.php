<?php
/**
 * Unit tests for the BPIRollbackManager class.
 *
 * @package BulkPluginInstaller
 */

namespace BPI\Tests\Unit;

use BPIRollbackManager;
use PHPUnit\Framework\TestCase;

/**
 * Tests for plugin backup, restore, cleanup, and partial install removal.
 *
 * Uses real temporary directories via sys_get_temp_dir() to exercise
 * actual filesystem operations.
 */
class RollbackManagerTest extends TestCase {

    /**
     * The rollback manager instance under test.
     *
     * @var BPIRollbackManager
     */
    private BPIRollbackManager $manager;

    /**
     * Temporary directory root for this test run.
     *
     * @var string
     */
    private string $tmpDir;

    /**
     * Set up test fixtures.
     */
    protected function setUp(): void {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bpi_rollback_test_' . uniqid();
        mkdir( $this->tmpDir, 0755, true );

        $this->manager = new BPIRollbackManager();
    }

    /**
     * Tear down test fixtures.
     */
    protected function tearDown(): void {
        global $bpi_test_options, $bpi_test_site_options, $bpi_test_deactivated, $bpi_test_is_multisite;
        unset( $bpi_test_options['active_plugins'] );
        $bpi_test_site_options = array();
        $bpi_test_deactivated  = array();
        $bpi_test_is_multisite = false;

        $this->recursiveDelete( $this->tmpDir );

        // Clean up backup directories created by createBackup().
        $backupBase = WP_CONTENT_DIR . '/bpi-backups';
        if ( is_dir( $backupBase ) ) {
            $this->recursiveDelete( $backupBase );
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Create a fake plugin directory with sample files.
     *
     * @param string $path    Directory path.
     * @param array  $files   Associative array of relative path => content.
     */
    private function createPluginDir( string $path, array $files = array() ): void {
        if ( empty( $files ) ) {
            $files = array(
                'my-plugin.php' => "<?php\n// Plugin Name: My Plugin\n// Version: 1.0.0\n",
                'readme.txt'    => "=== My Plugin ===\nStable tag: 1.0.0\n",
            );
        }

        mkdir( $path, 0755, true );

        foreach ( $files as $relative => $content ) {
            $full = $path . DIRECTORY_SEPARATOR . $relative;
            $dir  = dirname( $full );
            if ( ! is_dir( $dir ) ) {
                mkdir( $dir, 0755, true );
            }
            file_put_contents( $full, $content );
        }
    }

    /**
     * Read all files in a directory into an associative array.
     *
     * @param string $path Directory path.
     * @return array Relative path => content.
     */
    private function readDirContents( string $path ): array {
        $result   = array();
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator( $path, \RecursiveDirectoryIterator::SKIP_DOTS ),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ( $iterator as $file ) {
            $relative            = str_replace( $path . DIRECTORY_SEPARATOR, '', $file->getPathname() );
            $relative            = str_replace( '\\', '/', $relative );
            $result[ $relative ] = file_get_contents( $file->getPathname() );
        }

        ksort( $result );
        return $result;
    }

    /**
     * Recursively delete a directory.
     *
     * @param string $path Directory path.
     */
    private function recursiveDelete( string $path ): void {
        if ( ! is_dir( $path ) ) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator( $path, \RecursiveDirectoryIterator::SKIP_DOTS ),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ( $iterator as $item ) {
            if ( $item->isDir() ) {
                rmdir( $item->getPathname() );
            } else {
                unlink( $item->getPathname() );
            }
        }

        rmdir( $path );
    }

    // ------------------------------------------------------------------
    // createBackup() tests
    // ------------------------------------------------------------------

    /**
     * Test that createBackup creates a copy of the plugin directory.
     */
    public function test_create_backup_copies_plugin_directory(): void {
        $plugin_dir = $this->tmpDir . DIRECTORY_SEPARATOR . 'my-plugin';
        $files      = array(
            'my-plugin.php'       => "<?php\n// Plugin Name: My Plugin\n",
            'includes/helper.php' => "<?php\nfunction helper() {}\n",
        );
        $this->createPluginDir( $plugin_dir, $files );

        $backup_path = $this->manager->createBackup( $plugin_dir );

        $this->assertIsString( $backup_path, 'createBackup should return a string path' );
        $this->assertDirectoryExists( $backup_path );

        $original_contents = $this->readDirContents( $plugin_dir );
        $backup_contents   = $this->readDirContents( $backup_path );

        $this->assertSame( $original_contents, $backup_contents, 'Backup should be an exact copy' );
    }

    /**
     * Test that createBackup returns WP_Error when source doesn't exist.
     */
    public function test_create_backup_returns_error_when_source_missing(): void {
        $result = $this->manager->createBackup( $this->tmpDir . '/nonexistent-plugin' );

        $this->assertInstanceOf( \WP_Error::class, $result );
        $this->assertSame( 'backup_source_missing', $result->get_error_code() );
    }

    /**
     * Test that createBackup preserves nested directory structure.
     */
    public function test_create_backup_preserves_nested_structure(): void {
        $plugin_dir = $this->tmpDir . DIRECTORY_SEPARATOR . 'complex-plugin';
        $files      = array(
            'plugin.php'                  => '<?php // main file',
            'includes/class-a.php'        => '<?php class A {}',
            'includes/sub/class-b.php'    => '<?php class B {}',
            'assets/css/style.css'        => 'body { margin: 0; }',
            'assets/js/script.js'         => 'console.log("hi");',
        );
        $this->createPluginDir( $plugin_dir, $files );

        $backup_path = $this->manager->createBackup( $plugin_dir );

        $this->assertIsString( $backup_path );
        $this->assertSame(
            $this->readDirContents( $plugin_dir ),
            $this->readDirContents( $backup_path )
        );
    }

    // ------------------------------------------------------------------
    // restoreBackup() tests
    // ------------------------------------------------------------------

    /**
     * Test that restoreBackup restores files from backup.
     */
    public function test_restore_backup_restores_files(): void {
        // Create original plugin v1.
        $plugin_dir = $this->tmpDir . DIRECTORY_SEPARATOR . 'my-plugin';
        $v1_files   = array(
            'my-plugin.php' => "<?php\n// Version: 1.0.0\n",
            'readme.txt'    => 'v1 readme',
        );
        $this->createPluginDir( $plugin_dir, $v1_files );

        // Back it up.
        $backup_path = $this->manager->createBackup( $plugin_dir );
        $this->assertIsString( $backup_path );

        // Simulate an update by replacing plugin contents.
        file_put_contents( $plugin_dir . DIRECTORY_SEPARATOR . 'my-plugin.php', "<?php\n// Version: 2.0.0\n" );
        file_put_contents( $plugin_dir . DIRECTORY_SEPARATOR . 'readme.txt', 'v2 readme' );

        // Restore from backup.
        $result = $this->manager->restoreBackup( $backup_path, $plugin_dir );

        $this->assertTrue( $result );
        $this->assertSame( $v1_files, $this->readDirContents( $plugin_dir ) );
    }

    /**
     * Test that restoreBackup returns WP_Error when backup doesn't exist.
     */
    public function test_restore_backup_returns_error_when_backup_missing(): void {
        $plugin_dir = $this->tmpDir . DIRECTORY_SEPARATOR . 'my-plugin';
        $this->createPluginDir( $plugin_dir );

        $result = $this->manager->restoreBackup( $this->tmpDir . '/no-such-backup', $plugin_dir );

        $this->assertInstanceOf( \WP_Error::class, $result );
        $this->assertSame( 'restore_backup_missing', $result->get_error_code() );
    }

    /**
     * Test that restoreBackup works when plugin directory doesn't exist yet.
     */
    public function test_restore_backup_creates_plugin_dir_if_missing(): void {
        $plugin_dir = $this->tmpDir . DIRECTORY_SEPARATOR . 'my-plugin';
        $files      = array( 'plugin.php' => '<?php // test' );
        $this->createPluginDir( $plugin_dir, $files );

        $backup_path = $this->manager->createBackup( $plugin_dir );
        $this->assertIsString( $backup_path );

        // Remove the plugin directory entirely.
        $this->recursiveDelete( $plugin_dir );
        $this->assertDirectoryDoesNotExist( $plugin_dir );

        // Restore should recreate it.
        $result = $this->manager->restoreBackup( $backup_path, $plugin_dir );

        $this->assertTrue( $result );
        $this->assertDirectoryExists( $plugin_dir );
        $this->assertSame( $files, $this->readDirContents( $plugin_dir ) );
    }

    // ------------------------------------------------------------------
    // cleanupBackup() tests
    // ------------------------------------------------------------------

    /**
     * Test that cleanupBackup removes the backup directory.
     */
    public function test_cleanup_backup_removes_directory(): void {
        $plugin_dir = $this->tmpDir . DIRECTORY_SEPARATOR . 'my-plugin';
        $this->createPluginDir( $plugin_dir );

        $backup_path = $this->manager->createBackup( $plugin_dir );
        $this->assertIsString( $backup_path );
        $this->assertDirectoryExists( $backup_path );

        $this->manager->cleanupBackup( $backup_path );

        $this->assertDirectoryDoesNotExist( $backup_path );
    }

    /**
     * Test that cleanupBackup does nothing when path doesn't exist.
     */
    public function test_cleanup_backup_does_nothing_for_nonexistent_path(): void {
        // Should not throw or error.
        $this->manager->cleanupBackup( $this->tmpDir . '/nonexistent-backup' );
        $this->assertTrue( true, 'cleanupBackup should not throw for missing path' );
    }

    // ------------------------------------------------------------------
    // removePartialInstall() tests
    // ------------------------------------------------------------------

    /**
     * Test that removePartialInstall removes the plugin directory.
     */
    public function test_remove_partial_install_removes_directory(): void {
        $plugin_dir = $this->tmpDir . DIRECTORY_SEPARATOR . 'partial-plugin';
        $this->createPluginDir( $plugin_dir, array(
            'plugin.php'   => '<?php // partial',
            'includes/a.php' => '<?php // partial file',
        ) );

        $this->assertDirectoryExists( $plugin_dir );

        $this->manager->removePartialInstall( $plugin_dir );

        $this->assertDirectoryDoesNotExist( $plugin_dir );
    }

    /**
     * Test that removePartialInstall deactivates site-active and network-active files first.
     */
    public function test_remove_partial_install_deactivates_plugin_files_in_the_folder(): void {
        global $bpi_test_options, $bpi_test_site_options, $bpi_test_deactivated, $bpi_test_is_multisite;
        $bpi_test_deactivated = array();
        $bpi_test_is_multisite = true;
        $bpi_test_options['active_plugins'] = array( 'partial-plugin/main.php', 'partial-plugin/extra.php', 'other/other.php' );
        $bpi_test_site_options['active_sitewide_plugins'] = array( 'partial-plugin/net.php' => 1, 'other/net.php' => 1 );

        $plugin_dir = $this->tmpDir . DIRECTORY_SEPARATOR . 'partial-plugin';
        $this->createPluginDir( $plugin_dir, array( 'main.php' => '<?php' ) );

        $this->manager->removePartialInstall( $plugin_dir );

        $this->assertDirectoryDoesNotExist( $plugin_dir );
        $this->assertCount( 1, $bpi_test_deactivated );
        $this->assertEqualsCanonicalizing(
            array( 'partial-plugin/main.php', 'partial-plugin/extra.php', 'partial-plugin/net.php' ),
            $bpi_test_deactivated[0][0]
        );
        $this->assertSame( array( 'other/other.php' ), $bpi_test_options['active_plugins'] );
        $this->assertArrayHasKey( 'other/net.php', $bpi_test_site_options['active_sitewide_plugins'] );
        $bpi_test_is_multisite = false;
        $bpi_test_site_options = array();
    }

    /**
     * Test that removePartialInstall leaves other plugins' active entries alone when none match.
     */
    public function test_remove_partial_install_does_not_deactivate_when_nothing_is_active(): void {
        global $bpi_test_options, $bpi_test_deactivated;
        $bpi_test_deactivated = array();
        $bpi_test_options['active_plugins'] = array( 'other/other.php' );

        $plugin_dir = $this->tmpDir . DIRECTORY_SEPARATOR . 'idle-plugin';
        $this->createPluginDir( $plugin_dir, array( 'main.php' => '<?php' ) );

        $this->manager->removePartialInstall( $plugin_dir );

        $this->assertSame( array(), $bpi_test_deactivated );
    }

    /**
     * Test that an unreadable subfolder in a backup is a failed restore, not an exception.
     */
    public function test_restore_backup_returns_error_for_unreadable_backup_subfolder(): void {
        if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
            $this->markTestSkipped( 'Permissions are not enforced for root.' );
        }
        $plugin_dir = $this->tmpDir . DIRECTORY_SEPARATOR . 'keep-plugin';
        $this->createPluginDir( $plugin_dir, array( 'main.php' => 'current' ) );
        $backup = $this->tmpDir . DIRECTORY_SEPARATOR . 'bad-backup';
        $this->createPluginDir( $backup, array( 'main.php' => 'v1', 'sub/a.php' => 'x' ) );
        chmod( $backup . '/sub', 0000 );

        $result = $this->manager->restoreBackup( $backup, $plugin_dir );

        chmod( $backup . '/sub', 0755 );
        $this->assertInstanceOf( \WP_Error::class, $result );
        $this->assertSame( 'current', file_get_contents( $plugin_dir . '/main.php' ) );
        $this->assertSame( array( '.', '..', 'bad-backup', 'keep-plugin' ), scandir( $this->tmpDir ) );
    }

    /**
     * Test that a successful restore leaves no temporary folders next to the plugin.
     */
    public function test_restore_backup_leaves_no_temporary_folders(): void {
        $plugin_dir = $this->tmpDir . DIRECTORY_SEPARATOR . 'swap-plugin';
        $this->createPluginDir( $plugin_dir, array( 'main.php' => 'v2' ) );
        $backup = $this->tmpDir . DIRECTORY_SEPARATOR . 'swap-backup';
        $this->createPluginDir( $backup, array( 'main.php' => 'v1' ) );

        $this->assertTrue( $this->manager->restoreBackup( $backup, $plugin_dir ) );

        $this->assertSame( 'v1', file_get_contents( $plugin_dir . '/main.php' ) );
        $this->assertSame( array( '.', '..', 'swap-backup', 'swap-plugin' ), scandir( $this->tmpDir ) );
    }

    /**
     * Test that removePartialInstall does nothing when directory doesn't exist.
     */
    public function test_remove_partial_install_does_nothing_when_missing(): void {
        $this->manager->removePartialInstall( $this->tmpDir . '/nonexistent-plugin' );
        $this->assertTrue( true, 'removePartialInstall should not throw for missing dir' );
    }

    private function makeBackupDir( string $name ): string {
        $base = WP_CONTENT_DIR . '/bpi-backups';
        if ( ! is_dir( $base ) ) {
            mkdir( $base, 0755, true );
        }
        $dir = $base . '/' . $name;
        mkdir( $dir );
        file_put_contents( $dir . '/a.php', '<?php' );
        return $dir;
    }

    public function test_cleanup_old_backups_deletes_old_and_keeps_recent(): void {
        $old    = $this->makeBackupDir( 'plug_' . ( time() - 10 * 3600 ) . '_abc123' );
        $recent = $this->makeBackupDir( 'plug_' . time() . '_def456' );

        $this->manager->cleanupOldBackups( 3600 );

        $this->assertDirectoryDoesNotExist( $old );
        $this->assertDirectoryExists( $recent );
    }

    public function test_cleanup_old_backups_keeps_listed_paths(): void {
        $old = $this->makeBackupDir( 'plug_' . ( time() - 10 * 3600 ) . '_abc123' );

        $this->manager->cleanupOldBackups( 3600, array( $old ) );

        $this->assertDirectoryExists( $old );
    }

    public function test_cleanup_old_backups_ignores_symlinks_and_other_names(): void {
        $other  = $this->makeBackupDir( 'notabackup' );
        $target = $this->tmpDir . '/target';
        mkdir( $target );
        $link = WP_CONTENT_DIR . '/bpi-backups/plug_' . ( time() - 10 * 3600 ) . '_lnk123';
        symlink( $target, $link );

        $this->manager->cleanupOldBackups( 3600 );

        $this->assertDirectoryExists( $other );
        $this->assertDirectoryExists( $target );
        $this->assertTrue( is_link( $link ) );
        unlink( $link );
    }

    public function test_cleanup_old_backups_without_backup_folder_is_a_noop(): void {
        $this->manager->cleanupOldBackups( 3600 );
        $this->assertTrue( true );
    }

    public function test_failed_restore_then_cleanup_keeps_the_backup(): void {
        $plugin = $this->tmpDir . '/plug';
        mkdir( $plugin );
        file_put_contents( $plugin . '/a.php', '<?php' );
        $backup = $this->manager->createBackup( $plugin );
        $this->assertIsString( $backup );

        // A backup made just now is far younger than any retention period.
        $this->manager->cleanupOldBackups( 25 * 3600 );

        $this->assertDirectoryExists( $backup );
    }
}
