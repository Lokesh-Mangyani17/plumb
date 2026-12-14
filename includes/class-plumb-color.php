<?php
/**
 * Color parsing and perceptual distance helpers.
 *
 * @package Plumb
 */

defined( 'ABSPATH' ) || exit;

/**
 * Parses CSS color strings and measures how far apart two colors look.
 */
class Plumb_Color {

	/**
	 * Matches a string that is exactly one hex or rgb()/rgba() color.
	 */
	const SINGLE_COLOR_REGEX = '/^\s*(#[0-9a-f]{3,8}|rgba?\(\s*[0-9.\s,%\/]+\))\s*$/i';

	/**
	 * Matches hex or rgb()/rgba() colors anywhere inside a longer string.
	 */
	const EMBEDDED_COLOR_REGEX = '/#[0-9a-f]{8}\b|#[0-9a-f]{6}\b|#[0-9a-f]{3,4}\b|rgba?\(\s*[0-9.\s,%\/]+\)/i';

	/**
	 * Returns true when the whole string is one literal color.
	 *
	 * @param string $value Raw attribute value.
	 * @return bool
	 */
	public static function is_single_color( $value ) {
		return is_string( $value ) && 1 === preg_match( self::SINGLE_COLOR_REGEX, $value ) && null !== self::parse( $value );
	}

	/**
	 * Finds literal colors embedded in a longer string, such as a gradient.
	 *
	 * @param string $value  Raw attribute value.
	 * @param bool   $strict Skip 3 and 4 digit hex, which in HTML is often a link anchor such as "#add".
	 * @return string[]
	 */
	public static function find_embedded( $value, $strict = false ) {
		if ( ! is_string( $value ) || false !== strpos( $value, '$variable(' ) ) {
			return array();
		}
		preg_match_all( self::EMBEDDED_COLOR_REGEX, $value, $matches );
		$colors = array_filter( $matches[0], array( __CLASS__, 'parse' ) );
		if ( $strict ) {
			$colors = array_filter(
				$colors,
				static function ( $c ) {
					return '#' !== $c[0] || in_array( strlen( $c ), array( 7, 9 ), true );
				}
			);
		}
		return array_values( $colors );
	}

	/**
	 * Parses a hex or rgb()/rgba() string into channels.
	 *
	 * @param string $value Color string.
	 * @return array|null Array with r, g, b (0-255) and a (0-1), or null when not a color.
	 */
	public static function parse( $value ) {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = strtolower( trim( $value ) );

		if ( preg_match( '/^#([0-9a-f]{3,8})$/', $value, $m ) ) {
			$hex = $m[1];
			$len = strlen( $hex );
			if ( 3 === $len || 4 === $len ) {
				$hex = preg_replace( '/(.)/', '$1$1', $hex );
				$len = strlen( $hex );
			}
			if ( 6 !== $len && 8 !== $len ) {
				return null;
			}
			return array(
				'r' => hexdec( substr( $hex, 0, 2 ) ),
				'g' => hexdec( substr( $hex, 2, 2 ) ),
				'b' => hexdec( substr( $hex, 4, 2 ) ),
				'a' => 8 === $len ? round( hexdec( substr( $hex, 6, 2 ) ) / 255, 3 ) : 1.0,
			);
		}

		if ( preg_match( '/^rgba?\((.*)\)$/', $value, $m ) ) {
			$parts = preg_split( '/[\s,\/]+/', trim( $m[1] ) );
			$parts = array_values( array_filter( $parts, 'strlen' ) );
			if ( count( $parts ) < 3 || count( $parts ) > 4 ) {
				return null;
			}
			$channels = array();
			for ( $i = 0; $i < 3; $i++ ) {
				$p = $parts[ $i ];
				if ( ! is_numeric( rtrim( $p, '%' ) ) ) {
					return null;
				}
				$n          = '%' === substr( $p, -1 ) ? (float) $p * 2.55 : (float) $p;
				$channels[] = (int) round( max( 0, min( 255, $n ) ) );
			}
			$alpha = 1.0;
			if ( isset( $parts[3] ) ) {
				$p = $parts[3];
				if ( ! is_numeric( rtrim( $p, '%' ) ) ) {
					return null;
				}
				$alpha = '%' === substr( $p, -1 ) ? (float) $p / 100 : (float) $p;
				$alpha = max( 0, min( 1, $alpha ) );
			}
			return array(
				'r' => $channels[0],
				'g' => $channels[1],
				'b' => $channels[2],
				'a' => $alpha,
			);
		}

		return null;
	}

	/**
	 * Converts sRGB channels to CIE L*a*b* (D65).
	 *
	 * @param array $rgb Parsed color.
	 * @return float[] L, a, b.
	 */
	public static function to_lab( $rgb ) {
		$lin = array();
		foreach ( array( 'r', 'g', 'b' ) as $k ) {
			$c     = $rgb[ $k ] / 255;
			$lin[] = $c <= 0.04045 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		}
		$x = ( $lin[0] * 0.4124 + $lin[1] * 0.3576 + $lin[2] * 0.1805 ) / 0.95047;
		$y = ( $lin[0] * 0.2126 + $lin[1] * 0.7152 + $lin[2] * 0.0722 ) / 1.0;
		$z = ( $lin[0] * 0.0193 + $lin[1] * 0.1192 + $lin[2] * 0.9505 ) / 1.08883;

		$f = static function ( $t ) {
			return $t > 0.008856 ? pow( $t, 1 / 3 ) : ( 7.787 * $t ) + ( 16 / 116 );
		};

		$fx = $f( $x );
		$fy = $f( $y );
		$fz = $f( $z );

		return array( ( 116 * $fy ) - 16, 500 * ( $fx - $fy ), 200 * ( $fy - $fz ) );
	}

	/**
	 * Perceptual distance between two colors (CIE76 Delta E, plus an alpha penalty).
	 *
	 * Under about 2 is hard to see, under about 5 reads as "the same color" to most people.
	 *
	 * @param array $c1 Parsed color.
	 * @param array $c2 Parsed color.
	 * @return float
	 */
	public static function distance( $c1, $c2 ) {
		$l1 = self::to_lab( $c1 );
		$l2 = self::to_lab( $c2 );
		$de = sqrt( pow( $l1[0] - $l2[0], 2 ) + pow( $l1[1] - $l2[1], 2 ) + pow( $l1[2] - $l2[2], 2 ) );
		return round( $de + abs( $c1['a'] - $c2['a'] ) * 100, 2 );
	}

	/**
	 * Normalised #rrggbb or #rrggbbaa form, for display and exact comparison.
	 *
	 * @param array $rgb Parsed color.
	 * @return string
	 */
	public static function to_hex( $rgb ) {
		$hex = sprintf( '#%02x%02x%02x', $rgb['r'], $rgb['g'], $rgb['b'] );
		if ( $rgb['a'] < 1 ) {
			$hex .= sprintf( '%02x', (int) round( $rgb['a'] * 255 ) );
		}
		return $hex;
	}
}
