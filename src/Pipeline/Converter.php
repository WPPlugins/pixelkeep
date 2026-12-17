<?php
/**
 * Creates WebP and AVIF copies.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Pipeline;

use PixelKeep\Core\Settings;
use PixelKeep\Engine\BinaryRunner;
use PixelKeep\Engine\Capabilities;
use PixelKeep\Engine\EncodeOptions;
use PixelKeep\Engine\GdEditor;
use PixelKeep\Engine\ImageInfo;
use PixelKeep\Engine\ImagickEditor;
use PixelKeep\Engine\OptimizingEditor;
use PixelKeep\Storage\AttachmentState;
use PixelKeep\Storage\Derivatives;
use PixelKeep\Storage\LogRepository;
use PixelKeep\Support\Paths;
use Throwable;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Renders derivatives from the pristine master, next to the files they stand in for.
 *
 * Originals are never changed here. A derivative is only kept if it is smaller than the
 * file it replaces, so a size can legitimately have no derivative. Delivery checks for that.
 *
 * @phpstan-import-type Plan from Optimizer
 */
final class Converter {

	/**
	 * Marks PNG images whose WebP copy is the smaller of lossy and lossless, so older copies are made again.
	 */
	private const PNG_RULE = ':smaller-of-two';

	/**
	 * Builds the converter.
	 *
	 * @param Settings         $settings     Plugin settings.
	 * @param Capabilities     $capabilities Server capabilities.
	 * @param Optimizer        $optimizer    Plans shared with optimization.
	 * @param Derivatives      $derivatives  Derivative records.
	 * @param AttachmentState  $state        Attachment meta.
	 * @param LogRepository    $log          Activity log.
	 * @param MetadataStripper $stripper     Metadata handling.
	 * @param BinaryRunner     $binaries     Local programs.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Capabilities $capabilities,
		private readonly Optimizer $optimizer,
		private readonly Derivatives $derivatives,
		private readonly AttachmentState $state,
		private readonly LogRepository $log,
		private readonly MetadataStripper $stripper,
		private readonly BinaryRunner $binaries
	) {}

	/**
	 * Returns the formats that are turned on and that this server can encode.
	 *
	 * @return string[]
	 */
	public function enabled_formats(): array {
		$formats = array();
		foreach ( Derivatives::FORMATS as $format ) {
			if ( $this->settings->flag( 'convert_' . $format ) && $this->can_encode( $format ) ) {
				$formats[] = $format;
			}
		}
		return $formats;
	}

	/**
	 * Whether any format is turned on and usable.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return array() !== $this->enabled_formats();
	}

	/**
	 * Whether the selected engine setting allows encoding a format here.
	 *
	 * @param string $format `webp` or `avif`.
	 * @return bool
	 */
	public function can_encode( string $format ): bool {
		return null !== $this->engine_for( $format ) || ( $this->binaries->tool_for_format( $format ) !== null && null !== $this->engine_for( 'png' ) );
	}

