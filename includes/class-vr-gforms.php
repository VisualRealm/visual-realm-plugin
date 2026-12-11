<?php
/**
 * Gravity Forms tools: build forms and webhook feeds without ever reaching entries.
 *
 * Walls:
 * - No tool reads, exports or changes entries. Forms report an entry count only.
 * - Webhook feeds may only send to hosts on the site's allowlist.
 * - Notifications may only email addresses on allowed domains, merge tags,
 *   or addresses the stored form already used.
 * - Redirect confirmations stay on this site.
 * - Feeds for add-ons other than the allowed ones (payments, Zapier and the
 *   like) cannot be created or changed.
 * - Webhook URLs and header values are never returned.
 * - Every tool here is off until ticked on the Visual Realm settings screen.
 *
 * @package VisualRealm
 */

defined( 'ABSPATH' ) || exit;

class VR_GForms {

	/**
	 * Feed add-ons the connector may create or change.
	 */
	const FEED_ADDONS = array( 'gravityformswebhooks' );

	/**
	 * Default hosts a webhook feed may send to (Lead Copilot / LeadConnector).
	 */
	const DEFAULT_WEBHOOK_HOSTS = "services.leadconnectorhq.com\nservices.msgsndr.com\nrest.gohighlevel.com";

	/**
	 * Placeholder shown instead of a hidden value.
	 */
	const HIDDEN = '[hidden]';

	/**
	 * Whether Gravity Forms is active.
	 *
	 * @return bool
	 */
	public static function available() {
		return class_exists( 'GFAPI' );
	}

	/**
	 * Whether a tool belongs to this group.
	 *
	 * @param string $name Tool.
	 * @return bool
	 */
	public static function owns( $name ) {
		return 0 === strpos( (string) $name, 'gf_' );
	}

	/**
	 * Schema property.
	 *
	 * @param string $type Type.
	 * @param string $desc Description.
	 * @return array
	 */
	protected static function p( $type, $desc ) {
		return array(
			'type'        => $type,
			'description' => $desc,
		);
	}

	/**
	 * Tool definitions, in VR_Tools registry format.
	 *
	 * @return array
	 */
	public static function registry() {
		$read = array( 'readOnlyHint' => true );
		$edit = array( 'readOnlyHint' => false, 'destructiveHint' => false );
		$form = self::p( 'integer', 'Gravity Forms form ID.' );
		return array(
			'gf_get_forms'   => array(
				'List Gravity Forms forms: ID, title, active, field count, entry count (count only) and feeds. Entries themselves are never available.',
				array(),
				array(),
				$read,
			),
			'gf_get_form'    => array(
				'Get one Gravity Forms form definition (fields, button, confirmations, notifications, settings). Credential-like values show as "[hidden]".',
				array( 'form_id' => $form ),
				array( 'form_id' ),
				$read,
			),
			'gf_create_form' => array(
				'Create a Gravity Forms form from a form object (title, fields, button, confirmations, notifications, settings). Fields need unique integer ids; inputs (name, address, checkbox) need ids like "1.3". Notifications may only email allowed domains or merge tags; redirect confirmations must stay on this site. Embed with [gravityform id="ID" title="false" ajax="true"].',
				array( 'form' => self::p( 'object', 'Form object. "title" is required.' ) ),
				array( 'form' ),
				$edit,
			),
			'gf_update_form' => array(
				'Update a Gravity Forms form. Top-level keys you pass replace the stored ones (e.g. pass the whole "fields" array); other keys are kept. "[hidden]" keeps a stored secret.',
				array(
					'form_id' => $form,
					'form'    => self::p( 'object', 'Keys to replace.' ),
				),
				array( 'form_id', 'form' ),
				$edit,
			),
			'gf_get_feeds'   => array(
				'List add-on feeds for a form (or all forms). Webhook URLs and header values are hidden; the host is shown.',
				array( 'form_id' => self::p( 'integer', 'Only feeds for this form.' ) ),
				array(),
				$read,
			),
			'gf_create_feed' => array(
				'Create a Webhooks add-on feed (addon_slug "gravityformswebhooks"). meta keys: feedName, requestURL (host must be on the allowlist), requestMethod (POST), requestFormat (json), requestHeaders [{key,custom_key,value,custom_value}], requestBodyType ("all_fields" or "select_fields"), fieldValues [{key,custom_key,value,custom_value}] where value is a field id like "1.3" or "gf_custom" with custom_value merge tags, feed_condition_conditional_logic.',
				array(
					'form_id'    => $form,
					'addon_slug' => self::p( 'string', 'Add-on slug. Only "gravityformswebhooks".' ),
					'meta'       => self::p( 'object', 'Feed settings.' ),
					'is_active'  => self::p( 'boolean', 'Default true.' ),
				),
				array( 'form_id', 'meta' ),
				$edit,
			),
			'gf_update_feed' => array(
				'Update a feed. Meta keys you pass replace the stored ones; others are kept. A value of "[hidden]" (or a hidden URL) keeps the stored one.',
				array(
					'feed_id'   => self::p( 'integer', 'Feed ID.' ),
					'meta'      => self::p( 'object', 'Meta keys to replace.' ),
					'is_active' => self::p( 'boolean', 'Turn the feed on or off.' ),
				),
				array( 'feed_id' ),
				$edit,
			),
		);
	}

