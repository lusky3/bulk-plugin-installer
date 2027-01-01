<?php
/**
 * Unit tests for BPIFilesystem, the rollback move and the WordPress upload path.
 *
 * @package BulkPluginInstaller
 */

namespace BPI\Tests\Unit;

use BPIBulkUploader;
use BPIFilesystem;
use BPIRollbackManager;
use PHPUnit\Framework\TestCase;

/**
 * Filesystem subclass whose file deletes can be made to fail.
 */
class FailingDeleteFilesystem extends BPIFilesystem {

    /**
     * Name of the file that cannot be deleted.
     *
     * @var string
     */
    public string $stuck = '';

    /**
     * Paths the delete was attempted on.
     *
     * @var string[]
     */
    public array $attempts = array();

    protected function deleteFile( string $path ): bool {
        $this->attempts[] = basename( $path );
        return basename( $path ) === $this->stuck ? false : parent::deleteFile( $path );
    }
}

/**
 * Tests for the tree delete, the move and the upload.
 */
class FilesystemTest extends TestCase {

    private string $root;

    protected function setUp(): void {
        global $bpi_test_handle_upload_result, $bpi_test_handle_upload_calls, $bpi_test_hooks,
               $bpi_test_nonce_valid, $bpi_test_user_can, $bpi_test_json_responses, $bpi_test_options;

        $this->root = sys_get_temp_dir() . '/bpi_fs_' . uniqid();
        mkdir( $this->root, 0755, true );

        $bpi_test_handle_upload_result = null;
        $bpi_test_handle_upload_calls  = array();
        $bpi_test_hooks                = array();
        $bpi_test_nonce_valid          = true;
        $bpi_test_user_can             = true;
        $bpi_test_json_responses       = array();
        $bpi_test_options              = array( 'bpi_max_file_size' => 0 );
        unset( $_POST['_wpnonce'], $_FILES['plugin_zip'] );
    }

    protected function tearDown(): void {
        global $bpi_test_handle_upload_result, $bpi_test_hooks;
        $bpi_test_handle_upload_result = null;
        $bpi_test_hooks                = array();
        unset( $_POST['_wpnonce'], $_FILES['plugin_zip'] );
        ( new BPIFilesystem() )->deleteTree( $this->root );
    }

    public function test_direct_returns_core_direct_filesystem(): void {
        $this->assertInstanceOf( \WP_Filesystem_Direct::class, ( new BPIFilesystem() )->direct() );
    }

    public function test_delete_tree_removes_nested_folders_and_files(): void {
        $tree = $this->root . '/tree';
        mkdir( $tree . '/a/b', 0755, true );
        file_put_contents( $tree . '/a/b/f.txt', 'x' );
        file_put_contents( $tree . '/top.txt', 'x' );

        $this->assertTrue( ( new BPIFilesystem() )->deleteTree( $tree ) );
        $this->assertDirectoryDoesNotExist( $tree );
    }

    public function test_delete_tree_returns_false_for_a_missing_folder(): void {
        $this->assertFalse( ( new BPIFilesystem() )->deleteTree( $this->root . '/nope' ) );
    }

    public function test_link_to_a_file_outside_is_removed_but_the_target_survives(): void {
        $outside = $this->root . '/outside.txt';
        file_put_contents( $outside, 'keep' );
        $tree = $this->root . '/tree';
        mkdir( $tree );
        symlink( $outside, $tree . '/link.txt' );

        $this->assertTrue( ( new BPIFilesystem() )->deleteTree( $tree ) );

        $this->assertDirectoryDoesNotExist( $tree );
        $this->assertSame( 'keep', file_get_contents( $outside ) );
    }

    public function test_link_to_a_folder_outside_is_removed_but_its_contents_survive(): void {
        $outside = $this->root . '/outside';
        mkdir( $outside );
        file_put_contents( $outside . '/keep.txt', 'keep' );
        $tree = $this->root . '/tree';
        mkdir( $tree );
        symlink( $outside, $tree . '/link' );

        $this->assertTrue( ( new BPIFilesystem() )->deleteTree( $tree ) );

        $this->assertDirectoryDoesNotExist( $tree );
        $this->assertSame( 'keep', file_get_contents( $outside . '/keep.txt' ) );
    }

    public function test_a_broken_link_is_removed(): void {
        $tree = $this->root . '/tree';
        mkdir( $tree );
        symlink( $this->root . '/gone', $tree . '/dangling' );

        $this->assertTrue( ( new BPIFilesystem() )->deleteTree( $tree ) );
        $this->assertDirectoryDoesNotExist( $tree );
    }

    public function test_a_link_given_as_the_root_is_removed_not_followed(): void {
        $outside = $this->root . '/outside';
        mkdir( $outside );
        file_put_contents( $outside . '/keep.txt', 'keep' );
        symlink( $outside, $this->root . '/rootlink' );

        $this->assertTrue( ( new BPIFilesystem() )->deleteTree( $this->root . '/rootlink' ) );

        $this->assertFalse( is_link( $this->root . '/rootlink' ) );
        $this->assertFileExists( $outside . '/keep.txt' );
    }

    public function test_unreadable_subfolder_returns_false_without_an_exception(): void {
        if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
            $this->markTestSkipped( 'Permissions are not enforced for root.' );
        }
        $tree = $this->root . '/tree';
        mkdir( $tree . '/locked', 0755, true );
        chmod( $tree . '/locked', 0000 );

        $result = ( new BPIFilesystem() )->deleteTree( $tree );