	/**
	 * Creates an attachment's derivatives.
	 *
	 * @param int                  $id   Attachment ID.
	 * @param array<string, mixed> $args `force` renders again; `dry_run` writes nothing; `formats` overrides the settings.
	 * @return OptimizeResult
	 */
	public function convert( int $id, array $args = array() ): OptimizeResult {
		$dry_run = ! empty( $args['dry_run'] );
		$force   = ! empty( $args['force'] );

		if ( 'attachment' !== get_post_type( $id ) ) {
			return new OptimizeResult( $id, OptimizeResult::SKIPPED, 'not_image' );
		}

		$requested = isset( $args['formats'] ) ? (array) $args['formats'] : $this->enabled_formats();
		$formats   = array_values( array_filter( $requested, fn( $format ) => $this->can_encode( (string) $format ) ) );
		if ( array() === $formats ) {
			return $this->finish( $id, new OptimizeResult( $id, OptimizeResult::SKIPPED, 'conversion_off' ), $dry_run, false );
		}

		$work_dir = null;
		try {
			$plan = $this->optimizer->build_plan( $id );
			if ( $plan instanceof OptimizeResult ) {
				return $this->finish( $id, $plan, $dry_run, OptimizeResult::SKIPPED === $plan->status && 'no_engine' !== $plan->code );
			}

			$hash        = $this->settings->conversion_hash();
			$fingerprint = $this->optimizer->fingerprint( $plan['files'] ) . ( 'image/png' === $plan['mime'] ? self::PNG_RULE : '' );
			$conversion  = $this->state->get( $id )['conversion'] ?? array();
			if ( ! $force && ! isset( $args['formats'] ) && ( $conversion['hash'] ?? '' ) === $hash && ( $conversion['fingerprint'] ?? '' ) === $fingerprint ) {
				$status = array() === $this->derivatives->formats( $id ) ? OptimizeResult::ALREADY_OPTIMAL : OptimizeResult::OPTIMIZED;
				update_post_meta( $id, AttachmentState::META_CONVERT_STATUS, $status );
				return new OptimizeResult( $id, OptimizeResult::UNCHANGED );
			}

			$work_dir = Paths::new_work_dir();
			if ( null === $work_dir ) {
				return $this->finish( $id, new OptimizeResult( $id, OptimizeResult::FAILED, 'temp_dir' ), $dry_run, false );
			}

			/** This filter is documented in src/Pipeline/Optimizer.php */
			$deadline = time() + (int) apply_filters( 'pixelkeep_job_timeout', $this->settings->int( 'timeout' ), $id );

			$rendered = array();
			foreach ( $formats as $format ) {
				$result = $this->render_format( $plan, (string) $format, $work_dir, $deadline );
				if ( is_wp_error( $result ) ) {
					$this->log->write( 'error', (string) $result->get_error_code(), $id, (string) $format . ': ' . $result->get_error_message() );
					return $this->finish( $id, new OptimizeResult( $id, OptimizeResult::FAILED, (string) $result->get_error_code() ), $dry_run, false );
				}
				$rendered[ $format ] = $result;
			}

			if ( $dry_run ) {
				return $this->summarize( $id, $rendered );
			}

			$result = $this->commit( $plan, $rendered, $formats, isset( $args['formats'] ) );

			$state               = $this->state->get( $id );
			$state['conversion'] = array(
				'hash'        => $hash,
				'fingerprint' => $fingerprint,
			);
			unset( $state['status'] );
			update_post_meta( $id, AttachmentState::META_STATE, $state );

			return $this->finish( $id, $result, false, true );
		} catch ( Throwable $e ) {
			$this->log->write( 'error', 'internal_error', $id, $e->getMessage() );
			return $this->finish( $id, new OptimizeResult( $id, OptimizeResult::FAILED, 'internal_error' ), $dry_run, false );
		} finally {
			if ( null !== $work_dir ) {
				Paths::remove_work_dir( $work_dir );
			}
		}
	}

	/**
	 * Records a failure raised outside the pipeline, such as a worker that keeps dying.
	 *
	 * @param int    $id     Attachment ID.
	 * @param string $code   Error code.
	 * @param string $detail Technical detail for the debug log.
	 * @return OptimizeResult
	 */
	public function record_failure( int $id, string $code, string $detail = '' ): OptimizeResult {
		$this->log->write( 'error', $code, $id, $detail );
		return $this->finish( $id, new OptimizeResult( $id, OptimizeResult::FAILED, $code ), false, false );
	}

	/**
	 * Estimates savings from a sample without writing anything.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array{sampled: int, bytes_before: int, bytes_after: int}
	 */
	public function estimate( array $ids ): array {
		$summary = array(
			'sampled'      => 0,
			'bytes_before' => 0,
			'bytes_after'  => 0,
		);
		foreach ( $ids as $id ) {
			$result = $this->convert(
				(int) $id,
				array(
					'dry_run' => true,
					'force'   => true,
				)
			);
			if ( in_array( $result->status, array( OptimizeResult::OPTIMIZED, OptimizeResult::ALREADY_OPTIMAL ), true ) ) {
				++$summary['sampled'];
				$summary['bytes_before'] += $result->bytes_before;
				$summary['bytes_after']  += $result->bytes_after;
			}
		}
		return $summary;
	}

