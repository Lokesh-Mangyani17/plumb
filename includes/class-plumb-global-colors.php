<?php
/**
 * Reads Divi 5 global colors and finds the closest one to a literal color.
 *
 * @package Plumb
 */

defined( 'ABSPATH' ) || exit;

/**
 * Global color palette reader.
 *
 * Divi 5 keeps global colors in the theme options under
 * et_divi > et_global_data > global_colors, keyed by ids such as "gcid-abc123".
 * Each record holds at least "color", "label" and "status". The Divi Library
 * export format stores them as [ id, record ] pairs instead, so both shapes are accepted.
 */
class Plumb_Global_Colors {

	/**
	 * Cached palette.
	 *
	 * @var array|null
	 */
	private $colors = null;

	/**
	 * Returns active global colors.
	 *
	 * @return array[] Each with id, label, value (raw), parsed (channels) and hex.
	 */
	public function all() {
		if ( null !== $this->colors ) {
			return $this->colors;
		}

		$raw = self::read_raw();
		$map = array();
		foreach ( (array) $raw as $key => $record ) {
			// Tuple format: [ id, record ].
			if ( is_array( $record ) && isset( $record[0], $record[1] ) && is_string( $record[0] ) && is_array( $record[1] ) ) {
				$key    = $record[0];
				$record = $record[1];
			}
			if ( ! is_array( $record ) || ! isset( $record['color'] ) ) {
				continue;
			}
			$id = isset( $record['id'] ) && is_string( $record['id'] ) ? $record['id'] : (string) $key;
			if ( '' === $id ) {
				continue;
			}
			$map[ $id ] = $record;
		}

		// Divi's five built-in colors come from the theme customizer, not from the global colors list.
		foreach ( self::read_customizer() as $id => $record ) {
			if ( ! isset( $map[ $id ] ) ) {
				$map[ $id ] = $record;
			}
		}

		$colors = array();
		foreach ( $map as $id => $record ) {
			if ( isset( $record['status'] ) && 'active' !== $record['status'] ) {
				continue;
			}
			$value  = self::resolve( $record['color'], $map );
			$parsed = Plumb_Color::parse( $value );
			if ( null === $parsed ) {
				continue;
			}
			$colors[] = array(
				'id'     => $id,
				'label'  => isset( $record['label'] ) && '' !== $record['label'] ? (string) $record['label'] : __( 'Unnamed color', 'plumb' ),
				'value'  => $value,
				'parsed' => $parsed,
				'hex'    => Plumb_Color::to_hex( $parsed ),
			);
		}

		$this->colors = $colors;
		return $colors;
	}

	/**
	 * Looks up one global color by id.
	 *
	 * @param string $id Global color id.
	 * @return array|null
	 */
	public function get( $id ) {
		foreach ( $this->all() as $color ) {
			if ( $color['id'] === $id ) {
				return $color;
			}
		}
		return null;
	}

	/**
	 * Finds the visually closest global color.
	 *
	 * @param string $value Literal color.
	 * @return array|null The global color plus a "distance" key, or null when there is no palette.
	 */
	public function nearest( $value ) {
		$parsed = Plumb_Color::parse( $value );
		if ( null === $parsed ) {
			return null;
		}
		$best = null;
		foreach ( $this->all() as $color ) {
			$d = Plumb_Color::distance( $parsed, $color['parsed'] );
			if ( null === $best || $d < $best['distance'] ) {
				$best             = $color;
				$best['distance'] = $d;
			}
		}
		return $best;
	}

	/**
	 * Builds the attribute string Divi 5 uses to point at a global color.
	 *
	 * @param string $id Global color id.
	 * @return string
	 */
	public static function reference( $id ) {
		$payload = array(
			'type'  => 'color',
			'value' => array(
				'name'     => $id,
				'settings' => new stdClass(),
			),
		);
		return '$variable(' . wp_json_encode( $payload, JSON_UNESCAPED_SLASHES ) . ')$';
	}

	/**
	 * Reads the stored palette from the Divi theme options.
	 *
	 * @return array
	 */
	private static function read_raw() {
		$global_data = null;

		if ( function_exists( 'et_get_option' ) ) {
			$global_data = et_get_option( 'et_global_data', null );
		}
		if ( empty( $global_data ) ) {
			$options     = get_option( 'et_divi', array() );
			$global_data = is_array( $options ) && isset( $options['et_global_data'] ) ? $options['et_global_data'] : null;
		}
		if ( is_string( $global_data ) ) {
			$decoded     = json_decode( $global_data, true );
			$global_data = is_array( $decoded ) ? $decoded : maybe_unserialize( $global_data );
		}
		if ( ! is_array( $global_data ) || empty( $global_data['global_colors'] ) ) {
			return array();
		}

		$colors = $global_data['global_colors'];
		if ( is_string( $colors ) ) {
			$colors = json_decode( $colors, true );
		}
		return is_array( $colors ) ? $colors : array();
	}

	/**
	 * Reads Divi's built-in customizer colors (Primary, Secondary, Heading, Body, Link).
	 *
	 * Divi 5 exposes these as gcid-primary-color and friends, backed by theme options.
	 *
	 * @return array[] Records keyed by global color id.
	 */
	private static function read_customizer() {
		$options = get_option( 'et_divi', array() );
		$options = is_array( $options ) ? $options : array();
		$colors  = array(
			'gcid-primary-color'   => array( 'accent_color', '#2ea3f2', __( 'Primary Color', 'plumb' ) ),
			'gcid-secondary-color' => array( 'secondary_accent_color', '#2ea3f2', __( 'Secondary Color', 'plumb' ) ),
			'gcid-heading-color'   => array( 'header_color', '#666666', __( 'Heading Text Color', 'plumb' ) ),
			'gcid-body-color'      => array( 'font_color', '#666666', __( 'Body Text Color', 'plumb' ) ),
			'gcid-link-color'      => array( 'link_color', '#2ea3f2', __( 'Link Color', 'plumb' ) ),
		);

		$records = array();
		foreach ( $colors as $id => $def ) {
			list( $key, $fallback, $label ) = $def;
			if ( function_exists( 'et_get_option' ) ) {
				$value = et_get_option( $key, $fallback );
			} else {
				$value = isset( $options[ $key ] ) ? $options[ $key ] : $fallback;
			}
			$records[ $id ] = array(
				'color'  => is_string( $value ) && '' !== $value ? $value : $fallback,
				'label'  => $label,
				'status' => 'active',
			);
		}
		return $records;
	}

	/**
	 * Follows a global color that points at another global color.
	 *
	 * @param string $value Stored color value.
	 * @param array  $map   All records keyed by id.
	 * @param int    $depth Recursion guard.
	 * @return string
	 */
	private static function resolve( $value, $map, $depth = 0 ) {
		$id = Plumb_Block_Scanner::referenced_color_id( $value );
		if ( null === $id || $depth > 5 || ! isset( $map[ $id ]['color'] ) ) {
			return is_string( $value ) ? $value : '';
		}
		return self::resolve( $map[ $id ]['color'], $map, $depth + 1 );
	}
}
