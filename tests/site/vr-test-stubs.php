<?php
/**
 * Local test stand-ins for WP Rocket, Avada and the GitHub releases API.
 * Every call is recorded in the vr_test_calls option so tests can assert on it.
 */

function vr_test_log( $what ) {
	$calls   = get_option( 'vr_test_calls', array() );
	$calls[] = $what;
	update_option( 'vr_test_calls', $calls, false );
}

if ( ! defined( 'WP_ROCKET_VERSION' ) ) {
	define( 'WP_ROCKET_VERSION', '3.24-test' );
}
function rocket_clean_domain() { vr_test_log( 'rocket_clean_domain' ); }
function rocket_clean_minify() { vr_test_log( 'rocket_clean_minify' ); }
function rocket_clean_post( $id ) { vr_test_log( 'rocket_clean_post:' . $id ); }
function fusion_reset_all_caches() { vr_test_log( 'fusion_reset_all_caches' ); }

add_action(
	'init',
	function () {
		register_post_type( 'fusion_tb_section', array( 'public' => false, 'show_ui' => true, 'label' => 'Layout Sections' ) );
		if ( false === get_option( 'wp_rocket_settings' ) ) {
			update_option( 'wp_rocket_settings', array( 'remove_unused_css' => 1 ) );
		}
		global $wpdb;
		$t = $wpdb->prefix . 'wpr_rucss_used_css';
		$wpdb->query( "CREATE TABLE IF NOT EXISTS {$t} ( id bigint(20) unsigned NOT NULL AUTO_INCREMENT, url varchar(2000) NOT NULL, css longtext, PRIMARY KEY (id) )" );
	}
);

// The test release zip is served from localhost, which WordPress blocks by default.
add_filter( 'http_request_host_is_external', function ( $ok, $host ) { return 'localhost' === $host ? true : $ok; }, 10, 2 );

// Fake GitHub "latest release" when a test release file exists.
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		if ( 0 !== strpos( $url, 'https://api.github.com/repos/VisualRealm/visual-realm-plugin/releases/latest' ) ) {
			return $pre;
		}
		$file = ABSPATH . 'release/release.json';
		if ( ! file_exists( $file ) ) {
			return array( 'headers' => array(), 'body' => '{"message":"Not Found"}', 'response' => array( 'code' => 404, 'message' => 'Not Found' ), 'cookies' => array(), 'filename' => null );
		}
		vr_test_log( 'github_api:' . ( isset( $args['headers']['Authorization'] ) ? 'auth' : 'noauth' ) );
		return array( 'headers' => array(), 'body' => file_get_contents( $file ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	},
	10,
	3
);

// Content the connector must never reach, plus one type an admin may opt in.
add_action(
	'init',
	function () {
		register_post_type( 'shop_order', array( 'public' => false, 'show_ui' => true, 'label' => 'Orders' ) );
		register_post_type( 'secret_cpt', array( 'public' => true, 'show_ui' => true, 'label' => 'Secret' ) );
	}
);

// Record outgoing mail instead of sending it.
add_filter(
	'pre_wp_mail',
	function ( $null, $atts ) {
		vr_test_log( 'mail:' . implode( ',', (array) $atts['to'] ) . '|' . $atts['subject'] . '|' . $atts['message'] );
		return true;
	},
	10,
	2
);

/*
 * Minimal Gravity Forms API stand-in: forms, feeds and an entry count, stored in options.
 */
if ( ! class_exists( 'GFAPI' ) ) {
	class GFAPI {
		protected static function forms() { return (array) get_option( 'vr_test_gf_forms', array() ); }
		protected static function feeds() { return (array) get_option( 'vr_test_gf_feeds', array() ); }
		public static function get_forms( $active = true, $trash = false ) {
			return array_values( array_filter( self::forms(), function ( $f ) use ( $trash ) { return (bool) $trash === ! empty( $f['is_trash'] ); } ) );
		}
		public static function get_form( $id ) { $f = self::forms(); return isset( $f[ $id ] ) ? $f[ $id ] : false; }
		public static function add_form( $form ) {
			$all = self::forms(); $id = $all ? max( array_keys( $all ) ) + 1 : 1;
			$form['id'] = $id; $form['is_active'] = 1; $form['is_trash'] = 0; $all[ $id ] = $form;
			update_option( 'vr_test_gf_forms', $all, false ); return $id;
		}
		public static function update_form( $form, $id ) {
			$all = self::forms(); if ( ! isset( $all[ $id ] ) ) { return new WP_Error( 'not_found', 'Form not found' ); }
			$form['id'] = $id; $all[ $id ] = $form; update_option( 'vr_test_gf_forms', $all, false ); return true;
		}
		public static function update_form_property( $id, $key, $value ) {
			$all = self::forms(); $all[ $id ][ $key ] = $value; update_option( 'vr_test_gf_forms', $all, false ); return true;
		}
		public static function count_entries( $id ) { $c = (array) get_option( 'vr_test_gf_entries', array() ); return isset( $c[ $id ] ) ? (int) $c[ $id ] : 0; }
		public static function get_feeds( $ids = null, $form_id = null, $slug = null, $active = true ) {
			$out = array_values( array_filter( self::feeds(), function ( $f ) use ( $form_id ) { return null === $form_id || (int) $f['form_id'] === (int) $form_id; } ) );
			return $out ? $out : new WP_Error( 'not_found', 'Feed not found' );
		}
		public static function get_feed( $id ) { $f = self::feeds(); return isset( $f[ $id ] ) ? $f[ $id ] : new WP_Error( 'not_found', 'Feed not found' ); }
		public static function add_feed( $form_id, $meta, $slug ) {
			$all = self::feeds(); $id = $all ? max( array_keys( $all ) ) + 1 : 1;
			$all[ $id ] = array( 'id' => $id, 'form_id' => $form_id, 'addon_slug' => $slug, 'is_active' => 1, 'meta' => $meta );
			update_option( 'vr_test_gf_feeds', $all, false ); return $id;
		}
		public static function update_feed( $id, $meta ) { $all = self::feeds(); $all[ $id ]['meta'] = $meta; update_option( 'vr_test_gf_feeds', $all, false ); return true; }
		public static function update_feed_property( $id, $key, $value ) { $all = self::feeds(); $all[ $id ][ $key ] = $value; update_option( 'vr_test_gf_feeds', $all, false ); return true; }
		public static function delete_feed( $id ) { $all = self::feeds(); unset( $all[ $id ] ); update_option( 'vr_test_gf_feeds', $all, false ); return true; }
	}
}

// Test switch: tick every Gravity Forms tool (they are off by default).
add_action(
	'init',
	function () {
		if ( empty( $_GET['vr_test_gf_optin'] ) || ! in_array( $_SERVER['REMOTE_ADDR'], array( '127.0.0.1', '::1' ), true ) ) {
			return;
		}
		$s = (array) get_option( 'vr_settings', array() );
		$s['optin_tools'] = '1' === $_GET['vr_test_gf_optin'] ? array( 'gf_get_forms', 'gf_get_form', 'gf_create_form', 'gf_update_form', 'gf_get_feeds', 'gf_create_feed', 'gf_update_feed' ) : array();
		update_option( 'vr_settings', $s, false );
		wp_die( 'ok', '', array( 'response' => 200 ) );
	}
);
