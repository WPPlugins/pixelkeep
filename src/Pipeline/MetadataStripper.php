<?php
/**
 * Byte-level metadata handling for JPEG, PNG and WebP.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Pipeline;

use PixelKeep\Engine\IccProfile;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites container metadata without touching compressed pixel data.
 *
 * The engines always write metadata-free files. This class then adds back exactly
 * what the settings allow, so the result does not depend on which engine ran.
 * GPS never survives: it is left out of rebuilt EXIF and scrubbed from kept EXIF.
 */
final class MetadataStripper {

	private const TAG_ORIENTATION = 0x0112;
	private const TAG_ARTIST      = 0x013B;
	private const TAG_COPYRIGHT   = 0x8298;
	private const TAG_GPS_IFD     = 0x8825;

	private const EXIF_PREFIX = "Exif\0\0";
	private const XMP_PREFIX  = "http://ns.adobe.com/xap/1.0/\0";
	private const ICC_PREFIX  = "ICC_PROFILE\0";

	/**
	 * Applies the metadata policy to a finished output file.
	 *
	 * @param string              $output Output file, rewritten in place.
	 * @param string              $source File the metadata comes from.
	 * @param array<string, bool> $policy Keys: strip, keep_copyright, keep_icc, srgb, oriented.
	 * @return bool Whether the file was processed without error.
	 */
	public function finalize( string $output, string $source, array $policy ): bool {
		$bytes = file_get_contents( $output );
		if ( false === $bytes ) {
			return false;
		}

		$kept = $this->decide_kept_metadata( $this->read_metadata( $source ), $policy );

		if ( str_starts_with( $bytes, "\xFF\xD8" ) ) {
			$rebuilt = $this->rebuild_jpeg( $bytes, $kept );
		} elseif ( str_starts_with( $bytes, "\x89PNG" ) ) {
			$rebuilt = $this->rebuild_png( $bytes, $kept );
		} elseif ( str_starts_with( $bytes, 'RIFF' ) && 'WEBP' === substr( $bytes, 8, 4 ) ) {
			$rebuilt = $this->rebuild_webp( $bytes, $kept, $output );
		} else {
			return true;
		}

		if ( null === $rebuilt ) {
			return false;
		}
		return $rebuilt === $bytes || false !== file_put_contents( $output, $rebuilt );
	}

	/**
	 * Removes GPS data from a file in place, leaving all other metadata alone.
	 *
	 * @param string $path File to scrub.
	 * @return void
	 */
	public function scrub_gps_file( string $path ): void {
		if ( ! is_file( $path ) ) {
			return;
		}
		$bytes = file_get_contents( $path );
		if ( false === $bytes ) {
			return;
		}

		$metadata = $this->read_metadata_from_bytes( $bytes );
		if ( ! $this->metadata_has_gps( $metadata ) ) {
			return;
		}

		$kept = array(
			'icc'  => $metadata['icc'],
			'tiff' => null === $metadata['tiff'] ? null : $this->scrub_tiff( $metadata['tiff'], false ),
			'xmp'  => $this->clean_xmp( $metadata['xmp'] ),
			'iptc' => $metadata['iptc'],
			'text' => $metadata['text'],
		);

		if ( str_starts_with( $bytes, "\xFF\xD8" ) ) {
			$rebuilt = $this->rebuild_jpeg( $bytes, $kept );
		} elseif ( str_starts_with( $bytes, "\x89PNG" ) ) {
			$rebuilt = $this->rebuild_png( $bytes, $kept );
		} elseif ( str_starts_with( $bytes, 'RIFF' ) ) {
			$rebuilt = $this->rebuild_webp( $bytes, $kept, $path );
		} else {
			return;
		}

		if ( null !== $rebuilt && $rebuilt !== $bytes ) {
			file_put_contents( $path, $rebuilt );
		}
	}

	/**
	 * Whether a file's colors depend on a profile other than sRGB.
	 *
	 * @param string $path Image file.
	 * @return bool
	 */
	public function has_wide_gamut_profile( string $path ): bool {
		$icc = $this->read_metadata( $path )['icc'];
		return null !== $icc && ! IccProfile::is_srgb( $icc );
	}

	/**
	 * Whether a file holds location data, or EXIF that cannot be proven free of it.
	 *
	 * @param string $path Image file.
	 * @return bool
	 */
	public function has_gps( string $path ): bool {
		return $this->metadata_has_gps( $this->read_metadata( $path ) );
	}

