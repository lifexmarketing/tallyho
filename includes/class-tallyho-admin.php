<?php
/**
 * Settings → Tallyho: click ID capture, HighLevel iframes and Gravity Forms
 * click ID field maintenance. Per-form conversion settings stay in each
 * form's Form Settings (see Tallyho_Gravity_Forms).
 *
 * @package Tallyho
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Tallyho_Admin {

	const PAGE  = 'tallyho';
	const GROUP = 'tallyho_click_ids';
	const NONCE = 'tallyho_gf_maintenance';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TALLYHO_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_post_tallyho_add_click_id_fields', array( __CLASS__, 'handle_add_fields' ) );
		add_action( 'admin_post_tallyho_convert_handl_fields', array( __CLASS__, 'handle_convert_handl' ) );
	}

	public static function menu(): void {
		add_options_page( 'Tallyho', 'Tallyho', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function register_settings(): void {
		register_setting( self::GROUP, Tallyho_Click_Ids::OPTION, array( 'sanitize_callback' => array( 'Tallyho_Click_Ids', 'sanitize' ) ) );
		register_setting( self::GROUP, Tallyho_HighLevel::OPTION, array( 'sanitize_callback' => array( 'Tallyho_HighLevel', 'sanitize' ) ) );
	}

	public static function action_links( $links ) {
		$links = is_array( $links ) ? $links : array();
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'tallyho' ) . '</a>' );
		return $links;
	}

	private static function page_url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::PAGE ) + $args, admin_url( 'options-general.php' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s      = Tallyho_Click_Ids::settings();
		$name   = Tallyho_Click_Ids::OPTION;
		$hl     = Tallyho_HighLevel::settings();
		$labels = array(
			'gclid'  => __( 'GCLID (Google Ads)', 'tallyho' ),
			'fbclid' => __( 'fbclid (Facebook / Meta)', 'tallyho' ),
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Tallyho', 'tallyho' ); ?></h1>
			<?php self::render_notice(); ?>

			<?php if ( Tallyho_Click_Ids::trace_ids_plugin_active() ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'The Trace IDs plugin is still active, so it is handling click IDs with these same settings. Deactivate and delete it to let Tallyho take over.', 'tallyho' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>

				<h2><?php esc_html_e( 'Click IDs', 'tallyho' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Stores ad click IDs from the landing page URL in a first-party cookie and fills them into Gravity Forms hidden fields whose "Allow field to be populated dynamically" parameter name matches.', 'tallyho' ); ?></p>

				<?php foreach ( $labels as $key => $label ) : ?>
					<h3><?php echo esc_html( $label ); ?></h3>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Enable', 'tallyho' ); ?></th>
							<td><label><input type="checkbox" name="<?php echo esc_attr( "{$name}[{$key}][enabled]" ); ?>" value="1" <?php checked( 1, (int) $s[ $key ]['enabled'] ); ?>> <?php esc_html_e( 'Active', 'tallyho' ); ?></label></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Cookie expiry', 'tallyho' ); ?></th>
							<td><input type="number" name="<?php echo esc_attr( "{$name}[{$key}][cookie_expiry]" ); ?>" value="<?php echo esc_attr( (string) $s[ $key ]['cookie_expiry'] ); ?>" min="1" max="365" class="small-text"> <?php esc_html_e( 'days', 'tallyho' ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Parameter name', 'tallyho' ); ?></th>
							<td><input type="text" name="<?php echo esc_attr( "{$name}[{$key}][param]" ); ?>" value="<?php echo esc_attr( $s[ $key ]['param'] ); ?>" class="regular-text"></td>
						</tr>
					</table>
				<?php endforeach; ?>

				<h2><?php esc_html_e( 'HighLevel iframes', 'tallyho' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Works on HighLevel\'s own domains and on white-label domains.', 'tallyho' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Form conversions', 'tallyho' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( Tallyho_HighLevel::OPTION . '[enabled]' ); ?>" value="1" <?php checked( 1, $hl['enabled'] ); ?>> <?php esc_html_e( 'Push a conversion event when an embedded HighLevel form is submitted', 'tallyho' ); ?></label>
							<p class="description"><?php esc_html_e( 'Covers every HighLevel form embedded as an iframe on this site. Calendars, surveys and forms that post to a HighLevel webhook are not included. Before turning this on, pause any GTM trigger that already counts these forms, such as a confirmation page view, or they will count twice.', 'tallyho' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="tallyho-hl-forms"><?php esc_html_e( 'Event names', 'tallyho' ); ?></label></th>
						<td>
							<textarea id="tallyho-hl-forms" name="<?php echo esc_attr( Tallyho_HighLevel::OPTION . '[forms]' ); ?>" rows="4" class="large-text code" placeholder="Foz1EPMKxYgDRh3Ulcc9 newsletter_signup"><?php echo esc_textarea( Tallyho_HighLevel::forms_text( $hl['forms'] ) ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Optional, one form per line: the form ID or link from the embed code, a space, then the GA4 event name. Forms not listed are still tracked, under the neutral tallyho_form_submit name.', 'tallyho' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Click IDs', 'tallyho' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( "{$name}[highlevel][enabled]" ); ?>" value="1" <?php checked( 1, (int) $s['highlevel']['enabled'] ); ?>> <?php esc_html_e( 'Active', 'tallyho' ); ?></label>
							<p class="description"><?php esc_html_e( 'Appends stored click IDs to HighLevel iframe URLs, including lazy-loaded ones.', 'tallyho' ); ?></p>
						</td>
					</tr>
				</table>

				<?php self::render_meta_section(); ?>

				<h2><?php esc_html_e( 'Privacy signals', 'tallyho' ); ?></h2>
				<p><strong><?php esc_html_e( 'We do not respond to Do Not Track (DNT); we honor Global Privacy Control (GPC).', 'tallyho' ); ?></strong></p>
				<p class="description"><?php esc_html_e( 'Always on. Visitors who send Global Privacy Control are not tracked: no conversion event is pushed, click IDs are not stored, click ID cookies already set are removed, click ID fields are submitted blank, and nothing is appended to HighLevel iframes. Their forms still submit normally.', 'tallyho' ); ?></p>

				<?php submit_button(); ?>
			</form>

			<hr>
			<h2><?php esc_html_e( 'Gravity Forms maintenance', 'tallyho' ); ?></h2>
			<?php self::render_maintenance( $s ); ?>
		</div>
		<?php
	}

	/**
	 * When MetaTrac handles Meta, Tallyho's GTM Meta tags stand down, so any
	 * form MetaTrac isn't set to send never reaches Meta. Say so, and list
	 * those forms, so the admin reviews MetaTrac's settings.
	 */
	private static function render_meta_section(): void {
		if ( 'metatrac' !== Tallyho_Conversion::meta_handled_by() ) {
			return;
		}

		$skipped = array();
		if ( class_exists( 'GFAPI' ) ) {
			foreach ( GFAPI::get_forms() as $form ) {
				if ( false === Tallyho_Conversion::metatrac_sends_form( $form['id'] ?? 0 ) ) {
					$skipped[] = sprintf( '%s (#%d)', (string) ( $form['title'] ?? '' ), (int) ( $form['id'] ?? 0 ) );
				}
			}
		}
		$url = add_query_arg( array( 'page' => 'metatrac-settings' ), admin_url( 'options-general.php' ) );
		?>
		<h2><?php esc_html_e( 'Meta', 'tallyho' ); ?></h2>
		<div class="notice notice-<?php echo $skipped ? 'warning' : 'info'; ?> inline">
			<p><?php esc_html_e( 'MetaTrac is active on this site, so Tallyho depends on it to send form conversions to Meta. GTM\'s Meta tags skip Tallyho conversions (the "CE - tallyho_conversion (Meta)" trigger), so a form MetaTrac isn\'t set to send will not reach Meta at all. GA4 and Google Ads are unaffected.', 'tallyho' ); ?></p>
			<?php if ( $skipped ) : ?>
				<p><strong><?php esc_html_e( 'MetaTrac is not currently sending these forms to Meta:', 'tallyho' ); ?></strong> <?php echo esc_html( implode( ', ', $skipped ) ); ?></p>
			<?php endif; ?>
			<?php if ( Tallyho_HighLevel::enabled() ) : ?>
				<p><?php esc_html_e( 'HighLevel forms are different: MetaTrac doesn\'t send them, so GTM\'s Meta tags do fire for them.', 'tallyho' ); ?></p>
			<?php endif; ?>
			<p><a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Review MetaTrac settings', 'tallyho' ); ?></a></p>
		</div>
		<?php
	}

	private static function render_maintenance( array $s ): void {
		$gf = Tallyho_Click_Ids::gf_status();
		if ( ! $gf['available'] ) {
			echo '<p>' . esc_html__( 'Gravity Forms is not active.', 'tallyho' ) . '</p>';
			return;
		}

		foreach ( $gf['missing'] as $key => $missing ) {
			$param = $s[ $key ]['param'];
			if ( ! $missing ) {
				/* translators: %s: parameter name */
				echo '<p>' . esc_html( sprintf( __( 'All forms already have a %s field.', 'tallyho' ), $param ) ) . '</p>';
				continue;
			}
			/* translators: 1: form count, 2: parameter name */
			echo '<p>' . esc_html( sprintf( _n( '%1$d form does not have a %2$s field yet.', '%1$d forms do not have a %2$s field yet.', $missing, 'tallyho' ), $missing, $param ) ) . '</p>';
			self::action_form( 'tallyho_add_click_id_fields', sprintf( __( 'Add %s field to all forms', 'tallyho' ), $param ), array( 'tracker' => $key ) );
		}

		if ( $gf['handl_forms'] > 0 ) {
			/* translators: 1: field count, 2: form count */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'Found %1$d click ID field(s) on %2$d form(s) created by the HandL UTM Grabber plugin. These use a legacy field type and won\'t populate correctly.', 'tallyho' ), $gf['handl_fields'], $gf['handl_forms'] ) ) . '</p></div>';
			self::action_form( 'tallyho_convert_handl_fields', __( 'Convert HandL click ID fields to standard hidden fields', 'tallyho' ) );
		}
	}

	private static function action_form( string $action, string $label, array $fields = array() ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-bottom:1.5em;">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		foreach ( $fields as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		submit_button( $label, 'secondary', 'submit', false );
		echo '</form>';
	}

	private static function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		if ( empty( $_GET['tallyho_notice'] ) ) {
			return;
		}
		$count  = absint( $_GET['count'] ?? 0 );
		$notice = sanitize_key( wp_unslash( $_GET['tallyho_notice'] ) );
		$param  = sanitize_key( wp_unslash( $_GET['param'] ?? '' ) );
		// phpcs:enable

		if ( 'added' === $notice ) {
			/* translators: 1: parameter name, 2: form count */
			$message = sprintf( _n( 'Added a %1$s field to %2$d form.', 'Added a %1$s field to %2$d forms.', $count, 'tallyho' ), $param, $count );
		} elseif ( 'converted' === $notice ) {
			/* translators: %d: form count */
			$message = sprintf( _n( 'Converted the HandL click ID field(s) on %d form.', 'Converted the HandL click ID field(s) on %d forms.', $count, 'tallyho' ), $count );
		} else {
			return;
		}
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
	}

	private static function guard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'tallyho' ), 403 );
		}
		check_admin_referer( self::NONCE );
	}

	public static function handle_add_fields(): void {
		self::guard();
		$key   = sanitize_key( wp_unslash( $_POST['tracker'] ?? '' ) );
		$count = Tallyho_Click_Ids::add_missing_fields( $key );
		$param = Tallyho_Click_Ids::settings()[ $key ]['param'] ?? '';
		wp_safe_redirect( self::page_url( array( 'tallyho_notice' => 'added', 'param' => $param, 'count' => $count ) ) );
		exit;
	}

	public static function handle_convert_handl(): void {
		self::guard();
		$count = Tallyho_Click_Ids::convert_handl_fields();
		wp_safe_redirect( self::page_url( array( 'tallyho_notice' => 'converted', 'count' => $count ) ) );
		exit;
	}
}
