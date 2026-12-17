<?php
/**
 * WP-CLI commands.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Cli;

use PixelKeep\Admin\Format;
use PixelKeep\Engine\Capabilities;
use PixelKeep\Pipeline\Converter;
use PixelKeep\Pipeline\OptimizeResult;
use PixelKeep\Pipeline\Optimizer;
use PixelKeep\Pipeline\Restorer;
use PixelKeep\Queue\Lock;
use PixelKeep\Storage\ItemsRepository;
use PixelKeep\Storage\LibraryScanner;
use PixelKeep\Storage\Stats;
use PixelKeep\Support\ErrorCodes;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Optimize and restore images from the command line.
 */
final class Commands {

	private const PAGE_SIZE = 200;

	/**
	 * Builds the commands.
	 *
	 * @param Stats           $stats        Totals.
	 * @param LibraryScanner  $scanner      Library queries.
	 * @param Capabilities    $capabilities Server capabilities.
	 * @param Optimizer       $optimizer    Optimization pipeline.
	 * @param Restorer        $restorer     Restore pipeline.
	 * @param Lock            $lock         Lock service.
	 * @param Converter       $converter    Derivative pipeline.
	 * @param ItemsRepository $items Records table.
	 */
	public function __construct(
		private readonly Stats $stats,
		private readonly LibraryScanner $scanner,
		private readonly Capabilities $capabilities,
		private readonly Optimizer $optimizer,
		private readonly Restorer $restorer,
		private readonly Lock $lock,
		private readonly Converter $converter,
		private readonly ItemsRepository $items
	) {}

	/**
	 * Shows library totals and engine status.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 * @return void
	 */
	public function status( array $args, array $assoc_args ): void {
		$counts = $this->scanner->counts();
		$totals = $this->stats->totals();
		$saved  = $totals['bytes_before'] - $totals['bytes_after'];

		$rows = array(
			'library'   => $counts['total'],
			'optimized' => $counts['by_status']['optimized'] ?? 0,
			'optimal'   => $counts['by_status']['already_optimal'] ?? 0,
			'pending'   => $counts['pending'],
			'skipped'   => $counts['by_status']['skipped'] ?? 0,
			'failed'    => $counts['by_status']['failed'] ?? 0,
			'restored'  => $counts['by_status']['restored'] ?? 0,
			'saved'     => Format::bytes( $saved ),
			'average'   => $totals['bytes_before'] > 0 ? round( $saved / $totals['bytes_before'] * 100, 1 ) . '%' : 'n/a',
			'imagick'   => $this->capabilities->imagick_usable() ? 'usable' : 'unavailable',
			'gd'        => $this->capabilities->gd_usable() ? 'usable' : 'unavailable',
		);
		foreach ( $this->items->format_totals() as $format => $sums ) {
			$rows[ $format ] = sprintf( '%d images, %s smaller', $sums['images'], Format::saved_percent( $sums['bytes_before'], $sums['bytes_after'] ) );
		}

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::line( (string) wp_json_encode( $rows ) );
			return;
		}

