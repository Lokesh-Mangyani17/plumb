<?php
/**
 * Saves a single color swap to a post, with a one-step undo.
 *
 * @package Plumb
 */

defined( 'ABSPATH' ) || exit;

/**
 * Applies and reverts swaps.
 */
class Plumb_Swapper {

	/**
	 * Post meta key holding the content from before the last swap.
	 */
	const BACKUP_META = '_plumb_backup';

	/**
	 * Replaces one hardcoded color with a reference to a global color.
	 *
	 * @param int    $post_id     Post id.
	 * @param int    $block_index Block index from the scan.
	 * @param array  $path        Attribute path.
	 * @param string $expected    Value seen during the scan.
	 * @param string $color_id    Global color id.
	 * @return true|WP_Error
	 */
	public static function swap( $post_id, $block_index, $path, $expected, $color_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'plumb_no_post', __( 'Page not found.', 'plumb' ) );
		}

		$palette = new Plumb_Global_Colors();
		if ( null === $palette->get( $color_id ) ) {
			return new WP_Error( 'plumb_no_color', __( 'That global color does not exist or is inactive.', 'plumb' ) );
		}

		$before  = $post->post_content;
		$updated = Plumb_Block_Scanner::replace_value( $before, $block_index, $path, $expected, Plumb_Global_Colors::reference( $color_id ) );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		return self::save( $post, $before, $updated );
	}

	/**
	 * Restores the content saved before the last swap, if nothing else changed since.
	 *
	 * @param int $post_id Post id.
	 * @return true|WP_Error
	 */
	public static function undo( $post_id ) {
		$post   = get_post( $post_id );
		$backup = get_post_meta( $post_id, self::BACKUP_META, true );
		if ( ! $post || ! is_array( $backup ) || ! isset( $backup['before'], $backup['after_hash'] ) ) {
			return new WP_Error( 'plumb_no_backup', __( 'There is nothing to undo.', 'plumb' ) );
		}
		if ( md5( $post->post_content ) !== $backup['after_hash'] ) {
			return new WP_Error( 'plumb_undo_stale', __( 'The page was edited after the swap, so undo was skipped. Use Revisions instead.', 'plumb' ) );
		}

		$result = self::write( $post->ID, $backup['before'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		delete_post_meta( $post->ID, self::BACKUP_META );
		return true;
	}

	/**
	 * Whether an undo is available for a post.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function can_undo( $post_id ) {
		$backup = get_post_meta( $post_id, self::BACKUP_META, true );
		return is_array( $backup ) && isset( $backup['after_hash'] ) && md5( (string) get_post_field( 'post_content', $post_id, 'raw' ) ) === $backup['after_hash'];
	}

	/**
	 * Stores the backup, then writes the new content.
	 *
	 * @param WP_Post $post    Post.
	 * @param string  $before  Content before.
	 * @param string  $updated Content after.
	 * @return true|WP_Error
	 */
	private static function save( $post, $before, $updated ) {
		$result = self::write( $post->ID, $updated );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Confirm WordPress stored exactly what we wrote (content filters could alter block markup).
		$stored = get_post_field( 'post_content', $post->ID, 'raw' );
		if ( $stored !== $updated ) {
			self::write( $post->ID, $before );
			return new WP_Error( 'plumb_filtered', __( 'WordPress changed the content while saving, so the swap was rolled back.', 'plumb' ) );
		}

		update_post_meta(
			$post->ID,
			self::BACKUP_META,
			wp_slash(
				array(
					'before'     => $before,
					'after_hash' => md5( $updated ),
					'time'       => time(),
					'user'       => get_current_user_id(),
				)
			)
		);
		return true;
	}

	/**
	 * Writes post content through the normal WordPress API, so a revision is created.
	 *
	 * @param int    $post_id Post id.
	 * @param string $content New content.
	 * @return true|WP_Error
	 */
	private static function write( $post_id, $content ) {
		$result = wp_update_post(
			wp_slash(
				array(
					'ID'           => $post_id,
					'post_content' => $content,
				)
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		self::clear_divi_cache( $post_id );
		return true;
	}

	/**
	 * Clears Divi's generated CSS for the post so the front end picks up the change.
	 *
	 * @param int $post_id Post id.
	 */
	private static function clear_divi_cache( $post_id ) {
		if ( class_exists( 'ET_Core_PageResource' ) && method_exists( 'ET_Core_PageResource', 'remove_static_resources' ) ) {
			ET_Core_PageResource::remove_static_resources( $post_id, 'all' );
		}
	}
}