	/**
	 * Run a tool.
	 *
	 * @param string $name Tool.
	 * @param array  $a    Args.
	 * @return array
	 * @throws VR_Tool_Error On failure.
	 */
	public static function run( $name, array $a ) {
		if ( ! self::available() ) {
			throw new VR_Tool_Error( 'Gravity Forms is not active on this site.' );
		}
		$method = 'tool_' . $name;
		if ( ! method_exists( __CLASS__, $method ) ) {
			throw new VR_Tool_Error( 'Unknown tool.' );
		}
		return self::$method( $a );
	}

	/* ---------------------------------------------------------------------
	 * Permissions and settings
	 * ------------------------------------------------------------------- */

	/**
	 * Require a Gravity Forms capability (administrators always qualify).
	 *
	 * @param string $cap Capability.
	 * @throws VR_Tool_Error When missing.
	 */
	protected static function need( $cap ) {
		if ( current_user_can( 'manage_options' ) || current_user_can( 'gform_full_access' ) || current_user_can( $cap ) ) {
			return;
		}
		throw new VR_Tool_Error( 'Not allowed.' );
	}

	/**
	 * Lines of a settings textarea, lowercased.
	 *
	 * @param string $key Setting.
	 * @return string[]
	 */
	protected static function lines( $key ) {
		$out = array();
		foreach ( preg_split( '/[\s,]+/', strtolower( (string) VR_Settings::get( $key ) ) ) as $l ) {
			$l = trim( $l, " \t." );
			if ( '' !== $l ) {
				$out[] = $l;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Hosts webhook feeds may send to.
	 *
	 * @return string[]
	 */
	public static function webhook_hosts() {
		return self::lines( 'gf_webhook_hosts' );
	}

	/**
	 * Domains notifications may email, always including this site's own domain.
	 *
	 * @return string[]
	 */
	public static function notify_domains() {
		$own = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$own = preg_replace( '/^www\./', '', $own );
		return array_values( array_unique( array_filter( array_merge( array( $own ), self::lines( 'gf_notify_domains' ) ) ) ) );
	}

	/**
	 * Whether a host equals an allowed host or is a subdomain of one.
	 *
	 * @param string   $host  Host.
	 * @param string[] $allow Allowed.
	 * @return bool
	 */
	protected static function host_in( $host, array $allow ) {
		$host = strtolower( rtrim( (string) $host, '.' ) );
		if ( '' === $host ) {
			return false;
		}
		foreach ( $allow as $a ) {
			if ( $host === $a || substr( $host, -strlen( '.' . $a ) ) === '.' . $a ) {
				return true;
			}
		}
		return false;
	}

	/* ---------------------------------------------------------------------
	 * Redaction
	 * ------------------------------------------------------------------- */

	/**
	 * Hide credential-like keys anywhere in a form.
	 *
	 * @param mixed $v Value.
	 * @return mixed
	 */
	protected static function redact( $v ) {
		if ( is_object( $v ) ) {
			$v = get_object_vars( $v );
		}
		if ( ! is_array( $v ) ) {
			return $v;
		}
		foreach ( $v as $k => $item ) {
			if ( is_string( $k ) && preg_match( VR_Tools::SECRET_PATTERN, $k ) && is_scalar( $item ) && '' !== (string) $item ) {
				$v[ $k ] = self::HIDDEN;
			} else {
				$v[ $k ] = self::redact( $item );
			}
		}
		return $v;
	}

	/**
	 * Put stored values back wherever the incoming value says "[hidden]".
	 *
	 * @param mixed $in     Incoming.
	 * @param mixed $stored Stored.
	 * @return mixed
	 * @throws VR_Tool_Error When nothing is stored to keep.
	 */
	protected static function unredact( $in, $stored ) {
		if ( self::HIDDEN === $in ) {
			if ( ! is_scalar( $stored ) ) {
				throw new VR_Tool_Error( 'A value says "[hidden]" where nothing is stored to keep. Give a real value or remove the key.' );
			}
			return $stored;
		}
		if ( is_array( $in ) ) {
			$st = is_object( $stored ) ? get_object_vars( $stored ) : ( is_array( $stored ) ? $stored : array() );
			foreach ( $in as $k => $item ) {
				$in[ $k ] = self::unredact( $item, array_key_exists( $k, $st ) ? $st[ $k ] : null );
			}
		}
		return $in;
	}

	/**
	 * Feed meta as shown to the client.
	 *
	 * @param array $meta Meta.
	 * @return array
	 */
	protected static function show_meta( array $meta ) {
		if ( isset( $meta['requestURL'] ) && '' !== (string) $meta['requestURL'] ) {
			$host               = wp_parse_url( (string) $meta['requestURL'], PHP_URL_HOST );
			$meta['requestURL'] = self::HIDDEN . ' (host: ' . ( $host ? $host : 'unknown' ) . ')';
		}
		if ( ! empty( $meta['requestHeaders'] ) && is_array( $meta['requestHeaders'] ) ) {
			foreach ( $meta['requestHeaders'] as $i => $h ) {
				foreach ( array( 'value', 'custom_value' ) as $vk ) {
					if ( is_array( $h ) && isset( $h[ $vk ] ) && '' !== (string) $h[ $vk ] && 'gf_custom' !== $h[ $vk ] ) {
						$meta['requestHeaders'][ $i ][ $vk ] = self::HIDDEN;
					}
				}
			}
		}
		return self::redact( $meta );
	}

	/**
	 * Restore hidden feed values from the stored meta.
	 *
	 * @param array $in     Incoming meta.
	 * @param array $stored Stored meta.
	 * @return array
	 */
	protected static function keep_hidden_meta( array $in, array $stored ) {
		if ( isset( $in['requestURL'] ) && 0 === strpos( (string) $in['requestURL'], self::HIDDEN ) ) {
			if ( empty( $stored['requestURL'] ) ) {
				throw new VR_Tool_Error( 'requestURL is hidden but no URL is stored. Give the full URL.' );
			}
			$in['requestURL'] = $stored['requestURL'];
		}
		return self::unredact( $in, $stored );
	}

	/* ---------------------------------------------------------------------
	 * Guards
	 * ------------------------------------------------------------------- */

	/**
	 * Literal email addresses in a recipient string.
	 *
	 * @param string $s Recipients.
	 * @return string[]
	 */
	protected static function emails_in( $s ) {
		// Merge tags such as {admin_email} or {Email:3} are not literal addresses.
		$s = preg_replace( '/\{[^{}]*\}/', ' ', (string) $s );
		preg_match_all( '/[^\s,;<>"\']+@[^\s,;<>"\']+/', $s, $m );
		return array_map( 'strtolower', $m[0] );
	}

	/**
	 * Every literal address a form's notifications send to.
	 *
	 * @param array $form Form.
	 * @return string[]
	 */
	protected static function recipients( array $form ) {
		$out = array();
		foreach ( (array) ( isset( $form['notifications'] ) ? $form['notifications'] : array() ) as $n ) {
			if ( ! is_array( $n ) ) {
				continue;
			}
			foreach ( array( 'to', 'cc', 'bcc' ) as $k ) {
				if ( 'to' === $k && isset( $n['toType'] ) && 'field' === $n['toType'] ) {
					continue; // Sends to the address the visitor typed.
				}
				if ( isset( $n[ $k ] ) && is_scalar( $n[ $k ] ) ) {
					$out = array_merge( $out, self::emails_in( $n[ $k ] ) );
				}
			}
			if ( ! empty( $n['routing'] ) && is_array( $n['routing'] ) ) {
				foreach ( $n['routing'] as $r ) {
					if ( is_array( $r ) && isset( $r['email'] ) ) {
						$out = array_merge( $out, self::emails_in( $r['email'] ) );
					}
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Refuse notifications to outside addresses and off-site redirects.
	 *
	 * @param array $form   New form.
	 * @param array $before Stored form (empty when creating).
	 * @throws VR_Tool_Error When a rule is broken.
	 */
	protected static function check_form( array $form, array $before = array() ) {
		$known   = self::recipients( $before );
		$domains = self::notify_domains();
		foreach ( self::recipients( $form ) as $email ) {
			$domain = substr( strrchr( $email, '@' ), 1 );
			if ( in_array( $email, $known, true ) || self::host_in( $domain, $domains ) ) {
				continue;
			}
			throw new VR_Tool_Error( sprintf( 'Notifications cannot email %s. Allowed: merge tags such as {admin_email}, the visitor\'s own email field, addresses the form already used, and these domains: %s. Add a domain under Visual Realm settings → Gravity Forms.', $email, implode( ', ', $domains ) ) );
		}
		$own = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		foreach ( (array) ( isset( $form['confirmations'] ) ? $form['confirmations'] : array() ) as $c ) {
			if ( ! is_array( $c ) || ! isset( $c['type'] ) || 'redirect' !== $c['type'] ) {
				continue;
			}
			$url  = isset( $c['url'] ) ? trim( (string) $c['url'] ) : '';
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			$rel  = '' !== $url && '/' === $url[0] && ( ! isset( $url[1] ) || '/' !== $url[1] );
			if ( ! $rel && $host !== $own ) {
				throw new VR_Tool_Error( 'Redirect confirmations must go to a page on this site.' );
			}
		}
	}

	/**
	 * Refuse feeds for other add-ons and webhooks to unlisted hosts.
	 *
	 * @param string $slug Add-on slug.
	 * @param array  $meta Final meta.
	 * @throws VR_Tool_Error When a rule is broken.
	 */
	protected static function check_feed( $slug, array $meta ) {
		$allowed = (array) apply_filters( 'vr_gf_feed_addons', self::FEED_ADDONS );
		if ( ! in_array( $slug, $allowed, true ) ) {
			throw new VR_Tool_Error( 'Feeds for ' . $slug . ' cannot be created or changed through the connector. Allowed: ' . implode( ', ', $allowed ) . '.' );
		}
		if ( 'gravityformswebhooks' !== $slug ) {
			return;
		}
		$url = isset( $meta['requestURL'] ) ? trim( (string) $meta['requestURL'] ) : '';
		if ( '' === $url || false !== strpos( $url, '{' ) ) {
			throw new VR_Tool_Error( 'requestURL must be a fixed https address (no merge tags).' );
		}
		$parts = wp_parse_url( $url );
		if ( ! $parts || empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['port'] ) ) {
			throw new VR_Tool_Error( 'requestURL must be a plain https address.' );
		}
		if ( ! self::host_in( $parts['host'], self::webhook_hosts() ) ) {
			throw new VR_Tool_Error( sprintf( 'Webhooks cannot send to %s. Allowed hosts: %s. Add a host under Visual Realm settings → Gravity Forms.', $parts['host'], implode( ', ', self::webhook_hosts() ) ) );
		}
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Load a form.
	 *
	 * @param int $id ID.
	 * @return array
	 * @throws VR_Tool_Error When missing.
	 */
	protected static function form( $id ) {
		$form = GFAPI::get_form( (int) $id );
		if ( ! $form || ! is_array( $form ) ) {
			throw new VR_Tool_Error( 'No Gravity Forms form with ID ' . (int) $id . '.' );
		}
		return $form;
	}

	/**
	 * Load a feed.
	 *
	 * @param int $id ID.
	 * @return array
	 * @throws VR_Tool_Error When missing.
	 */
	protected static function feed( $id ) {
		$feed = GFAPI::get_feed( (int) $id );
		if ( ! $feed || is_wp_error( $feed ) ) {
			throw new VR_Tool_Error( 'No feed with ID ' . (int) $id . '.' );
		}
		return $feed;
	}

	/**
	 * Object/array argument as an array.
	 *
	 * @param array  $a Args.
	 * @param string $k Key.
	 * @return array
	 * @throws VR_Tool_Error When not an object.
	 */
	protected static function obj( array $a, $k ) {
		if ( ! isset( $a[ $k ] ) || ! is_array( $a[ $k ] ) ) {
			throw new VR_Tool_Error( $k . ' must be an object.' );
		}
		return $a[ $k ];
	}

	/**
	 * Feed as shown.
	 *
	 * @param array $f Feed.
	 * @return array
	 */
	protected static function feed_row( array $f ) {
		return array(
			'id'         => (int) $f['id'],
			'form_id'    => (int) $f['form_id'],
			'addon_slug' => (string) $f['addon_slug'],
			'is_active'  => (bool) $f['is_active'],
			'meta'       => self::show_meta( is_array( $f['meta'] ) ? $f['meta'] : array() ),
		);
	}

	/**
	 * Admin links for a form.
	 *
	 * @param int $id Form.
	 * @return array
	 */
	protected static function form_links( $id ) {
		return array(
			'edit_link' => admin_url( 'admin.php?page=gf_edit_forms&id=' . (int) $id ),
			'shortcode' => '[gravityform id="' . (int) $id . '" title="false" ajax="true"]',
		);
	}

	/* ---------------------------------------------------------------------
	 * Tools
	 * ------------------------------------------------------------------- */

	protected static function tool_gf_get_forms( array $a ) {
		self::need( 'gravityforms_edit_forms' );
		$out = array();
		foreach ( (array) GFAPI::get_forms( null, false ) as $f ) {
			$id    = (int) $f['id'];
			$feeds = GFAPI::get_feeds( null, $id, null, null );
			$out[] = array(
				'id'          => $id,
				'title'       => (string) $f['title'],
				'active'      => ! empty( $f['is_active'] ),
				'fields'      => isset( $f['fields'] ) ? count( (array) $f['fields'] ) : 0,
				'entry_count' => (int) GFAPI::count_entries( $id ),
				'feeds'       => is_wp_error( $feeds ) ? array() : array_map(
					function ( $x ) {
						return array(
							'id'         => (int) $x['id'],
							'addon_slug' => (string) $x['addon_slug'],
							'name'       => isset( $x['meta']['feedName'] ) ? (string) $x['meta']['feedName'] : '',
							'is_active'  => (bool) $x['is_active'],
						);
					},
					(array) $feeds
				),
			) + self::form_links( $id );
		}
		return $out;
	}

	protected static function tool_gf_get_form( array $a ) {
		self::need( 'gravityforms_edit_forms' );
		$form = self::form( VR_Tools::arg_int( $a, 'form_id' ) );
		return array(
			'form' => self::redact( json_decode( wp_json_encode( $form ), true ) ),
		) + self::form_links( (int) $form['id'] );
	}

	protected static function tool_gf_create_form( array $a ) {
		self::need( 'gravityforms_create_form' );
		$form = self::obj( $a, 'form' );
		if ( empty( $form['title'] ) || ! is_scalar( $form['title'] ) ) {
			throw new VR_Tool_Error( 'form.title is required.' );
		}
		unset( $form['id'] );
		if ( ! isset( $form['fields'] ) ) {
			$form['fields'] = array();
		}
		self::check_form( $form );
		$id = GFAPI::add_form( $form );
		if ( is_wp_error( $id ) ) {
			throw new VR_Tool_Error( $id->get_error_message() );
		}
		$change = VR_Changes::record( 'gf_create_form', 'gf_form_create', 'gf_form:' . (int) $id, sprintf( 'Created Gravity Forms form "%s" (#%d)', (string) $form['title'], (int) $id ), array( 'form_id' => (int) $id ) );
		return array(
			'form_id'   => (int) $id,
			'change_id' => $change,
		) + self::form_links( (int) $id );
	}

	protected static function tool_gf_update_form( array $a ) {
		self::need( 'gravityforms_edit_forms' );
		$before = self::form( VR_Tools::arg_int( $a, 'form_id' ) );
		$plain  = json_decode( wp_json_encode( $before ), true );
		$patch  = self::obj( $a, 'form' );
		unset( $patch['id'] );
		$patch = self::unredact( $patch, $plain );
		$form  = array_merge( $plain, $patch );
		self::check_form( $form, $plain );
		$res = GFAPI::update_form( $form, (int) $before['id'] );
		if ( is_wp_error( $res ) ) {
			throw new VR_Tool_Error( $res->get_error_message() );
		}
		$change = VR_Changes::record( 'gf_update_form', 'gf_form', 'gf_form:' . (int) $before['id'], sprintf( 'Updated Gravity Forms form #%d (%s)', (int) $before['id'], implode( ', ', array_keys( $patch ) ) ), array( 'form_id' => (int) $before['id'], 'form' => $plain ) );
		return array(
			'form_id'   => (int) $before['id'],
			'updated'   => array_keys( $patch ),
			'change_id' => $change,
		) + self::form_links( (int) $before['id'] );
	}

	protected static function tool_gf_get_feeds( array $a ) {
		self::need( 'gravityforms_edit_forms' );
		$form_id = VR_Tools::arg_int( $a, 'form_id' );
		$feeds   = GFAPI::get_feeds( null, $form_id ? $form_id : null, null, null );
		if ( is_wp_error( $feeds ) ) {
			return array();
		}
		return array_map( array( __CLASS__, 'feed_row' ), (array) $feeds );
	}

	protected static function tool_gf_create_feed( array $a ) {
		self::need( 'gravityforms_edit_forms' );
		$form = self::form( VR_Tools::arg_int( $a, 'form_id' ) );
		$slug = isset( $a['addon_slug'] ) && is_scalar( $a['addon_slug'] ) ? sanitize_key( $a['addon_slug'] ) : 'gravityformswebhooks';
		$meta = self::obj( $a, 'meta' );
		self::check_feed( $slug, $meta );
		$id = GFAPI::add_feed( (int) $form['id'], $meta, $slug );
		if ( is_wp_error( $id ) ) {
			throw new VR_Tool_Error( $id->get_error_message() );
		}
		if ( array_key_exists( 'is_active', $a ) && ! $a['is_active'] ) {
			GFAPI::update_feed_property( (int) $id, 'is_active', 0 );
		}
		$name   = isset( $meta['feedName'] ) && is_scalar( $meta['feedName'] ) ? (string) $meta['feedName'] : $slug;
		$change = VR_Changes::record( 'gf_create_feed', 'gf_feed_create', 'gf_feed:' . (int) $id, sprintf( 'Created %s feed "%s" (#%d) on form #%d', $slug, $name, (int) $id, (int) $form['id'] ), array( 'feed_id' => (int) $id ) );
		return array(
			'feed_id'   => (int) $id,
			'change_id' => $change,
			'feed'      => self::feed_row( self::feed( (int) $id ) ),
		);
	}

	protected static function tool_gf_update_feed( array $a ) {
		self::need( 'gravityforms_edit_forms' );
		$feed  = self::feed( VR_Tools::arg_int( $a, 'feed_id' ) );
		$slug  = (string) $feed['addon_slug'];
		$st    = is_array( $feed['meta'] ) ? $feed['meta'] : array();
		$patch = isset( $a['meta'] ) ? self::obj( $a, 'meta' ) : array();
		$meta  = array_merge( $st, self::keep_hidden_meta( $patch, $st ) );
		self::check_feed( $slug, $meta );
		if ( $patch ) {
			$res = GFAPI::update_feed( (int) $feed['id'], $meta );
			if ( is_wp_error( $res ) ) {
				throw new VR_Tool_Error( $res->get_error_message() );
			}
		}
		if ( array_key_exists( 'is_active', $a ) ) {
			GFAPI::update_feed_property( (int) $feed['id'], 'is_active', $a['is_active'] ? 1 : 0 );
		}
		$change = VR_Changes::record( 'gf_update_feed', 'gf_feed', 'gf_feed:' . (int) $feed['id'], sprintf( 'Updated feed #%d on form #%d', (int) $feed['id'], (int) $feed['form_id'] ), array( 'feed_id' => (int) $feed['id'], 'meta' => $st, 'is_active' => (int) $feed['is_active'] ) );
		return array(
			'feed_id'   => (int) $feed['id'],
			'change_id' => $change,
			'feed'      => self::feed_row( self::feed( (int) $feed['id'] ) ),
		);
	}

	/* ---------------------------------------------------------------------
	 * Undo
	 * ------------------------------------------------------------------- */

	/**
	 * Undo a Gravity Forms change.
	 *
	 * @param string $type Snapshot type.
	 * @param array  $snap Snapshot.
	 * @return true|WP_Error
	 */
	public static function undo( $type, array $snap ) {
		if ( ! self::available() ) {
			return new WP_Error( 'missing', 'Gravity Forms is not active.' );
		}
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'gform_full_access' ) && ! current_user_can( 'gravityforms_edit_forms' ) ) {
			return new WP_Error( 'forbidden', 'Not allowed.' );
		}
		switch ( $type ) {
			case 'gf_form_create':
				$form = GFAPI::get_form( (int) $snap['form_id'] );
				if ( ! $form ) {
					return true;
				}
				if ( (int) GFAPI::count_entries( (int) $snap['form_id'] ) > 0 ) {
					return new WP_Error( 'has_entries', 'That form already has entries, so it was left in place. Deactivate or trash it in Gravity Forms.' );
				}
				$res = GFAPI::update_form_property( (int) $snap['form_id'], 'is_trash', 1 );
				return is_wp_error( $res ) ? $res : true;
			case 'gf_form':
				if ( ! GFAPI::get_form( (int) $snap['form_id'] ) ) {
					return new WP_Error( 'missing', 'That form no longer exists.' );
				}
				$res = GFAPI::update_form( $snap['form'], (int) $snap['form_id'] );
				return is_wp_error( $res ) ? $res : true;
			case 'gf_feed_create':
				$res = GFAPI::delete_feed( (int) $snap['feed_id'] );
				return is_wp_error( $res ) && 'not_found' !== $res->get_error_code() ? $res : true;
			case 'gf_feed':
				$feed = GFAPI::get_feed( (int) $snap['feed_id'] );
				if ( ! $feed || is_wp_error( $feed ) ) {
					return new WP_Error( 'missing', 'That feed no longer exists.' );
				}
				$res = GFAPI::update_feed( (int) $snap['feed_id'], (array) $snap['meta'] );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				GFAPI::update_feed_property( (int) $snap['feed_id'], 'is_active', (int) $snap['is_active'] );
				return true;
		}
		return new WP_Error( 'unknown_type', 'Unknown change type.' );
	}
}
