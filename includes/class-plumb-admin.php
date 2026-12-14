<?php
/**
 * Tools > Plumb admin screen.
 *
 * @package Plumb
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the scan screen and handles swap and undo requests.
 */
class Plumb_Admin {

	const PAGE_SLUG  = 'plumb';
	const CAPABILITY = 'manage_options';

	/**
	 * Hooks into WordPress.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_plumb_swap', array( __CLASS__, 'handle_swap' ) );
		add_action( 'admin_post_plumb_undo', array( __CLASS__, 'handle_undo' ) );
	}

	/**
	 * Registers the Tools submenu.
	 */
	public static function menu() {
		add_management_page(
			__( 'Plumb', 'plumb' ),
			__( 'Plumb', 'plumb' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * URL of the screen, optionally for one post.
	 *
	 * @param int   $post_id Post id.
	 * @param array $args    Extra query args.
	 * @return string
	 */
	private static function url( $post_id = 0, $args = array() ) {
		$args = array_merge( array( 'page' => self::PAGE_SLUG ), $post_id ? array( 'post_id' => $post_id ) : array(), $args );
		return add_query_arg( $args, admin_url( 'tools.php' ) );
	}

	/**
	 * Lists posts whose content contains Divi 5 blocks.
	 *
	 * @return WP_Post[]
	 */
	private static function divi_posts() {
		global $wpdb;
		$types = get_post_types( array( 'show_ui' => true ) );
		unset( $types['attachment'] );
		if ( empty( $types ) ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$params       = array_merge( array( '%' . $wpdb->esc_like( '<!-- wp:divi/' ) . '%' ), array_values( $types ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin-only list, a meta-free LIKE query is not possible via WP_Query.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholders are built above.
				"SELECT ID FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_type IN ($placeholders) AND post_status NOT IN ('trash','auto-draft','inherit') ORDER BY post_modified DESC LIMIT 200",
				$params
			)
		);
		return array_filter( array_map( 'get_post', $ids ) );
	}

	/**
	 * Renders the screen.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to use Plumb.', 'plumb' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view state.
		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
		$notice  = isset( $_GET['plumb_notice'] ) ? sanitize_key( wp_unslash( $_GET['plumb_notice'] ) ) : '';
		$error   = isset( $_GET['plumb_error'] ) ? sanitize_key( wp_unslash( $_GET['plumb_error'] ) ) : '';
		// phpcs:enable

		$palette = new Plumb_Global_Colors();
		$colors  = $palette->all();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Plumb: hardcoded color check', 'plumb' ); ?></h1>
			<p><?php esc_html_e( 'Prototype. Scans one Divi 5 page for colors typed in by hand instead of taken from your global colors, and swaps one at a time.', 'plumb' ); ?></p>

			<?php self::render_notice( $notice, $error, $post_id ); ?>

			<form method="get" action="<?php echo esc_url( admin_url( 'tools.php' ) ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
				<label for="plumb-post"><?php esc_html_e( 'Page to scan:', 'plumb' ); ?></label>
				<select id="plumb-post" name="post_id">
					<option value=""><?php esc_html_e( 'Choose a Divi 5 page', 'plumb' ); ?></option>
					<?php foreach ( self::divi_posts() as $p ) : ?>
						<option value="<?php echo esc_attr( $p->ID ); ?>" <?php selected( $post_id, $p->ID ); ?>>
							<?php echo esc_html( sprintf( '%s (%s #%d)', get_the_title( $p ) ? get_the_title( $p ) : __( '(no title)', 'plumb' ), $p->post_type, $p->ID ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<?php submit_button( __( 'Scan', 'plumb' ), 'primary', '', false ); ?>
			</form>

			<h2><?php esc_html_e( 'Global colors found', 'plumb' ); ?></h2>
			<?php if ( empty( $colors ) ) : ?>
				<p><?php esc_html_e( 'No active global colors were found. Add some in the Divi 5 Visual Builder (Global Variables > Colors), then scan again.', 'plumb' ); ?></p>
			<?php else : ?>
				<p>
					<?php foreach ( $colors as $c ) : ?>
						<span style="display:inline-flex;align-items:center;gap:4px;margin:0 12px 6px 0;">
							<?php self::swatch( $c['hex'] ); ?>
							<?php echo esc_html( $c['label'] . ' ' . $c['hex'] ); ?>
						</span>
					<?php endforeach; ?>
				</p>
			<?php endif; ?>

			<?php
			if ( $post_id ) {
				self::render_results( $post_id, $palette );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Renders a success or error notice after a redirect.
	 *
	 * @param string $notice  Notice code.
	 * @param string $error   Error code.
	 * @param int    $post_id Post id.
	 */
	private static function render_notice( $notice, $error, $post_id ) {
		$messages = array(
			'swapped' => __( 'Swapped. Open the page in the Visual Builder and check that it loads and the color looks right.', 'plumb' ),
			'undone'  => __( 'Undone. The page is back to how it was before the swap.', 'plumb' ),
		);
		if ( isset( $messages[ $notice ] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( $messages[ $notice ] );
			if ( $post_id && 'swapped' === $notice ) {
				echo ' <a href="' . esc_url( self::builder_url( $post_id ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open in Visual Builder', 'plumb' ) . '</a>';
			}
			echo '</p></div>';
		}
		if ( '' !== $error ) {
			$text = get_transient( 'plumb_error_' . get_current_user_id() );
			delete_transient( 'plumb_error_' . get_current_user_id() );
			echo '<div class="notice notice-error"><p>' . esc_html( $text ? $text : __( 'Something went wrong.', 'plumb' ) ) . '</p></div>';
		}
	}

	/**
	 * Renders scan results for one post.
	 *
	 * @param int                 $post_id Post id.
	 * @param Plumb_Global_Colors $palette Palette.
	 */
	private static function render_results( $post_id, $palette ) {
		$post = get_post( $post_id );
		if ( ! $post || ! current_user_can( 'edit_post', $post_id ) ) {
			echo '<p>' . esc_html__( 'You cannot edit that page.', 'plumb' ) . '</p>';
			return;
		}

		echo '<h2>' . esc_html( sprintf( /* translators: %s: page title */ __( 'Results for "%s"', 'plumb' ), get_the_title( $post ) ) ) . '</h2>';

		if ( ! Plumb_Block_Scanner::is_divi5( $post->post_content ) ) {
			$msg = Plumb_Block_Scanner::is_divi4( $post->post_content )
				? __( 'This page still uses Divi 4 shortcodes. Open it in the Divi 5 builder once to convert it, then scan again.', 'plumb' )
				: __( 'This page has no Divi 5 modules.', 'plumb' );
			echo '<p>' . esc_html( $msg ) . '</p>';
			return;
		}

		$scan      = Plumb_Block_Scanner::scan( $post->post_content, $palette );
		$hardcoded = array_filter(
			$scan['findings'],
			static function ( $f ) {
				return 'hardcoded' === $f['kind'];
			}
		);
		$embedded  = array_diff_key( $scan['findings'], $hardcoded );
		$colors    = $palette->all();

		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: modules scanned, 2: hardcoded colors, 3: global color references, 4: colors inside gradients or CSS */
				__( 'Scanned %1$d modules. %2$d hardcoded colors, %3$d values already use a global color, %4$d colors inside gradients or custom CSS (listed, not swappable yet).', 'plumb' ),
				$scan['blocks'],
				count( $hardcoded ),
				$scan['references'],
				count( $embedded )
			)
		) . '</p>';

		if ( $scan['unreadable'] ) {
			echo '<p>' . esc_html( sprintf( /* translators: %d: count */ __( '%d modules had settings Plumb could not read and were skipped.', 'plumb' ), $scan['unreadable'] ) ) . '</p>';
		}

		if ( Plumb_Swapper::can_undo( $post_id ) ) {
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:1em;">
				<input type="hidden" name="action" value="plumb_undo" />
				<input type="hidden" name="post_id" value="<?php echo esc_attr( $post_id ); ?>" />
				<?php wp_nonce_field( 'plumb_undo_' . $post_id ); ?>
				<?php submit_button( __( 'Undo last swap', 'plumb' ), 'secondary', '', false ); ?>
				<a class="button" href="<?php echo esc_url( self::builder_url( $post_id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open in Visual Builder', 'plumb' ); ?></a>
			</form>
			<?php
		}

		if ( empty( $scan['findings'] ) ) {
			echo '<p>' . esc_html__( 'No hardcoded colors. Nice.', 'plumb' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Color', 'plumb' ); ?></th>
					<th><?php esc_html_e( 'Module', 'plumb' ); ?></th>
					<th><?php esc_html_e( 'Setting', 'plumb' ); ?></th>
					<th><?php esc_html_e( 'Closest global color', 'plumb' ); ?></th>
					<th><?php esc_html_e( 'Action', 'plumb' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $scan['findings'] as $f ) : ?>
				<tr>
					<td><?php self::swatch( $f['hex'] ); ?> <code><?php echo esc_html( $f['color'] ); ?></code></td>
					<td><?php echo esc_html( $f['block_name'] . ' #' . $f['block_index'] ); ?></td>
					<td><code><?php echo esc_html( implode( ' › ', $f['path'] ) ); ?></code></td>
					<td>
						<?php if ( $f['nearest'] ) : ?>
							<?php self::swatch( $f['nearest']['hex'] ); ?>
							<?php echo esc_html( $f['nearest']['label'] ); ?>
							<br /><small><?php echo esc_html( self::match_label( $f['nearest']['distance'] ) ); ?></small>
						<?php else : ?>
							&mdash;
						<?php endif; ?>
					</td>
					<td>
						<?php if ( 'hardcoded' === $f['kind'] && ! empty( $colors ) ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="plumb_swap" />
								<input type="hidden" name="post_id" value="<?php echo esc_attr( $post_id ); ?>" />
								<input type="hidden" name="block_index" value="<?php echo esc_attr( $f['block_index'] ); ?>" />
								<input type="hidden" name="path" value="<?php echo esc_attr( wp_json_encode( $f['path'] ) ); ?>" />
								<input type="hidden" name="expected" value="<?php echo esc_attr( $f['value'] ); ?>" />
								<?php wp_nonce_field( 'plumb_swap_' . $post_id ); ?>
								<select name="color_id" aria-label="<?php esc_attr_e( 'Global color', 'plumb' ); ?>">
									<?php foreach ( $colors as $c ) : ?>
										<option value="<?php echo esc_attr( $c['id'] ); ?>" <?php selected( $f['nearest'] ? $f['nearest']['id'] : '', $c['id'] ); ?>><?php echo esc_html( $c['label'] . ' ' . $c['hex'] ); ?></option>
									<?php endforeach; ?>
								</select>
								<?php submit_button( __( 'Swap', 'plumb' ), 'small', '', false ); ?>
							</form>
						<?php elseif ( 'embedded' === $f['kind'] ) : ?>
							<em><?php esc_html_e( 'Inside a gradient or CSS. Report only.', 'plumb' ); ?></em>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Plain-language label for a color distance.
	 *
	 * @param float $distance Delta E.
	 * @return string
	 */
	private static function match_label( $distance ) {
		if ( $distance < 0.5 ) {
			return __( 'Exact match', 'plumb' );
		}
		if ( $distance < 5 ) {
			/* translators: %s: distance */
			return sprintf( __( 'Near match (difference %s, hard to see)', 'plumb' ), number_format_i18n( $distance, 1 ) );
		}
		/* translators: %s: distance */
		return sprintf( __( 'Not close (difference %s, the color will visibly change)', 'plumb' ), number_format_i18n( $distance, 1 ) );
	}

	/**
	 * Prints a small color swatch. The value is always a normalised hex from Plumb_Color::to_hex().
	 *
	 * @param string $hex Hex color.
	 */
	private static function swatch( $hex ) {
		if ( ! preg_match( '/^#[0-9a-f]{6}([0-9a-f]{2})?$/i', $hex ) ) {
			return;
		}
		printf(
			'<span style="display:inline-block;width:16px;height:16px;border:1px solid #8c8f94;border-radius:3px;vertical-align:middle;background:%s;"></span>',
			esc_attr( $hex )
		);
	}

	/**
	 * Visual Builder URL for a post.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private static function builder_url( $post_id ) {
		return add_query_arg( 'et_fb', '1', get_permalink( $post_id ) );
	}

	/**
	 * Handles a swap request.
	 */
	public static function handle_swap() {
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		check_admin_referer( 'plumb_swap_' . $post_id );
		if ( ! current_user_can( self::CAPABILITY ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to edit this page.', 'plumb' ), 403 );
		}

		$block_index = isset( $_POST['block_index'] ) ? absint( $_POST['block_index'] ) : -1;
		// Path and expected value are compared against the stored content, never written as-is, so they are only unslashed here.
		$path     = isset( $_POST['path'] ) ? json_decode( wp_unslash( $_POST['path'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$expected = isset( $_POST['expected'] ) ? wp_unslash( $_POST['expected'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$color_id = isset( $_POST['color_id'] ) ? sanitize_text_field( wp_unslash( $_POST['color_id'] ) ) : '';

		$valid_path = is_array( $path ) && ! empty( $path ) && count( $path ) < 32 && count( array_filter( $path, 'is_scalar' ) ) === count( $path );
		if ( ! $valid_path ) {
			$result = new WP_Error( 'plumb_path_invalid', __( 'Invalid request. Scan again.', 'plumb' ) );
		} else {
			$result = Plumb_Swapper::swap( $post_id, $block_index, $path, $expected, $color_id );
		}

		self::redirect( $post_id, $result, 'swapped' );
	}

	/**
	 * Handles an undo request.
	 */
	public static function handle_undo() {
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		check_admin_referer( 'plumb_undo_' . $post_id );
		if ( ! current_user_can( self::CAPABILITY ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to edit this page.', 'plumb' ), 403 );
		}
		self::redirect( $post_id, Plumb_Swapper::undo( $post_id ), 'undone' );
	}

	/**
	 * Redirects back to the screen with a notice.
	 *
	 * @param int           $post_id Post id.
	 * @param true|WP_Error $result  Result.
	 * @param string        $notice  Success notice code.
	 */
	private static function redirect( $post_id, $result, $notice ) {
		if ( is_wp_error( $result ) ) {
			set_transient( 'plumb_error_' . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS );
			$args = array( 'plumb_error' => $result->get_error_code() );
		} else {
			$args = array( 'plumb_notice' => $notice );
		}
		wp_safe_redirect( self::url( $post_id, $args ) );
		exit;
	}
}
