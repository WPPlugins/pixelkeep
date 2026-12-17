<?php
/**
 * Display helpers.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Admin;

use PixelKeep\Support\ErrorCodes;

defined( 'ABSPATH' ) || exit;

/**
 * Formats values for the admin screens.
 */
final class Format {

	/**
	 * Formats a byte count.
	 *
	 * @param int $bytes Bytes.
	 * @return string
	 */
	public static function bytes( int $bytes ): string {
		return (string) size_format( max( 0, $bytes ), 1 );
	}

	/**
	 * Formats a percentage saved.
	 *
	 * @param int $before Bytes before.
	 * @param int $after  Bytes after.
	 * @return string
	 */
	public static function saved_percent( int $before, int $after ): string {
		if ( $before <= 0 ) {
			return '0%';
		}
		return number_format_i18n( ( $before - $after ) / $before * 100, 1 ) . '%';
	}

	/**
	 * Returns how a file was encoded: its quality, or "Lossless" for a lossless WebP copy.
	 *
	 * @param array<string, mixed> $row Record row.
	 * @return string Empty when not known.
	 */
	public static function quality( array $row ): string {
		if ( null !== $row['quality'] ) {
			return (string) (int) $row['quality'];
		}
		return self::is_lossless_copy( $row ) ? __( 'Lossless', 'pixelkeep' ) : '';
	}

	/**
	 * Whether a row is a lossless WebP copy. After a rebuild the method can be blank, and then nobody knows.
	 *
	 * @param array<string, mixed> $row Record row.
	 * @return bool
	 */
	public static function is_lossless_copy( array $row ): bool {
		return null === $row['quality'] && 1 === (int) $row['is_derivative'] && '' !== (string) $row['method'];
	}

	/**
	 * Returns the label for a status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function status_label( string $status ): string {
		$labels = array(
			'optimized'       => __( 'Optimized', 'pixelkeep' ),
			'already_optimal' => __( 'Already optimal', 'pixelkeep' ),
			'pending'         => __( 'Pending', 'pixelkeep' ),
			'skipped'         => __( 'Skipped', 'pixelkeep' ),
			'failed'          => __( 'Failed', 'pixelkeep' ),
			'restored'        => __( 'Restored', 'pixelkeep' ),
			''                => __( 'Not optimized', 'pixelkeep' ),
		);
		return $labels[ $status ] ?? $labels[''];
	}

	/**
	 * Returns a status pill.
	 *
	 * @param string $status Status.
	 * @param string $code   Error or skip code, shown as a tooltip and to screen readers.
	 * @return string Safe HTML.
	 */
	public static function status_pill( string $status, string $code = '' ): string {
		$message = '' !== $code ? ErrorCodes::message( $code ) : '';
		return sprintf(
			'<span class="pixelkeep-pill pixelkeep-pill--%1$s"%3$s>%2$s</span>%4$s',
			esc_attr( '' === $status ? 'none' : $status ),
			esc_html( self::status_label( $status ) ),
			'' !== $message ? ' title="' . esc_attr( $message ) . '"' : '',
			'' !== $message ? '<span class="screen-reader-text">' . esc_html( $message ) . '</span>' : ''
		);
	}

	/**
	 * Formats a stored UTC date in the site's format.
	 *
	 * @param string $mysql_utc MySQL UTC datetime.
	 * @return string
	 */
	public static function date( string $mysql_utc ): string {
		if ( '' === $mysql_utc ) {
			return '';
		}
		$timestamp = strtotime( $mysql_utc . ' UTC' );
		return false === $timestamp ? '' : wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $timestamp );
	}
}