	/**
	 * Renders one format for all served files.
	 *
	 * @param array<string, mixed> $plan     Optimizer plan.
	 * @param string               $format   `webp` or `avif`.
	 * @param string               $work_dir Temp folder.
	 * @param int                  $deadline Time budget end.
	 * @phpstan-param Plan $plan
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private function render_format( array $plan, string $format, string $work_dir, int $deadline ): array|WP_Error {
		$animated = $plan['info']->is_animated();
		$results  = array();

		if ( $animated && 'avif' === $format ) {
			return array();
		}

		$tool   = $animated ? null : $this->binaries->tool_for_format( $format );
		$editor = $this->open_editor( $plan['source'], null === $tool ? $format : 'png' );
		if ( is_wp_error( $editor ) ) {
			return $editor;
		}

		$srgb = true;
		if ( ! $animated ) {
			$srgb = $editor->normalize();
			// AVIF output has no way here to carry a profile, and dropping it would shift the colors.
			if ( 'avif' === $format && ! $srgb && $this->stripper->has_wide_gamut_profile( $plan['source'] ) ) {
				return array();
			}
		}

		$policy = array(
			'strip'          => $this->settings->flag( 'strip_metadata' ),
			'keep_copyright' => $this->settings->flag( 'keep_copyright' ),
			'keep_icc'       => $this->settings->flag( 'keep_icc' ),
			'srgb'           => $srgb,
			'oriented'       => true,
		);

		foreach ( $plan['files'] as $index => $file ) {
			if ( $file['drop'] || ( Optimizer::ROLE_MASTER === $file['role'] && $file['path'] !== $plan['file'] ) ) {
				continue;
			}
			if ( $animated && $file['path'] !== $plan['file'] ) {
				continue;
			}
			if ( time() > $deadline ) {
				return new WP_Error( 'timeout', 'Time budget used up.' );
			}

			$best = null;
			foreach ( $this->encode_attempts( $plan, $format, $file['name'], $animated ) as $attempt => $options ) {
				if ( $attempt > 0 && time() > $deadline ) {
					break;
				}
				$temp   = $work_dir . '/' . $format . '-' . $index . '-' . $attempt . '-' . wp_basename( $file['path'] ) . '.' . $format;
				$render = $this->render_copy( $editor, $temp, $options, $file, $plan, $format, $tool, $policy );
				if ( is_wp_error( $render ) && 0 === $attempt ) {
					return $render;
				}
				if ( ! is_array( $render ) || ( null !== $best && $render['bytes'] > $best['bytes'] ) ) {
					wp_delete_file( $temp );
					continue;
				}
				if ( null !== $best ) {
					wp_delete_file( $best['temp'] );
				}
				$best = $render;
			}
			if ( null !== $best ) {
				$results[] = $best;
			}
		}

		return $results;
	}

	/**
	 * Returns the ways to encode a file. The smallest usable result wins, and a tie goes to the last.
	 *
	 * Neither kind of WebP always wins for a PNG: lossless suits graphics and lossy suits photos.
	 * With Lossless WebP on, lossy is never tried.
	 *
	 * @param array<string, mixed> $plan     Optimizer plan.
	 * @param string               $format   `webp` or `avif`.
	 * @param string               $name     Size name.
	 * @param bool                 $animated Whether the image is animated.
	 * @phpstan-param Plan $plan
	 * @return array<int, EncodeOptions>
	 */
	private function encode_attempts( array $plan, string $format, string $name, bool $animated ): array {
		$options  = $this->encode_options( $plan, $format, $name );
		$attempts = array( $options );
		if ( 'webp' === $format && 'image/png' === $plan['mime'] && ! $options->lossless && ! $animated ) {
			$attempts[] = new EncodeOptions( $options->mime, $options->quality, true );
		}
		return $attempts;
	}

	/**
	 * Renders one copy and checks that it is worth keeping.
	 *
	 * @param OptimizingEditor     $editor  Editor.
	 * @param string               $temp    Output path.
	 * @param EncodeOptions        $options Encoding parameters.
	 * @param array<string, mixed> $file    Planned file.
	 * @param array<string, mixed> $plan    Optimizer plan.
	 * @param string               $format  `webp` or `avif`.
	 * @param string|null          $tool    Program name.
	 * @param array<string, bool>  $policy  Metadata policy.
	 * @phpstan-param Plan $plan
	 * @return array<string, mixed>|WP_Error|null Null when the copy is not usable or not smaller.
	 */
	private function render_copy( OptimizingEditor $editor, string $temp, EncodeOptions $options, array $file, array $plan, string $format, ?string $tool, array $policy ): array|WP_Error|null {
		$animated = $plan['info']->is_animated();
		$size     = $this->render_file( $editor, $temp, $options, $file, $animated, $tool );
		if ( ! is_wp_error( $size ) && ! $animated && null !== $file['box'] && ( $size['width'] !== $file['width'] || $size['height'] !== $file['height'] ) ) {
			// Rounding can differ from the original resize, and a srcset width must stay true.
			$file['box']['crop'] = true;
			$size                = $this->render_file( $editor, $temp, $options, $file, false, $tool );
		}
		if ( is_wp_error( $size ) ) {
			return new WP_Error( 'engine_error', $size->get_error_message() );
		}

		if ( ! $animated && ! $this->stripper->finalize( $temp, $plan['source'], $policy ) ) {
			return null;
		}

		$output = ImageInfo::probe( $temp );
		$before = (int) filesize( $file['path'] );
		if ( null === $output || $output->mime !== $options->mime || ! $this->should_keep( $before, $output->bytes ) ) {
			return null;
		}
		if ( 'webp' === $format && $plan['info']->has_alpha && ! $output->has_alpha ) {
			return null;
		}
		if ( $animated && $output->frames !== $plan['info']->frames ) {
			return null;
		}

		return array(
			'file'    => $file,
			'temp'    => $temp,
			'bytes'   => $output->bytes,
			'before'  => $before,
			'width'   => $output->width,
			'height'  => $output->height,
			'quality' => $options->lossless ? null : $options->quality,
			'method'  => $tool ?? $editor->engine_name(),
		);
	}

