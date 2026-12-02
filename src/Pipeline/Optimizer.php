<?php
/**
 * The optimization pipeline.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Pipeline;

use PixelKeep\Core\Settings;
use PixelKeep\Engine\BinaryRunner;
use PixelKeep\Engine\Capabilities;
use PixelKeep\Engine\EncodeOptions;
use PixelKeep\Engine\ImageInfo;
use PixelKeep\Engine\OptimizingEditor;
use PixelKeep\Engine\QualitySearch;
use PixelKeep\Storage\AttachmentState;
use PixelKeep\Storage\BackupManager;
use PixelKeep\Storage\ItemsRepository;
use PixelKeep\Storage\LibraryScanner;
use PixelKeep\Storage\LogRepository;
use PixelKeep\Storage\Stats;
use PixelKeep\Support\Paths;
use Throwable;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Optimizes an attachment's files.
 *
 * Everything is rendered to a temp folder first and only committed once all of it has
 * succeeded, so a crash or timeout leaves the library unchanged. Sub-sizes are always
 * re-rendered from the pristine master and never recompressed from themselves.
 *
 * @phpstan-type PlanFile array{name: string, aliases: string[], path: string, role: string, box: array{width: int, height: int, crop: bool}|null, width: int, height: int, resizes: bool, drop: bool}
 * @phpstan-type Plan array{id: int, mime: string, format: string, file: string, master: string, info: ImageInfo, source: string, known_master: bool, meta: array<string, mixed>, files: array<int, PlanFile>}
 */
final class Optimizer {

	public const ROLE_MASTER = 'master';
	public const ROLE_FULL   = 'full';
	public const ROLE_SIZE   = 'size';

	private const NAME_ORIGINAL = 'original';
	private const NAME_FULL     = 'full';

	/**
	 * Memory needed per pixel: 4 channels with a 1.8× working margin.
	 */
	private const MEMORY_FACTOR = 7.2;

	/**
	 * Builds the optimizer.
	 *
	 * @param Settings         $settings     Plugin settings.
	 * @param Capabilities     $capabilities Server capabilities.
	 * @param ItemsRepository  $items        Records table.
	 * @param AttachmentState  $state        Attachment meta.
	 * @param BackupManager    $backups      Backups.
	 * @param Stats            $stats        Totals.
	 * @param LogRepository    $log          Activity log.
	 * @param MetadataStripper $stripper     Metadata handling.
	 * @param Resizer          $resizer      Resize calculations.
	 * @param QualitySearch    $quality      Smart quality.
	 * @param BinaryRunner     $binaries     Local programs.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Capabilities $capabilities,
		private readonly ItemsRepository $items,
		private readonly AttachmentState $state,
		private readonly BackupManager $backups,
		private readonly Stats $stats,
		private readonly LogRepository $log,
		private readonly MetadataStripper $stripper,
		private readonly Resizer $resizer,
		private readonly QualitySearch $quality,
		private readonly BinaryRunner $binaries
	) {}

	/**
	 * Optimizes one attachment.
	 *
	 * @param int                  $id   Attachment ID.
	 * @param array<string, mixed> $args `force` re-renders when settings changed; `dry_run` writes nothing.
	 * @return OptimizeResult
	 */
	public function optimize( int $id, array $args = array() ): OptimizeResult {
		$force    = ! empty( $args['force'] );
		$dry_run  = ! empty( $args['dry_run'] );
		$work_dir = null;

		// The image can be deleted while its job waits. A deleted image must leave no record behind.
		if ( 'attachment' !== get_post_type( $id ) ) {
			return new OptimizeResult( $id, OptimizeResult::SKIPPED, 'not_image' );
		}

		try {
			$plan = $this->build_plan( $id );
			if ( $plan instanceof OptimizeResult ) {
				return $dry_run || 'no_engine' === $plan->code ? $plan : $this->record_outcome( $plan->status, $id, $plan->code );
			}

			$state = $this->state->get( $id );
			if ( $this->is_settled( $state, $plan, $force ) ) {
				$totals = $this->items->attachment_totals( $id );
				return new OptimizeResult( $id, OptimizeResult::UNCHANGED, '', $totals['before'], $totals['after'] );
			}

			$work_dir = Paths::new_work_dir();
			if ( null === $work_dir ) {
				return $dry_run ? new OptimizeResult( $id, OptimizeResult::FAILED, 'temp_dir' ) : $this->record_outcome( OptimizeResult::FAILED, $id, 'temp_dir' );
			}

			if ( ! $dry_run ) {
				/**
				 * Fires before an attachment is optimized.
				 *
				 * @param int $id Attachment ID.
				 */
				do_action( 'pixelkeep_before_optimize', $id );
			}

			$renders = $this->render_files( $plan, $state, $work_dir );
			if ( is_wp_error( $renders ) ) {
				$code = (string) $renders->get_error_code();
				if ( $dry_run ) {
					return new OptimizeResult( $id, OptimizeResult::FAILED, $code );
				}
				return $this->record_outcome( OptimizeResult::FAILED, $id, $code, $renders->get_error_message() );
			}

			if ( $dry_run ) {
				return $this->summarize_dry_run( $id, $renders );
			}

			$result = $this->commit( $plan, $state, $renders );

			/**
			 * Fires after an attachment was processed.
			 *
			 * @param int            $id     Attachment ID.
			 * @param OptimizeResult $result Outcome.
			 */
			do_action( 'pixelkeep_after_optimize', $id, $result );
			return $result;
		} catch ( Throwable $e ) {
			return $dry_run ? new OptimizeResult( $id, OptimizeResult::FAILED, 'internal_error' ) : $this->record_outcome( OptimizeResult::FAILED, $id, 'internal_error', $e->getMessage() );
		} finally {
			if ( null !== $work_dir ) {
				Paths::remove_work_dir( $work_dir );
			}
		}
	}