	/**
	 * Reads a file's EXIF orientation without depending on the exif extension.
	 *
	 * @param string $path Image file.
	 * @return int 1–8; 1 when absent.
	 */
	public function orientation( string $path ): int {
		$tiff = $this->read_metadata( $path )['tiff'];
		if ( null === $tiff ) {
			return 1;
		}
		$value = $this->read_tiff_tags( $tiff )[ self::TAG_ORIENTATION ] ?? 1;
		return is_int( $value ) && $value >= 1 && $value <= 8 ? $value : 1;
	}

	/**
	 * Works out what the output should carry.
	 *
	 * @param array<string, mixed> $metadata Source metadata.
	 * @param array<string, bool>  $policy   Policy flags.
	 * @return array<string, mixed>
	 */
	private function decide_kept_metadata( array $metadata, array $policy ): array {
		$strip = ! empty( $policy['strip'] );

		$source_icc = $metadata['icc'];
		$is_srgb    = null === $source_icc || IccProfile::is_srgb( (string) $source_icc );
		$wants_icc  = ! empty( $policy['keep_icc'] ) || ! $strip;
		if ( ! $is_srgb && empty( $policy['srgb'] ) ) {
			// The pixels are still in the source's color space, so dropping its profile would shift colors.
			$icc = $source_icc;
		} elseif ( $wants_icc ) {
			$icc = $is_srgb ? $source_icc : IccProfile::srgb();
		} else {
			$icc = null;
		}

		if ( $strip ) {
			return array(
				'icc'  => $icc,
				'tiff' => $this->build_minimal_tiff( $metadata, $policy ),
				'xmp'  => null,
				'iptc' => null,
				'text' => $this->copyright_text_chunks( $metadata, $policy ),
			);
		}

		return array(
			'icc'  => $icc,
			'tiff' => null === $metadata['tiff'] ? null : $this->scrub_tiff( (string) $metadata['tiff'], ! empty( $policy['oriented'] ) ),
			'xmp'  => $this->clean_xmp( $metadata['xmp'] ),
			'iptc' => $metadata['iptc'],
			'text' => $metadata['text'],
		);
	}

	/**
	 * Builds EXIF holding only what stripping must preserve.
	 *
	 * @param array<string, mixed> $metadata Source metadata.
	 * @param array<string, bool>  $policy   Policy flags.
	 * @return string|null TIFF bytes, or null when nothing needs keeping.
	 */
	private function build_minimal_tiff( array $metadata, array $policy ): ?string {
		$tags   = array();
		$source = null === $metadata['tiff'] ? array() : $this->read_tiff_tags( (string) $metadata['tiff'] );

		$orientation = $source[ self::TAG_ORIENTATION ] ?? 1;
		if ( empty( $policy['oriented'] ) && is_int( $orientation ) && $orientation > 1 && $orientation <= 8 ) {
			$tags[ self::TAG_ORIENTATION ] = $orientation;
		}

		if ( ! empty( $policy['keep_copyright'] ) ) {
			$artist    = $source[ self::TAG_ARTIST ] ?? ( $metadata['iptc_artist'] ?? null );
			$copyright = $source[ self::TAG_COPYRIGHT ] ?? ( $metadata['iptc_copyright'] ?? null );
			if ( is_string( $artist ) && '' !== $artist ) {
				$tags[ self::TAG_ARTIST ] = $artist;
			}
			if ( is_string( $copyright ) && '' !== $copyright ) {
				$tags[ self::TAG_COPYRIGHT ] = $copyright;
			}
		}

		return array() === $tags ? null : $this->build_tiff( $tags );
	}

	/**
	 * Builds PNG text chunks for kept copyright fields.
	 *
	 * @param array<string, mixed> $metadata Source metadata.
	 * @param array<string, bool>  $policy   Policy flags.
	 * @return array<int, array{type: string, data: string}>
	 */
	private function copyright_text_chunks( array $metadata, array $policy ): array {
		if ( empty( $policy['keep_copyright'] ) ) {
			return array();
		}
		$chunks = array();
		foreach ( $metadata['text'] as $chunk ) {
			if ( 'tEXt' !== $chunk['type'] ) {
				continue;
			}
			$keyword = strstr( $chunk['data'], "\0", true );
			if ( 'Copyright' === $keyword || 'Author' === $keyword ) {
				$chunks[] = $chunk;
			}
		}
		return $chunks;
	}

	/**
	 * Removes an XMP packet that mentions GPS. Editing XMP safely needs a full parser.
	 *
	 * @param mixed $xmp XMP packet or null.
	 * @return string|null
	 */
	private function clean_xmp( mixed $xmp ): ?string {
		if ( ! is_string( $xmp ) || false !== stripos( $xmp, 'GPS' ) ) {
			return null;
		}
		return $xmp;
	}