        chmod( $tree . '/locked', 0755 );
        $this->assertFalse( $result );
        $this->assertDirectoryExists( $tree );
    }

    public function test_failed_delete_stops_at_the_first_failure(): void {
        $tree = $this->root . '/tree';
        mkdir( $tree . '/sub', 0755, true );
        file_put_contents( $tree . '/sub/stuck.txt', 'x' );
        file_put_contents( $tree . '/sub/later.txt', 'x' );
        $fs        = new FailingDeleteFilesystem();
        $fs->stuck = 'stuck.txt';

        $this->assertFalse( $fs->deleteTree( $tree ) );

        $this->assertDirectoryExists( $tree . '/sub' );
        $this->assertFileExists( $tree . '/sub/stuck.txt' );
        $this->assertLessThanOrEqual( 2, count( $fs->attempts ) );
    }

    public function test_tree_deeper_than_the_limit_is_not_reported_as_deleted(): void {
        $tree = $this->root . '/tree';
        $deep = $tree . str_repeat( '/d', 52 );
        mkdir( $deep, 0755, true );

        try {
            $this->assertFalse( ( new BPIFilesystem() )->deleteTree( $tree ) );
            $this->assertDirectoryExists( $tree );
        } finally {
            // The limit stops the helper, so the fixture is removed level by level.
            for ( $level = 52; $level >= 0; $level-- ) {
                rmdir( $tree . str_repeat( '/d', $level ) );
            }
        }
    }

    public function test_rollback_move_fails_when_the_destination_exists(): void {
        mkdir( $this->root . '/from' );
        mkdir( $this->root . '/to' );
        $manager = new class() extends BPIRollbackManager {
            public function move( string $from, string $to ): bool {
                return $this->renameDir( $from, $to );
            }
        };

        $this->assertFalse( $manager->move( $this->root . '/from', $this->root . '/to' ) );
        $this->assertDirectoryExists( $this->root . '/from' );
    }

    public function test_rollback_move_renames_a_folder(): void {
        mkdir( $this->root . '/from' );
        $manager = new class() extends BPIRollbackManager {
            public function move( string $from, string $to ): bool {
                return $this->renameDir( $from, $to );
            }
        };

        $this->assertTrue( $manager->move( $this->root . '/from', $this->root . '/to' ) );
        $this->assertDirectoryExists( $this->root . '/to' );
    }

    public function test_upload_goes_through_wp_handle_upload_into_the_private_folder(): void {
        global $bpi_test_handle_upload_calls, $bpi_test_json_responses, $bpi_test_hooks;
        $this->postZip( 'core-upload' );

        ( new BPIBulkUploader() )->handleUpload();

        $this->assertTrue( $bpi_test_json_responses[0]['success'] );
        $call = $bpi_test_handle_upload_calls[0];
        $this->assertFalse( $call['overrides']['test_form'] );
        $this->assertFalse( $call['overrides']['test_type'] );
        $this->assertSame( array(), $bpi_test_hooks, 'The upload_dir filter must be removed again.' );
        $stored = glob( \BPIQueueManager::getTempDir() . 'core-upload-*.zip' );
        $this->assertNotEmpty( $stored );
        foreach ( $stored as $file ) {
            wp_delete_file( $file );
        }
    }

    public function test_upload_core_rejects_shows_core_message_and_removes_the_filter(): void {
        global $bpi_test_handle_upload_result, $bpi_test_json_responses, $bpi_test_hooks;
        $bpi_test_handle_upload_result = array( 'error' => 'Sorry, you are not allowed to upload this file type.' );
        $before                        = (array) glob( \BPIQueueManager::getTempDir() . '*.zip' );
        $this->postZip( 'rejected-upload' );

        ( new BPIBulkUploader() )->handleUpload();

        $response = $bpi_test_json_responses[0];
        $this->assertFalse( $response['success'] );
        $this->assertSame( 'Sorry, you are not allowed to upload this file type.', $response['data']['message'] );
        $this->assertSame( array(), $bpi_test_hooks );
        $this->assertSame( $before, (array) glob( \BPIQueueManager::getTempDir() . '*.zip' ) );
    }

    public function test_upload_filter_is_removed_when_core_throws(): void {
        global $bpi_test_hooks;
        add_filter(
            'upload_dir',
            static function ( array $dirs ): array {
                throw new \RuntimeException( 'boom' );
            }
        );
        $bpi_test_hooks_before = count( $bpi_test_hooks );
        $this->postZip( 'throwing-upload' );

        try {
            ( new BPIBulkUploader() )->handleUpload();
            $this->fail( 'The exception should reach the caller.' );
        } catch ( \RuntimeException $e ) {
            $this->assertCount( $bpi_test_hooks_before, $bpi_test_hooks, 'Only the test filter may remain.' );
        }
    }

    private function postZip( string $slug ): void {
        $zip_path = $this->root . '/' . $slug . '.zip';
        $zip      = new \ZipArchive();
        $zip->open( $zip_path, \ZipArchive::CREATE );
        $zip->addFromString(
            $slug . '/' . $slug . '.php',
            "<?php\n/**\n * Plugin Name: Test\n * Version: 1.0.0\n * Author: Test\n * Description: Test plugin\n */"
        );
        $zip->close();

        $_POST['_wpnonce']    = 'valid';
        $_FILES['plugin_zip'] = array(
            'tmp_name' => $zip_path,
            'name'     => $slug . '.zip',
            'size'     => filesize( $zip_path ),
            'error'    => UPLOAD_ERR_OK,
        );
    }
}
