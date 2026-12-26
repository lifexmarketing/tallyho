<?php
/**
 * Conversion tracking for HighLevel forms embedded as iframes.
 *
 * Off by default. When on, assets/js/tallyho-highlevel.js pushes the same
 * tallyho_conversion event as Gravity Forms when HighLevel accepts a
 * submission. Forms are recognized by the iframe's path, so white-label
 * domains need no setup.
 *
 * Unlike Gravity Forms, the submission never touches this server: spam
 * filtering is whatever HighLevel applies before accepting it.
 *
 * Kept in its own option rather than with the click ID settings, which the
 * old Trace IDs plugin also writes and would strip.
 *
 * @package Tallyho
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Tallyho_HighLevel {

	const OPTION = 'tallyho_highlevel';
	const HANDLE = 'tallyho-highlevel';

	public static function init(): void {
		// After Tallyho_Frontend has enqueued the listener this depends on.
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 11 );
	}

	/**
	 * @return array{enabled:int,forms:array<string,string>} Forms map a HighLevel form ID to its event name.
	 */
	public static function settings(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$forms = array();
		foreach ( is_array( $saved['forms'] ?? null ) ? $saved['forms'] : array() as $id => $name ) {
			$name = Tallyho_Conversion::sanitize_event_name( $name );
			if ( self::valid_id( (string) $id ) && '' !== $name ) {
				$forms[ (string) $id ] = $name;
			}
		}
		return array(
			'enabled' => empty( $saved['enabled'] ) ? 0 : 1,
			'forms'   => $forms,
		);
	}

	public static function enabled(): bool {
		return 1 === self::settings()['enabled'];
	}

	private static function valid_id( string $id ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{6,64}$/', $id );
	}

	/**
	 * register_setting() sanitize callback. WordPress can run it twice on a
	 * first save, so it also accepts its own output.
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$forms = $input['forms'] ?? '';
		return array(
			'enabled' => empty( $input['enabled'] ) ? 0 : 1,
			'forms'   => is_array( $forms ) ? self::parse_forms( self::forms_text( $forms ) ) : self::parse_forms( (string) $forms ),
		);
	}

	/**
	 * Reads the settings box: one form per line, a form ID or form link, then
	 * its event name. Lines without both are dropped.
	 *
	 * @return array<string,string>
	 */
	public static function parse_forms( string $text ): array {
		$out = array();
		foreach ( (array) preg_split( '/\R/', $text ) as $line ) {
			$parts = preg_split( '/[\s,|]+/', trim( (string) $line ), 2 );
			if ( ! is_array( $parts ) || count( $parts ) < 2 ) {
				continue;
			}
			$id = $parts[0];
			if ( preg_match( '#/widget/form/([A-Za-z0-9_-]+)#', $id, $m ) ) {
				$id = $m[1];
			}
			$name = Tallyho_Conversion::sanitize_event_name( $parts[1] );
			if ( self::valid_id( $id ) && '' !== $name ) {
				$out[ $id ] = $name;
			}
		}
		return $out;
	}

	/**
	 * The saved forms as the settings box shows them.
	 */
	public static function forms_text( array $forms ): string {
		$lines = array();
		foreach ( $forms as $id => $name ) {
			$lines[] = $id . ' ' . ( is_scalar( $name ) ? $name : '' );
		}
		return implode( "\n", $lines );
	}

	/**
	 * The config is the same for every visitor, so it is cache-safe.
	 */
	public static function enqueue(): void {
		$s = self::settings();
		if ( ! $s['enabled'] ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, TALLYHO_URL . 'assets/js/tallyho-highlevel.js', array( Tallyho_Frontend::HANDLE ), TALLYHO_VERSION, true );
		$config = array(
			'site'  => Tallyho_Conversion::site_key(),
			'forms' => (object) $s['forms'],
		);
		wp_add_inline_script( self::HANDLE, 'window.tallyhoHighLevel=' . wp_json_encode( $config ) . ';', 'before' );
	}
}