	/**
	 * Writes one derivative, through a local program when one is in use.
	 *
	 * The engine resizes and orients; the program only encodes, from a lossless PNG.
	 *
	 * @param OptimizingEditor     $editor   Editor.
	 * @param string               $temp     Output path.
	 * @param EncodeOptions        $options  Encoding parameters.
	 * @param array<string, mixed> $file     Planned file.
	 * @param bool                 $animated Whether to keep all frames.
	 * @param string|null          $tool     Program name.
	 * @return array{width: int, height: int}|WP_Error
	 */
	private function render_file( OptimizingEditor $editor, string $temp, EncodeOptions $options, array $file, bool $animated, ?string $tool ): array|WP_Error {
		if ( $animated ) {
			return $editor->render_animated( $temp, $options );
		}
		if ( null === $tool ) {
			return $editor->render( $temp, $options, $file['box'] );
		}

		$png  = $temp . '.png';
		$size = $editor->render( $png, new EncodeOptions( 'image/png', 100, true ), $file['box'] );
		if ( is_wp_error( $size ) ) {
			return $size;
		}
		$encoded = $this->binaries->encode( $tool, $png, $temp, $options );
		wp_delete_file( $png );
		return $encoded ? $size : new WP_Error( 'engine_error', $tool . ' could not encode the image.' );
	}

	/**
	 * Moves the renders into place and removes derivatives that no longer earn their place.
	 *
	 * @param array<string, mixed>                            $plan     Optimizer plan.
	 * @param array<string, array<int, array<string, mixed>>> $rendered Renders by format.
	 * @param array<int, string>                              $formats  Formats processed.
	 * @param bool                                            $partial  Whether other formats must be left alone.
	 * @phpstan-param Plan $plan
	 * @return OptimizeResult
	 */
	private function commit( array $plan, array $rendered, array $formats, bool $partial ): OptimizeResult {
		$id       = $plan['id'];
		$existing = $this->derivatives->records( $id );
		$records  = $partial ? $existing : array();
		$before   = 0;
		$after    = 0;

		foreach ( $formats as $format ) {
			$records[ $format ] = array();
			foreach ( $rendered[ $format ] as $render ) {
				$target = Derivatives::path_for( $render['file']['path'], $format );
				if ( ! Paths::replace_file( $render['temp'], $target ) ) {
					continue;
				}
				foreach ( array_merge( array( $render['file']['name'] ), $render['file']['aliases'] ) as $name ) {
					$records[ $format ][ $name ] = array(
						'path'    => Paths::relative( $target ),
						'source'  => wp_basename( $render['file']['path'] ),
						'bytes'   => (int) $render['bytes'],
						'before'  => (int) $render['before'],
						'width'   => (int) $render['width'],
						'height'  => (int) $render['height'],
						'quality' => $render['quality'],
						'method'  => (string) $render['method'],
						'sha256'  => (string) hash_file( 'sha256', $target ),
					);
				}
				$before += (int) $render['before'];
				$after  += (int) $render['bytes'];
			}
		}

		$kept = array();
		foreach ( $records as $sizes ) {
			foreach ( $sizes as $record ) {
				$kept[ (string) $record['path'] ] = true;
			}
		}
		foreach ( $existing as $sizes ) {
			foreach ( $sizes as $record ) {
				if ( ! isset( $kept[ (string) $record['path'] ] ) ) {
					$this->derivatives->delete_file( (string) $record['path'] );
				}
			}
		}

		$records = array_filter( $records );
		$rows    = array();
		foreach ( $records as $format => $sizes ) {
			foreach ( $sizes as $name => $record ) {
				$rows[] = array(
					'size_name'    => (string) $name,
					'format'       => (string) $format,
					'bytes_before' => (int) $record['before'],
					'bytes_after'  => (int) $record['bytes'],
					'w_before'     => (int) $record['width'],
					'h_before'     => (int) $record['height'],
					'w_after'      => (int) $record['width'],
					'h_after'      => (int) $record['height'],
					'method'       => (string) $record['method'],
					'quality'      => $record['quality'],
					'status'       => OptimizeResult::OPTIMIZED,
					'error_code'   => '',
					'backup_path'  => '',
					'checksum'     => (string) $record['sha256'],
				);
			}
		}
		$this->derivatives->save( $id, $records, $rows );

		return new OptimizeResult( $id, array() === $records ? OptimizeResult::ALREADY_OPTIMAL : OptimizeResult::OPTIMIZED, '', $before, $after );
	}

