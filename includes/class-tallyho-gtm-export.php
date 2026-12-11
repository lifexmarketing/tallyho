<?php
/**
 * Site-specific GTM import file.
 *
 * Starts from gtm/tallyho-gtm-import.json (the generic template, shipped with
 * the plugin) and adds this site's Gravity Forms:
 * - one trigger per tracked form, filtered on its form ID;
 * - the "LKP - form_id to conversion event" rows, one per tracked form.
 *
 * Forms with tracking turned off are left out, since they never push. No
 * tags are created.
 *
 * A form's lookup value and trigger label are saved the first time the file
 * is downloaded and reused after that, so renaming a form (an easy edit a
 * client can make without telling anyone) never changes its GA4 event name
 * or trigger. Only setting a Conversion name in Form Settings does. Item
 * names stay the same, so a fresh file imported with "Merge → Overwrite
 * conflicting" updates the same items instead of adding copies.
 *
 * @package Tallyho
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Tallyho_Gtm_Export {

	const TEMPLATE        = 'gtm/tallyho-gtm-import.json';
	const OPTION          = 'tallyho_gtm_forms';
	const LOOKUP_NAME     = 'LKP - form_id to conversion event';
	const FORM_ID_VAR     = 'DLV - form_id';
	const EVENT_NAME      = 'tallyho_conversion';
	const TRIGGER_PREFIX  = 'CE - tallyho_conversion - #';
	const FIRST_ID        = 100;
	const TITLE_MAX       = 60;
	const RESERVED_PREFIX = '/^(google_|ga_|firebase_)/';

	/**
	 * The generic template, decoded. Null if it is missing or unreadable.
	 */
	public static function template(): ?array {
		$file = TALLYHO_DIR . self::TEMPLATE;
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
		return ( is_array( $data ) && isset( $data['containerVersion'] ) ) ? $data : null;
	}

	/**
	 * This site's active Gravity Forms, reduced to what the export needs, with
	 * any name and label saved by an earlier download (see remember()).
	 *
	 * @return array<int,array{id:int,title:string,enabled:bool,conversion_name:string,saved_event:string,saved_label:string}>
	 */
	public static function site_forms(): array {
		if ( ! class_exists( 'GFAPI' ) ) {
			return array();
		}
		$saved = self::saved();
		$out   = array();
		foreach ( (array) GFAPI::get_forms() as $form ) {
			if ( ! is_array( $form ) || empty( $form['id'] ) ) {
				continue;
			}
			$id    = absint( $form['id'] );
			$out[] = array(
				'id'              => $id,
				'title'           => self::clean_title( (string) ( $form['title'] ?? '' ) ),
				'enabled'         => Tallyho_Gravity_Forms::form_enabled( $form ),
				'conversion_name' => Tallyho_Conversion::sanitize_event_name( $form[ Tallyho_Gravity_Forms::SETTING_NAME ] ?? '' ),
				'saved_event'     => $saved[ $id ]['event'] ?? '',
				'saved_label'     => $saved[ $id ]['label'] ?? '',
			);
		}
		usort( $out, static fn( $a, $b ) => $a['id'] <=> $b['id'] );
		return $out;
	}

	private static function clean_title( string $title ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $title ) ) );
	}

	/**
	 * Names and labels saved per form ID by earlier downloads.
	 *
	 * @return array<int,array{event:string,label:string}>
	 */
	public static function saved(): array {
		$raw = get_option( self::OPTION, array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $id => $row ) {
			$event = Tallyho_Conversion::sanitize_event_name( is_array( $row ) ? ( $row['event'] ?? '' ) : '' );
			if ( absint( $id ) > 0 && '' !== $event ) {
				$out[ absint( $id ) ] = array(
					'event' => $event,
					'label' => self::clean_title( (string) ( $row['label'] ?? '' ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Saves a name and label for every tracked form that has none yet, so
	 * later downloads give the same lookup values and trigger names even if
	 * a form's title changes. Existing entries are never changed.
	 *
	 * @param array $forms From site_forms().
	 * @return array<int,array{event:string,label:string}> The saved map.
	 */
	public static function remember( array $forms ): array {
		$saved = self::saved();
		$added = false;
		foreach ( $forms as $form ) {
			$id = absint( $form['id'] ?? 0 );
			if ( empty( $form['enabled'] ) || ! $id || isset( $saved[ $id ] ) ) {
				continue;
			}
			$saved[ $id ] = array(
				'event' => self::title_event_name( (string) ( $form['title'] ?? '' ), $id ),
				'label' => (string) ( $form['title'] ?? '' ),
			);
			$added        = true;
		}
		if ( $added ) {
			ksort( $saved );
			update_option( self::OPTION, $saved, false );
		}
		return $saved;
	}

	/**
	 * The forms with what remember() would save filled in, for a download.
	 *
	 * @param array $forms From site_forms().
	 * @param array $saved From remember().
	 */
	public static function with_saved( array $forms, array $saved ): array {
		foreach ( $forms as &$form ) {
			$id                  = absint( $form['id'] ?? 0 );
			$form['saved_event'] = $saved[ $id ]['event'] ?? ( $form['saved_event'] ?? '' );
			$form['saved_label'] = $saved[ $id ]['label'] ?? ( $form['saved_label'] ?? '' );
		}
		unset( $form );
		return $forms;
	}

	/**
	 * A GA4 event name made from a title, or form_<id> if the title has no
	 * usable letters. Names GA4 reserves (google_, ga_, firebase_) get a
	 * form_ prefix.
	 */
	public static function title_event_name( string $title, int $id ): string {
		$name = Tallyho_Conversion::sanitize_event_name( $title );
		if ( '' === $name ) {
			return 'form_' . $id;
		}
		if ( preg_match( self::RESERVED_PREFIX, $name ) ) {
			$name = rtrim( substr( 'form_' . $name, 0, 40 ), '_' );
		}
		return $name;
	}

	/**
	 * The event name the lookup gives a form: its Conversion name if set (a
	 * deliberate choice in Form Settings, and what the push itself carries), otherwise the name saved on its
	 * first download, otherwise one made from its current title (what the
	 * next download will save).
	 */
	public static function event_name( array $form ): string {
		$name = (string) ( $form['conversion_name'] ?? '' );
		if ( '' !== $name ) {
			// GA4 gets this name straight from the push, so the lookup matches it as is.
			return $name;
		}
		if ( '' !== (string) ( $form['saved_event'] ?? '' ) ) {
			return (string) $form['saved_event'];
		}
		return self::title_event_name( (string) ( $form['title'] ?? '' ), absint( $form['id'] ?? 0 ) );
	}

	/**
	 * Trigger name for a form: its ID, so it stays unique, and the title saved
	 * on its first download, so it is recognizable in GTM's trigger picker and
	 * doesn't change when the form is renamed.
	 */
	public static function trigger_name( array $form ): string {
		$label = (string) ( $form['saved_label'] ?? '' );
		if ( '' === $label ) {
			$label = (string) ( $form['title'] ?? '' );
		}
		$label = function_exists( 'mb_substr' ) ? mb_substr( $label, 0, self::TITLE_MAX ) : substr( $label, 0, self::TITLE_MAX );
		return trim( self::TRIGGER_PREFIX . absint( $form['id'] ?? 0 ) . ' ' . $label );
	}

	/**
	 * Builds the site-specific import from the template. Pure: no WordPress
	 * or Gravity Forms calls, so it is fully testable.
	 *
	 * @param array  $template   Decoded generic template.
	 * @param array  $forms      From site_forms().
	 * @param string $site_label Host name, shown in GTM's import dialog.
	 * @param string $time       Export time, 'Y-m-d H:i:s' UTC.
	 */
	public static function build( array $template, array $forms, string $site_label, string $time ): array {
		$data = $template;
		$cv   = &$data['containerVersion'];

		$data['exportTime']      = $time;
		$cv['container']['name'] = trim( 'Tallyho Form Tracking ' . $site_label );
		$cv['trigger']           = array_values( (array) ( $cv['trigger'] ?? array() ) );
		$cv['variable']          = array_values( (array) ( $cv['variable'] ?? array() ) );
		$account                 = (string) ( $cv['accountId'] ?? '0' );
		$container               = (string) ( $cv['containerId'] ?? '0' );

		$tracked = array_values( array_filter( $forms, static fn( $f ) => ! empty( $f['enabled'] ) && absint( $f['id'] ?? 0 ) > 0 ) );

		// Lookup rows, one per tracked form. Replaces the template's example row.
		$rows = array();
		foreach ( $tracked as $form ) {
			$rows[] = array(
				'type' => 'MAP',
				'map'  => array(
					array( 'type' => 'TEMPLATE', 'key' => 'key', 'value' => (string) absint( $form['id'] ) ),
					array( 'type' => 'TEMPLATE', 'key' => 'value', 'value' => self::event_name( $form ) ),
				),
			);
		}
		foreach ( $cv['variable'] as &$variable ) {
			if ( self::LOOKUP_NAME !== ( $variable['name'] ?? '' ) ) {
				continue;
			}
			$variable['notes'] = 'Generated by Tallyho from this site\'s tracked forms: each form\'s Conversion name, or a name made from its title. Used only when a push has no conversion_name. Regenerate after forms change.';
			foreach ( $variable['parameter'] as &$param ) {
				if ( 'map' === ( $param['key'] ?? '' ) ) {
					$param['list'] = $rows;
				}
			}
			unset( $param );
		}
		unset( $variable );

		// One trigger per tracked form, after the template's own IDs.
		$next = max( self::FIRST_ID, 1 + max( array_merge( array( 0 ), array_map( static fn( $t ) => (int) ( $t['triggerId'] ?? 0 ), $cv['trigger'] ) ) ) );
		foreach ( $tracked as $form ) {
			$notes = sprintf( 'Gravity Forms form %d, currently titled "%s".', absint( $form['id'] ), (string) $form['title'] );
			if ( '' !== (string) ( $form['conversion_name'] ?? '' ) ) {
				$notes .= ' Conversion name: ' . $form['conversion_name'] . '.';
			}
			$cv['trigger'][] = array(
				'accountId'         => $account,
				'containerId'       => $container,
				'triggerId'         => (string) $next++,
				'name'              => self::trigger_name( $form ),
				'type'              => 'CUSTOM_EVENT',
				'customEventFilter' => array(
					array(
						'type'      => 'EQUALS',
						'parameter' => array(
							array( 'type' => 'TEMPLATE', 'key' => 'arg0', 'value' => '{{_event}}' ),
							array( 'type' => 'TEMPLATE', 'key' => 'arg1', 'value' => self::EVENT_NAME ),
						),
					),
				),
				'filter'            => array(
					array(
						'type'      => 'EQUALS',
						'parameter' => array(
							array( 'type' => 'TEMPLATE', 'key' => 'arg0', 'value' => '{{' . self::FORM_ID_VAR . '}}' ),
							array( 'type' => 'TEMPLATE', 'key' => 'arg1', 'value' => (string) absint( $form['id'] ) ),
						),
					),
				),
				'notes'             => $notes . ' Generated by Tallyho; regenerate after forms change.',
			);
		}

		return $data;
	}

	/**
	 * Download file name, for example tallyho-gtm-example-com-2026-12-11.json.
	 */
	public static function filename( string $host, string $date ): string {
		$slug = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $host ) ), '-' );
		return 'tallyho-gtm-' . ( '' !== $slug ? $slug . '-' : '' ) . $date . '.json';
	}
}
