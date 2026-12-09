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
	 * A photo frame with a speed gauge badge. Same shapes as the plugin directory icon.
	 */
	private const ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><defs><clipPath id="pk-gap"><path clip-rule="evenodd" d="M0 0H20V20H0ZM9.1 15a5.9 5.9 0 1 0 11.8 0a5.9 5.9 0 1 0-11.8 0Z"/></clipPath></defs><g clip-path="url(#pk-gap)"><path fill="black" fill-rule="evenodd" d="M3.3 3h8.9a2.3 2.3 0 0 1 2.3 2.3v6.4a2.3 2.3 0 0 1-2.3 2.3H3.3A2.3 2.3 0 0 1 1 11.7V5.3A2.3 2.3 0 0 1 3.3 3zM3.5 4.7a.8.8 0 0 0-.8.8v6a.8.8 0 0 0 .8.8h8.5a.8.8 0 0 0 .8-.8v-6a.8.8 0 0 0-.8-.8z"/><path fill="black" d="M2.7 12.3 7.3 8l2.1 1.9 1.2-1 2.2 2v1.4zM4.35 7.3a1.25 1.25 0 1 0 2.5 0a1.25 1.25 0 1 0-2.5 0z"/></g><path fill="black" fill-rule="evenodd" d="M10.4 15a4.6 4.6 0 1 0 9.2 0a4.6 4.6 0 1 0-9.2 0zM11.99 14.51A3.2 3.2 0 0 1 18.01 14.51L16.88 14.92A2 2 0 0 0 13.12 14.92zM15.85 14.13 15.52 15.9 14.7 16.12 14.48 15.3z"/></svg>';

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