	/**
	 * Reports what a dry run would do.
	 *
	 * @param int                                             $id       Attachment ID.
	 * @param array<string, array<int, array<string, mixed>>> $rendered Renders by format.
	 * @return OptimizeResult
	 */
	private function summarize( int $id, array $rendered ): OptimizeResult {
		$before = 0;
		$after  = 0;
		foreach ( $rendered as $renders ) {
			foreach ( $renders as $render ) {
				$before += (int) $render['before'];
				$after  += (int) $render['bytes'];
			}
		}
		return new OptimizeResult( $id, $before > 0 ? OptimizeResult::OPTIMIZED : OptimizeResult::ALREADY_OPTIMAL, '', $before, $after );
	}

	/**
	 * Stores the conversion status for run progress and for the library scope.
	 *
	 * @param int            $id       Attachment ID.
	 * @param OptimizeResult $result   Outcome.
	 * @param bool           $dry_run  Whether to write nothing.
	 * @param bool           $settled  Whether the image should leave the scope until settings change.
	 * @return OptimizeResult
	 */
	private function finish( int $id, OptimizeResult $result, bool $dry_run, bool $settled ): OptimizeResult {
		if ( $dry_run || 'attachment' !== get_post_type( $id ) ) {
			return $result;
		}
		update_post_meta( $id, AttachmentState::META_CONVERT_STATUS, $result->status );
		if ( $settled ) {
			update_post_meta( $id, AttachmentState::META_CONVERTED, $this->settings->conversion_hash() );
		} else {
			delete_post_meta( $id, AttachmentState::META_CONVERTED );
		}
		return $result;
	}

	/**
	 * Builds encoding options for a file.
	 *
	 * @param array<string, mixed> $plan   Optimizer plan.
	 * @param string               $format `webp` or `avif`.
	 * @param string               $name   Size name.
	 * @phpstan-param Plan $plan
	 * @return EncodeOptions
	 */
	private function encode_options( array $plan, string $format, string $name ): EncodeOptions {
		$mime     = 'image/' . $format;
		$lossless = 'webp' === $format && $this->settings->flag( 'webp_lossless' );

		/** This filter is documented in src/Pipeline/Optimizer.php */
		$quality = (int) apply_filters( 'pixelkeep_quality', $this->settings->int( $format . '_quality' ), $mime, $plan['id'], $name );

		return new EncodeOptions( $mime, max( 1, min( 100, $quality ) ), $lossless );
	}

	/**
	 * Whether a derivative is worth keeping.
	 *
	 * @param int $before Size of the file it stands in for.
	 * @param int $after  Derivative size.
	 * @return bool
	 */
	private function should_keep( int $before, int $after ): bool {
		return $after < $before && ( $before - $after ) >= $before * $this->settings->int( 'min_savings' ) / 100;
	}

	/**
	 * Opens the source with the engine that can write the format.
	 *
	 * @param string $source Source path.
	 * @param string $format `webp` or `avif`.
	 * @return OptimizingEditor|WP_Error
	 */
	private function open_editor( string $source, string $format ): OptimizingEditor|WP_Error {
		$engine = $this->engine_for( $format );
		if ( null === $engine ) {
			return new WP_Error( 'no_engine', 'No engine can write ' . $format );
		}

		// Loads the core editor classes that the plugin's editors extend.
		wp_image_editor_supports();

		$editor = 'imagick' === $engine ? new ImagickEditor( $source ) : new GdEditor( $source );
		$loaded = $editor->load();
		return is_wp_error( $loaded ) ? new WP_Error( 'engine_error', $loaded->get_error_message() ) : $editor;
	}

	/**
	 * Picks the engine for a format, following the engine setting and real encode tests.
	 *
	 * @param string $format `webp` or `avif`.
	 * @return string|null
	 */
	private function engine_for( string $format ): ?string {
		$choice = (string) $this->settings->get( 'engine' );
		if ( 'gd' !== $choice && $this->capabilities->can_encode( 'imagick', $format ) ) {
			return 'imagick';
		}
		if ( 'imagick' !== $choice && $this->capabilities->can_encode( 'gd', $format ) ) {
			return 'gd';
		}
		return null;
	}
}