	/**
	 * Estimates savings by rendering a sample without writing anything.
	 *
	 * @param int[] $ids Attachment IDs to sample.
	 * @return array{sampled: int, bytes_before: int, bytes_after: int}
	 */
	public function estimate( array $ids ): array {
		$summary = array(
			'sampled'      => 0,
			'bytes_before' => 0,
			'bytes_after'  => 0,
		);
		foreach ( $ids as $id ) {
			$result = $this->optimize( (int) $id, array( 'dry_run' => true ) );
			if ( in_array( $result->status, array( OptimizeResult::OPTIMIZED, OptimizeResult::ALREADY_OPTIMAL ), true ) ) {
				++$summary['sampled'];
				$summary['bytes_before'] += $result->bytes_before;
				$summary['bytes_after']  += $result->bytes_after;
			}
		}
		return $summary;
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
		if ( 'attachment' !== get_post_type( $id ) ) {
			return new OptimizeResult( $id, OptimizeResult::SKIPPED, 'not_image' );
		}
		return $this->record_outcome( OptimizeResult::FAILED, $id, $code, $detail );
	}

	/**
	 * Works out what to do, or why nothing should be done.
	 *
	 * @param int $id Attachment ID.
	 * @phpstan-return Plan|OptimizeResult
	 * @return array<string, mixed>|OptimizeResult
	 */
	public function build_plan( int $id ): array|OptimizeResult {
		$skip = static fn( string $code ) => new OptimizeResult( $id, OptimizeResult::SKIPPED, $code );
		$fail = static fn( string $code ) => new OptimizeResult( $id, OptimizeResult::FAILED, $code );

		if ( ! $this->capabilities->has_engine() ) {
			return $skip( 'no_engine' );
		}
		if ( ! wp_attachment_is_image( $id ) ) {
			return $skip( 'not_image' );
		}

		$mime = (string) get_post_mime_type( $id );
		if ( ! in_array( $mime, LibraryScanner::SUPPORTED_MIMES, true ) ) {
			return $skip( 'unsupported_format' );
		}
		if ( 'image/gif' === $mime && $this->settings->flag( 'exclude_gif' ) ) {
			return $skip( 'gif_excluded' );
		}

		/**
		 * Filters whether an attachment should be optimized.
		 *
		 * @param bool $should Whether to optimize.
		 * @param int  $id     Attachment ID.
		 */
		if ( ! apply_filters( 'pixelkeep_should_optimize', true, $id ) ) {
			return $skip( 'filtered' );
		}

		$file = (string) get_attached_file( $id );
		if ( '' === $file || wp_is_stream( $file ) ) {
			return $skip( 'offloaded' );
		}
		if ( ! is_file( $file ) ) {
			return $this->is_offloaded( $id ) ? $skip( 'offloaded' ) : $fail( 'missing_file' );
		}
		if ( ! Paths::is_inside( $file ) ) {
			return $skip( 'outside_uploads' );
		}

		$meta = $this->attachment_meta( $id );
		$dir  = dirname( $file );

		$master = $file;
		if ( ! empty( $meta['original_image'] ) ) {
			$candidate = $dir . '/' . wp_basename( (string) $meta['original_image'] );
			if ( is_file( $candidate ) && Paths::is_inside( $candidate ) ) {
				$master = $candidate;
			}
		}

		if ( (int) filesize( $master ) > $this->settings->int( 'max_file_mb' ) * MB_IN_BYTES ) {
			return $skip( 'file_too_large' );
		}

		$info = ImageInfo::probe( $master );
		if ( null === $info ) {
			return $fail( 'corrupt_file' );
		}

		$engine = $this->engine_for( $mime );
		if ( null === $engine ) {
			return $skip( 'no_engine' );
		}
		if ( $info->is_animated() ) {
			if ( 'image/png' === $mime ) {
				return $skip( 'animated_png' );
			}
			if ( 'gd' === $engine ) {
				return $skip( 'animated_gd' );
			}
		}
		if ( 'gd' === $engine && 'image/png' === $mime && $info->bit_depth > 8 ) {
			return $skip( 'png_16bit_gd' );
		}

		$needed = (int) ceil( $info->width * $info->height * self::MEMORY_FACTOR * max( 1, $info->frames ) );
		if ( $needed > $this->available_memory() ) {
			return $skip( 'memory_limit' );
		}

		$state        = $this->state->get( $id );
		$known_master = $this->is_known_master( $state, $master, $info->bytes );
		$source       = $master;
		if ( $known_master && isset( $state['backup'] ) && is_array( $state['backup'] ) && $this->backups->record_is_for_master( $state['backup'], $master ) ) {
			$backup = $this->backups->absolute_path( $state['backup'] );
			if ( null !== $backup ) {
				$source = $backup;
			}
		}

		return array(
			'id'           => $id,
			'mime'         => $mime,
			'format'       => str_replace( 'image/', '', $mime ),
			'file'         => $file,
			'master'       => $master,
			'info'         => $info,
			'source'       => $source,
			'known_master' => $known_master,
			'meta'         => $meta,
			'files'        => $this->plan_files( $id, $file, $master, $info, $meta ),
		);
	}

