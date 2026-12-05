<?php
/**
 * Plugin Name:       Dopic Exact-KB Image Compressor for WebP
 * Plugin URI:        https://dopic.app/tools/compress/
 * Description:       Cap uploaded JPG & PNG images to an exact KB budget, convert locally to WebP with smart size-guard, auto-fix EXIF orientation, and strip GPS metadata—100% locally on your server.
 * Version:           1.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Dopic Studio
 * Author URI:        https://dopic.app/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dopic-local-webp-image-optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DOPIC_WEBP_VERSION', '1.1.0' );
define( 'DOPIC_WEBP_OPTION_KEY', 'dopic_webp_settings' );
define( 'DOPIC_WEBP_TOTALS_KEY', 'dopic_webp_totals' );
define( 'DOPIC_WEBP_META_KEY', '_dopic_webp_stats' );

/**
 * In-memory buffer linking recently processed upload paths to their stats
 * until WordPress creates the attachment post.
 *
 * @param string|null $file_path File path key.
 * @param array|null  $stats     Stats payload to store, or null to pop.
 * @return array|null
 */
function dopic_webp_pending_stats( $file_path = null, $stats = null ) {
	static $buffer = array();

	if ( null === $file_path ) {
		return $buffer;
	}

	$norm = wp_normalize_path( $file_path );

	if ( null !== $stats ) {
		$buffer[ $norm ] = $stats;
		return $stats;
	}

	if ( isset( $buffer[ $norm ] ) ) {
		$found = $buffer[ $norm ];
		unset( $buffer[ $norm ] );
		return $found;
	}

	return null;
}

/**
 * Default plugin settings.
 *
 * @return array
 */
function dopic_webp_default_settings() {
	return array(
		'enable_webp'      => 1,
		'webp_quality'     => 82,
		'target_max_kb'    => 200,
		'max_dimension'    => 2048,
		'smart_size_guard' => 1,
		'auto_orient_exif' => 1,
	);
}

/**
 * Get merged plugin settings.
 *
 * @return array
 */
