<?php
/**
 * The space-saved chart.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Draws real daily totals as inline SVG, with a table view of the same numbers.
 */
final class ActivityChart {

	private const WIDTH  = 720;
	private const HEIGHT = 200;
	private const LEFT   = 56;
	private const BOTTOM = 24;
	private const TOP    = 28;

	/**
	 * Prints the chart.
	 *
	 * @param array<string, array{saved: int, images: int}> $days Date to totals, oldest first.
	 * @return void
	 */
	public static function render( array $days ): void {
		$max = 0;
		foreach ( $days as $day ) {
			$max = max( $max, $day['saved'] );
		}
		if ( 0 === $max ) {
			echo '<p class="pixelkeep-muted">' . esc_html__( 'No space was saved in the last 30 days.', 'pixelkeep' ) . '</p>';
			return;
		}

		$scale  = self::nice_ceiling( $max );
		$plot_h = self::HEIGHT - self::TOP - self::BOTTOM;
		$plot_w = self::WIDTH - self::LEFT;
		$slot   = $plot_w / max( 1, count( $days ) );
		$base   = self::TOP + $plot_h;
		$total  = array_sum( array_column( $days, 'saved' ) );
		?>
		<div class="pixelkeep-chart" data-pixelkeep-chart>
			<div class="pixelkeep-chart__tip" data-chart-tip hidden></div>
			<svg viewBox="0 0 <?php echo (int) self::WIDTH; ?> <?php echo (int) self::HEIGHT; ?>" role="img" aria-label="
			<?php
			echo esc_attr(
				sprintf(
					/* translators: %s: Size. */
					__( 'Bar chart of space saved per day over the last 30 days, %s in total. The table below has the same numbers.', 'pixelkeep' ),
					Format::bytes( (int) $total )
				)
			);
			?>
			">
				<?php foreach ( array( 0, 0.5, 1 ) as $tick ) : ?>
					<?php $y = $base - $tick * $plot_h; ?>
					<line class="pixelkeep-chart__grid" x1="<?php echo (int) self::LEFT; ?>" x2="<?php echo (int) self::WIDTH; ?>" y1="<?php echo esc_attr( (string) $y ); ?>" y2="<?php echo esc_attr( (string) $y ); ?>" />
					<text class="pixelkeep-chart__axis" x="<?php echo (int) self::LEFT - 8; ?>" y="<?php echo esc_attr( (string) ( $y + 4 ) ); ?>" text-anchor="end"><?php echo esc_html( 0 === $tick ? '0' : Format::bytes( (int) ( $tick * $scale ) ) ); ?></text>
				<?php endforeach; ?>

				<?php
				$index = 0;
				$count = count( $days );
				foreach ( $days as $date => $day ) :
					$x     = self::LEFT + $index * $slot;
					$label = self::date_label( (string) $date );
					$tip   = sprintf(
						/* translators: 1: Date, 2: Size, 3: Number of images. */
						_n( '%1$s: %2$s saved on %3$d image', '%1$s: %2$s saved on %3$d images', $day['images'], 'pixelkeep' ),
						$label,
						Format::bytes( $day['saved'] ),
						$day['images']
					);
					?>
					<g>
						<rect class="pixelkeep-chart__hit" x="<?php echo esc_attr( (string) $x ); ?>" y="<?php echo (int) self::TOP; ?>" width="<?php echo esc_attr( (string) $slot ); ?>" height="<?php echo (int) $plot_h; ?>" data-tip="<?php echo esc_attr( $tip ); ?>"><title><?php echo esc_html( $tip ); ?></title></rect>
						<?php if ( $day['saved'] > 0 ) : ?>
							<path class="pixelkeep-chart__bar" pointer-events="none" d="<?php echo esc_attr( self::bar_path( $x + 1, $slot - 2, $base, max( 2, $day['saved'] / $scale * $plot_h ) ) ); ?>" />
						<?php endif; ?>
						<?php if ( 0 === $index || (int) floor( $count / 2 ) === $index || $count - 1 === $index ) : ?>
							<text class="pixelkeep-chart__axis" x="<?php echo esc_attr( (string) ( $x + $slot / 2 ) ); ?>" y="<?php echo (int) self::HEIGHT - 6; ?>" text-anchor="<?php echo esc_attr( $index === $count - 1 ? 'end' : ( 0 === $index ? 'start' : 'middle' ) ); ?>"><?php echo esc_html( $label ); ?></text>
						<?php endif; ?>
					</g>
					<?php
					++$index;
				endforeach;
				?>
			</svg>
		</div>
		<details class="pixelkeep-chart-table">
			<summary><?php esc_html_e( 'Show as table', 'pixelkeep' ); ?></summary>
			<div class="pixelkeep-table-scroll">
				<table class="widefat striped">
					<thead><tr><th scope="col"><?php esc_html_e( 'Date', 'pixelkeep' ); ?></th><th scope="col"><?php esc_html_e( 'Space saved', 'pixelkeep' ); ?></th><th scope="col"><?php esc_html_e( 'Images', 'pixelkeep' ); ?></th></tr></thead>
					<tbody>
						<?php foreach ( $days as $date => $day ) : ?>
							<?php if ( $day['images'] > 0 ) : ?>
								<tr><th scope="row"><?php echo esc_html( self::date_label( (string) $date ) ); ?></th><td><?php echo esc_html( Format::bytes( $day['saved'] ) ); ?></td><td><?php echo esc_html( number_format_i18n( $day['images'] ) ); ?></td></tr>
							<?php endif; ?>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</details>
		<p class="pixelkeep-muted"><?php esc_html_e( 'Each image counts on the day it was last processed, in UTC.', 'pixelkeep' ); ?></p>
		<?php
	}

	/**
	 * Rounds a maximum up to a tidy axis value.
	 *
	 * @param int $value Largest value.
	 * @return int
	 */
	public static function nice_ceiling( int $value ): int {
		// Sizes print in units of 1024, so the steps are chosen in those units too.
		$unit = 1;
		while ( $value >= $unit * 1024 ) {
			$unit *= 1024;
		}
		$scaled    = max( 1, $value ) / $unit;
		$magnitude = 10 ** (int) floor( log10( $scaled ) );
		foreach ( array( 1, 2, 5, 10 ) as $step ) {
			if ( $step * $magnitude >= $scaled ) {
				return (int) ( $step * $magnitude * $unit );
			}
		}
		return $value;
	}

	/**
	 * Formats a date for the axis.
	 *
	 * @param string $date Y-m-d.
	 * @return string
	 */
	private static function date_label( string $date ): string {
		return (string) wp_date( 'M j', (int) strtotime( $date . ' 12:00:00 UTC' ) );
	}

	/**
	 * Builds a bar with rounded top corners, anchored to the baseline.
	 *
	 * @param float $x      Left edge.
	 * @param float $width  Width.
	 * @param float $base   Baseline.
	 * @param float $height Height.
	 * @return string
	 */
	private static function bar_path( float $x, float $width, float $base, float $height ): string {
		$r = min( 4, $width / 2, $height );
		$t = $base - $height;
		return sprintf(
			'M%1$.2f %2$.2f V%3$.2f Q%1$.2f %4$.2f %5$.2f %4$.2f H%6$.2f Q%7$.2f %4$.2f %7$.2f %3$.2f V%2$.2f Z',
			$x,
			$base,
			$t + $r,
			$t,
			$x + $r,
			$x + $width - $r,
			$x + $width
		);
	}
}
