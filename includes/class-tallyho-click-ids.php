<?php
/**
 * Click IDs (formerly the Trace IDs plugin).
 *
 * Captures ad click IDs (gclid, fbclid) from the landing URL into first-party
 * cookies, fills them into Gravity Forms hidden fields, and optionally appends
 * them to HighLevel iframes.
 *
 * Cache safety: page HTML never carries a per-visitor value. Fields render
 * empty and assets/js/tallyho-click-ids.js fills them in the browser; the
 * submission request (never cached) falls back to the submitter's cookies.
 *
 * Privacy: visitors sending Global Privacy Control get nothing stored, earlier
 * cookies removed, click ID fields submitted blank and no iframe parameters.
 * Their forms still submit normally. Do Not Track is not honored.
 *
 * Settings, cookie names and field names are unchanged from Trace IDs, so a
 * site moving over keeps working without reconfiguration.
 *
 * @package Tallyho
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Tallyho_Click_Ids {

	const OPTION        = 'trace_ids_settings';
	const COOKIE_PREFIX = 'tid_';
	const HANDLE        = 'tallyho-click-ids';

	public static function init(): void {
		// After every plugin has loaded, so an active Trace IDs is detectable.
		add_action( 'plugins_loaded', array( __CLASS__, 'register' ), 20 );
	}

	/**
	 * The standalone Trace IDs plugin is still active. It does the same job
	 * with the same cookies and settings, so this module stays off until it
	 * is deactivated, rather than running both.
	 */
	public static function trace_ids_plugin_active(): bool {
		return defined( 'TRACE_IDS_VERSION' );
	}

	public static function register(): void {
		if ( self::trace_ids_plugin_active() ) {
			add_action( 'admin_notices', array( __CLASS__, 'trace_ids_plugin_notice' ) );
			return;
		}
		if ( ! self::trackers() ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'gform_field_content', array( __CLASS__, 'mark_field' ), 10, 2 );
		add_action( 'gform_pre_submission', array( __CLASS__, 'fill_from_cookies' ) );

		// Never render a per-visitor value (query string or cookie) into
		// possibly cached HTML. The browser script fills the field instead.
		foreach ( self::params() as $param ) {
			add_filter( "gform_field_value_{$param}", '__return_empty_string' );
		}
	}

	/**
	 * @return array<string,array{enabled:int,param:string,cookie_expiry:int}>
	 */
	public static function defaults(): array {
		return array(
			'gclid'  => array( 'enabled' => 1, 'param' => 'gclid', 'cookie_expiry' => 90 ),
			'fbclid' => array( 'enabled' => 0, 'param' => 'fbclid', 'cookie_expiry' => 90 ),
		);
	}

	public static function settings(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = array();
		foreach ( self::defaults() as $key => $default ) {
			$out[ $key ] = wp_parse_args( is_array( $saved[ $key ] ?? null ) ? $saved[ $key ] : array(), $default );
		}
		$out['highlevel'] = wp_parse_args( is_array( $saved['highlevel'] ?? null ) ? $saved['highlevel'] : array(), array( 'enabled' => 0 ) );
		return $out;
	}

	/**
	 * register_setting() sanitize callback.
	 */
	public static function sanitize( $input ): array {
		$input  = is_array( $input ) ? $input : array();
		$output = array();
		foreach ( self::defaults() as $key => $default ) {
			$raw    = is_array( $input[ $key ] ?? null ) ? $input[ $key ] : array();
			$expiry = absint( $raw['cookie_expiry'] ?? $default['cookie_expiry'] );
			$param  = sanitize_key( $raw['param'] ?? $default['param'] );

			$output[ $key ] = array(
				'enabled'       => empty( $raw['enabled'] ) ? 0 : 1,
				'param'         => '' !== $param ? $param : $default['param'],
				'cookie_expiry' => $expiry > 0 ? min( $expiry, 365 ) : $default['cookie_expiry'],
			);
		}
		$output['highlevel'] = array( 'enabled' => empty( $input['highlevel']['enabled'] ) ? 0 : 1 );
		return $output;
	}

	/**
	 * Every configured click ID parameter name, enabled or not.
	 *
	 * @return string[]
	 */
	public static function params(): array {
		$s = self::settings();
		return array_values( array_map( static fn( $key ) => $s[ $key ]['param'], array_keys( self::defaults() ) ) );
	}

	/**
	 * Enabled trackers, as handed to the browser script.
	 *
	 * @return array<int,array{param:string,cookie:string,expiry:int}>
	 */
	public static function trackers(): array {
		$s      = self::settings();
		$active = array();
		foreach ( array_keys( self::defaults() ) as $key ) {
			if ( ! empty( $s[ $key ]['enabled'] ) ) {
				$active[] = array(
					'param'  => $s[ $key ]['param'],
					'cookie' => self::COOKIE_PREFIX . $s[ $key ]['param'],
					'expiry' => (int) $s[ $key ]['cookie_expiry'],
				);
			}
		}
		return $active;
	}

	/**
	 * Loaded in <head> so click IDs are captured even if the visitor leaves
	 * quickly. The config is the same for every visitor, so it is cache-safe.
	 */
	public static function enqueue(): void {
		wp_enqueue_script( self::HANDLE, TALLYHO_URL . 'assets/js/tallyho-click-ids.js', array(), TALLYHO_VERSION, false );
		$config = array(
			'trackers'  => self::trackers(),
			'highlevel' => ! empty( self::settings()['highlevel']['enabled'] ),
		);
		wp_add_inline_script( self::HANDLE, 'window.tallyhoClickIds=' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * Tags click ID inputs so the browser script can find them.
	 */
	public static function mark_field( $content, $field ) {
		$name = is_object( $field ) && ! empty( $field->inputName ) ? (string) $field->inputName : '';
		if ( '' === $name || ! in_array( $name, self::params(), true ) ) {
			return $content;
		}
		return preg_replace( '/<input\b/', '<input data-trace-param="' . esc_attr( $name ) . '"', (string) $content, 1 );
	}

	/**
	 * Cookie value for a parameter, falling back to the unprefixed cookie
	 * Trace IDs used before 1.5.3 until those expire.
	 */
	public static function cookie_value( string $param ): string {
		foreach ( array( self::COOKIE_PREFIX . $param, $param ) as $name ) {
			if ( ! empty( $_COOKIE[ $name ] ) ) {
				return sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) );
			}
		}
		return '';
	}

	/**
	 * Submissions are never page-cached, so the submitter's own cookies and
	 * request headers are safe to read here. Fills only fields the browser
	 * script left empty, and blanks every click ID field for opted-out visitors.
	 *
	 * @param array $form
	 */
	public static function fill_from_cookies( $form ): void {
		if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
			return;
		}

		$params    = array_column( self::trackers(), 'param' );
		$opted_out = Tallyho_Conversion::visitor_opted_out();

		foreach ( $form['fields'] as $field ) {
			$name = is_object( $field ) && ! empty( $field->inputName ) ? (string) $field->inputName : '';
			if ( '' === $name || ! in_array( $name, self::params(), true ) ) {
				continue;
			}

			$input = 'input_' . $field->id;
			if ( $opted_out ) {
				$_POST[ $input ] = '';
				continue;
			}
			if ( ! in_array( $name, $params, true ) || ( isset( $_POST[ $input ] ) && '' !== $_POST[ $input ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				continue;
			}

			$value = self::cookie_value( $name );
			if ( '' !== $value ) {
				$_POST[ $input ] = $value;
			}
		}
	}

	public static function trace_ids_plugin_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>'
			. esc_html__( 'Trace IDs is now part of Tallyho Form Tracking. Deactivate and delete the Trace IDs plugin; its settings carry over to Settings → Tallyho. Until then, Tallyho leaves click ID tracking to Trace IDs.', 'tallyho' )
			. '</p></div>';
	}

	// ---- Gravity Forms maintenance ------------------------------------------

	public static function gf_available(): bool {
		return class_exists( 'GFAPI' ) && class_exists( 'GF_Fields' );
	}

	/**
	 * A click ID field created by the HandL UTM Grabber plugin, which won't
	 * populate correctly.
	 */
	public static function field_is_handl( $field ): bool {
		// Older HandL Free versions registered a custom GF field type.
		if ( 0 === strpos( (string) ( $field->type ?? '' ), 'handlfree_' ) ) {
			return true;
		}
		if ( ! empty( $field->inputType ) && 0 === strpos( (string) $field->inputType, 'handlfree_' ) ) {
			return true;
		}
		// Current HandL: a standard hidden field labeled "HandL ( param )".
		return (bool) preg_match( '/^HandL\s*\(/i', (string) ( $field->label ?? '' ) );
	}

	/**
	 * @return array{available:bool,missing:array<string,int>,handl_forms:int,handl_fields:int}
	 */
	public static function gf_status(): array {
		$params = array_map( static fn( $t ) => $t['param'], array_intersect_key( self::settings(), self::defaults() ) );
		$status = array(
			'available'    => self::gf_available(),
			'missing'      => array_fill_keys( array_keys( $params ), 0 ),
			'handl_forms'  => 0,
			'handl_fields' => 0,
		);
		if ( ! $status['available'] ) {
			return $status;
		}

		foreach ( GFAPI::get_forms() as $form ) {
			$has       = array_fill_keys( array_keys( $params ), false );
			$has_handl = false;
			foreach ( $form['fields'] as $field ) {
				$key = empty( $field->inputName ) ? false : array_search( $field->inputName, $params, true );
				if ( false === $key ) {
					continue;
				}
				$has[ $key ] = true;
				if ( self::field_is_handl( $field ) ) {
					$has_handl = true;
					$status['handl_fields']++;
				}
			}
			foreach ( $has as $key => $found ) {
				if ( ! $found ) {
					$status['missing'][ $key ]++;
				}
			}
			if ( $has_handl ) {
				$status['handl_forms']++;
			}
		}
		return $status;
	}

	/**
	 * Adds a prepopulated hidden field for the tracker to every form lacking one.
	 *
	 * @return int Forms updated.
	 */
	public static function add_missing_fields( string $tracker_key ): int {
		$settings = self::settings();
		if ( ! self::gf_available() || ! isset( self::defaults()[ $tracker_key ] ) ) {
			return 0;
		}

		$param   = $settings[ $tracker_key ]['param'];
		$updated = 0;
		foreach ( GFAPI::get_forms() as $form ) {
			foreach ( $form['fields'] as $field ) {
				if ( ! empty( $field->inputName ) && $field->inputName === $param ) {
					continue 2;
				}
			}

			$next_id = class_exists( 'GFFormsModel' )
				? GFFormsModel::get_next_field_id( $form['fields'] )
				: (int) array_reduce( $form['fields'], static fn( $max, $f ) => max( $max, (int) $f->id ), 0 ) + 1;

			$form['fields'][] = GF_Fields::create(
				array(
					'type'              => 'hidden',
					'id'                => $next_id,
					'formId'            => $form['id'],
					'label'             => $param,
					'inputName'         => $param,
					'allowsPrepopulate' => true,
				)
			);
			GFAPI::update_form( $form );
			$updated++;
		}
		return $updated;
	}

	/**
	 * Turns HandL click ID fields into standard prepopulated hidden fields.
	 *
	 * @return int Forms updated.
	 */
	public static function convert_handl_fields(): int {
		if ( ! self::gf_available() ) {
			return 0;
		}

		$params  = self::params();
		$updated = 0;
		foreach ( GFAPI::get_forms() as $form ) {
			$changed = false;
			foreach ( $form['fields'] as $field ) {
				if ( empty( $field->inputName ) || ! in_array( $field->inputName, $params, true ) || ! self::field_is_handl( $field ) ) {
					continue;
				}
				$field->type              = 'hidden';
				$field->label             = $field->inputName;
				$field->allowsPrepopulate = true;
				unset( $field->inputType );
				$changed = true;
			}
			if ( $changed ) {
				GFAPI::update_form( $form );
				$updated++;
			}
		}
		return $updated;
	}
}