	/**
	 * Whether metadata holds location data.
	 *
	 * @param array{tiff: ?string, xmp: ?string} $metadata Parsed metadata.
	 * @return bool
	 */
	private function metadata_has_gps( array $metadata ): bool {
		if ( is_string( $metadata['xmp'] ) && false !== stripos( $metadata['xmp'], 'GPS' ) ) {
			return true;
		}
		return null !== $metadata['tiff'] && $this->tiff_has_gps( $metadata['tiff'] );
	}

	/**
	 * Reads a file's metadata.
	 *
	 * @param string $path File path.
	 * @return array{icc: ?string, tiff: ?string, xmp: ?string, iptc: ?string, text: array<int, array{type: string, data: string}>, iptc_artist?: string, iptc_copyright?: string}
	 */
	private function read_metadata( string $path ): array {
		$bytes = is_file( $path ) ? file_get_contents( $path ) : false;
		return $this->read_metadata_from_bytes( false === $bytes ? '' : $bytes );
	}

	/**
	 * Reads metadata from file contents.
	 *
	 * @param string $bytes File contents.
	 * @return array{icc: ?string, tiff: ?string, xmp: ?string, iptc: ?string, text: array<int, array{type: string, data: string}>, iptc_artist?: string, iptc_copyright?: string}
	 */
	private function read_metadata_from_bytes( string $bytes ): array {
		$metadata = array(
			'icc'  => null,
			'tiff' => null,
			'xmp'  => null,
			'iptc' => null,
			'text' => array(),
		);

		if ( str_starts_with( $bytes, "\xFF\xD8" ) ) {
			return $this->read_jpeg_metadata( $bytes, $metadata );
		}
		if ( str_starts_with( $bytes, "\x89PNG" ) ) {
			return $this->read_png_metadata( $bytes, $metadata );
		}
		if ( str_starts_with( $bytes, 'RIFF' ) && 'WEBP' === substr( $bytes, 8, 4 ) ) {
			return $this->read_webp_metadata( $bytes, $metadata );
		}
		return $metadata;
	}

	/**
	 * Collects JPEG metadata segments.
	 *
	 * @param string $bytes    File contents.
	 * @param array  $metadata Empty metadata structure.
	 * @phpstan-param array{icc: ?string, tiff: ?string, xmp: ?string, iptc: ?string, text: array<int, array{type: string, data: string}>} $metadata
	 * @return array{icc: ?string, tiff: ?string, xmp: ?string, iptc: ?string, text: array<int, array{type: string, data: string}>, iptc_artist?: string, iptc_copyright?: string}
	 */
	private function read_jpeg_metadata( string $bytes, array $metadata ): array {
		$split = $this->split_jpeg( $bytes );
		if ( null === $split ) {
			return $metadata;
		}

		$icc_parts = array();
		foreach ( $split['segments'] as $segment ) {
			list( $marker, $payload ) = $segment;
			if ( 0xE1 === $marker && str_starts_with( $payload, self::EXIF_PREFIX ) && null === $metadata['tiff'] ) {
				$metadata['tiff'] = substr( $payload, strlen( self::EXIF_PREFIX ) );
			} elseif ( 0xE1 === $marker && str_starts_with( $payload, self::XMP_PREFIX ) ) {
				$metadata['xmp'] = substr( $payload, strlen( self::XMP_PREFIX ) );
			} elseif ( 0xE2 === $marker && str_starts_with( $payload, self::ICC_PREFIX ) && strlen( $payload ) > 14 ) {
				$icc_parts[ ord( $payload[12] ) ] = substr( $payload, 14 );
			} elseif ( 0xED === $marker && str_starts_with( $payload, 'Photoshop 3.0' ) ) {
				$metadata['iptc'] = $payload;
				$iptc             = function_exists( 'iptcparse' ) ? iptcparse( $payload ) : false;
				if ( is_array( $iptc ) ) {
					if ( ! empty( $iptc['2#080'][0] ) ) {
						$metadata['iptc_artist'] = (string) $iptc['2#080'][0];
					}
					if ( ! empty( $iptc['2#116'][0] ) ) {
						$metadata['iptc_copyright'] = (string) $iptc['2#116'][0];
					}
				}
			}
		}

		if ( array() !== $icc_parts ) {
			ksort( $icc_parts );
			$metadata['icc'] = implode( '', $icc_parts );
		}
		return $metadata;
	}