	/**
	 * Lists each file to process and how to produce it.
	 *
	 * @param int                  $id     Attachment ID.
	 * @param string               $file   The attachment's main file.
	 * @param string               $master The master file.
	 * @param ImageInfo            $info   Master details.
	 * @param array<string, mixed> $meta   Attachment metadata.
	 * @phpstan-return array<int, PlanFile>
	 * @return array<int, array<string, mixed>>
	 */
	private function plan_files( int $id, string $file, string $master, ImageInfo $info, array $meta ): array {
		$upright = $this->upright_size( $master, $info );
		$files   = array();
		$box     = $this->resizer->target( $upright['width'], $upright['height'] );

		$files[] = array(
			'name'    => $master === $file ? self::NAME_FULL : self::NAME_ORIGINAL,
			'aliases' => array(),
			'path'    => $master,
			'role'    => self::ROLE_MASTER,
			'box'     => $box,
			'width'   => $box['width'] ?? $upright['width'],
			'height'  => $box['height'] ?? $upright['height'],
			'resizes' => null !== $box,
			'drop'    => false,
		);

		$full_width  = $box['width'] ?? $upright['width'];
		$full_height = $box['height'] ?? $upright['height'];

		if ( $master !== $file ) {
			$meta_width  = (int) ( $meta['width'] ?? $upright['width'] );
			$meta_height = (int) ( $meta['height'] ?? $upright['height'] );
			$full_box    = $this->resizer->target( $meta_width, $meta_height );
			$full_width  = $full_box['width'] ?? $meta_width;
			$full_height = $full_box['height'] ?? $meta_height;

			$files[] = array(
				'name'    => self::NAME_FULL,
				'aliases' => array(),
				'path'    => $file,
				'role'    => self::ROLE_FULL,
				'box'     => array(
					'width'  => $full_width,
					'height' => $full_height,
					'crop'   => false,
				),
				'width'   => $full_width,
				'height'  => $full_height,
				'resizes' => null !== $full_box,
				'drop'    => false,
			);
		}

		$sizes = is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array();
		/**
		 * Filters which sub-sizes are processed.
		 *
		 * @param string[] $names Sub-size names.
		 * @param int      $id    Attachment ID.
		 */
		$names      = (array) apply_filters( 'pixelkeep_sizes', array_keys( $sizes ), $id );
		$registered = wp_get_registered_image_subsizes();
		$by_path    = array();

		foreach ( $names as $name ) {
			$name = (string) $name;
			if ( ! isset( $sizes[ $name ]['file'] ) ) {
				continue;
			}
			$path = dirname( $file ) . '/' . wp_basename( (string) $sizes[ $name ]['file'] );
			if ( ! is_file( $path ) || ! Paths::is_inside( $path ) ) {
				continue;
			}
			if ( isset( $by_path[ $path ] ) ) {
				$files[ $by_path[ $path ] ]['aliases'][] = $name;
				continue;
			}

			$width  = (int) ( $sizes[ $name ]['width'] ?? 0 );
			$height = (int) ( $sizes[ $name ]['height'] ?? 0 );
			if ( 0 === $width || 0 === $height ) {
				continue;
			}

			$crop = $registered[ $name ]['crop'] ?? false;
			if ( ! isset( $registered[ $name ] ) ) {
				// The size is no longer registered, so infer the crop from its shape.
				$crop = abs( $width / $height - $upright['width'] / $upright['height'] ) > 0.01;
			}

			$by_path[ $path ] = count( $files );
			$files[]          = array(
				'name'    => $name,
				'aliases' => array(),
				'path'    => $path,
				'role'    => self::ROLE_SIZE,
				'box'     => array(
					'width'  => $width,
					'height' => $height,
					'crop'   => $crop,
				),
				'width'   => $width,
				'height'  => $height,
				'resizes' => false,
				'drop'    => null !== $box && ( $width > $full_width || $height > $full_height ),
			);
		}

		return $files;
	}

	/**
	 * Renders all files into the temp folder.
	 *
	 * @param array<string, mixed> $plan     The plan.
	 * @param array<string, mixed> $state    Attachment state.
	 * @param string               $work_dir Temp folder.
	 * @phpstan-param Plan $plan
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private function render_files( array $plan, array $state, string $work_dir ): array|WP_Error {
		/**
		 * Filters the time budget for one attachment.
		 *
		 * @param int $seconds Seconds.
		 * @param int $id      Attachment ID.
		 */
		$timeout  = (int) apply_filters( 'pixelkeep_job_timeout', $this->settings->int( 'timeout' ), $plan['id'] );
		$deadline = time() + $timeout;

		$mime       = $plan['mime'];
		$animated   = $plan['info']->is_animated();
		$strip_only = 'image/jpeg' === $mime && $this->settings->flag( 'jpeg_lossless' );

		// A lossy master that has no backup is already recompressed. Encoding it again would compound the loss.
		$keep_master = ! empty( $state['master_optimized'] ) && $plan['source'] === $plan['master'] && $plan['known_master'] && ! $this->is_lossless_format( $mime, $plan['source'] );