function dopic_webp_get_settings() {
	$saved = get_option( DOPIC_WEBP_OPTION_KEY, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return wp_parse_args( $saved, dopic_webp_default_settings() );
}

/**
 * Sanitize settings on save.
 *
 * @param array $input Raw form input.
 * @return array
 */
function dopic_webp_sanitize_settings( $input ) {
	$defaults = dopic_webp_default_settings();
	$input    = is_array( $input ) ? $input : array();

	$quality = isset( $input['webp_quality'] ) ? absint( $input['webp_quality'] ) : $defaults['webp_quality'];
	$quality = max( 30, min( 100, $quality ) );

	$target_kb = isset( $input['target_max_kb'] ) ? absint( $input['target_max_kb'] ) : $defaults['target_max_kb'];
	if ( $target_kb > 0 ) {
		$target_kb = max( 20, min( 5000, $target_kb ) );
	}

	$max_dim = isset( $input['max_dimension'] ) ? absint( $input['max_dimension'] ) : $defaults['max_dimension'];
	if ( $max_dim > 0 ) {
		$max_dim = max( 320, min( 8000, $max_dim ) );
	}

	return array(
		'enable_webp'      => ! empty( $input['enable_webp'] ) ? 1 : 0,
		'webp_quality'     => $quality,
		'target_max_kb'    => $target_kb,
		'max_dimension'    => $max_dim,
		'smart_size_guard' => ! empty( $input['smart_size_guard'] ) ? 1 : 0,
		'auto_orient_exif' => ! empty( $input['auto_orient_exif'] ) ? 1 : 0,
	);
}

/**
 * Register plugin settings.
 */
function dopic_webp_register_settings() {
	register_setting(
		'dopic_webp_settings_group',
		DOPIC_WEBP_OPTION_KEY,
		array(
			'type'              => 'array',
			'sanitize_callback' => 'dopic_webp_sanitize_settings',
			'default'           => dopic_webp_default_settings(),
		)
	);
}
add_action( 'admin_init', 'dopic_webp_register_settings' );

/**
 * Add Settings link on the Plugins list page.
 *
 * @param array $links Existing plugin action links.
 * @return array
 */
function dopic_webp_plugin_action_links( $links ) {
	$settings_url  = admin_url( 'options-general.php?page=dopic-local-webp-image-optimizer' );
	$settings_link = '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'dopic-local-webp-image-optimizer' ) . '</a>';
	array_unshift( $links, $settings_link );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'dopic_webp_plugin_action_links' );

/**
 * Add Settings submenu.
 */
function dopic_webp_add_admin_menu() {
	add_options_page(
		esc_html__( 'Dopic Exact-KB Compressor', 'dopic-local-webp-image-optimizer' ),
		esc_html__( 'Dopic Image Compressor', 'dopic-local-webp-image-optimizer' ),
		'manage_options',
		'dopic-local-webp-image-optimizer',
		'dopic_webp_render_settings_page'
	);
}
add_action( 'admin_menu', 'dopic_webp_add_admin_menu' );

/**
 * Render settings page.
 */
function dopic_webp_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$opts         = dopic_webp_get_settings();
	$webp_capable = extension_loaded( 'gd' ) && function_exists( 'imagewebp' );
	$exif_capable = function_exists( 'exif_read_data' );
	$totals       = get_option(
		DOPIC_WEBP_TOTALS_KEY,
		array(
			'count'       => 0,
			'saved_bytes' => 0,
		)
	);
	$total_count  = isset( $totals['count'] ) ? absint( $totals['count'] ) : 0;
	$total_saved  = isset( $totals['saved_bytes'] ) ? absint( $totals['saved_bytes'] ) : 0;
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Dopic Exact-KB Image Compressor for WebP', 'dopic-local-webp-image-optimizer' ); ?></h1>
		<p><?php esc_html_e( 'Cap newly uploaded JPG and PNG images to an exact KB target, convert locally to WebP with smart size-guard, and strip EXIF/GPS metadata—100% locally on your server.', 'dopic-local-webp-image-optimizer' ); ?></p>

		<?php if ( ! $webp_capable ) : ?>
			<div class="notice notice-warning">
				<p><?php esc_html_e( 'PHP GD with WebP support (imagewebp) is not enabled on this server. JPEG/PNG resizing and compression will still work, or enable GD WebP in your PHP settings.', 'dopic-local-webp-image-optimizer' ); ?></p>
			</div>
		<?php endif; ?>

		<div class="card" style="max-width: 720px; margin-bottom: 16px;">
			<h2 style="margin-top: 0;"><?php esc_html_e( 'Local Optimization Summary', 'dopic-local-webp-image-optimizer' ); ?></h2>
			<p>
				<strong><?php esc_html_e( 'Images Optimized:', 'dopic-local-webp-image-optimizer' ); ?></strong>
				<?php echo esc_html( number_format_i18n( $total_count ) ); ?>
				&nbsp;&nbsp;|&nbsp;&nbsp;
				<strong><?php esc_html_e( 'Total Storage Saved:', 'dopic-local-webp-image-optimizer' ); ?></strong>
				<?php echo esc_html( size_format( $total_saved, 1 ) ); ?>
			</p>
			<p class="description">
				<?php
				printf(
					/* translators: 1: GD WebP status, 2: EXIF status */
					esc_html__( 'Server capabilities — PHP GD WebP: %1$s | EXIF Auto-Orient: %2$s', 'dopic-local-webp-image-optimizer' ),
					$webp_capable ? esc_html__( 'Ready', 'dopic-local-webp-image-optimizer' ) : esc_html__( 'Unavailable', 'dopic-local-webp-image-optimizer' ),
					$exif_capable ? esc_html__( 'Ready', 'dopic-local-webp-image-optimizer' ) : esc_html__( 'Unavailable', 'dopic-local-webp-image-optimizer' )
				);
				?>
			</p>
		</div>

		<form method="post" action="options.php">
			<?php settings_fields( 'dopic_webp_settings_group' ); ?>
			<table class="form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><label for="dopic_webp_target_kb"><?php esc_html_e( 'Target Max File Size (KB)', 'dopic-local-webp-image-optimizer' ); ?></label></th>
						<td>
							<input id="dopic_webp_target_kb" type="number" min="0" max="5000" name="<?php echo esc_attr( DOPIC_WEBP_OPTION_KEY ); ?>[target_max_kb]" value="<?php echo esc_attr( (int) $opts['target_max_kb'] ); ?>" class="small-text" />
							<p class="description"><?php esc_html_e( 'Automatically binary-search the highest visual quality that stays under this KB budget (e.g. 150 or 200 KB for Core Web Vitals). Set 0 to disable KB cap.', 'dopic-local-webp-image-optimizer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Auto-Convert to WebP', 'dopic-local-webp-image-optimizer' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( DOPIC_WEBP_OPTION_KEY ); ?>[enable_webp]" value="1" <?php checked( 1, (int) $opts['enable_webp'] ); ?> />
								<?php esc_html_e( 'Convert newly uploaded JPG and PNG images to WebP automatically', 'dopic-local-webp-image-optimizer' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Smart Size Guard', 'dopic-local-webp-image-optimizer' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( DOPIC_WEBP_OPTION_KEY ); ?>[smart_size_guard]" value="1" <?php checked( 1, (int) $opts['smart_size_guard'] ); ?> />
								<?php esc_html_e( 'Keep the original file if the converted output is larger than the original (prevents negative optimization)', 'dopic-local-webp-image-optimizer' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dopic_webp_quality"><?php esc_html_e( 'Starting Quality (30-100)', 'dopic-local-webp-image-optimizer' ); ?></label></th>
						<td>
							<input id="dopic_webp_quality" type="number" min="30" max="100" name="<?php echo esc_attr( DOPIC_WEBP_OPTION_KEY ); ?>[webp_quality]" value="<?php echo esc_attr( (int) $opts['webp_quality'] ); ?>" class="small-text" />
							<p class="description"><?php esc_html_e( 'Upper quality ceiling (recommended: 80–85). When Target Max File Size is active, quality is lowered only as needed to meet your KB budget.', 'dopic-local-webp-image-optimizer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dopic_webp_max_dim"><?php esc_html_e( 'Max Width / Height (px)', 'dopic-local-webp-image-optimizer' ); ?></label></th>
						<td>
							<input id="dopic_webp_max_dim" type="number" min="0" max="8000" name="<?php echo esc_attr( DOPIC_WEBP_OPTION_KEY ); ?>[max_dimension]" value="<?php echo esc_attr( (int) $opts['max_dimension'] ); ?>" class="small-text" />
							<p class="description"><?php esc_html_e( 'Proportionally resize oversized uploads (set 0 to disable resizing).', 'dopic-local-webp-image-optimizer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'EXIF Orientation & GPS Strip', 'dopic-local-webp-image-optimizer' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( DOPIC_WEBP_OPTION_KEY ); ?>[auto_orient_exif]" value="1" <?php checked( 1, (int) $opts['auto_orient_exif'] ); ?> />
								<?php esc_html_e( 'Auto-rotate phone photos using EXIF orientation before stripping GPS & camera metadata', 'dopic-local-webp-image-optimizer' ); ?>
							</label>
						</td>
					</tr>
				</tbody>
			</table>
			<?php submit_button(); ?>
		</form>

		<hr />
		<p>
			<?php esc_html_e( 'Need browser-based exact KB compression, passport photo sizing, or background removal?', 'dopic-local-webp-image-optimizer' ); ?>
			<a href="<?php echo esc_url( 'https://dopic.app/tools/compress/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Visit Dopic Online Image Studio', 'dopic-local-webp-image-optimizer' ); ?></a>
		</p>
	</div>
	<?php
}

/**
 * Safely free a GD image resource on PHP 7.4 (no-op on PHP 8+ where GdImage is GC'd).
 *
 * @param resource|\GdImage $img GD image handle.
 */
function dopic_webp_free_gd( $img ) {
	if ( PHP_VERSION_ID < 80000 && is_resource( $img ) ) {
		imagedestroy( $img );
	}
}

/**
 * Create a resampled GD canvas from a source image.
 *
 * @param resource|\GdImage $src_img Source GD image.
 * @param int               $orig_w  Original width.
 * @param int               $orig_h  Original height.
 * @param int               $new_w   Target width.
 * @param int               $new_h   Target height.
 * @return resource|\GdImage|false
 */
function dopic_webp_resample_gd( $src_img, $orig_w, $orig_h, $new_w, $new_h ) {
	$canvas = imagecreatetruecolor( $new_w, $new_h );
	if ( ! $canvas ) {
		return false;
	}
	imagealphablending( $canvas, false );
	imagesavealpha( $canvas, true );
	$transparent = imagecolorallocatealpha( $canvas, 0, 0, 0, 127 );
	imagefilledrectangle( $canvas, 0, 0, $new_w, $new_h, $transparent );
	imagecopyresampled( $canvas, $src_img, 0, 0, 0, 0, $new_w, $new_h, $orig_w, $orig_h );
	return $canvas;
}

/**
 * Encode a GD image to a file path as WebP, JPEG, or PNG and return byte size.
 *
 * @param resource|\GdImage $img      GD image.
 * @param string            $dest     Destination file path.
 * @param string            $format   Target format: 'webp', 'jpeg', or 'png'.
 * @param int               $quality  Quality (30-100 for webp/jpeg).
 * @return int File size in bytes, or 0 on failure.
 */
function dopic_webp_encode_to_file( $img, $dest, $format, $quality ) {
	$ok = false;
	if ( 'webp' === $format && function_exists( 'imagewebp' ) ) {
		$ok = imagewebp( $img, $dest, $quality );
	} elseif ( 'png' === $format ) {
		$ok = imagepng( $img, $dest, 8 );
	} else {
		$ok = imagejpeg( $img, $dest, $quality );
	}

	if ( ! $ok || ! file_exists( $dest ) ) {
		return 0;
	}

	clearstatcache( true, $dest );
	return (int) filesize( $dest );
}

/**
 * Encode image with optional binary-search quality fitting to stay under a target KB cap.
 *
 * @param resource|\GdImage $work_img     GD image canvas.
 * @param string            $tmp_file     Temporary output path.
 * @param string            $format       'webp', 'jpeg', or 'png'.
 * @param int               $max_quality  Starting quality ceiling (30-100).
 * @param int               $target_bytes Max allowed bytes (0 to disable).
 * @return array { size: int, quality: int, capped: bool }
 */
function dopic_webp_encode_with_kb_cap( $work_img, $tmp_file, $format, $max_quality, $target_bytes ) {
	$size = dopic_webp_encode_to_file( $work_img, $tmp_file, $format, $max_quality );
	if ( $size <= 0 || $target_bytes <= 0 || $size <= $target_bytes || 'png' === $format ) {
		return array(
			'size'    => $size,
			'quality' => $max_quality,
			'capped'  => false,
		);
	}

	$low          = 30;
	$high         = max( 30, $max_quality - 1 );
	$best_quality = 30;
	$best_size    = 0;

	// Binary search for the highest quality that fits within the KB budget.
	for ( $i = 0; $i < 6 && $low <= $high; $i++ ) {
		$mid      = (int) floor( ( $low + $high ) / 2 );
		$mid_size = dopic_webp_encode_to_file( $work_img, $tmp_file, $format, $mid );
		if ( $mid_size <= 0 ) {
			break;
		}
		if ( $mid_size <= $target_bytes ) {
			$best_quality = $mid;
			$best_size    = $mid_size;
			$low          = $mid + 1;
		} else {
			$high = $mid - 1;
		}
	}

	// Write the best fitting quality found, or fallback to minimum quality 30.
	if ( $best_size > 0 ) {
		$final_size = dopic_webp_encode_to_file( $work_img, $tmp_file, $format, $best_quality );
		return array(
			'size'    => $final_size,
			'quality' => $best_quality,
			'capped'  => true,
		);
	}

	$min_size = dopic_webp_encode_to_file( $work_img, $tmp_file, $format, 30 );

	// If even quality 30 exceeds the KB budget, proportionally downscale once to hit target.
	if ( $min_size > $target_bytes ) {
		$cur_w = imagesx( $work_img );
		$cur_h = imagesy( $work_img );
		$scale = sqrt( $target_bytes / $min_size ) * 0.92;
		$new_w = max( 320, (int) round( $cur_w * $scale ) );
		$new_h = max( 320, (int) round( $cur_h * $scale ) );

		if ( $new_w < $cur_w || $new_h < $cur_h ) {
			$scaled = dopic_webp_resample_gd( $work_img, $cur_w, $cur_h, $new_w, $new_h );
			if ( $scaled ) {
				$scaled_size = dopic_webp_encode_to_file( $scaled, $tmp_file, $format, 45 );
				dopic_webp_free_gd( $scaled );
				if ( $scaled_size > 0 && $scaled_size < $min_size ) {
					return array(
						'size'    => $scaled_size,
						'quality' => 45,
						'capped'  => true,
					);
				}
			}
		}
	}

	return array(
		'size'    => $min_size,
		'quality' => 30,
		'capped'  => true,
	);
}

/**
 * Auto-orient JPEG image using EXIF Orientation tag before metadata is stripped.
 *
 * @param resource|\GdImage $src_img   GD image.
 * @param string            $file_path Original JPEG file path.
 * @return resource|\GdImage
 */
function dopic_webp_apply_exif_orientation( $src_img, $file_path ) {
	if ( ! function_exists( 'exif_read_data' ) || ! function_exists( 'imagerotate' ) ) {
		return $src_img;
	}

	$exif = @exif_read_data( $file_path );
	if ( empty( $exif['Orientation'] ) ) {
		return $src_img;
	}

	$angle = 0;
	switch ( (int) $exif['Orientation'] ) {
		case 3:
			$angle = 180;
			break;
		case 6:
			$angle = -90;
			break;
		case 8:
			$angle = 90;
			break;
	}

	if ( 0 !== $angle ) {
		$rotated = imagerotate( $src_img, $angle, 0 );
		if ( $rotated ) {
			dopic_webp_free_gd( $src_img );
			return $rotated;
		}
	}

	return $src_img;
}

/**
 * Compress, cap to exact KB budget, resize, and convert uploaded JPG/PNG images locally via PHP GD.
 *
 * @param array $upload Upload array from wp_handle_upload.
 * @return array
 */
function dopic_webp_process_upload( $upload ) {
	if ( empty( $upload['file'] ) || empty( $upload['type'] ) ) {
		return $upload;
	}

	if ( ! in_array( $upload['type'], array( 'image/jpeg', 'image/png' ), true ) ) {
		return $upload;
	}

	if ( ! extension_loaded( 'gd' ) ) {
		return $upload;
	}

	$opts         = dopic_webp_get_settings();
	$do_webp      = ! empty( $opts['enable_webp'] ) && function_exists( 'imagewebp' );
	$max_dim      = (int) $opts['max_dimension'];
	$target_bytes = (int) $opts['target_max_kb'] * 1024;
	$size_guard   = ! empty( $opts['smart_size_guard'] );

	if ( ! $do_webp && $max_dim <= 0 && $target_bytes <= 0 ) {
		return $upload;
	}

	$file_path = $upload['file'];
	if ( ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
		return $upload;
	}

	clearstatcache( true, $file_path );
	$orig_bytes = (int) filesize( $file_path );
	if ( $orig_bytes <= 0 ) {
		return $upload;
	}

	$src_img = ( 'image/png' === $upload['type'] )
		? @imagecreatefrompng( $file_path )
		: @imagecreatefromjpeg( $file_path );

	if ( ! $src_img ) {
		return $upload;
	}

	if ( 'image/jpeg' === $upload['type'] && ! empty( $opts['auto_orient_exif'] ) ) {
		$src_img = dopic_webp_apply_exif_orientation( $src_img, $file_path );
	}

	$orig_w = imagesx( $src_img );
	$orig_h = imagesy( $src_img );
	if ( $orig_w <= 0 || $orig_h <= 0 ) {
		dopic_webp_free_gd( $src_img );
		return $upload;
	}

	$new_w   = $orig_w;
	$new_h   = $orig_h;
	$resized = false;
	if ( $max_dim > 0 && ( $orig_w > $max_dim || $orig_h > $max_dim ) ) {
		$ratio   = min( $max_dim / $orig_w, $max_dim / $orig_h );
		$new_w   = max( 1, (int) round( $orig_w * $ratio ) );
		$new_h   = max( 1, (int) round( $orig_h * $ratio ) );
		$resized = true;
	}

	$work_img = dopic_webp_resample_gd( $src_img, $orig_w, $orig_h, $new_w, $new_h );
	dopic_webp_free_gd( $src_img );
	if ( ! $work_img ) {
		return $upload;
	}

	$target_format = $do_webp ? 'webp' : ( 'image/png' === $upload['type'] ? 'png' : 'jpeg' );
	$path_info     = pathinfo( $file_path );
	$tmp_file      = $path_info['dirname'] . DIRECTORY_SEPARATOR . $path_info['filename'] . '.dopic-tmp.' . $target_format;

	$result = dopic_webp_encode_with_kb_cap(
		$work_img,
		$tmp_file,
		$target_format,
		(int) $opts['webp_quality'],
		$target_bytes
	);
	dopic_webp_free_gd( $work_img );

	$new_bytes = (int) $result['size'];
	if ( $new_bytes <= 0 || ! file_exists( $tmp_file ) ) {
		if ( file_exists( $tmp_file ) ) {
			wp_delete_file( $tmp_file );
		}
		return $upload;
	}

	// Smart Size Guard: never replace a smaller original with a larger output unless resizing was required.
	if ( $size_guard && ! $resized && $new_bytes >= $orig_bytes ) {
		wp_delete_file( $tmp_file );
		dopic_webp_pending_stats(
			$file_path,
			array(
				'orig_bytes'   => $orig_bytes,
				'new_bytes'    => $orig_bytes,
				'saved_bytes'  => 0,
				'saved_pct'    => 0,
				'format'       => $upload['type'],
				'guarded'      => 1,
				'capped_kb'    => 0,
			)
		);
		return $upload;
	}

	$final_path = $file_path;
	if ( $do_webp ) {
		$final_path = $path_info['dirname'] . DIRECTORY_SEPARATOR . $path_info['filename'] . '.webp';
		if ( file_exists( $final_path ) && $final_path !== $file_path ) {
			$unique_name = wp_unique_filename( $path_info['dirname'], $path_info['filename'] . '.webp' );
			$final_path  = $path_info['dirname'] . DIRECTORY_SEPARATOR . $unique_name;
		}
	}

	// Move temp file into place.
	if ( ! @rename( $tmp_file, $final_path ) ) {
		if ( @copy( $tmp_file, $final_path ) ) {
			wp_delete_file( $tmp_file );
		} else {
			wp_delete_file( $tmp_file );
			return $upload;
		}
	}

	if ( $do_webp && $final_path !== $file_path ) {
		wp_delete_file( $file_path );
		$final_basename = wp_basename( $final_path );
		$upload['file'] = $final_path;
		$upload['url']  = trailingslashit( dirname( $upload['url'] ) ) . $final_basename;
		$upload['type'] = 'image/webp';
	}

	$saved_bytes = max( 0, $orig_bytes - $new_bytes );
	$saved_pct   = $orig_bytes > 0 ? (int) round( ( $saved_bytes / $orig_bytes ) * 100 ) : 0;

	dopic_webp_pending_stats(
		$upload['file'],
		array(
			'orig_bytes'  => $orig_bytes,
			'new_bytes'   => $new_bytes,
			'saved_bytes' => $saved_bytes,
			'saved_pct'   => $saved_pct,
			'format'      => $target_format,
			'guarded'     => 0,
			'capped_kb'   => ! empty( $result['capped'] ) ? (int) $opts['target_max_kb'] : 0,
		)
	);

	return $upload;
}
add_filter( 'wp_handle_upload', 'dopic_webp_process_upload' );

/**
 * Persist per-image optimization stats when the attachment post is created.
 *
 * @param int $attachment_id Attachment post ID.
 */
function dopic_webp_save_attachment_stats( $attachment_id ) {
	$attached_file = get_attached_file( $attachment_id );
	if ( empty( $attached_file ) ) {
		return;
	}

	$stats = dopic_webp_pending_stats( $attached_file );
	if ( empty( $stats ) || ! is_array( $stats ) ) {
		return;
	}

	update_post_meta( $attachment_id, DOPIC_WEBP_META_KEY, $stats );

	if ( ! empty( $stats['saved_bytes'] ) ) {
		$totals = get_option(
			DOPIC_WEBP_TOTALS_KEY,
			array(
				'count'       => 0,
				'saved_bytes' => 0,
			)
		);
		$totals['count']       = ( isset( $totals['count'] ) ? absint( $totals['count'] ) : 0 ) + 1;
		$totals['saved_bytes'] = ( isset( $totals['saved_bytes'] ) ? absint( $totals['saved_bytes'] ) : 0 ) + absint( $stats['saved_bytes'] );
		update_option( DOPIC_WEBP_TOTALS_KEY, $totals, false );
	}
}
add_action( 'add_attachment', 'dopic_webp_save_attachment_stats' );

/**
 * Add optimization savings column to the Media Library list view.
 *
 * @param array $columns Existing columns.
 * @return array
 */
function dopic_webp_media_columns( $columns ) {
	$columns['dopic_webp_savings'] = esc_html__( 'Dopic Savings', 'dopic-local-webp-image-optimizer' );
	return $columns;
}
add_filter( 'manage_media_columns', 'dopic_webp_media_columns' );

/**
 * Render the optimization savings column in the Media Library list view.
 *
 * @param string $column_name   Column slug.
 * @param int    $attachment_id Attachment post ID.
 */
function dopic_webp_render_media_column( $column_name, $attachment_id ) {
	if ( 'dopic_webp_savings' !== $column_name ) {
		return;
	}

	$stats = get_post_meta( $attachment_id, DOPIC_WEBP_META_KEY, true );
	if ( empty( $stats ) || ! is_array( $stats ) ) {
		echo '&mdash;';
		return;
	}

	if ( ! empty( $stats['guarded'] ) ) {
		echo esc_html__( 'Kept original (smaller)', 'dopic-local-webp-image-optimizer' );
		return;
	}

	$orig = size_format( absint( $stats['orig_bytes'] ), 1 );
	$new  = size_format( absint( $stats['new_bytes'] ), 1 );
	$pct  = absint( $stats['saved_pct'] );

	echo '<strong>' . esc_html( $orig . ' → ' . $new ) . '</strong>';
	if ( $pct > 0 ) {
		echo '<br /><span style="color:#007017;">' . esc_html( sprintf( '-%d%%', $pct ) ) . '</span>';
	}
	if ( ! empty( $stats['capped_kb'] ) ) {
		echo ' <span class="description">(' . esc_html( sprintf( '≤ %dKB', absint( $stats['capped_kb'] ) ) ) . ')</span>';
	}
}
add_action( 'manage_media_custom_column', 'dopic_webp_render_media_column', 10, 2 );