	/**
	 * Splits a JPEG into header segments and everything from SOS onward.
	 *
	 * @param string $bytes File contents.
	 * @return array{segments: array<int, array{0: int, 1: string}>, rest: string}|null
	 */
	private function split_jpeg( string $bytes ): ?array {
		$length   = strlen( $bytes );
		$position = 2;
		$segments = array();

		while ( $position + 4 <= $length ) {
			if ( "\xFF" !== $bytes[ $position ] ) {
				return null;
			}
			while ( $position + 1 < $length && "\xFF" === $bytes[ $position + 1 ] ) {
				++$position;
			}
			$marker = ord( $bytes[ $position + 1 ] );
			if ( 0xDA === $marker ) {
				return array(
					'segments' => $segments,
					'rest'     => substr( $bytes, $position ),
				);
			}
			$size = $this->read_int( 'n', substr( $bytes, $position + 2, 2 ) );
			$end  = $position + 2 + $size;
			if ( $size < 2 || $end > $length ) {
				return null;
			}
			$segments[] = array( $marker, substr( $bytes, $position + 4, $size - 2 ) );
			$position   = $end;
		}
		return null;
	}

	/**
	 * Rebuilds a JPEG with only the given metadata.
	 *
	 * @param string               $bytes File contents.
	 * @param array<string, mixed> $kept  Metadata to write.
	 * @return string|null
	 */
	private function rebuild_jpeg( string $bytes, array $kept ): ?string {
		$split = $this->split_jpeg( $bytes );
		if ( null === $split ) {
			return null;
		}

		$jfif = '';
		$body = '';
		foreach ( $split['segments'] as $segment ) {
			list( $marker, $payload ) = $segment;
			// APP14 (Adobe) stays because it tells decoders how to read the color channels.
			$is_metadata = ( $marker >= 0xE1 && $marker <= 0xEF && 0xEE !== $marker ) || 0xFE === $marker;
			if ( $is_metadata ) {
				continue;
			}
			if ( 0xE0 === $marker && '' === $jfif ) {
				$jfif = $this->jpeg_segment( $marker, $payload );
				continue;
			}
			$body .= $this->jpeg_segment( $marker, $payload );
		}

		$metadata = '';
		if ( is_string( $kept['tiff'] ) ) {
			$metadata .= $this->jpeg_segment( 0xE1, self::EXIF_PREFIX . $kept['tiff'] );
		}
		if ( is_string( $kept['xmp'] ) && strlen( $kept['xmp'] ) < 65000 ) {
			$metadata .= $this->jpeg_segment( 0xE1, self::XMP_PREFIX . $kept['xmp'] );
		}
		if ( is_string( $kept['icc'] ) ) {
			$parts = str_split( $kept['icc'], 65519 );
			foreach ( $parts as $index => $part ) {
				$metadata .= $this->jpeg_segment( 0xE2, self::ICC_PREFIX . chr( $index + 1 ) . chr( count( $parts ) ) . $part );
			}
		}
		if ( is_string( $kept['iptc'] ) ) {
			$metadata .= $this->jpeg_segment( 0xED, $kept['iptc'] );
		}

		return "\xFF\xD8" . $jfif . $metadata . $body . $split['rest'];
	}

	/**
	 * Encodes one JPEG segment.
	 *
	 * @param int    $marker  Marker byte.
	 * @param string $payload Segment contents.
	 * @return string
	 */
	private function jpeg_segment( int $marker, string $payload ): string {
		return "\xFF" . chr( $marker ) . pack( 'n', strlen( $payload ) + 2 ) . $payload;
	}

	/**
	 * Collects PNG metadata chunks.
	 *
	 * @param string $bytes    File contents.
	 * @param array  $metadata Empty metadata structure.
	 * @phpstan-param array{icc: ?string, tiff: ?string, xmp: ?string, iptc: ?string, text: array<int, array{type: string, data: string}>} $metadata
	 * @return array{icc: ?string, tiff: ?string, xmp: ?string, iptc: ?string, text: array<int, array{type: string, data: string}>}
	 */
	private function read_png_metadata( string $bytes, array $metadata ): array {
		foreach ( $this->png_chunks( $bytes ) as $chunk ) {
			if ( 'iCCP' === $chunk['type'] ) {
				$separator = strpos( $chunk['data'], "\0" );
				if ( false !== $separator ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A damaged profile is simply treated as absent.
					$profile = @gzuncompress( substr( $chunk['data'], $separator + 2 ) );
					if ( false !== $profile ) {
						$metadata['icc'] = $profile;
					}
				}
			} elseif ( 'eXIf' === $chunk['type'] ) {
				$metadata['tiff'] = $chunk['data'];
			} elseif ( 'iTXt' === $chunk['type'] && str_starts_with( $chunk['data'], 'XML:com.adobe.xmp' ) ) {
				$metadata['xmp'] = $this->read_png_xmp( $chunk['data'] );
			} elseif ( in_array( $chunk['type'], array( 'tEXt', 'zTXt', 'iTXt' ), true ) ) {
				// ImageMagick embeds raw EXIF as hex text. It may hold GPS and is not worth parsing.
				if ( ! str_starts_with( $chunk['data'], 'Raw profile type' ) ) {
					$metadata['text'][] = array(
						'type' => $chunk['type'],
						'data' => $chunk['data'],
					);
				} elseif ( null === $metadata['xmp'] ) {
					$metadata['xmp'] = 'GPS';
				}
			}
		}
		return $metadata;
	}