		$editor      = null;
		$srgb        = false;
		$smart       = null;
		$renders     = array();
		$strip_rules = $this->metadata_policy();

		foreach ( $plan['files'] as $index => $file ) {
			if ( $timeout <= 0 || time() > $deadline ) {
				return new WP_Error( 'timeout', 'Time budget used up.' );
			}

			$render = array(
				'file'     => $file,
				'temp'     => null,
				'bytes'    => (int) filesize( $file['path'] ),
				'width'    => 0,
				'height'   => 0,
				'method'   => '',
				'quality'  => null,
				'accepted' => false,
			);
			$before = $render['bytes'];

			if ( $file['drop'] || ( self::ROLE_MASTER === $file['role'] && $keep_master ) || ( $animated && self::ROLE_MASTER !== $file['role'] ) ) {
				$renders[] = $render;
				continue;
			}

			$temp = $work_dir . '/' . $index . '-' . wp_basename( $file['path'] );

			if ( $strip_only && ! $file['resizes'] ) {
				if ( ! copy( $file['path'], $temp ) ) {
					return new WP_Error( 'write_failed', 'Could not copy to temp folder.' );
				}
				$render['tools'] = $this->binaries->optimize_file( $temp, $mime );
				$policy          = array_merge(
					$strip_rules,
					array(
						'srgb'     => false,
						'oriented' => false,
					)
				);
				if ( ! $this->stripper->finalize( $temp, $file['path'], $policy ) ) {
					$renders[] = $render;
					continue;
				}
				$render['method'] = 'strip';
			} else {
				if ( null === $editor ) {
					$editor = wp_get_image_editor( $plan['source'], array( 'mime_type' => $mime ) );
					if ( is_wp_error( $editor ) ) {
						return new WP_Error( 'engine_error', $editor->get_error_message() );
					}
					if ( ! $editor instanceof OptimizingEditor ) {
						return new WP_Error( 'no_engine', 'No PixelKeep editor could open this file.' );
					}
					if ( ! $animated ) {
						$srgb  = $editor->normalize();
						$smart = $this->settings->flag( 'smart_quality' ) ? $this->quality->find( $editor, $mime, (float) $this->settings->get( 'smart_target' ), $this->configured_quality( $mime ) ) : null;
					}
				}

				$options = $this->encode_options( $plan, $file['name'], $smart );
				$size    = $animated
					? $editor->render_animated( $temp, $options )
					: $this->render_exact_size( $editor, $temp, $options, $file['box'], $file['width'], $file['height'] );

				if ( is_wp_error( $size ) ) {
					if ( self::ROLE_MASTER === $file['role'] ) {
						return new WP_Error( 'engine_error', $size->get_error_message() );
					}
					$this->log->write( 'warning', 'engine_error', $plan['id'], $file['name'] . ': ' . $size->get_error_message() );
					$renders[] = $render;
					continue;
				}

				if ( ! $animated ) {
					$render['tools'] = $this->binaries->optimize_file( $temp, $mime );
					$policy          = array_merge(
						$strip_rules,
						array(
							'srgb'     => $srgb,
							'oriented' => true,
						)
					);
					if ( ! $this->stripper->finalize( $temp, $plan['source'], $policy ) ) {
						$renders[] = $render;
						continue;
					}
				}

				$render['method']  = $editor->engine_name() . ( null !== $smart ? '+smart' : '' );
				$render['quality'] = $options->lossless ? null : $options->quality;
			}

			$output = ImageInfo::probe( $temp );
			if ( null === $output || ! $this->output_is_valid( $output, $plan['info'], $mime ) ) {
				$this->log->write( 'warning', 'engine_error', $plan['id'], $file['name'] . ': output failed verification' );
				$renders[] = $render;
				continue;
			}

			$after              = $output->bytes;
			$render['temp']     = $temp;
			$render['bytes']    = $after;
			$render['width']    = $output->width;
			$render['height']   = $output->height;
			$render['accepted'] = $this->should_keep( $before, $after, $file['resizes'] );
			if ( ! $render['accepted'] ) {
				$render['bytes'] = $before;
				if ( 'strip' === $render['method'] ) {
					// Only metadata changed. Below the savings threshold, it still has to go if it holds GPS.
					if ( $after <= $before && $this->stripper->has_gps( $file['path'] ) ) {
						$render['bytes']    = $after;
						$render['accepted'] = true;
					}
				} else {
					$render = $this->try_metadata_only( $render, $work_dir . '/' . $index . '-strip-' . wp_basename( $file['path'] ), $strip_rules );
				}
			}

			$renders[] = $render;
		}

