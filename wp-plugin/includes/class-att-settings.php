<?php
/**
 * Plugin settings page (Settings → Ads Tracking).
 *
 * @package AdsTrackingToolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ATT_Settings {

	public const OPTION = 'att_settings';

	/**
	 * Default settings.
	 *
	 * @return array<string, string>
	 */
	public static function defaults(): array {
		return array(
			'event_server_url'              => '',
			'event_server_secret'           => '',
			'meta_pixel_id'                 => '',
			'meta_capi_token'               => '',
			'meta_test_event_code'          => '',
			'google_conversion_id'          => '',
			'google_conversion_label'       => '',
			'enable_meta_pixel'             => '1',
			'enable_google_tag'             => '1',
			'send_view_content'             => '1',
			'send_add_to_cart'              => '1',
			'send_initiate_checkout'        => '1',
			'send_purchase'                 => '1',
			'debug_log'                     => '0',
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::defaults() );
	}

	/**
	 * Get a single setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback value.
	 * @return mixed
	 */
	public static function get( string $key, $default = '' ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Whether a boolean setting is enabled.
	 *
	 * @param string $key Setting key.
	 * @return bool
	 */
	public static function is_enabled( string $key ): bool {
		return '1' === (string) self::get( $key, '0' );
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	public function menu(): void {
		add_options_page(
			__( 'Ads Tracking Settings', 'ads-tracking-toolkit' ),
			__( 'Ads Tracking', 'ads-tracking-toolkit' ),
			'manage_options',
			'ads-tracking-settings',
			array( $this, 'render' )
		);
	}

	public function register_settings(): void {
		register_setting(
			'att_settings_group',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * Sanitize submitted settings.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, string>
	 */
	public function sanitize( $input ): array {
		$input      = is_array( $input ) ? $input : array();
		$defaults   = self::defaults();
		$sanitized  = array();
		$checkboxes = array(
			'enable_meta_pixel',
			'enable_google_tag',
			'send_view_content',
			'send_add_to_cart',
			'send_initiate_checkout',
			'send_purchase',
			'debug_log',
		);
		$url_fields = array( 'event_server_url' );

		foreach ( $defaults as $key => $default ) {
			if ( in_array( $key, $checkboxes, true ) ) {
				$sanitized[ $key ] = ! empty( $input[ $key ] ) ? '1' : '0';
				continue;
			}
			$value = isset( $input[ $key ] ) ? $input[ $key ] : $default;
			if ( in_array( $key, $url_fields, true ) ) {
				$sanitized[ $key ] = esc_url_raw( trim( (string) $value ) );
			} else {
				$sanitized[ $key ] = sanitize_text_field( trim( (string) $value ) );
			}
		}

		return $sanitized;
	}

	/**
	 * Render the settings form.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = self::all();
		?>
		<div class="wrap att-settings">
			<h1><?php esc_html_e( 'Ads Tracking Settings', 'ads-tracking-toolkit' ); ?></h1>
			<p>
				<?php esc_html_e( 'Configure the event server endpoint and the browser-side Meta Pixel / Google tag.', 'ads-tracking-toolkit' ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=ads-tracking' ) ); ?>"><?php esc_html_e( 'View event log', 'ads-tracking-toolkit' ); ?></a>
			</p>

			<form method="post" action="options.php">
				<?php settings_fields( 'att_settings_group' ); ?>

				<h2 class="title"><?php esc_html_e( 'Event Server', 'ads-tracking-toolkit' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="att_event_server_url"><?php esc_html_e( 'Event server URL', 'ads-tracking-toolkit' ); ?></label></th>
						<td>
							<input type="url" class="regular-text" id="att_event_server_url" name="<?php echo esc_attr( self::OPTION ); ?>[event_server_url]" value="<?php echo esc_attr( $s['event_server_url'] ); ?>" placeholder="https://events.example.com" />
							<p class="description"><?php esc_html_e( 'Base URL of the FastAPI event server. The plugin posts to /events automatically.', 'ads-tracking-toolkit' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="att_event_server_secret"><?php esc_html_e( 'Shared secret', 'ads-tracking-toolkit' ); ?></label></th>
						<td>
							<input type="password" class="regular-text" id="att_event_server_secret" name="<?php echo esc_attr( self::OPTION ); ?>[event_server_secret]" value="<?php echo esc_attr( $s['event_server_secret'] ); ?>" autocomplete="off" />
							<p class="description"><?php esc_html_e( 'Must match EVENT_SERVER_SECRET on the event server. Also protects the WordPress REST endpoint.', 'ads-tracking-toolkit' ); ?></p>
						</td>
					</tr>
				</table>

				<h2 class="title"><?php esc_html_e( 'Meta Pixel + Conversions API', 'ads-tracking-toolkit' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="att_meta_pixel_id"><?php esc_html_e( 'Meta Pixel ID', 'ads-tracking-toolkit' ); ?></label></th>
						<td><input type="text" class="regular-text" id="att_meta_pixel_id" name="<?php echo esc_attr( self::OPTION ); ?>[meta_pixel_id]" value="<?php echo esc_attr( $s['meta_pixel_id'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="att_meta_capi_token"><?php esc_html_e( 'Conversions API access token', 'ads-tracking-toolkit' ); ?></label></th>
						<td><input type="password" class="regular-text" id="att_meta_capi_token" name="<?php echo esc_attr( self::OPTION ); ?>[meta_capi_token]" value="<?php echo esc_attr( $s['meta_capi_token'] ); ?>" autocomplete="off" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="att_meta_test_event_code"><?php esc_html_e( 'Test event code (optional)', 'ads-tracking-toolkit' ); ?></label></th>
						<td><input type="text" class="regular-text" id="att_meta_test_event_code" name="<?php echo esc_attr( self::OPTION ); ?>[meta_test_event_code]" value="<?php echo esc_attr( $s['meta_test_event_code'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Browser tracking', 'ads-tracking-toolkit' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[enable_meta_pixel]" value="1" <?php checked( '1', $s['enable_meta_pixel'] ); ?> /> <?php esc_html_e( 'Output Meta Pixel and fire browser events', 'ads-tracking-toolkit' ); ?></label>
						</td>
					</tr>
				</table>

				<h2 class="title"><?php esc_html_e( 'Google Ads Enhanced Conversions', 'ads-tracking-toolkit' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="att_google_conversion_id"><?php esc_html_e( 'Google conversion ID', 'ads-tracking-toolkit' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="att_google_conversion_id" name="<?php echo esc_attr( self::OPTION ); ?>[google_conversion_id]" value="<?php echo esc_attr( $s['google_conversion_id'] ); ?>" placeholder="AW-123456789" />
							<p class="description"><?php esc_html_e( 'Used for gtag.js on the frontend. Server-side API credentials are configured on the event server.', 'ads-tracking-toolkit' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="att_google_conversion_label"><?php esc_html_e( 'Google conversion label', 'ads-tracking-toolkit' ); ?></label></th>
						<td><input type="text" class="regular-text" id="att_google_conversion_label" name="<?php echo esc_attr( self::OPTION ); ?>[google_conversion_label]" value="<?php echo esc_attr( $s['google_conversion_label'] ); ?>" placeholder="AbC-D_efG-h12_34-567" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Browser tracking', 'ads-tracking-toolkit' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[enable_google_tag]" value="1" <?php checked( '1', $s['enable_google_tag'] ); ?> /> <?php esc_html_e( 'Output gtag.js and fire the purchase conversion', 'ads-tracking-toolkit' ); ?></label>
						</td>
					</tr>
				</table>

				<h2 class="title"><?php esc_html_e( 'WooCommerce Events', 'ads-tracking-toolkit' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					$events = array(
						'send_view_content'      => __( 'ViewContent — product page views', 'ads-tracking-toolkit' ),
						'send_add_to_cart'       => __( 'AddToCart — items added to the cart', 'ads-tracking-toolkit' ),
						'send_initiate_checkout' => __( 'InitiateCheckout — checkout started', 'ads-tracking-toolkit' ),
						'send_purchase'          => __( 'Purchase — paid / completed orders', 'ads-tracking-toolkit' ),
					);
					foreach ( $events as $key => $label ) :
						?>
						<tr>
							<th scope="row"><?php echo esc_html( $label ); ?></th>
							<td>
								<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( '1', $s[ $key ] ); ?> /> <?php esc_html_e( 'Enabled', 'ads-tracking-toolkit' ); ?></label>
							</td>
						</tr>
					<?php endforeach; ?>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