		$items = array();
		foreach ( $rows as $metric => $value ) {
			$items[] = array(
				'metric' => $metric,
				'value'  => $value,
			);
		}
		WP_CLI\Utils\format_items( 'table', $items, array( 'metric', 'value' ) );
	}

	/**
	 * Counts the library by format and status.
	 *
	 * @return void
	 */
	public function scan(): void {
		$scan   = $this->scanner->scan();
		$counts = $scan['counts'];
		WP_CLI::success( sprintf( 'Scanned %d images: %d pending.', $counts['total'], $counts['pending'] ) );
		foreach ( $counts['by_format'] as $format => $count ) {
			WP_CLI::line( sprintf( '  %-6s %d', $format, $count ) );
		}
	}

	/**
	 * Optimizes images. Without --ids, processes everything pending.
	 *
	 * ## OPTIONS
	 *
	 * [--ids=<ids>]
	 * : Comma-separated attachment IDs.
	 *
	 * [--format=<format>]
	 * : Only this image format: jpeg, png, gif or webp.
	 *
	 * [--batch=<number>]
	 * : Stop after this many images.
	 *
	 * [--restored]
	 * : Process restored images instead of pending ones.
	 *
	 * [--force]
	 * : Re-optimize images already done, if the settings changed.
	 *
	 * [--dry-run]
	 * : Report the savings without changing any file.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 * @return void
	 */
	public function optimize( array $args, array $assoc_args ): void {
		$dry_run = ! empty( $assoc_args['dry-run'] );
		$force   = ! empty( $assoc_args['force'] );
		$limit   = isset( $assoc_args['batch'] ) ? max( 1, (int) $assoc_args['batch'] ) : PHP_INT_MAX;
		$format  = isset( $assoc_args['format'] ) ? strtolower( (string) $assoc_args['format'] ) : '';

		$processed = 0;
		$before    = 0;
		$after     = 0;
		$tally     = array();

		foreach ( $this->target_ids( $assoc_args ) as $id ) {
			if ( $processed >= $limit ) {
				break;
			}
			if ( '' !== $format && get_post_mime_type( $id ) !== 'image/' . $format ) {
				continue;
			}

			$result = $this->with_lock( $id, fn() => $this->optimizer->optimize( $id, array( 'force' => $force, 'dry_run' => $dry_run ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			if ( null === $result ) {
				WP_CLI::warning( sprintf( '#%d: %s', $id, ErrorCodes::message( 'locked' ) ) );
				continue;
			}

			++$processed;
			$before                  += $result->bytes_before;
			$after                   += $result->bytes_after;
			$tally[ $result->status ] = ( $tally[ $result->status ] ?? 0 ) + 1;
			$this->report( $result );
		}

		$prefix = $dry_run ? 'Dry run: ' : '';
		WP_CLI::success( sprintf( '%sprocessed %d images, %s saved. %s', $prefix, $processed, Format::bytes( $before - $after ), $this->format_tally( $tally ) ) );
	}

	/**
	 * Creates WebP and AVIF copies. Without --ids, processes everything not yet converted.
	 *
	 * ## OPTIONS
	 *
	 * [--ids=<ids>]
	 * : Comma-separated attachment IDs.
	 *
	 * [--format=<format>]
	 * : Only create this format: webp or avif. Works even if the format is off in the settings.
	 *
	 * [--batch=<number>]
	 * : Stop after this many images.
	 *
	 * [--force]
	 * : Render again even if nothing changed.
	 *
	 * [--dry-run]
	 * : Report the savings without writing any file.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 * @return void
	 */
	public function convert( array $args, array $assoc_args ): void {
		$options = array(
			'force'   => ! empty( $assoc_args['force'] ),
			'dry_run' => ! empty( $assoc_args['dry-run'] ),
		);
		if ( isset( $assoc_args['format'] ) ) {
			$format = strtolower( (string) $assoc_args['format'] );
			if ( ! in_array( $format, array( 'webp', 'avif' ), true ) ) {
				WP_CLI::error( 'Use --format=webp or --format=avif.' );
			}
			if ( ! $this->converter->can_encode( $format ) ) {
				WP_CLI::error( ErrorCodes::message( 'conversion_off' ) );
			}
			$options['formats'] = array( $format );
		} elseif ( ! $this->converter->is_enabled() ) {
			WP_CLI::error( ErrorCodes::message( 'conversion_off' ) );
		}

		$limit     = isset( $assoc_args['batch'] ) ? max( 1, (int) $assoc_args['batch'] ) : PHP_INT_MAX;
		$processed = 0;
		$tally     = array();
		foreach ( $this->convert_ids( $assoc_args ) as $id ) {
			if ( $processed >= $limit ) {
				break;
			}
			$result = $this->with_lock( $id, fn() => $this->converter->convert( $id, $options ) );
			if ( null === $result ) {
				WP_CLI::warning( sprintf( '#%d: %s', $id, ErrorCodes::message( 'locked' ) ) );
				continue;
			}
			++$processed;
			$tally[ $result->status ] = ( $tally[ $result->status ] ?? 0 ) + 1;
			$this->report( $result );
		}

		WP_CLI::success( sprintf( '%sprocessed %d images. %s', $options['dry_run'] ? 'Dry run: ' : '', $processed, $this->format_tally( $tally ) ) );
	}

	/**
	 * Restores images from their backups.
	 *
	 * ## OPTIONS
	 *
	 * [--ids=<ids>]
	 * : Comma-separated attachment IDs.
	 *
	 * [--all]
	 * : Restore everything that has a backup.
	 *
	 * [--dry-run]
	 * : List what would be restored without changing any file.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 * @return void
	 */
	public function restore( array $args, array $assoc_args ): void {
		if ( empty( $assoc_args['ids'] ) && empty( $assoc_args['all'] ) ) {
			WP_CLI::error( 'Pass --ids or --all.' );
		}

		$dry_run  = ! empty( $assoc_args['dry-run'] );
		$restored = 0;
		$failed   = 0;

		foreach ( $this->restore_ids( $assoc_args ) as $id ) {
			if ( $dry_run ) {
				if ( $this->restorer->can_restore( $id ) ) {
					WP_CLI::line( sprintf( '#%d would be restored', $id ) );
					++$restored;
				} else {
					WP_CLI::warning( sprintf( '#%d: %s', $id, ErrorCodes::message( 'no_backup' ) ) );
					++$failed;
				}
				continue;
			}
			$result = $this->with_lock( $id, fn() => $this->restorer->restore( $id ) );
			if ( null === $result || OptimizeResult::RESTORED !== $result->status ) {
				++$failed;
				WP_CLI::warning( sprintf( '#%d: %s', $id, ErrorCodes::message( null === $result ? 'locked' : $result->code ) ) );
				continue;
			}
			++$restored;
			WP_CLI::line( sprintf( '#%d restored', $id ) );
		}

		$message = sprintf( '%s %d images, %d failed.', $dry_run ? 'Would restore' : 'Restored', $restored, $failed );
		if ( $failed > 0 ) {
			WP_CLI::warning( $message );
			return;
		}
		WP_CLI::success( $message );
	}

	/**
	 * Yields the attachments to optimize.
	 *
	 * @param array<string, string> $assoc_args Named arguments.
	 * @return iterable<int>
	 */
	private function target_ids( array $assoc_args ): iterable {
		if ( ! empty( $assoc_args['ids'] ) ) {
			yield from $this->parse_ids( (string) $assoc_args['ids'] );
			return;
		}

		$cursor = 0;
		do {
			$page = $this->scanner->ids_in_scope( empty( $assoc_args['restored'] ) ? LibraryScanner::SCOPE_PENDING : LibraryScanner::SCOPE_RESTORED, $cursor, self::PAGE_SIZE );
			$size = count( $page );
			foreach ( $page as $id ) {
				yield $id;
				$cursor = $id;
			}
		} while ( self::PAGE_SIZE === $size );
	}

	/**
	 * Yields the attachments to convert.
	 *
	 * Reads ahead one page at a time from the last ID, so images leaving the scope cannot shift the pages.
	 *
	 * @param array<string, string> $assoc_args Named arguments.
	 * @return iterable<int>
	 */
	private function convert_ids( array $assoc_args ): iterable {
		if ( ! empty( $assoc_args['ids'] ) ) {
			yield from $this->parse_ids( (string) $assoc_args['ids'] );
			return;
		}

		$cursor = 0;
		do {
			$page = $this->scanner->ids_in_scope( LibraryScanner::SCOPE_CONVERT, $cursor, self::PAGE_SIZE );
			$size = count( $page );
			foreach ( $page as $id ) {
				yield $id;
				$cursor = $id;
			}
		} while ( self::PAGE_SIZE === $size );
	}

	/**
	 * Yields the attachments to restore.
	 *
	 * @param array<string, string> $assoc_args Named arguments.
	 * @return iterable<int>
	 */
	private function restore_ids( array $assoc_args ): iterable {
		if ( ! empty( $assoc_args['ids'] ) ) {
			yield from $this->parse_ids( (string) $assoc_args['ids'] );
			return;
		}

		$cursor = 0;
		do {
			$page = $this->restorer->restorable_ids( $cursor, self::PAGE_SIZE );
			$size = count( $page );
			foreach ( $page as $id ) {
				yield $id;
				$cursor = $id;
			}
		} while ( self::PAGE_SIZE === $size );
	}

	/**
	 * Parses a comma-separated ID list.
	 *
	 * @param string $ids Raw value.
	 * @return int[]
	 */
	private function parse_ids( string $ids ): array {
		return array_values( array_filter( array_map( 'absint', explode( ',', $ids ) ) ) );
	}

	/**
	 * Runs work while holding the attachment's lock.
	 *
	 * @param int                       $id   Attachment ID.
	 * @param callable():OptimizeResult $work Work to run.
	 * @return OptimizeResult|null Null when another process holds the lock.
	 */
	private function with_lock( int $id, callable $work ): ?OptimizeResult {
		$key   = $this->lock->attachment_key( $id );
		$token = $this->lock->acquire( $key );
		if ( null === $token ) {
			return null;
		}
		try {
			return $work();
		} finally {
			$this->lock->release( $key, $token );
		}
	}

	/**
	 * Prints one image's outcome.
	 *
	 * @param OptimizeResult $result Outcome.
	 * @return void
	 */
	private function report( OptimizeResult $result ): void {
		if ( '' !== $result->code ) {
			WP_CLI::line( sprintf( '#%d %s: %s', $result->attachment_id, $result->status, ErrorCodes::message( $result->code ) ) );
			return;
		}
		WP_CLI::line( sprintf( '#%d %s: %s to %s', $result->attachment_id, $result->status, Format::bytes( $result->bytes_before ), Format::bytes( $result->bytes_after ) ) );
	}

	/**
	 * Formats the outcome counts.
	 *
	 * @param array<string, int> $tally Status counts.
	 * @return string
	 */
	private function format_tally( array $tally ): string {
		$parts = array();
		foreach ( $tally as $status => $count ) {
			$parts[] = "{$status}: {$count}";
		}
		return implode( ', ', $parts );
	}
}