	/**
	 * Extracts the XMP packet from a PNG iTXt chunk.
	 *
	 * @param string $data Chunk data.
	 * @return string
	 */
	private function read_png_xmp( string $data ): string {
		$parts = explode( "\0", $data, 2 );
		$rest  = $parts[1] ?? '';
		if ( strlen( $rest ) < 2 ) {
			return '';
		}
		$compressed = "\x01" === $rest[0];
		$fields     = explode( "\0", substr( $rest, 2 ), 3 );
		$text       = $fields[2] ?? '';
		if ( $compressed ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Damaged packets are discarded by the GPS check.
			$text = @gzuncompress( $text );
			return false === $text ? 'GPS' : $text;
		}
		return $text;
	}

	/**
	 * Parses PNG chunks.
	 *
	 * @param string $bytes File contents.
	 * @return array<int, array{type: string, data: string}>
	 */
	private function png_chunks( string $bytes ): array {
		$chunks   = array();
		$position = 8;
		$length   = strlen( $bytes );
		while ( $position + 12 <= $length ) {
			$size = $this->read_int( 'N', substr( $bytes, $position, 4 ) );
			if ( $position + 12 + $size > $length ) {
				break;
			}
			$chunks[]  = array(
				'type' => substr( $bytes, $position + 4, 4 ),
				'data' => substr( $bytes, $position + 8, $size ),
			);
			$position += 12 + $size;
		}
		return $chunks;
	}

	/**
	 * Encodes one PNG chunk.
	 *
	 * @param string $type Chunk type.
	 * @param string $data Chunk data.
	 * @return string
	 */
	private function png_chunk( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
	}

	/**
	 * Rebuilds a PNG with only the given metadata.
	 *
	 * @param string               $bytes File contents.
	 * @param array<string, mixed> $kept  Metadata to write.
	 * @return string|null
	 */
	private function rebuild_png( string $bytes, array $kept ): ?string {
		$chunks = $this->png_chunks( $bytes );
		if ( array() === $chunks || 'IHDR' !== $chunks[0]['type'] ) {
			return null;
		}

		$output = substr( $bytes, 0, 8 );
		$drop   = array( 'iCCP', 'eXIf', 'tEXt', 'zTXt', 'iTXt', 'tIME' );
		if ( is_string( $kept['icc'] ) ) {
			// The sRGB chunk and an embedded profile must not coexist.
			$drop[] = 'sRGB';
		}

		foreach ( $chunks as $index => $chunk ) {
			if ( in_array( $chunk['type'], $drop, true ) ) {
				continue;
			}
			$output .= $this->png_chunk( $chunk['type'], $chunk['data'] );

			if ( 0 === $index ) {
				if ( is_string( $kept['icc'] ) ) {
					$output .= $this->png_chunk( 'iCCP', "ICC Profile\0\0" . (string) gzcompress( $kept['icc'] ) );
				}
				if ( is_string( $kept['tiff'] ) ) {
					$output .= $this->png_chunk( 'eXIf', $kept['tiff'] );
				}
				foreach ( $kept['text'] as $text ) {
					$output .= $this->png_chunk( $text['type'], $text['data'] );
				}
				if ( is_string( $kept['xmp'] ) ) {
					$output .= $this->png_chunk( 'iTXt', "XML:com.adobe.xmp\0\0\0\0\0" . $kept['xmp'] );
				}
			}
		}
		return $output;
	}

