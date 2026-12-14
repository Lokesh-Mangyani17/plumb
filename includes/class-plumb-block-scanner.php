<?php
/**
 * Finds hardcoded colors in Divi 5 block content and swaps one of them safely.
 *
 * @package Plumb
 */

defined( 'ABSPATH' ) || exit;

/**
 * Divi 5 saves a page as WordPress block markup, for example
 * <!-- wp:divi/text {"module":{"decoration":{"background":{"desktop":{"value":{"color":"#2ea3f2"}}}}}} /-->.
 *
 * The scanner tokenises block comment delimiters with the same pattern WordPress core's
 * block parser uses, but keeps byte offsets. That lets a swap rewrite one block's
 * attribute JSON and leave every other byte of the page untouched.
 */
class Plumb_Block_Scanner {

	/**
	 * Block delimiter pattern, kept in step with WP_Block_Parser::next_token().
	 */
	const DELIMITER_REGEX = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';

	/**
	 * Matches a Divi variable reference to a global color and captures its id.
	 */
	const COLOR_REFERENCE_REGEX = '/^\$variable\((\{.*\})\)\$$/s';

	/**
	 * Returns opening block delimiters that carry attributes, with offsets.
	 *
	 * @param string $content Post content.
	 * @return array[] Each with index, name, offset, length, attrs_json, attrs.
	 */
	public static function tokenize( $content ) {
		$tokens = array();
		if ( ! is_string( $content ) || '' === $content ) {
			return $tokens;
		}
		$count = preg_match_all( self::DELIMITER_REGEX, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		if ( ! $count ) {
			return $tokens;
		}
		$index = 0;
		foreach ( $matches as $m ) {
			if ( isset( $m['closer'] ) && '' !== $m['closer'][0] ) {
				continue;
			}
			$namespace = isset( $m['namespace'] ) && '' !== $m['namespace'][0] ? $m['namespace'][0] : 'core/';
			// The captured group includes the whitespace after the JSON; keep only the JSON itself.
			$json  = isset( $m['attrs'] ) && -1 !== $m['attrs'][1] ? rtrim( $m['attrs'][0] ) : '';
			$attrs = '' === $json ? array() : json_decode( $json, true );

			$tokens[] = array(
				'index'      => $index++,
				'name'       => $namespace . $m['name'][0],
				'offset'     => $m[0][1],
				'length'     => strlen( $m[0][0] ),
				'raw'        => $m[0][0],
				'attrs_json' => $json,
				'attrs'      => is_array( $attrs ) ? $attrs : null,
				'void'       => isset( $m['void'] ) && '' !== $m['void'][0],
			);
		}
		return $tokens;
	}

	/**
	 * Whether the content looks like a Divi 5 page.
	 *
	 * @param string $content Post content.
	 * @return bool
	 */
	public static function is_divi5( $content ) {
		return is_string( $content ) && false !== strpos( $content, 'wp:divi/' );
	}

	/**
	 * Whether the content still uses Divi 4 shortcodes.
	 *
	 * @param string $content Post content.
	 * @return bool
	 */
	public static function is_divi4( $content ) {
		return is_string( $content ) && false !== strpos( $content, '[et_pb_section' );
	}

	/**
	 * Scans content and reports every color value.
	 *
	 * @param string                   $content Post content.
	 * @param Plumb_Global_Colors|null $palette Palette used to suggest replacements.
	 * @return array {
	 *     @type array[] $findings   Hardcoded colors (swappable) and embedded colors (report only).
	 *     @type int     $references Count of values already pointing at a global color.
	 *     @type int     $blocks     Count of Divi blocks scanned.
	 *     @type int     $unreadable Count of blocks whose attributes could not be decoded.
	 * }
	 */
	public static function scan( $content, $palette = null ) {
		$result = array(
			'findings'   => array(),
			'references' => 0,
			'blocks'     => 0,
			'unreadable' => 0,
		);

		foreach ( self::tokenize( $content ) as $token ) {
			if ( 0 !== strpos( $token['name'], 'divi/' ) || '' === $token['attrs_json'] ) {
				continue;
			}
			++$result['blocks'];
			if ( null === $token['attrs'] ) {
				++$result['unreadable'];
				continue;
			}
			self::walk( $token['attrs'], array(), $token, $palette, $result );
		}

		return $result;
	}

	/**
	 * Recursively visits attribute leaves.
	 *
	 * @param mixed                    $node    Current node.
	 * @param array                    $path    Keys leading to the node.
	 * @param array                    $token   Block token.
	 * @param Plumb_Global_Colors|null $palette Palette.
	 * @param array                    $result  Accumulator.
	 */
	private static function walk( $node, $path, $token, $palette, &$result ) {
		if ( is_array( $node ) ) {
			foreach ( $node as $key => $child ) {
				$child_path   = $path;
				$child_path[] = $key;
				self::walk( $child, $child_path, $token, $palette, $result );
			}
			return;
		}
		if ( ! is_string( $node ) || '' === $node ) {
			return;
		}

		if ( null !== self::referenced_color_id( $node ) ) {
			++$result['references'];
			return;
		}

		$path_text  = implode( '.', $path );
		$color_path = 1 === preg_match( '/colou?r/i', $path_text );

		if ( Plumb_Color::is_single_color( $node ) && ( $color_path || self::is_unambiguous_color( $node ) ) ) {
			$result['findings'][] = self::finding( 'hardcoded', $node, $node, $path, $token, $palette );
			return;
		}

		// Colors inside gradients, shadows, custom CSS or Code modules: reported, not swapped.
		$is_code = 'divi/code' === $token['name'] && 'content' === reset( $path );
		if ( $color_path || $is_code || 1 === preg_match( '/gradient|shadow|css|style/i', $path_text ) ) {
			foreach ( Plumb_Color::find_embedded( $node, $is_code ) as $color ) {
				$result['findings'][] = self::finding( 'embedded', $color, $node, $path, $token, $palette );
			}
		}
	}

	/**
	 * Rules out values like an "#add" link anchor that only look like short hex colors.
	 *
	 * @param string $value Single color string.
	 * @return bool
	 */
	private static function is_unambiguous_color( $value ) {
		$value = trim( $value );
		return 0 === stripos( $value, 'rgb' ) || 1 === preg_match( '/^#([0-9a-f]{6}|[0-9a-f]{8})$/i', $value );
	}

	/**
	 * Builds one finding row.
	 *
	 * @param string                   $kind    hardcoded or embedded.
	 * @param string                   $color   The literal color.
	 * @param string                   $value   The full attribute value.
	 * @param array                    $path    Attribute path.
	 * @param array                    $token   Block token.
	 * @param Plumb_Global_Colors|null $palette Palette.
	 * @return array
	 */
	private static function finding( $kind, $color, $value, $path, $token, $palette ) {
		$parsed = Plumb_Color::parse( $color );
		return array(
			'kind'        => $kind,
			'block_index' => $token['index'],
			'block_name'  => $token['name'],
			'path'        => $path,
			'value'       => $value,
			'color'       => $color,
			'hex'         => $parsed ? Plumb_Color::to_hex( $parsed ) : '',
			'nearest'     => $palette ? $palette->nearest( $color ) : null,
		);
	}

	/**
	 * Returns the global color id a value points at, or null.
	 *
	 * @param mixed $value Attribute value.
	 * @return string|null
	 */
	public static function referenced_color_id( $value ) {
		if ( ! is_string( $value ) || 0 !== strpos( $value, '$variable(' ) ) {
			return null;
		}
		if ( ! preg_match( self::COLOR_REFERENCE_REGEX, $value, $m ) ) {
			return null;
		}
		$data = json_decode( $m[1], true );
		if ( ! is_array( $data ) || ! isset( $data['type'], $data['value']['name'] ) || 'color' !== $data['type'] ) {
			return null;
		}
		return (string) $data['value']['name'];
	}

	/**
	 * Replaces one attribute value in one block, leaving every other byte as it was.
	 *
	 * @param string $content     Current post content.
	 * @param int    $block_index Index from tokenize().
	 * @param array  $path        Attribute path.
	 * @param string $expected    Value the caller saw when scanning. The swap is refused if it changed.
	 * @param string $replacement New value.
	 * @return string|WP_Error New content.
	 */
	public static function replace_value( $content, $block_index, $path, $expected, $replacement ) {
		$tokens = self::tokenize( $content );
		if ( ! isset( $tokens[ $block_index ] ) ) {
			return new WP_Error( 'plumb_block_missing', __( 'That module is no longer on the page. Scan again.', 'plumb' ) );
		}
		$token = $tokens[ $block_index ];
		if ( 0 !== strpos( $token['name'], 'divi/' ) || ! is_array( $token['attrs'] ) ) {
			return new WP_Error( 'plumb_block_invalid', __( 'That block is not a readable Divi module.', 'plumb' ) );
		}
		if ( empty( $path ) ) {
			return new WP_Error( 'plumb_path_invalid', __( 'Invalid attribute path.', 'plumb' ) );
		}

		// Decode to objects so empty objects stay "{}" when re-encoded, exactly as Divi wrote them.
		$attrs = json_decode( $token['attrs_json'] );
		if ( ! is_object( $attrs ) ) {
			return new WP_Error( 'plumb_block_invalid', __( 'That block is not a readable Divi module.', 'plumb' ) );
		}
		$parent = $attrs;
		$last   = array_pop( $path );
		foreach ( $path as $key ) {
			$parent = self::child( $parent, $key );
			if ( null === $parent ) {
				return new WP_Error( 'plumb_path_missing', __( 'That setting is no longer on the module. Scan again.', 'plumb' ) );
			}
		}
		if ( self::child( $parent, $last ) !== $expected ) {
			return new WP_Error( 'plumb_value_changed', __( 'The value changed since the scan. Scan again before swapping.', 'plumb' ) );
		}
		$path[] = $last;
		$attrs  = self::set_path( $attrs, $path, $replacement );

		return self::splice( $content, $token, $tokens, $attrs );
	}

	/**
	 * Returns a copy of $node with the value at $path replaced.
	 *
	 * @param mixed $node  Object or list.
	 * @param array $path  Remaining path.
	 * @param mixed $value New value.
	 * @return mixed
	 */
	private static function set_path( $node, $path, $value ) {
		$key = array_shift( $path );
		if ( is_object( $node ) ) {
			$node->{$key} = empty( $path ) ? $value : self::set_path( $node->{$key}, $path, $value );
		} else {
			$node[ $key ] = empty( $path ) ? $value : self::set_path( $node[ $key ], $path, $value );
		}
		return $node;
	}

	/**
	 * Reads one child of an object or list.
	 *
	 * @param mixed      $node Object or list.
	 * @param int|string $key  Key.
	 * @return mixed|null
	 */
	private static function child( $node, $key ) {
		if ( is_object( $node ) && property_exists( $node, (string) $key ) ) {
			return $node->{$key};
		}
		if ( is_array( $node ) && array_key_exists( $key, $node ) ) {
			return $node[ $key ];
		}
		return null;
	}

	/**
	 * Writes new attributes into one block opener and verifies the result.
	 *
	 * @param string $content Post content.
	 * @param array  $token   Target token.
	 * @param array  $tokens  All tokens before the edit.
	 * @param object $attrs   New attributes.
	 * @return string|WP_Error
	 */
	private static function splice( $content, $token, $tokens, $attrs ) {
		$new_json = serialize_block_attributes( $attrs );
		$opener   = substr_replace( $token['raw'], $new_json, strpos( $token['raw'], $token['attrs_json'] ), strlen( $token['attrs_json'] ) );
		$updated  = substr_replace( $content, $opener, $token['offset'], $token['length'] );

		// Safety net: the page must still tokenise to the same blocks, and the edited block must decode to exactly what we meant to write.
		$after    = self::tokenize( $updated );
		$expected = json_decode( wp_json_encode( $attrs ), true );
		if ( count( $after ) !== count( $tokens ) || ! isset( $after[ $token['index'] ] ) || $after[ $token['index'] ]['attrs'] !== $expected ) {
			return new WP_Error( 'plumb_verify_failed', __( 'The edit could not be verified, so nothing was saved.', 'plumb' ) );
		}
		foreach ( $tokens as $i => $before ) {
			if ( $i !== $token['index'] && $before['raw'] !== $after[ $i ]['raw'] ) {
				return new WP_Error( 'plumb_verify_failed', __( 'The edit could not be verified, so nothing was saved.', 'plumb' ) );
			}
		}

		return $updated;
	}
}
