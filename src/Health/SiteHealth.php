<?php
/**
 * Site Health tests.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Health;

use PixelKeep\Engine\Capabilities;
use PixelKeep\Queue\Jobs;
use PixelKeep\Storage\BackupManager;
use PixelKeep\Storage\LibraryScanner;
use PixelKeep\Storage\Stats;
use PixelKeep\Support\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * Adds tests and debug details to Tools → Site Health.
 */
final class SiteHealth {

	/**
	 * Builds the service.
	 *
	 * @param Capabilities   $capabilities Server capabilities.
	 * @param BackupManager  $backups      Backups.
	 * @param Jobs           $jobs         Background jobs.
	 * @param Stats          $stats        Totals.
	 * @param LibraryScanner $scanner      Library queries.
	 */
	public function __construct(
		private readonly Capabilities $capabilities,
		private readonly BackupManager $backups,
		private readonly Jobs $jobs,
		private readonly Stats $stats,
		private readonly LibraryScanner $scanner
	) {}

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add_tests' ) );
		add_filter( 'debug_information', array( $this, 'add_debug_information' ) );
	}

	/**
	 * Registers the tests.
	 *
	 * @param array<string, mixed> $tests Tests.
	 * @return array<string, mixed>
	 */
	public function add_tests( $tests ) {
		$tests['direct']['pixelkeep_engine']  = array(
			'label' => __( 'PixelKeep image engine', 'pixelkeep' ),
			'test'  => array( $this, 'test_engine' ),
		);
		$tests['direct']['pixelkeep_backups'] = array(
			'label' => __( 'PixelKeep backup protection', 'pixelkeep' ),
			'test'  => array( $this, 'test_backups' ),
		);
		$tests['direct']['pixelkeep_queue']   = array(
			'label' => __( 'PixelKeep background queue', 'pixelkeep' ),
			'test'  => array( $this, 'test_queue' ),
		);
		$tests['direct']['pixelkeep_uploads'] = array(
			'label' => __( 'PixelKeep uploads folder', 'pixelkeep' ),
			'test'  => array( $this, 'test_uploads' ),
		);
		return $tests;
	}

	/**
	 * Tests for a working image engine.
	 *
	 * @return array<string, mixed>
	 */
	public function test_engine(): array {
		if ( $this->capabilities->has_engine() ) {
			return $this->result( 'pixelkeep_engine', 'good', __( 'PixelKeep has a working image engine', 'pixelkeep' ), __( 'Imagick or GD passed a real encoding test on this server.', 'pixelkeep' ) );
		}
		return $this->result( 'pixelkeep_engine', 'critical', __( 'PixelKeep has no working image engine', 'pixelkeep' ), __( 'Neither Imagick nor GD works in PHP, so no image is optimized. Ask your host to enable one of them.', 'pixelkeep' ) );
	}

	/**
	 * Tests whether backups can be opened from the web.
	 *
	 * @return array<string, mixed>
	 */
	public function test_backups(): array {
		if ( ! $this->backups->needs_server_rules() ) {
			return $this->result( 'pixelkeep_backups', 'good', __( 'PixelKeep backups are blocked from the web', 'pixelkeep' ), __( 'A test request could not open the backup folder.', 'pixelkeep' ) );
		}
		$fix = $this->backups->is_nginx()
			? __( 'Add this rule to your Nginx site configuration: location ~* /wp-content/uploads/pixelkeep-(backups|tmp)/ { deny all; }', 'pixelkeep' )
			: __( 'Allow .htaccess files in the uploads folder, or block the pixelkeep-backups folder in your server configuration.', 'pixelkeep' );
		return $this->result( 'pixelkeep_backups', 'recommended', __( 'PixelKeep backups can be opened from the web', 'pixelkeep' ), $fix );
	}

	/**
	 * Tests whether background jobs are running on time.
	 *
	 * @return array<string, mixed>
	 */
	public function test_queue(): array {
		$overdue = $this->jobs->overdue_count();
		if ( 0 === $overdue ) {
			return $this->result( 'pixelkeep_queue', 'good', __( 'PixelKeep background jobs are on time', 'pixelkeep' ), __( 'No job has been waiting for more than an hour.', 'pixelkeep' ) );
		}
		return $this->result(
			'pixelkeep_queue',
			'recommended',
			__( 'PixelKeep background jobs are behind', 'pixelkeep' ),
			sprintf(
				/* translators: %d: Number of jobs. */
				_n( '%d job has been waiting for over an hour. WP-Cron may not be running: set up a system cron for wp-cron.php, or check that this site can reach itself.', '%d jobs have been waiting for over an hour. WP-Cron may not be running: set up a system cron for wp-cron.php, or check that this site can reach itself.', $overdue, 'pixelkeep' ),
				$overdue
			)
		);
	}

	/**
	 * Tests whether the uploads folder is writable.
	 *
	 * @return array<string, mixed>
	 */
	public function test_uploads(): array {
		if ( wp_is_writable( Paths::uploads_base() ) ) {
			return $this->result( 'pixelkeep_uploads', 'good', __( 'PixelKeep can write to the uploads folder', 'pixelkeep' ), __( 'Optimized images and backups can be saved.', 'pixelkeep' ) );
		}
		return $this->result( 'pixelkeep_uploads', 'critical', __( 'PixelKeep cannot write to the uploads folder', 'pixelkeep' ), __( 'Images cannot be optimized or backed up. Check the folder permissions with your host.', 'pixelkeep' ) );
	}

	/**
	 * Adds details for support requests. Holds no paths beyond program locations.
	 *
	 * @param array<string, mixed> $info Debug sections.
	 * @return array<string, mixed>
	 */
	public function add_debug_information( $info ) {
		$capabilities = $this->capabilities->all();
		$counts       = $this->scanner->counts();
		$totals       = $this->stats->totals();

		$info['pixelkeep'] = array(
			'label'  => __( 'PixelKeep', 'pixelkeep' ),
			'fields' => array(
				'version'  => array(
					'label' => __( 'Version', 'pixelkeep' ),
					'value' => PIXELKEEP_VERSION,
				),
				'imagick'  => array(
					'label' => 'Imagick',
					'value' => $capabilities['imagick']['available'] ? (string) $capabilities['imagick']['version'] : __( 'Not available', 'pixelkeep' ),
				),
				'gd'       => array(
					'label' => 'GD',
					'value' => $capabilities['gd']['available'] ? (string) $capabilities['gd']['version'] : __( 'Not available', 'pixelkeep' ),
				),
				'binaries' => array(
					'label' => __( 'Local programs', 'pixelkeep' ),
					'value' => implode( ', ', array_keys( array_filter( $capabilities['binaries'] ) ) ),
				),
				'images'   => array(
					'label' => __( 'Images in library', 'pixelkeep' ),
					'value' => (string) $counts['total'],
				),
				'saved'    => array(
					'label' => __( 'Bytes saved', 'pixelkeep' ),
					'value' => (string) ( $totals['bytes_before'] - $totals['bytes_after'] ),
				),
			),
		);
		return $info;
	}

	/**
	 * Builds a test result.
	 *
	 * @param string $test        Test ID.
	 * @param string $status      `good`, `recommended` or `critical`.
	 * @param string $label       Headline.
	 * @param string $description Detail.
	 * @return array<string, mixed>
	 */
	private function result( string $test, string $status, string $label, string $description ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Media', 'pixelkeep' ),
				'color' => 'good' === $status ? 'blue' : 'orange',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => '',
			'test'        => $test,
		);
	}
}