	/**
	 * Collects WebP metadata chunks.
	 *
	 * @param string $bytes    File contents.
	 * @param array  $metadata Empty metadata structure.
	 * @phpstan-param array{icc: ?string, tiff: ?string, xmp: ?string, iptc: ?string, text: array<int, array{type: string, data: string}>} $metadata
	 * @return array{icc: ?string, tiff: ?string, xmp: ?string, iptc: ?string, text: array<int, array{type: string, data: string}>}
	 */
	private function read_webp_metadata( string $bytes, array $metadata ): array {
		foreach ( $this->webp_chunks( $bytes ) as $chunk ) {
			if ( 'ICCP' === $chunk['type'] ) {
				$metadata['icc'] = $chunk['data'];
			} elseif ( 'EXIF' === $chunk['type'] ) {
				$metadata['tiff'] = str_starts_with( $chunk['data'], self::EXIF_PREFIX ) ? substr( $chunk['data'], strlen( self::EXIF_PREFIX ) ) : $chunk['data'];
			} elseif ( 'XMP ' === $chunk['type'] ) {
				$metadata['xmp'] = $chunk['data'];
			}
		}
		return $metadata;
	}

	/**
	 * Parses WebP RIFF chunks.
	 *
	 * @param string $bytes File contents.
	 * @return array<int, array{type: string, data: string}>
	 */
	private function webp_chunks( string $bytes ): array {
		$chunks   = array();
		$position = 12;
		$length   = strlen( $bytes );
		while ( $position + 8 <= $length ) {
			$size = $this->read_int( 'V', substr( $bytes, $position + 4, 4 ) );
			if ( $position + 8 + $size > $length ) {
				break;
			}
			$chunks[]  = array(
				'type' => substr( $bytes, $position, 4 ),
				'data' => substr( $bytes, $position + 8, $size ),
			);
			$position += 8 + $size + ( $size % 2 );
		}
		return $chunks;
	}

	/**
	 * Encodes one RIFF chunk.
	 *
	 * @param string $type Chunk type.
	 * @param string $data Chunk data.
	 * @return string
	 */
	private function webp_chunk( string $type, string $data ): string {
		return $type . pack( 'V', strlen( $data ) ) . $data . ( strlen( $data ) % 2 ? "\0" : '' );
	}

	/**
	 * Rebuilds a WebP with only the given metadata, adding or removing the VP8X header as needed.
	 *
	 * @param string               $bytes File contents.
	 * @param array<string, mixed> $kept  Metadata to write.
	 * @param string               $path  File path, used to read the canvas size.
	 * @return string|null
	 */
	private function rebuild_webp( string $bytes, array $kept, string $path ): ?string {
		$chunks = $this->webp_chunks( $bytes );
		if ( array() === $chunks ) {
			return null;
		}

		$image_chunks = array();
		$has_alpha    = false;
		$has_anim     = false;
		$canvas       = null;
		foreach ( $chunks as $chunk ) {
			switch ( $chunk['type'] ) {
				case 'VP8X':
					$canvas = substr( $chunk['data'], 4, 6 );
					if ( ord( $chunk['data'][0] ) & 0x10 ) {
						$has_alpha = true;
					}
					break;
				case 'ICCP':
				case 'EXIF':
				case 'XMP ':
					break;
				case 'ALPH':
					$has_alpha      = true;
					$image_chunks[] = $chunk;
					break;
				case 'ANIM':
					$has_anim       = true;
					$image_chunks[] = $chunk;
					break;
				default:
					$image_chunks[] = $chunk;
			}
		}
		if ( array() === $image_chunks ) {
			return null;
		}

		$icc  = is_string( $kept['icc'] ) ? $kept['icc'] : null;
		$tiff = is_string( $kept['tiff'] ) ? $kept['tiff'] : null;
		$xmp  = is_string( $kept['xmp'] ) ? $kept['xmp'] : null;

		$needs_extended = null !== $icc || null !== $tiff || null !== $xmp || $has_anim || ( $has_alpha && 'VP8L' !== $image_chunks[0]['type'] );

		$body = '';
		if ( $needs_extended ) {
			if ( null === $canvas ) {
				$size = wp_getimagesize( $path );
				if ( false === $size ) {
					return null;
				}
				$canvas = substr( pack( 'V', (int) $size[0] - 1 ), 0, 3 ) . substr( pack( 'V', (int) $size[1] - 1 ), 0, 3 );
			}
			$flags = ( null !== $icc ? 0x20 : 0 ) | ( $has_alpha ? 0x10 : 0 ) | ( null !== $tiff ? 0x08 : 0 ) | ( null !== $xmp ? 0x04 : 0 ) | ( $has_anim ? 0x02 : 0 );
			$body .= $this->webp_chunk( 'VP8X', chr( $flags ) . "\0\0\0" . $canvas );
		}
		if ( null !== $icc ) {
			$body .= $this->webp_chunk( 'ICCP', $icc );
		}
		foreach ( $image_chunks as $chunk ) {
			$body .= $this->webp_chunk( $chunk['type'], $chunk['data'] );
		}
		if ( null !== $tiff ) {
			$body .= $this->webp_chunk( 'EXIF', $tiff );
		}
		if ( null !== $xmp ) {
			$body .= $this->webp_chunk( 'XMP ', $xmp );
		}

		return 'RIFF' . pack( 'V', strlen( $body ) + 4 ) . 'WEBP' . $body;
	}

