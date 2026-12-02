<?php
/**
 * Admin menu.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Admin;

use PixelKeep\Admin\Pages\BulkPage;
use PixelKeep\Admin\Pages\ConversionPage;
use PixelKeep\Admin\Pages\HistoryPage;
use PixelKeep\Admin\Pages\NetworkSettingsPage;
use PixelKeep\Admin\Pages\OverviewPage;
use PixelKeep\Admin\Pages\SettingsPage;
use PixelKeep\Admin\Pages\ToolsPage;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the PixelKeep menu.
 */
final class Menu {

	public const SLUG          = 'pixelkeep';
	public const SLUG_BULK     = 'pixelkeep-bulk';
	public const SLUG_HISTORY  = 'pixelkeep-history';
	public const SLUG_CONVERT  = 'pixelkeep-conversion';
	public const SLUG_SETTINGS = 'pixelkeep-settings';
	public const SLUG_TOOLS    = 'pixelkeep-tools';

	/**
	 * Builds the menu.
	 *
	 * @param OverviewPage        $overview Overview page.
	 * @param BulkPage            $bulk     Bulk page.
	 * @param HistoryPage         $history  History page.
	 * @param ConversionPage      $conversion Format Conversion page.
	 * @param SettingsPage        $settings Settings page.
	 * @param ToolsPage           $tools    Tools page.
	 * @param NetworkSettingsPage $network Network defaults page.
	 */
	public function __construct(
		private readonly OverviewPage $overview,
		private readonly BulkPage $bulk,
		private readonly HistoryPage $history,
		private readonly ConversionPage $conversion,
		private readonly SettingsPage $settings,
		private readonly ToolsPage $tools,
		private readonly NetworkSettingsPage $network
	) {}

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_pages' ) );
		add_action( 'network_admin_menu', array( $this, 'add_network_page' ) );
		$this->network->register();
	}

	/**
	 * The PixelKeep mark in one color, which WordPress repaints to match the admin color scheme.
	 *
	 * A photo whose edge turns into shrinking pixels. Same shapes as the plugin directory icon.
	 */
	private const ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" fill-rule="evenodd" d="M3.5 4h7A2.5 2.5 0 0 1 13 6.5v7a2.5 2.5 0 0 1-2.5 2.5h-7A2.5 2.5 0 0 1 1 13.5v-7A2.5 2.5 0 0 1 3.5 4zM2.4 15l4-5.2 2.2 2.7 1.5-1.4 2.2 2.7V15zM8.6 7.3a1.3 1.3 0 1 0 2.6 0 1.3 1.3 0 1 0-2.6 0z"/><path fill="black" d="M14.6 6.4h2.6a.6.6 0 0 1 .6.6v2.6a.6.6 0 0 1-.6.6h-2.6a.6.6 0 0 1-.6-.6V7a.6.6 0 0 1 .6-.6zm0 4.8h2.6a.6.6 0 0 1 .6.6v2.6a.6.6 0 0 1-.6.6h-2.6a.6.6 0 0 1-.6-.6v-2.6a.6.6 0 0 1 .6-.6zM18.6 7.6h.9a.4.4 0 0 1 .4.4v.9a.4.4 0 0 1-.4.4h-.9a.4.4 0 0 1-.4-.4V8a.4.4 0 0 1 .4-.4zm0 4.8h.9a.4.4 0 0 1 .4.4v.9a.4.4 0 0 1-.4.4h-.9a.4.4 0 0 1-.4-.4v-.9a.4.4 0 0 1 .4-.4z" opacity=".7"/></svg>';

	/**
	 * Returns the menu icon as the data URI WordPress expects for SVG menu icons.
	 *
	 * @return string
	 */
	public static function icon(): string {
		// Base64 is the format add_menu_page() documents for SVG icons; it encodes a constant, nothing is hidden.
		return 'data:image/svg+xml;base64,' . base64_encode( self::ICON_SVG ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Adds the network settings page.
	 *
	 * @return void
	 */
	public function add_network_page(): void {
		if ( ! $this->network->is_available() ) {
			return;
		}
		add_menu_page(
			__( 'PixelKeep', 'pixelkeep' ),
			__( 'PixelKeep', 'pixelkeep' ),
			'manage_network_options',
			'pixelkeep-network',
			array( $this->network, 'render' ),
			self::icon(),
			81
		);
	}

	/**
	 * Adds the menu pages.
	 *
	 * @return void
	 */
	public function add_pages(): void {
		add_menu_page(
			__( 'PixelKeep', 'pixelkeep' ),
			__( 'PixelKeep', 'pixelkeep' ),
			'manage_options',
			self::SLUG,
			array( $this->overview, 'render' ),
			self::icon(),
			81
		);

		$pages = array(
			self::SLUG          => array( __( 'Overview', 'pixelkeep' ), array( $this->overview, 'render' ) ),
			self::SLUG_BULK     => array( __( 'Bulk Optimization', 'pixelkeep' ), array( $this->bulk, 'render' ) ),
			self::SLUG_HISTORY  => array( __( 'History', 'pixelkeep' ), array( $this->history, 'render' ) ),
			self::SLUG_CONVERT  => array( __( 'Format Conversion', 'pixelkeep' ), array( $this->conversion, 'render' ) ),
			self::SLUG_SETTINGS => array( __( 'Settings', 'pixelkeep' ), array( $this->settings, 'render' ) ),
			self::SLUG_TOOLS    => array( __( 'Tools', 'pixelkeep' ), array( $this->tools, 'render' ) ),
		);
		foreach ( $pages as $slug => $page ) {
			add_submenu_page( self::SLUG, $page[0], $page[0], 'manage_options', $slug, $page[1] );
		}
	}
}
