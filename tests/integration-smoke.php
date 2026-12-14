<?php
/**
 * Integration smoke test. Run inside a throwaway WordPress with:
 *   wp eval-file tests/integration-smoke.php
 *
 * Seeds Divi 5 style global colors and a page, then scans, swaps, verifies and undoes.
 *
 * @package Plumb
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DevelopmentFunctions

$fail = 0;
$ok   = static function ( $cond, $label ) use ( &$fail ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	if ( ! $cond ) {
		++$fail;
	}
};

$ref = static function ( $id ) {
	return '$variable({"type":"color","value":{"name":"' . $id . '","settings":{}}})$';
};

update_option(
	'et_divi',
	array(
		'font_color'     => '#123123',
		'et_global_data' => array(
			'global_colors' => array(
				'gcid-primary-color'   => array( 'color' => '#2ea3f2', 'status' => 'active', 'label' => 'Primary', 'id' => 'gcid-primary-color' ),
				'gcid-heading-color'   => array( 'color' => '#333333', 'status' => 'active', 'label' => 'Heading' ),
				'gcid-alias'           => array( 'color' => $ref( 'gcid-primary-color' ), 'status' => 'active', 'label' => 'Alias of primary' ),
				'gcid-old'             => array( 'color' => '#ff0000', 'status' => 'inactive', 'label' => 'Old red' ),
				'gcid-nolabel'         => array( 'color' => '#00ff00', 'status' => 'active', 'label' => '' ),
			),
		),
	)
);

$block = static function ( $name, $attrs, $inner = '' ) {
	$json = serialize_block_attributes( $attrs );
	if ( '' === $inner ) {
		return "<!-- wp:divi/$name $json /-->";
	}
	return "<!-- wp:divi/$name $json -->\n$inner\n<!-- /wp:divi/$name -->";
};

$text_attrs = json_decode(
	'{"module":{"decoration":{"background":{"desktop":{"value":{"color":"#2ea3f3"}}},"spacing":{}}},"content":{"innerContent":{"desktop":{"value":"<p>Hello <a href=\"#add\">link</a></p>"}},"decoration":{"bodyFont":{"body":{"font":{"desktop":{"value":{"color":"rgba(51, 51, 51, 1)"}}}}}}},"builderVersion":"5.0.0"}'
);
$button_attrs = json_decode(
	'{"button":{"innerContent":{"desktop":{"value":{"linkUrl":"#add","text":"Go"}}}},"module":{"decoration":{"background":{"desktop":{"value":{"gradient":{"stops":[{"position":"0","color":"#123456"},{"position":"100","color":"' . str_replace( '"', '\\"', $ref( 'gcid-heading-color' ) ) . '"}]}}}}},"advanced":{}},"css":{"desktop":{"value":{"freeForm":"selector { border-color: #abcdef; }"}}},"builderVersion":"5.0.0"}'
);

$content = "<!-- wp:divi/placeholder -->\n"
	. $block(
		'section',
		json_decode( '{"module":{"decoration":{"background":{"desktop":{"value":{"color":"' . str_replace( '"', '\\"', $ref( 'gcid-primary-color' ) ) . '"}}}}},"builderVersion":"5.0.0"}' ),
		$block( 'row', json_decode( '{"builderVersion":"5.0.0"}' ), $block( 'column', json_decode( '{"builderVersion":"5.0.0"}' ), $block( 'text', $text_attrs ) . "\n" . $block( 'button', $button_attrs ) . "\n" . $block( 'code', json_decode( '{"content":{"innerContent":{"desktop":{"value":"<style>:root{--brand:#2b0710;}</style><a href=\\"#add\\">x</a>"}}}}' ) ) ) )
	)
	. "\n<!-- /wp:divi/placeholder -->";

$post_id = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Plumb smoke',
			'post_content' => $content,
		)
	)
);
$ok( get_post_field( 'post_content', $post_id, 'raw' ) === $content, 'seed content stored verbatim' );

// Palette.
$palette = new Plumb_Global_Colors();
$ids     = wp_list_pluck( $palette->all(), 'id' );
sort( $ids );
$ok( array( 'gcid-alias', 'gcid-body-color', 'gcid-heading-color', 'gcid-link-color', 'gcid-nolabel', 'gcid-primary-color', 'gcid-secondary-color' ) === $ids, 'palette: active colors + built-in customizer colors (' . implode( ',', $ids ) . ')' );
$ok( '#123123' === $palette->get( 'gcid-body-color' )['hex'], 'palette: body color read from theme options' );
$ok( '#333333' === $palette->get( 'gcid-heading-color' )['hex'], 'palette: stored record wins over customizer default' );
$ok( 'Unnamed color' === $palette->get( 'gcid-nolabel' )['label'], 'palette: unnamed color gets a readable label' );
$ok( '#2ea3f2' === $palette->get( 'gcid-alias' )['hex'], 'palette: alias resolves to primary hex' );

// Scan.
$scan = Plumb_Block_Scanner::scan( $content, $palette );
$rows = array_map(
	static function ( $f ) {
		return $f['kind'] . ':' . $f['color'] . '@' . $f['block_name'] . '#' . $f['block_index'] . ':' . implode( '.', $f['path'] );
	},
	$scan['findings']
);
echo '  findings: ' . implode( "\n            ", $rows ) . "\n";
$ok( 2 === $scan['references'], 'scan: counts 2 global references, got ' . $scan['references'] );
$ok( 3 === count( array_filter( $rows, static function ( $r ) { return 0 === strpos( $r, 'hardcoded' ); } ) ), 'scan: 3 hardcoded (bg, font, gradient stop)' );
$ok( 1 === count( array_filter( $rows, static function ( $r ) { return 0 === strpos( $r, 'embedded:#abcdef' ); } ) ), 'scan: custom CSS color reported as embedded' );
$ok( 1 === count( array_filter( $rows, static function ( $r ) { return 0 === strpos( $r, 'embedded:#2b0710@divi/code' ); } ) ), 'scan: color inside a Code module reported' );
$ok( 0 === count( array_filter( $rows, static function ( $r ) { return false !== strpos( $r, '#add' ); } ) ), 'scan: "#add" link anchor ignored' );

$bg = null;
foreach ( $scan['findings'] as $f ) {
	if ( '#2ea3f3' === $f['color'] ) {
		$bg = $f;
	}
}
$ok( $bg && 'gcid-primary-color' === $bg['nearest']['id'] && $bg['nearest']['distance'] < 1, 'nearest: #2ea3f3 maps to Primary as near-exact' );

// Swap: background color on the text module.
$result = Plumb_Swapper::swap( $post_id, $bg['block_index'], $bg['path'], $bg['value'], 'gcid-primary-color' );
$ok( true === $result, 'swap: returns true ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
$after = get_post_field( 'post_content', $post_id, 'raw' );
$ok( 1 === count( parse_blocks( $after ) ), 'swap: content still parses' );
$tok = Plumb_Block_Scanner::tokenize( $after )[ $bg['block_index'] ];
$ok( $ref( 'gcid-primary-color' ) === $tok['attrs']['module']['decoration']['background']['desktop']['value']['color'], 'swap: value is now a global reference' );
$ok( false !== strpos( $tok['attrs_json'], '"spacing":{}' ), 'swap: empty objects kept as {}' );
$before_tokens = Plumb_Block_Scanner::tokenize( $content );
$after_tokens  = Plumb_Block_Scanner::tokenize( $after );
$changed       = 0;
foreach ( $before_tokens as $i => $t ) {
	$changed += $t['raw'] !== $after_tokens[ $i ]['raw'] ? 1 : 0;
}
$ok( 1 === $changed, 'swap: exactly one block opener changed' );
$ok( strlen( $content ) - strlen( $before_tokens[ $bg['block_index'] ]['raw'] ) === strlen( $after ) - strlen( $after_tokens[ $bg['block_index'] ]['raw'] ), 'swap: rest of page byte-identical in length' );
$rescan = Plumb_Block_Scanner::scan( $after, $palette );
$ok( 3 === $rescan['references'], 'rescan: 3 references now' );
$ok( count( wp_get_post_revisions( $post_id ) ) >= 1, 'swap: revision created' );

// Stale swap is refused.
$stale = Plumb_Swapper::swap( $post_id, $bg['block_index'], $bg['path'], $bg['value'], 'gcid-primary-color' );
$ok( is_wp_error( $stale ) && 'plumb_value_changed' === $stale->get_error_code(), 'stale swap refused' );

// Swap inside a list (gradient stop).
foreach ( $rescan['findings'] as $f ) {
	if ( '#123456' === $f['color'] ) {
		$r = Plumb_Swapper::swap( $post_id, $f['block_index'], $f['path'], $f['value'], 'gcid-heading-color' );
		$ok( true === $r, 'swap: gradient stop inside list ' . ( is_wp_error( $r ) ? $r->get_error_message() : '' ) );
	}
}
$ok( Plumb_Swapper::can_undo( $post_id ), 'undo available' );
$u = Plumb_Swapper::undo( $post_id );
$ok( true === $u && get_post_field( 'post_content', $post_id, 'raw' ) === $after, 'undo restores content before last swap' );

// Bad color id.
$bad = Plumb_Swapper::swap( $post_id, 0, array( 'x' ), 'y', 'gcid-old' );
$ok( is_wp_error( $bad ) && 'plumb_no_color' === $bad->get_error_code(), 'inactive color refused' );

wp_delete_post( $post_id, true );
echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