	/**
	 * Reads one integer from packed bytes.
	 *
	 * @param string $format `unpack()` format for a single value.
	 * @param string $bytes  Packed bytes.
	 * @return int 0 when the bytes are too short.
	 */
	private function read_int( string $format, string $bytes ): int {
		$sizes = array(
			'n' => 2,
			'v' => 2,
			'N' => 4,
			'V' => 4,
		);
		if ( strlen( $bytes ) < ( $sizes[ $format ] ?? 4 ) ) {
			return 0;
		}
		$value = unpack( $format, $bytes );
		return false === $value ? 0 : (int) $value[1];
	}

	/**
	 * Locates IFD0 in a TIFF block.
	 *
	 * @param string $tiff TIFF bytes.
	 * @return array{short: string, long: string, offset: int, count: int}|null
	 */
	private function tiff_ifd0( string $tiff ): ?array {
		if ( strlen( $tiff ) < 8 ) {
			return null;
		}
		$byte_order = substr( $tiff, 0, 2 );
		if ( 'II' === $byte_order ) {
			$short = 'v';
			$long  = 'V';
		} elseif ( 'MM' === $byte_order ) {
			$short = 'n';
			$long  = 'N';
		} else {
			return null;
		}

		$offset = $this->read_int( $long, substr( $tiff, 4, 4 ) );
		if ( $offset + 2 > strlen( $tiff ) ) {
			return null;
		}
		$count = $this->read_int( $short, substr( $tiff, $offset, 2 ) );
		if ( $offset + 2 + 12 * $count > strlen( $tiff ) ) {
			return null;
		}

		return array(
			'short'  => $short,
			'long'   => $long,
			'offset' => $offset,
			'count'  => $count,
		);
	}

	/**
	 * Reads the orientation, artist and copyright tags from IFD0.
	 *
	 * @param string $tiff TIFF bytes.
	 * @return array<int, int|string>
	 */
	private function read_tiff_tags( string $tiff ): array {
		$ifd = $this->tiff_ifd0( $tiff );
		if ( null === $ifd ) {
			return array();
		}

		$tags = array();
		for ( $i = 0; $i < $ifd['count']; $i++ ) {
			$entry = substr( $tiff, $ifd['offset'] + 2 + 12 * $i, 12 );
			$tag   = $this->read_int( $ifd['short'], substr( $entry, 0, 2 ) );
			if ( self::TAG_ORIENTATION === $tag ) {
				$tags[ $tag ] = $this->read_int( $ifd['short'], substr( $entry, 8, 2 ) );
			} elseif ( self::TAG_ARTIST === $tag || self::TAG_COPYRIGHT === $tag ) {
				$count = $this->read_int( $ifd['long'], substr( $entry, 4, 4 ) );
				if ( $count <= 4 ) {
					$value = substr( $entry, 8, $count );
				} else {
					$value = substr( $tiff, $this->read_int( $ifd['long'], substr( $entry, 8, 4 ) ), min( $count, 2048 ) );
				}
				$tags[ $tag ] = rtrim( $value, "\0 " );
			}
		}
		return $tags;
	}

