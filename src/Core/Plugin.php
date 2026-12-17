<?php
/**
 * Plugin composition root.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Core;

// This comes before the imports so that automated checks, which only read a file's start, can see it.
defined( 'ABSPATH' ) || exit;

use PixelKeep\Admin\Assets;
use PixelKeep\Admin\MediaLibrary;
use PixelKeep\Admin\Menu;
use PixelKeep\Admin\Notices;
use PixelKeep\Admin\Pages\BulkPage;
use PixelKeep\Admin\Pages\ConversionPage;
use PixelKeep\Admin\Pages\HistoryPage;
use PixelKeep\Admin\Pages\NetworkSettingsPage;
use PixelKeep\Admin\Pages\OverviewPage;
use PixelKeep\Admin\Pages\SettingsPage;
use PixelKeep\Admin\Pages\ToolsPage;
use PixelKeep\Admin\SetupSteps;
use PixelKeep\Api\BulkController;
use PixelKeep\Api\ConversionController;
use PixelKeep\Api\HistoryController;
use PixelKeep\Api\ItemsController;
use PixelKeep\Api\OverviewController;
use PixelKeep\Api\ToolsController;
use PixelKeep\Cli\Commands;
use PixelKeep\Health\SiteHealth;
use PixelKeep\Engine\BinaryRunner;
use PixelKeep\Engine\Capabilities;
use PixelKeep\Engine\EditorRegistry;
use PixelKeep\Engine\QualitySearch;
use PixelKeep\Delivery\PageRewriter;
use PixelKeep\Delivery\PictureRewriter;
use PixelKeep\Delivery\RewriteRules;
use PixelKeep\Pipeline\Converter;
use PixelKeep\Pipeline\MetadataStripper;
use PixelKeep\Pipeline\Optimizer;
use PixelKeep\Pipeline\Resizer;
use PixelKeep\Pipeline\Restorer;
use PixelKeep\Queue\BulkRun;
use PixelKeep\Queue\Jobs;
use PixelKeep\Queue\Lock;
use PixelKeep\Storage\AttachmentState;
use PixelKeep\Storage\BackupAudit;
use PixelKeep\Storage\BackupManager;
use PixelKeep\Storage\HistoryExporter;
use PixelKeep\Storage\RecordRebuilder;
use PixelKeep\Storage\Derivatives;
use PixelKeep\Storage\ItemsRepository;
use PixelKeep\Storage\LibraryScanner;
use PixelKeep\Storage\LogRepository;
use PixelKeep\Storage\Stats;

/**
 * Builds services and registers WordPress hooks.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Service container.
	 *
	 * @var Container
	 */
	private Container $container;

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Registers service factories.
	 */
	private function __construct() {
		$this->container = new Container();
		$this->register_services();
	}

	/**
	 * Returns the shared instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Returns a service.
	 *
	 * @template T of object
	 * @param string $id Class name.
	 * @phpstan-param class-string<T> $id
	 * @return T
	 */
	public function get( string $id ): object {
		return $this->container->get( $id );
	}

	/**
	 * Registers the hooks that run on every request.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		add_action( 'plugins_loaded', array( Upgrader::class, 'maybe_upgrade' ) );
		add_action( 'plugins_loaded', array( $this->get( Capabilities::class ), 'maybe_refresh' ) );

		$this->get( EditorRegistry::class )->register();
		$this->get( Jobs::class )->register();
		$this->get( BackupManager::class )->register();
		$this->get( PictureRewriter::class )->register();
		$this->get( PageRewriter::class )->register();
		$this->get( RewriteRules::class )->register();
		$this->get( SiteHealth::class )->register();

		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		if ( is_admin() ) {
			$this->get( Menu::class )->register();
			$this->get( SettingsPage::class )->register();
			$this->get( Assets::class )->register();
			$this->get( Notices::class )->register();
			$this->get( MediaLibrary::class )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'pixelkeep', $this->get( Commands::class ) );
		}
	}

	/**
	 * Registers REST controllers.
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		$this->get( OverviewController::class )->register_routes();
		$this->get( BulkController::class )->register_routes();
		$this->get( ItemsController::class )->register_routes();
		$this->get( ConversionController::class )->register_routes();
		$this->get( HistoryController::class )->register_routes();
		$this->get( ToolsController::class )->register_routes();
	}

	/**
	 * Declares how each service is built.
	 *
	 * @return void
	 */
	private function register_services(): void {
		$c = $this->container;

		$c->set( Settings::class, fn() => new Settings() );
		$c->set( Capabilities::class, fn() => new Capabilities() );
		$c->set( BinaryRunner::class, fn( Container $c ) => new BinaryRunner( $c->get( Settings::class ), $c->get( Capabilities::class ) ) );
		$c->set( EditorRegistry::class, fn( Container $c ) => new EditorRegistry( $c->get( Settings::class ), $c->get( Capabilities::class ) ) );
		$c->set( ItemsRepository::class, fn() => new ItemsRepository() );
		$c->set( LogRepository::class, fn( Container $c ) => new LogRepository( $c->get( Settings::class ) ) );
		$c->set( AttachmentState::class, fn() => new AttachmentState() );
		$c->set( Stats::class, fn( Container $c ) => new Stats( $c->get( ItemsRepository::class ), $c->get( Lock::class ) ) );
		$c->set( Lock::class, fn( Container $c ) => new Lock( $c->get( Settings::class ) ) );
		$c->set( LibraryScanner::class, fn( Container $c ) => new LibraryScanner( $c->get( Settings::class ) ) );
		$c->set( Derivatives::class, fn( Container $c ) => new Derivatives( $c->get( AttachmentState::class ), $c->get( ItemsRepository::class ) ) );
		$c->set(
			BackupManager::class,
			fn( Container $c ) => new BackupManager( $c->get( Settings::class ), $c->get( AttachmentState::class ), $c->get( ItemsRepository::class ), $c->get( Stats::class ), $c->get( LogRepository::class ), $c->get( Derivatives::class ) )
		);
		$c->set( MetadataStripper::class, fn() => new MetadataStripper() );
		$c->set( Resizer::class, fn( Container $c ) => new Resizer( $c->get( Settings::class ) ) );
		$c->set( QualitySearch::class, fn() => new QualitySearch() );
		$c->set(
			Optimizer::class,
			fn( Container $c ) => new Optimizer(
				$c->get( Settings::class ),
				$c->get( Capabilities::class ),
				$c->get( ItemsRepository::class ),
				$c->get( AttachmentState::class ),
				$c->get( BackupManager::class ),
				$c->get( Stats::class ),
				$c->get( LogRepository::class ),
				$c->get( MetadataStripper::class ),
				$c->get( Resizer::class ),
				$c->get( QualitySearch::class ),
				$c->get( BinaryRunner::class )
			)
		);
		$c->set(
			Restorer::class,
			fn( Container $c ) => new Restorer(
				$c->get( AttachmentState::class ),
				$c->get( BackupManager::class ),
				$c->get( ItemsRepository::class ),
				$c->get( Stats::class ),
				$c->get( LogRepository::class ),
				$c->get( EditorRegistry::class ),
				$c->get( Derivatives::class )
			)
		);
		$c->set(
			Converter::class,
			fn( Container $c ) => new Converter(
				$c->get( Settings::class ),
				$c->get( Capabilities::class ),
				$c->get( Optimizer::class ),
				$c->get( Derivatives::class ),
				$c->get( AttachmentState::class ),
				$c->get( LogRepository::class ),
				$c->get( MetadataStripper::class ),
				$c->get( BinaryRunner::class )
			)
		);
		$c->set( PictureRewriter::class, fn( Container $c ) => new PictureRewriter( $c->get( Settings::class ), $c->get( Derivatives::class ) ) );
		$c->set( PageRewriter::class, fn( Container $c ) => new PageRewriter( $c->get( Settings::class ), $c->get( PictureRewriter::class ) ) );
		$c->set( RewriteRules::class, fn( Container $c ) => new RewriteRules( $c->get( Settings::class ), $c->get( Derivatives::class ) ) );
		$c->set( BulkRun::class, fn( Container $c ) => new BulkRun( $c->get( LibraryScanner::class ) ) );
		$c->set(
			Jobs::class,
			fn( Container $c ) => new Jobs(
				$c->get( Settings::class ),
				$c->get( Capabilities::class ),
				$c->get( Optimizer::class ),
				$c->get( Restorer::class ),
				$c->get( Converter::class ),
				$c->get( Lock::class ),
				$c->get( BulkRun::class ),
				$c->get( LibraryScanner::class ),
				$c->get( AttachmentState::class ),
				$c->get( BackupManager::class ),
				$c->get( LogRepository::class )
			)
		);

		$c->set( OverviewController::class, fn( Container $c ) => new OverviewController( $c->get( Stats::class ), $c->get( LibraryScanner::class ), $c->get( Capabilities::class ), $c->get( ItemsRepository::class ) ) );
		$c->set( BulkController::class, fn( Container $c ) => new BulkController( $c->get( Jobs::class ), $c->get( BulkRun::class ), $c->get( LibraryScanner::class ), $c->get( Optimizer::class ), $c->get( Settings::class ) ) );
		$c->set( ItemsController::class, fn( Container $c ) => new ItemsController( $c->get( Jobs::class ), $c->get( Optimizer::class ), $c->get( Restorer::class ), $c->get( ItemsRepository::class ), $c->get( AttachmentState::class ), $c->get( BackupManager::class ), $c->get( Lock::class ) ) );
		$c->set( ConversionController::class, fn( Container $c ) => new ConversionController( $c->get( Jobs::class ), $c->get( LibraryScanner::class ), $c->get( Converter::class ), $c->get( RewriteRules::class ) ) );
		$c->set( BackupAudit::class, fn( Container $c ) => new BackupAudit( $c->get( BackupManager::class ), $c->get( AttachmentState::class ), $c->get( ItemsRepository::class ) ) );
		$c->set( RecordRebuilder::class, fn( Container $c ) => new RecordRebuilder( $c->get( ItemsRepository::class ), $c->get( AttachmentState::class ), $c->get( BackupManager::class ), $c->get( Derivatives::class ), $c->get( Stats::class ) ) );
		$c->set( HistoryExporter::class, fn( Container $c ) => new HistoryExporter( $c->get( ItemsRepository::class ) ) );
		$c->set( HistoryController::class, fn( Container $c ) => new HistoryController( $c->get( HistoryExporter::class ) ) );
		$c->set( SiteHealth::class, fn( Container $c ) => new SiteHealth( $c->get( Capabilities::class ), $c->get( BackupManager::class ), $c->get( Jobs::class ), $c->get( Stats::class ), $c->get( LibraryScanner::class ) ) );
		$c->set( NetworkSettingsPage::class, fn( Container $c ) => new NetworkSettingsPage( $c->get( Settings::class ), $c->get( SettingsPage::class ) ) );
		$c->set( ToolsController::class, fn( Container $c ) => new ToolsController( $c->get( Capabilities::class ), $c->get( LogRepository::class ), $c->get( LibraryScanner::class ), $c->get( BackupManager::class ), $c->get( BackupAudit::class ), $c->get( RecordRebuilder::class ) ) );

		$c->set( OverviewPage::class, fn( Container $c ) => new OverviewPage( $c->get( Stats::class ), $c->get( LibraryScanner::class ), $c->get( Capabilities::class ), $c->get( ItemsRepository::class ), $c->get( Settings::class ), $c->get( BackupManager::class ), $c->get( SetupSteps::class ) ) );
		$c->set( SetupSteps::class, fn( Container $c ) => new SetupSteps( $c->get( Settings::class ), $c->get( LibraryScanner::class ), $c->get( Converter::class ) ) );
		$c->set( ConversionPage::class, fn( Container $c ) => new ConversionPage( $c->get( Settings::class ), $c->get( Capabilities::class ), $c->get( LibraryScanner::class ), $c->get( ItemsRepository::class ), $c->get( BulkRun::class ), $c->get( RewriteRules::class ), $c->get( PictureRewriter::class ), $c->get( BinaryRunner::class ) ) );
		$c->set( BulkPage::class, fn( Container $c ) => new BulkPage( $c->get( LibraryScanner::class ), $c->get( Settings::class ), $c->get( BulkRun::class ), $c->get( ItemsRepository::class ) ) );
		$c->set( HistoryPage::class, fn( Container $c ) => new HistoryPage( $c->get( ItemsRepository::class ) ) );
		$c->set( SettingsPage::class, fn( Container $c ) => new SettingsPage( $c->get( Settings::class ), $c->get( Capabilities::class ), $c->get( BackupManager::class ), $c->get( BinaryRunner::class ) ) );
		$c->set( ToolsPage::class, fn( Container $c ) => new ToolsPage( $c->get( Capabilities::class ), $c->get( LibraryScanner::class ), $c->get( LogRepository::class ) ) );
		$c->set(
			Menu::class,
			fn( Container $c ) => new Menu( $c->get( OverviewPage::class ), $c->get( BulkPage::class ), $c->get( HistoryPage::class ), $c->get( ConversionPage::class ), $c->get( SettingsPage::class ), $c->get( ToolsPage::class ), $c->get( NetworkSettingsPage::class ) )
		);
		$c->set( Assets::class, fn() => new Assets() );
		$c->set( Notices::class, fn( Container $c ) => new Notices( $c->get( Capabilities::class ), $c->get( BackupManager::class ) ) );
		$c->set( MediaLibrary::class, fn( Container $c ) => new MediaLibrary( $c->get( ItemsRepository::class ), $c->get( AttachmentState::class ), $c->get( Jobs::class ), $c->get( Derivatives::class ) ) );

		$c->set(
			Commands::class,
			fn( Container $c ) => new Commands( $c->get( Stats::class ), $c->get( LibraryScanner::class ), $c->get( Capabilities::class ), $c->get( Optimizer::class ), $c->get( Restorer::class ), $c->get( Lock::class ), $c->get( Converter::class ), $c->get( ItemsRepository::class ) )
		);
	}
}