		return $renders;
	}

	/**
	 * Removes metadata without touching pixels, for files a re-encode could not shrink.
	 *
	 * Keeping the current file must not keep its GPS, so any result that is not larger is
	 * accepted when location data would otherwise stay.
	 *
	 * @param array<string, mixed> $render Rejected render.
	 * @param string               $temp   Path for the stripped copy.
	 * @param array<string, bool>  $rules  Metadata settings.
	 * @return array<string, mixed>
	 */
	private function try_metadata_only( array $render, string $temp, array $rules ): array {
		$path = (string) $render['file']['path'];
		$mime = wp_get_image_mime( $path );
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) || ! copy( $path, $temp ) ) {
			return $render;
		}

		$policy = array_merge(
			$rules,
			array(
				'srgb'     => false,
				'oriented' => false,
			)
		);
		if ( ! $this->stripper->finalize( $temp, $path, $policy ) ) {
			return $render;
		}

		$output = ImageInfo::probe( $temp );
		$before = (int) filesize( $path );
		if ( null === $output || $output->mime !== $mime || $output->bytes > $before ) {
			return $render;
		}

		if ( $this->stripper->has_gps( $path ) || $this->should_keep( $before, $output->bytes, false ) ) {
			$render['temp']     = $temp;
			$render['bytes']    = $output->bytes;
			$render['width']    = $output->width;
			$render['height']   = $output->height;
			$render['method']   = 'strip';
			$render['quality']  = null;
			$render['accepted'] = true;
		}
		return $render;
	}

	/**
	 * Renders a size, falling back to a hard crop when rounding produces different dimensions.
	 *
	 * @param OptimizingEditor                                 $editor  Editor.
	 * @param string                                           $temp    Output path.
	 * @param EncodeOptions                                    $options Encoding parameters.
	 * @param array{width: int, height: int, crop: mixed}|null $box    Target box.
	 * @param int                                              $width   Expected width.
	 * @param int                                              $height  Expected height.
	 * @return array{width: int, height: int}|WP_Error
	 */
	private function render_exact_size( OptimizingEditor $editor, string $temp, EncodeOptions $options, ?array $box, int $width, int $height ): array|WP_Error {
		$size = $editor->render( $temp, $options, $box );
		if ( is_wp_error( $size ) || null === $box || ( $size['width'] === $width && $size['height'] === $height ) ) {
			return $size;
		}
		$box['crop'] = true;
		return $editor->render( $temp, $options, $box );
	}

	/**
	 * Applies the results: backup first, then swap files, then update records.
	 *
	 * @param array<string, mixed>             $plan    The plan.
	 * @param array<string, mixed>             $state   Attachment state.
	 * @param array<int, array<string, mixed>> $renders Rendered files.
	 * @phpstan-param Plan $plan
	 * @return OptimizeResult
	 */
	private function commit( array $plan, array $state, array $renders ): OptimizeResult {
		$id = $plan['id'];

		$has_changes = false;
		foreach ( $renders as $render ) {
			if ( $render['accepted'] || $render['file']['drop'] ) {
				$has_changes = true;
				break;
			}
		}

		$baseline = $plan['known_master'] && is_array( $state['baseline'] ?? null ) ? $state['baseline'] : array();
		foreach ( $renders as $render ) {
			$name = $render['file']['name'];
			if ( ! isset( $baseline[ $name ] ) ) {
				$current           = wp_getimagesize( $render['file']['path'] );
				$baseline[ $name ] = array(
					'bytes'  => (int) filesize( $render['file']['path'] ),
					'width'  => false === $current ? 0 : (int) $current[0],
					'height' => false === $current ? 0 : (int) $current[1],
				);
			}
		}

		$backup = $plan['known_master'] && is_array( $state['backup'] ?? null ) ? $state['backup'] : null;
		if ( ! $plan['known_master'] ) {
			unset( $state['master_optimized'] );
		}

		if ( $has_changes && $this->settings->flag( 'backup' ) ) {
			$master_render = $renders[0];
			$record        = $this->backups->ensure( $id, $plan['master'], (string) $master_render['method'], $master_render['quality'], $plan['known_master'] );
			if ( is_wp_error( $record ) ) {
				return $this->record_outcome( OptimizeResult::FAILED, $id, (string) $record->get_error_code(), $record->get_error_message() );
			}
			$backup = $record;
		}

		$master_bytes = (int) filesize( $plan['master'] );
		$final_master = $renders[0]['accepted'] ? (int) $renders[0]['bytes'] : $master_bytes;

		// The journal lets a crash mid-commit be told apart from someone replacing the file.
		$state['master']       = Paths::relative( $plan['master'] );
		$state['master_bytes'] = $master_bytes;
		$state['baseline']     = $baseline;
		$state['committing']   = array( 'master_bytes' => $final_master );
		if ( null !== $backup ) {
			$state['backup'] = $backup;
		} else {
			unset( $state['backup'] );
		}
		unset( $state['status'] );
		update_post_meta( $id, AttachmentState::META_STATE, $state );

		$meta = $plan['meta'];
		foreach ( $renders as $render ) {
			$file = $render['file'];

			if ( $file['drop'] ) {
				$still_used = false;
				foreach ( $renders as $other ) {
					if ( $other['file']['path'] === $file['path'] && ! $other['file']['drop'] ) {
						$still_used = true;
					}
				}
				if ( ! $still_used && Paths::is_inside( $file['path'] ) ) {
					wp_delete_file( $file['path'] );
				}
				foreach ( array_merge( array( $file['name'] ), $file['aliases'] ) as $name ) {
					unset( $meta['sizes'][ $name ] );
				}
				continue;
			}

			if ( $render['accepted'] && ! Paths::replace_file( $render['temp'], $file['path'] ) ) {
				return $this->record_outcome( OptimizeResult::FAILED, $id, 'write_failed', 'Could not replace ' . wp_basename( $file['path'] ) );
			}
		}

		clearstatcache();
		$rows          = array();
		$any_optimized = false;
		$bytes_before  = 0;
		$bytes_after   = 0;
		foreach ( $renders as $index => $render ) {
			$file = $render['file'];
			if ( $file['drop'] ) {
				continue;
			}

			$now_bytes = (int) filesize( $file['path'] );
			$dims      = wp_getimagesize( $file['path'] );
			$width     = false === $dims ? (int) $render['width'] : (int) $dims[0];
			$height    = false === $dims ? (int) $render['height'] : (int) $dims[1];

			foreach ( array_merge( array( $file['name'] ), $file['aliases'] ) as $alias_index => $name ) {
				$before = $baseline[ $name ] ?? $baseline[ $file['name'] ];
				$status = $now_bytes < (int) $before['bytes'] ? OptimizeResult::OPTIMIZED : OptimizeResult::ALREADY_OPTIMAL;
				if ( OptimizeResult::OPTIMIZED === $status ) {
					$any_optimized = true;
				}
				if ( 0 === $alias_index ) {
					$bytes_before += (int) $before['bytes'];
					$bytes_after  += $now_bytes;
				}

				$rows[] = array(
					'size_name'    => $name,
					'format'       => $plan['format'],
					'bytes_before' => (int) $before['bytes'],
					'bytes_after'  => $now_bytes,
					'w_before'     => (int) $before['width'],
					'h_before'     => (int) $before['height'],
					'w_after'      => $width,
					'h_after'      => $height,
					'method'       => $this->row_method( $render, $state, $name ),
					'quality'      => $this->row_quality( $render, $state, $name ),
					'status'       => $status,
					'error_code'   => '',
					'backup_path'  => 0 === $index && null !== $backup ? (string) $backup['path'] : '',
					'checksum'     => (string) hash_file( 'sha256', $file['path'] ),
				);

				if ( self::ROLE_SIZE === $file['role'] && isset( $meta['sizes'][ $name ] ) ) {
					$meta['sizes'][ $name ]['filesize'] = $now_bytes;
					$meta['sizes'][ $name ]['width']    = $width;
					$meta['sizes'][ $name ]['height']   = $height;
				}
			}

			if ( $file['path'] === $plan['file'] ) {
				$meta['filesize'] = $now_bytes;
				$meta['width']    = $width;
				$meta['height']   = $height;
			}
		}

		$this->stats->apply( $this->items->replace( $id, $rows ) );
		wp_update_attachment_metadata( $id, $meta );

		$lossy_master = $renders[0]['accepted'] && ! $this->is_lossless_format( $plan['mime'], $plan['source'] ) && 'strip' !== $renders[0]['method'];

		$status                 = $any_optimized ? OptimizeResult::OPTIMIZED : OptimizeResult::ALREADY_OPTIMAL;
		$state['status']        = $status;
		$state['error_code']    = '';
		$state['master_bytes']  = (int) filesize( $plan['master'] );
		$state['settings_hash'] = $this->settings->output_hash();
		$state['updated_at']    = current_time( 'mysql', true );
		$state['methods']       = $this->collect_methods( $rows );
		$state['fingerprint']   = $this->fingerprint( $plan['files'] );
		if ( $lossy_master ) {
			$state['master_optimized'] = true;
		}
		unset( $state['committing'] );
		$this->state->save( $id, $state );

		$this->log->write( 'info', $status, $id, sprintf( '%d to %d bytes', $bytes_before, $bytes_after ) );

		return new OptimizeResult( $id, $status, '', $bytes_before, $bytes_after );
	}

	/**
	 * Reports what a dry run would do.
	 *
	 * @param int                              $id      Attachment ID.
	 * @param array<int, array<string, mixed>> $renders Rendered files.
	 * @return OptimizeResult
	 */
	private function summarize_dry_run( int $id, array $renders ): OptimizeResult {
		$before = 0;
		$after  = 0;
		$any    = false;
		foreach ( $renders as $render ) {
			$current = (int) filesize( $render['file']['path'] );
			$before += $current;
			$after  += $render['accepted'] ? (int) $render['bytes'] : ( $render['file']['drop'] ? 0 : $current );
			$any     = $any || $render['accepted'] || $render['file']['drop'];
		}
		return new OptimizeResult( $id, $any ? OptimizeResult::OPTIMIZED : OptimizeResult::ALREADY_OPTIMAL, '', $before, $after );
	}

	/**
	 * Stores a skip or failure.
	 *
	 * An image that was optimized earlier keeps its records, since its files are still good.
	 *
	 * @param string $status OptimizeResult status.
	 * @param int    $id     Attachment ID.
	 * @param string $code   Error or skip code.
	 * @param string $detail Technical detail for the debug log.
	 * @return OptimizeResult
	 */
	private function record_outcome( string $status, int $id, string $code, string $detail = '' ): OptimizeResult {
		$this->log->write( OptimizeResult::FAILED === $status ? 'error' : 'info', $code, $id, $detail );

		$state    = $this->state->get( $id );
		$previous = $state['status'] ?? '';
		if ( in_array( $previous, array( OptimizeResult::OPTIMIZED, OptimizeResult::ALREADY_OPTIMAL, OptimizeResult::RESTORED ), true ) ) {
			$this->state->set_status( $id, (string) $previous );
			$totals = $this->items->attachment_totals( $id );
			return new OptimizeResult( $id, $status, $code, $totals['before'], $totals['after'] );
		}

		$file  = (string) get_attached_file( $id );
		$bytes = '' !== $file && is_file( $file ) ? (int) filesize( $file ) : 0;
		$meta  = $this->attachment_meta( $id );
		$width = (int) ( $meta['width'] ?? 0 );
		$high  = (int) ( $meta['height'] ?? 0 );

		$this->stats->apply(
			$this->items->replace(
				$id,
				array(
					array(
						'size_name'    => self::NAME_FULL,
						'format'       => str_replace( 'image/', '', (string) get_post_mime_type( $id ) ),
						'bytes_before' => $bytes,
						'bytes_after'  => $bytes,
						'w_before'     => $width,
						'h_before'     => $high,
						'w_after'      => $width,
						'h_after'      => $high,
						'method'       => '',
						'quality'      => null,
						'status'       => $status,
						'error_code'   => $code,
						'backup_path'  => '',
						'checksum'     => '',
					),
				)
			)
		);

		$state['status']     = $status;
		$state['error_code'] = $code;
		$state['updated_at'] = current_time( 'mysql', true );
		$this->state->save( $id, $state );

		return new OptimizeResult( $id, $status, $code, $bytes, $bytes );
	}

	/**
	 * Whether this attachment is already done and must not be touched.
	 *
	 * A forced run with unchanged settings is also a no-op, so re-optimizing never changes bytes.
	 *
	 * @param array<string, mixed> $state Attachment state.
	 * @param array<string, mixed> $plan  The plan.
	 * @param bool                 $force Whether a re-optimization was requested.
	 * @phpstan-param Plan $plan
	 * @return bool
	 */
	private function is_settled( array $state, array $plan, bool $force ): bool {
		if ( ! in_array( $state['status'] ?? '', array( OptimizeResult::OPTIMIZED, OptimizeResult::ALREADY_OPTIMAL ), true ) ) {
			return false;
		}
		if ( ( $state['fingerprint'] ?? '' ) !== $this->fingerprint( $plan['files'] ) ) {
			return false;
		}
		return ! $force || ( $state['settings_hash'] ?? '' ) === $this->settings->output_hash();
	}

	/**
	 * Whether the master on disk is the one recorded earlier.
	 *
	 * @param array<string, mixed> $state  Attachment state.
	 * @param string               $master Master path.
	 * @param int                  $bytes  Master size.
	 * @return bool
	 */
	private function is_known_master( array $state, string $master, int $bytes ): bool {
		if ( ( $state['master'] ?? '' ) !== Paths::relative( $master ) ) {
			return false;
		}
		return (int) ( $state['master_bytes'] ?? -1 ) === $bytes || (int) ( $state['committing']['master_bytes'] ?? -1 ) === $bytes;
	}

	/**
	 * Fingerprints the files by name and size.
	 *
	 * @param array<int, array<string, mixed>> $files Planned files.
	 * @return string
	 */
	public function fingerprint( array $files ): string {
		clearstatcache();
		$parts = array();
		foreach ( $files as $file ) {
			if ( is_file( $file['path'] ) ) {
				$parts[ (string) $file['name'] ] = wp_basename( (string) $file['path'] ) . ':' . (int) filesize( (string) $file['path'] );
			}
		}
		return sha1( (string) wp_json_encode( $parts ) );
	}

	/**
	 * Builds encoding options for a file.
	 *
	 * @param array<string, mixed> $plan  The plan.
	 * @param string               $name  Size name.
	 * @param int|null             $smart Smart quality, when one was found.
	 * @phpstan-param Plan $plan
	 * @return EncodeOptions
	 */
	private function encode_options( array $plan, string $name, ?int $smart ): EncodeOptions {
		$mime = $plan['mime'];
		if ( in_array( $mime, array( 'image/png', 'image/gif' ), true ) ) {
			return new EncodeOptions( $mime, 100, true );
		}

		$lossless = 'image/webp' === $mime && $this->is_lossless_format( $mime, $plan['source'] );
		$quality  = $smart ?? $this->configured_quality( $mime );

		/**
		 * Filters the encoding quality for one file.
		 *
		 * @param int    $quality Quality, 1–100.
		 * @param string $mime    Output MIME type.
		 * @param int    $id      Attachment ID.
		 * @param string $name    Size name.
		 */
		$quality = (int) apply_filters( 'pixelkeep_quality', $quality, $mime, $plan['id'], $name );

		return new EncodeOptions( $mime, max( 1, min( 100, $quality ) ), $lossless );
	}

	/**
	 * Returns the configured quality for a format.
	 *
	 * @param string $mime MIME type.
	 * @return int
	 */
	private function configured_quality( string $mime ): int {
		return 'image/webp' === $mime ? $this->settings->int( 'webp_quality' ) : $this->settings->int( 'jpeg_quality' );
	}

	/**
	 * Whether a format is encoded without loss.
	 *
	 * @param string $mime   MIME type.
	 * @param string $source Source path, used to spot lossless WebP files.
	 * @return bool
	 */
	private function is_lossless_format( string $mime, string $source ): bool {
		if ( 'image/png' === $mime ) {
			return ! $this->binaries->lossy_png_active();
		}
		if ( 'image/gif' === $mime ) {
			return true;
		}
		if ( 'image/webp' === $mime ) {
			if ( $this->settings->flag( 'webp_lossless' ) ) {
				return true;
			}
			$info = wp_get_webp_info( $source );
			return 'lossless' === $info['type'];
		}
		return false;
	}

	/**
	 * Metadata settings shared by all files.
	 *
	 * @return array<string, bool>
	 */
	private function metadata_policy(): array {
		return array(
			'strip'          => $this->settings->flag( 'strip_metadata' ),
			'keep_copyright' => $this->settings->flag( 'keep_copyright' ),
			'keep_icc'       => $this->settings->flag( 'keep_icc' ),
		);
	}

	/**
	 * Whether a render should replace the current file.
	 *
	 * @param int  $before  Current size.
	 * @param int  $after   New size.
	 * @param bool $resized Whether dimensions changed, which justifies any size reduction.
	 * @return bool
	 */
	private function should_keep( int $before, int $after, bool $resized ): bool {
		if ( $after >= $before ) {
			return false;
		}
		return $resized || ( $before - $after ) >= $before * $this->settings->int( 'min_savings' ) / 100;
	}

	/**
	 * Checks a render before it can replace anything.
	 *
	 * @param ImageInfo $output Rendered file.
	 * @param ImageInfo $source Master details.
	 * @param string    $mime   Expected MIME type.
	 * @return bool
	 */
	private function output_is_valid( ImageInfo $output, ImageInfo $source, string $mime ): bool {
		if ( $output->mime !== $mime ) {
			return false;
		}
		if ( $source->has_alpha && in_array( $mime, array( 'image/png', 'image/webp' ), true ) && ! $output->has_alpha ) {
			return false;
		}
		return ! $source->is_animated() || $output->frames === $source->frames;
	}

	/**
	 * Returns a master's size as displayed, swapping sides for rotated EXIF orientations.
	 *
	 * @param string    $master Master path.
	 * @param ImageInfo $info   Master details.
	 * @return array{width: int, height: int}
	 */
	private function upright_size( string $master, ImageInfo $info ): array {
		$sideways = 'image/jpeg' === $info->mime && $this->stripper->orientation( $master ) >= 5;
		return array(
			'width'  => $sideways ? $info->height : $info->width,
			'height' => $sideways ? $info->width : $info->height,
		);
	}

	/**
	 * Picks the engine that will open a format, matching the order the editors are registered in.
	 *
	 * @param string $mime MIME type.
	 * @return string|null `imagick`, `gd`, or null when neither can.
	 */
	private function engine_for( string $mime ): ?string {
		$format = str_replace( 'image/', '', $mime );
		$choice = (string) $this->settings->get( 'engine' );
		if ( 'gd' !== $choice && $this->capabilities->can_encode( 'imagick', $format ) ) {
			return 'imagick';
		}
		if ( 'imagick' !== $choice && $this->capabilities->can_encode( 'gd', $format ) ) {
			return 'gd';
		}
		return null;
	}

	/**
	 * Returns the memory PHP can still use, after raising the limit as WordPress does for images.
	 *
	 * @return int
	 */
	private function available_memory(): int {
		wp_raise_memory_limit( 'image' );
		$limit     = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$available = $limit < 0 ? PHP_INT_MAX : $limit - memory_get_usage( true );

		/**
		 * Filters the memory considered available for processing one image.
		 *
		 * @param int $available Bytes.
		 */
		return (int) apply_filters( 'pixelkeep_available_memory', $available );
	}

	/**
	 * Returns an attachment's metadata, which may be missing keys or absent altogether.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>
	 */
	private function attachment_meta( int $id ): array {
		$meta = wp_get_attachment_metadata( $id );
		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * Detects media moved off this server by an offload plugin.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	private function is_offloaded( int $id ): bool {
		$url = wp_get_attachment_url( $id );
		if ( false === $url ) {
			return false;
		}
		$uploads = wp_upload_dir( null, false );
		return wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( (string) $uploads['baseurl'], PHP_URL_HOST );
	}

	/**
	 * Returns the method to record: this run's, or the earlier run's when the file was left alone.
	 *
	 * @param array<string, mixed> $render Render result.
	 * @param array<string, mixed> $state  Attachment state.
	 * @param string               $name   Size name.
	 * @return string
	 */
	private function row_method( array $render, array $state, string $name ): string {
		if ( $render['accepted'] ) {
			$tools = (array) ( $render['tools'] ?? array() );
			return (string) $render['method'] . ( array() === $tools ? '' : '+' . implode( '+', $tools ) );
		}
		return (string) ( $state['methods'][ $name ]['method'] ?? '' );
	}

	/**
	 * Returns the quality to record: this run's, or the earlier run's when the file was left alone.
	 *
	 * @param array<string, mixed> $render Render result.
	 * @param array<string, mixed> $state  Attachment state.
	 * @param string               $name   Size name.
	 * @return int|null
	 */
	private function row_quality( array $render, array $state, string $name ): ?int {
		if ( $render['accepted'] ) {
			return null === $render['quality'] ? null : (int) $render['quality'];
		}
		$quality = $state['methods'][ $name ]['quality'] ?? null;
		return null === $quality ? null : (int) $quality;
	}

	/**
	 * Remembers each file's method and quality for later runs.
	 *
	 * @param array<int, array<string, mixed>> $rows Records.
	 * @return array<string, array{method: string, quality: int|null}>
	 */
	private function collect_methods( array $rows ): array {
		$methods = array();
		foreach ( $rows as $row ) {
			$methods[ (string) $row['size_name'] ] = array(
				'method'  => (string) $row['method'],
				'quality' => $row['quality'],
			);
		}
		return $methods;
	}
}