	/**
	 * Whether IFD0 points to a GPS directory.
	 *
	 * @param string $tiff TIFF bytes.
	 * @return bool
	 */
	private function tiff_has_gps( string $tiff ): bool {
		$ifd = $this->tiff_ifd0( $tiff );
		if ( null === $ifd ) {
			// Unreadable EXIF cannot be proven clean.
			return true;
		}
		for ( $i = 0; $i < $ifd['count']; $i++ ) {
			if ( self::TAG_GPS_IFD === $this->read_int( $ifd['short'], substr( $tiff, $ifd['offset'] + 2 + 12 * $i, 2 ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Removes GPS from a TIFF block and optionally resets its orientation.
	 *
	 * @param string $tiff              TIFF bytes.
	 * @param bool   $reset_orientation Whether pixels were rotated, making the tag stale.
	 * @return string|null Null when the block cannot be parsed, so the caller drops all of it.
	 */
	private function scrub_tiff( string $tiff, bool $reset_orientation ): ?string {
		$ifd = $this->tiff_ifd0( $tiff );
		if ( null === $ifd ) {
			return null;
		}

		$kept_entries = '';
		$kept_count   = 0;
		for ( $i = 0; $i < $ifd['count']; $i++ ) {
			$entry = substr( $tiff, $ifd['offset'] + 2 + 12 * $i, 12 );
			$tag   = $this->read_int( $ifd['short'], substr( $entry, 0, 2 ) );

			if ( self::TAG_GPS_IFD === $tag ) {
				$tiff = $this->zero_gps_directory( $tiff, $this->read_int( $ifd['long'], substr( $entry, 8, 4 ) ), $ifd );
				continue;
			}
			if ( self::TAG_ORIENTATION === $tag && $reset_orientation ) {
				$entry = substr( $entry, 0, 8 ) . pack( $ifd['short'], 1 ) . "\0\0";
			}
			$kept_entries .= $entry;
			++$kept_count;
		}

		$next = substr( $tiff, $ifd['offset'] + 2 + 12 * $ifd['count'], 4 );

		// Rewrite in place: the freed entries become padding, so existing value offsets stay valid.
		$rebuilt = str_pad( pack( $ifd['short'], $kept_count ) . $kept_entries . $next, 2 + 12 * $ifd['count'] + 4, "\0" );

		return substr_replace( $tiff, $rebuilt, $ifd['offset'], strlen( $rebuilt ) );
	}

	/**
	 * Overwrites a GPS directory and the values it points to with zeros.
	 *
	 * @param string                                                      $tiff   TIFF bytes.
	 * @param int                                                         $offset GPS IFD offset.
	 * @param array{short: string, long: string, offset: int, count: int} $ifd    Byte-order info.
	 * @return string
	 */
	private function zero_gps_directory( string $tiff, int $offset, array $ifd ): string {
		$length = strlen( $tiff );
		if ( $offset <= 0 || $offset + 2 > $length ) {
			return $tiff;
		}
		$count = $this->read_int( $ifd['short'], substr( $tiff, $offset, 2 ) );
		if ( $offset + 2 + 12 * $count > $length ) {
			return $tiff;
		}

		$type_sizes = array(
			1  => 1,
			2  => 1,
			3  => 2,
			4  => 4,
			5  => 8,
			7  => 1,
			9  => 4,
			10 => 8,
		);
		for ( $i = 0; $i < $count; $i++ ) {
			$entry  = substr( $tiff, $offset + 2 + 12 * $i, 12 );
			$type   = $this->read_int( $ifd['short'], substr( $entry, 2, 2 ) );
			$items  = $this->read_int( $ifd['long'], substr( $entry, 4, 4 ) );
			$bytes  = ( $type_sizes[ $type ] ?? 1 ) * $items;
			$target = $this->read_int( $ifd['long'], substr( $entry, 8, 4 ) );
			if ( $bytes > 4 && $target > 0 && $target + $bytes <= $length ) {
				$tiff = substr_replace( $tiff, str_repeat( "\0", $bytes ), $target, $bytes );
			}
		}
		$directory = min( 2 + 12 * $count + 4, $length - $offset );
		return substr_replace( $tiff, str_repeat( "\0", $directory ), $offset, $directory );
	}

	/**
	 * Builds a little-endian TIFF block with one IFD.
	 *
	 * @param array<int, int|string> $tags Tag number to value; integers become SHORT, strings ASCII.
	 * @return string
	 */
	private function build_tiff( array $tags ): string {
		ksort( $tags );

		$entries     = '';
		$values      = '';
		$data_offset = 8 + 2 + 12 * count( $tags ) + 4;

		foreach ( $tags as $tag => $value ) {
			if ( is_int( $value ) ) {
				$entries .= pack( 'vvV', $tag, 3, 1 ) . pack( 'v', $value ) . "\0\0";
				continue;
			}
			$ascii = substr( $value, 0, 1024 ) . "\0";
			$count = strlen( $ascii );
			if ( $count <= 4 ) {
				$entries .= pack( 'vvV', $tag, 2, $count ) . str_pad( $ascii, 4, "\0" );
			} else {
				$entries .= pack( 'vvVV', $tag, 2, $count, $data_offset + strlen( $values ) );
				$values  .= $ascii . ( $count % 2 ? "\0" : '' );
			}
		}

		return "II*\0" . pack( 'V', 8 ) . pack( 'v', count( $tags ) ) . $entries . pack( 'V', 0 ) . $values;
	}
}
