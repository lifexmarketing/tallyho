<?php
/**
 * Gravity Forms integration.
 *
 * Gravity Forms shows a confirmation even to entries it marks as spam (Akismet,
 * reCAPTCHA v3 scoring, CleanTalk in some modes), so a bare client-side listener
 * would count spam. This class decides server-side whether the entry is a real
 * conversion, and only then hands the browser a marker or a redirect cookie.
 *
 * The decision waits for the last moment the entry can still change. Within one
 * submission Gravity Forms runs:
 *   1. The entry is saved and, if its spam filter says so, marked spam.
 *   2. gform_confirmation: the confirmation is resolved (note_confirmation()).
 *   3. gform_after_submission: some spam add-ons mark the entry here, from their
 *      own handlers. decide() runs at priority 99, after them, and re-reads the
 *      stored status.
 *   4. A non-AJAX redirect sends its Location header and exits; anything else
 *      is rendered through gform_get_form_confirmation_filter (add_marker()).
 * So a redirect cookie is set in step 3 (headers are not sent until step 4),
 * and a marker is added to the markup in step 4.
 *
 * @package Tallyho
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Tallyho_Gravity_Forms {

	const SETTING_ENABLED = 'tallyhoEnabled';
	const SETTING_NAME    = 'tallyhoConversionName';

	/**
	 * Resolved confirmation per form ID, from note_confirmation().
	 *
	 * @var array<int,array{redirect:bool,ajax:bool}>
	 */
	private static $confirmations = array();

	/**
	 * Approved payloads per form ID waiting for add_marker().
	 *
	 * @var array<int,array>
	 */
	private static $markers = array();

	public static function init(): void {
		// Late, after any other plugin has swapped in a redirect.
		add_filter( 'gform_confirmation', array( __CLASS__, 'note_confirmation' ), 99, 4 );
		// Late, after spam add-ons that mark the entry from their own handlers.
		add_action( 'gform_after_submission', array( __CLASS__, 'decide' ), 99, 2 );
		add_filter( 'gform_get_form_confirmation_filter', array( __CLASS__, 'add_marker' ), 10, 2 );
		add_filter( 'gform_form_settings_fields', array( __CLASS__, 'form_settings_fields' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'missing_gravity_forms_notice' ) );
	}

	/**
	 * Step 2: records how this submission's confirmation is delivered. Gravity
	 * Forms passes a redirect as ['redirect' => url] and a text confirmation as
	 * a string. Returned untouched.
	 *
	 * @param string|array $confirmation
	 * @param array        $form
	 * @param array        $entry
	 * @param bool         $ajax
	 * @return string|array
	 */
	public static function note_confirmation( $confirmation, $form, $entry, $ajax = false ) {
		self::$confirmations[ (int) self::get( $form, 'id' ) ] = array(
			'redirect' => is_array( $confirmation ) && ! empty( $confirmation['redirect'] ),
			'ajax'     => (bool) $ajax,
		);
		return $confirmation;
	}

	/**
	 * Step 3: decides whether this entry is a conversion and, if so, sets the
	 * redirect cookie or queues the marker for add_marker().
	 *
	 * @param array $entry
	 * @param array $form
	 */
	public static function decide( $entry, $form ): void {
		$form_id = (int) self::get( $form, 'id' );
		unset( self::$markers[ $form_id ] );

		if ( ! self::should_track( $form, $entry ) ) {
			return;
		}

		$seen        = self::$confirmations[ $form_id ] ?? array( 'redirect' => false, 'ajax' => false );
		$is_redirect = $seen['redirect'];
		$delivery    = $is_redirect ? 'redirect' : ( $seen['ajax'] ? 'ajax' : 'page' );

		$payload = Tallyho_Conversion::payload(
			'gravityforms',
			self::get( $form, 'id' ),
			self::get( $entry, 'id' ),
			(string) self::get( $form, 'title' ),
			(string) self::get( $form, self::SETTING_NAME ),
			$delivery
		);

		/**
		 * Filter the conversion payload before it is handed to the browser.
		 * Return a non-array to skip this conversion.
		 */
		$payload = apply_filters( 'tallyho_payload', $payload, $form, $entry );
		if ( ! is_array( $payload ) || '0' === ( $payload['entry_id'] ?? '0' ) ) {
			return;
		}

		if ( $is_redirect ) {
			Tallyho_Conversion::set_cookie( $payload );
			return;
		}

		self::$markers[ $form_id ] = $payload;
	}

	/**
	 * Step 4: adds the marker to the rendered text confirmation. For AJAX the
	 * markup is a GF_AJAX_POSTBACK document whose body Gravity Forms' JS copies
	 * into the page, so the marker goes inside that body. Runs once per
	 * approved entry; an AJAX redirect also renders through here, but it never
	 * queued a marker.
	 *
	 * @param string $confirmation
	 * @param array  $form
	 * @return string
	 */
	public static function add_marker( $confirmation, $form ) {
		$form_id = (int) self::get( $form, 'id' );
		if ( empty( self::$markers[ $form_id ] ) || ! is_string( $confirmation ) ) {
			return $confirmation;
		}

		$marker = Tallyho_Conversion::marker_html( self::$markers[ $form_id ] );
		unset( self::$markers[ $form_id ] );

		$body_end = strripos( $confirmation, '</body>' );
		if ( false !== strpos( $confirmation, 'GF_AJAX_POSTBACK' ) && false !== $body_end ) {
			return substr_replace( $confirmation, $marker, $body_end, 0 );
		}
		return $confirmation . $marker;
	}

	/**
	 * Real entry, not spam, tracking enabled for the form, no Global Privacy Control.
	 */
	public static function should_track( $form, $entry ): bool {
		$track = is_array( $form ) && is_array( $entry )
			&& ! empty( $entry['id'] )
			&& ! self::is_spam( $entry )
			&& self::form_enabled( $form )
			&& ! Tallyho_Conversion::visitor_opted_out();

		/**
		 * Final say on whether this submission pushes a conversion.
		 */
		return (bool) apply_filters( 'tallyho_should_track', $track, $form, $entry );
	}

	/**
	 * Whether Gravity Forms, or a spam add-on, has marked the entry spam. An
	 * add-on that updates the stored status from its own after-submission
	 * handler only shows up in the database, so a non-spam status is re-read.
	 */
	public static function is_spam( array $entry ): bool {
		$status = self::get( $entry, 'status' );
		if ( 'spam' !== $status && ! empty( $entry['id'] ) && class_exists( 'GFAPI' ) ) {
			$fresh = GFAPI::get_entry( $entry['id'] );
			if ( is_array( $fresh ) ) {
				$status = self::get( $fresh, 'status' );
			}
		}
		return 'spam' === $status;
	}

	/**
	 * Enabled unless the form's toggle has been explicitly switched off.
	 */
	public static function form_enabled( array $form ): bool {
		if ( ! array_key_exists( self::SETTING_ENABLED, $form ) ) {
			return true;
		}
		$value = $form[ self::SETTING_ENABLED ];
		return ! ( false === $value || 0 === $value || '0' === $value || '' === $value || 'false' === $value );
	}

	/**
	 * Adds a "LifeX Conversion Tracking" section to Form Settings (Gravity Forms 2.5+).
	 */
	public static function form_settings_fields( $fields, $form ) {
		if ( ! is_array( $fields ) ) {
			return $fields;
		}

		$section = array(
			'title'  => esc_html__( 'LifeX Conversion Tracking', 'tallyho' ),
			'fields' => array(
				array(
					'name'          => self::SETTING_ENABLED,
					'type'          => 'toggle',
					'label'         => esc_html__( 'Push a conversion event when this form is submitted', 'tallyho' ),
					'default_value' => true,
				),
				array(
					'name'        => self::SETTING_NAME,
					'type'        => 'text',
					'label'       => esc_html__( 'Conversion name', 'tallyho' ),
					'description' => esc_html__( 'Sent as conversion_name, for example estimate_form. Lowercase letters, numbers and underscores. Leave blank to let GTM map this form by its ID.', 'tallyho' ),
				),
			),
		);

		$meta_note = self::metatrac_note( (int) self::get( $form, 'id' ) );
		if ( '' !== $meta_note ) {
			$section['description'] = esc_html( $meta_note );
		}

		$fields['tallyho_conversions'] = $section;
		return $fields;
	}

	/**
	 * Explains, on a form's settings, that Meta conversions for this form are
	 * up to MetaTrac. '' when MetaTrac isn't handling Meta on this site.
	 */
	public static function metatrac_note( int $form_id ): string {
		$sends = Tallyho_Conversion::metatrac_sends_form( $form_id );
		if ( null === $sends ) {
			return '';
		}
		$note = __( 'Meta: MetaTrac sends this site\'s form conversions to Meta, so GTM\'s Meta tags skip Tallyho conversions. GA4 and Google Ads are unaffected.', 'tallyho' );
		if ( ! $sends ) {
			$note .= ' ' . __( 'MetaTrac is not currently set to send this form, so it will not reach Meta at all. Review Settings → MetaTrac if it should.', 'tallyho' );
		} else {
			$note .= ' ' . __( 'Manage which forms reach Meta, and as which event, in Settings → MetaTrac.', 'tallyho' );
		}
		return $note;
	}

	/**
	 * Array lookup that does not depend on Gravity Forms' rgar() being loaded.
	 */
	private static function get( $array, string $key ) {
		return ( is_array( $array ) && isset( $array[ $key ] ) ) ? $array[ $key ] : '';
	}

	public static function missing_gravity_forms_notice(): void {
		if ( class_exists( 'GFForms' ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'plugins' !== $screen->id ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>'
			. esc_html__( 'Tallyho Form Tracking is active, but Gravity Forms is not. No conversions will be pushed until Gravity Forms is active.', 'tallyho' )
			. '</p></div>';
	}
}
