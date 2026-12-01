<?php
/**
 * Dukkan > WhatsApp Number tab, and the WhatsApp button on the home page.
 *
 * The tab has a switch and a number. When the switch is on and a number is
 * saved, a round WhatsApp button shows on the website's home page and opens a
 * chat with that number (wa.me link).
 *
 * Option: dukkan_whatsapp_button = array( 'enabled' => 0|1, 'number' => '+962…' ).
 * The app reads and saves it through GET/POST /dukkan-general-api/v1/whatsapp-button
 * (store keys, like the app's other routes) since 1.0.79.
 *
 * @since 1.0.78
 */

defined( 'ABSPATH' ) || exit;

class Dukkan_WhatsApp_Button {

	const TAB    = 'whatsapp-number';
	const OPTION = 'dukkan_whatsapp_button';
	const ACTION = 'dukkan_whatsapp_button_save';

	public function __construct() {
		if ( is_admin() ) {
			add_filter( 'dukkan_settings_tabs', array( $this, 'add_tab' ) );
			add_action( 'dukkan_settings_tab_content_' . self::TAB, array( $this, 'render' ) );
			add_action( 'admin_post_' . self::ACTION, array( $this, 'save' ) );
		}
		add_action( 'wp_footer', array( $this, 'button' ) );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/** For the app: read and save the switch and number. */
	public function routes() {
		register_rest_route(
			'dukkan-general-api/v1',
			'/whatsapp-button',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rest_get' ),
					'permission_callback' => function () {
						return function_exists( 'wc_rest_check_manager_permissions' ) && wc_rest_check_manager_permissions( 'settings', 'read' );
					},
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'rest_save' ),
					'permission_callback' => function () {
						return function_exists( 'wc_rest_check_manager_permissions' ) && wc_rest_check_manager_permissions( 'settings', 'edit' );
					},
					'args'                => array(
						'enabled' => array( 'type' => 'boolean' ),
						'number'  => array( 'type' => 'string' ),
					),
				),
			)
		);
	}

	private static function payload(): array {
		$s = self::settings();
		return array( 'enabled' => $s['enabled'], 'number' => $s['number'], 'active' => self::active() );
	}

	public function rest_get() {
		return rest_ensure_response( self::payload() );
	}

	public function rest_save( WP_REST_Request $request ) {
		$s = self::settings();
		$enabled = $request->has_param( 'enabled' ) ? (bool) $request->get_param( 'enabled' ) : $s['enabled'];
		$number  = $request->has_param( 'number' ) ? sanitize_text_field( (string) $request->get_param( 'number' ) ) : $s['number'];
		$digits  = self::digits( $number );
		if ( '' !== $digits && ( strlen( $digits ) < 8 || strlen( $digits ) > 15 ) ) {
			return new WP_Error( 'dukkan_whatsapp_bad_number', __( 'Enter the number with the country code, e.g. +962791234567.', 'dukkan-plugin' ), array( 'status' => 400 ) );
		}
		if ( $enabled && '' === $digits ) {
			return new WP_Error( 'dukkan_whatsapp_no_number', __( 'Add a WhatsApp number to turn the button on.', 'dukkan-plugin' ), array( 'status' => 400 ) );
		}
		update_option( self::OPTION, array( 'enabled' => $enabled ? 1 : 0, 'number' => '' === $digits ? '' : '+' . $digits ) );
		if ( function_exists( 'dukkan_auto_purge_full_site' ) ) {
			dukkan_auto_purge_full_site();
		}
		return rest_ensure_response( self::payload() );
	}

	/** Saved settings with defaults. */
	public static function settings(): array {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'enabled' => ! empty( $s['enabled'] ),
			'number'  => isset( $s['number'] ) ? (string) $s['number'] : '',
		);
	}

	/** Digits only, as wa.me wants them (no +, spaces or leading 00). */
	public static function digits( string $number ): string {
		$d = preg_replace( '/\D+/', '', $number );
		return (string) preg_replace( '/^00/', '', (string) $d );
	}

	/** On, with a usable number (8–15 digits, the international range). */
	public static function active(): bool {
		$s   = self::settings();
		$len = strlen( self::digits( $s['number'] ) );
		return $s['enabled'] && $len >= 8 && $len <= 15;
	}

	public function add_tab( $tabs ) {
		$tabs[ self::TAB ] = array(
			'title' => __( 'WhatsApp Number', 'dukkan-plugin' ),
			'icon'  => 'dashicons-whatsapp',
		);
		return $tabs;
	}

	public function render() {
		$s = self::settings();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['dukkan_wa'] ) ? sanitize_key( wp_unslash( $_GET['dukkan_wa'] ) ) : '';
		?>
		<div class="wrap">
			<?php if ( 'saved' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Saved.', 'dukkan-plugin' ); ?></p></div>
			<?php elseif ( 'bad' === $notice ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Enter the number with the country code, e.g. +962791234567.', 'dukkan-plugin' ); ?></p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<?php wp_nonce_field( self::ACTION, 'dukkan_wa_nonce' ); ?>
				<div class="dukkan-loyalty-card">
					<div class="dukkan-loyalty-card__head">
						<h2><?php esc_html_e( 'WhatsApp Number', 'dukkan-plugin' ); ?></h2>
						<p><?php esc_html_e( 'Show a WhatsApp button on your home page so customers can message you.', 'dukkan-plugin' ); ?></p>
					</div>
					<table class="form-table" role="presentation"><tbody>
						<tr>
							<th scope="row"><?php esc_html_e( 'Show the button', 'dukkan-plugin' ); ?></th>
							<td><label><input type="checkbox" name="enabled" value="1" <?php checked( $s['enabled'] ); ?>> <?php esc_html_e( 'On', 'dukkan-plugin' ); ?></label></td>
						</tr>
						<tr>
							<th scope="row"><label for="dukkan-wa-number"><?php esc_html_e( 'WhatsApp number', 'dukkan-plugin' ); ?></label></th>
							<td>
								<input type="tel" id="dukkan-wa-number" name="number" class="regular-text" dir="ltr" value="<?php echo esc_attr( $s['number'] ); ?>" placeholder="+962791234567">
								<p class="description"><?php esc_html_e( 'With the country code. The button shows only when it is on and a number is saved.', 'dukkan-plugin' ); ?></p>
							</td>
						</tr>
					</tbody></table>
				</div>
				<?php submit_button( __( 'Save changes', 'dukkan-plugin' ) ); ?>
			</form>
		</div>
		<?php
	}

	public function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dukkan-plugin' ) );
		}
		check_admin_referer( self::ACTION, 'dukkan_wa_nonce' );
		$number = isset( $_POST['number'] ) ? sanitize_text_field( wp_unslash( $_POST['number'] ) ) : '';
		$digits = self::digits( $number );
		$ok     = '' === $digits || ( strlen( $digits ) >= 8 && strlen( $digits ) <= 15 );
		if ( $ok ) {
			update_option(
				self::OPTION,
				array(
					'enabled' => empty( $_POST['enabled'] ) ? 0 : 1,
					'number'  => '' === $digits ? '' : '+' . $digits,
				)
			);
			// The button is in the home page's HTML: refresh cached pages.
			if ( function_exists( 'dukkan_auto_purge_full_site' ) ) {
				dukkan_auto_purge_full_site();
			}
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'dukkan-settings', 'tab' => self::TAB, 'dukkan_wa' => $ok ? 'saved' : 'bad' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** The round button, bottom corner of the home page. */
	public function button() {
		if ( is_admin() || ! is_front_page() || ! self::active() ) {
			return;
		}
		$url  = 'https://wa.me/' . self::digits( self::settings()['number'] );
		?>
		<a class="dukkan-wa-btn" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener" aria-label="<?php esc_attr_e( 'Chat with us on WhatsApp', 'dukkan-plugin' ); ?>"
			style="position:fixed;bottom:20px;right:20px;z-index:9999;width:56px;height:56px;border-radius:50%;background:#25D366;display:flex;align-items:center;justify-content:center;box-shadow:0 4px 14px rgba(0,0,0,.18);">
			<svg width="30" height="30" viewBox="0 0 32 32" aria-hidden="true" fill="#fff"><path d="M16.04 3C9.4 3 4 8.36 4 14.97c0 2.11.56 4.17 1.62 5.99L4 29l8.25-2.15a12.1 12.1 0 0 0 3.79.6h.01C22.68 27.45 28 22.09 28 15.48 28 8.87 22.68 3 16.04 3zm0 22.38h-.01a10.04 10.04 0 0 1-5.1-1.39l-.37-.22-4.9 1.28 1.31-4.76-.24-.39a9.9 9.9 0 0 1-1.53-5.3c0-5.5 4.5-9.98 10.04-9.98 2.68 0 5.2 1.04 7.1 2.93a9.88 9.88 0 0 1 2.94 7.06c0 5.5-4.5 10.77-9.24 10.77zm5.5-7.47c-.3-.15-1.78-.87-2.05-.97-.28-.1-.48-.15-.68.15-.2.3-.78.97-.96 1.17-.18.2-.35.22-.65.07-.3-.15-1.27-.46-2.42-1.48-.9-.8-1.5-1.78-1.67-2.08-.18-.3-.02-.46.13-.61.14-.13.3-.35.45-.52.15-.18.2-.3.3-.5.1-.2.05-.37-.02-.52-.08-.15-.68-1.63-.93-2.23-.25-.58-.5-.5-.68-.51h-.58c-.2 0-.52.07-.8.37-.27.3-1.04 1.02-1.04 2.48 0 1.47 1.07 2.88 1.22 3.08.15.2 2.1 3.2 5.08 4.48.71.31 1.27.49 1.7.63.72.23 1.37.2 1.88.12.57-.09 1.78-.73 2.03-1.43.25-.7.25-1.3.18-1.43-.08-.12-.28-.2-.58-.35z"/></svg>
		</a>
		<?php
	}
}
