<?php
/**
 * Browser-side integration: Meta Pixel base code, gtag.js, and the thin frontend
 * script that fires ViewContent / Purchase with event IDs matching the server.
 *
 * @package AdsTrackingToolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ATT_Frontend {

	/**
	 * Register frontend hooks.
	 */
	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_head', array( $this, 'output_pixel_base' ), 5 );
		add_action( 'wp_head', array( $this, 'output_gtag_base' ), 6 );
	}

	/**
	 * Enqueue the thin browser script and localize configuration.
	 */
	public function enqueue_assets(): void {
		$pixel_enabled  = ATT_Settings::is_enabled( 'enable_meta_pixel' ) && '' !== trim( (string) ATT_Settings::get( 'meta_pixel_id' ) );
		$google_enabled = ATT_Settings::is_enabled( 'enable_google_tag' ) && '' !== trim( (string) ATT_Settings::get( 'google_conversion_id' ) );
		$page           = $this->get_page_data();

		if ( ! $pixel_enabled && ! $google_enabled && null === $page ) {
			return;
		}

		wp_enqueue_script(
			'att-frontend',
			ATT_PLUGIN_URL . 'assets/js/frontend.js',
			array(),
			ATT_VERSION,
			true
		);

		wp_localize_script(
			'att-frontend',
			'ATT_CONFIG',
			array(
				'restUrl'                => esc_url_raw( rest_url( ATT_REST::REST_NAMESPACE . '/event' ) ),
				'nonce'                  => wp_create_nonce( 'att_event' ),
				'metaPixelId'            => $pixel_enabled ? trim( (string) ATT_Settings::get( 'meta_pixel_id' ) ) : '',
				'enableMetaPixel'        => $pixel_enabled,
				'googleConversionId'     => $google_enabled ? trim( (string) ATT_Settings::get( 'google_conversion_id' ) ) : '',
				'googleConversionLabel'  => trim( (string) ATT_Settings::get( 'google_conversion_label' ) ),
				'enableGoogleTag'        => $google_enabled,
				'debug'                  => ATT_Settings::is_enabled( 'debug_log' ),
				'page'                   => $page,
			)
		);
	}

	/**
	 * Build page-specific tracking data (ViewContent on product pages, Purchase on
	 * the order-received page). Returns null when the current page has no event.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_page_data(): ?array {
		if ( ! function_exists( 'is_product' ) ) {
			return null;
		}

		$woo = new ATT_WooCommerce();

		if ( is_product() && ATT_Settings::is_enabled( 'send_view_content' ) ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product instanceof WC_Product ) {
				return array(
					'type'       => 'view_content',
					'eventName'  => 'ViewContent',
					'eventId'    => ATT_WooCommerce::view_content_event_id( $product->get_id() ),
					'userData'   => $woo->current_user_data(),
					'customData' => $woo->product_custom_data( $product, 1 ),
				);
			}
		}

		if ( is_checkout() && is_wc_endpoint_url( 'order-received' ) && ATT_Settings::is_enabled( 'send_purchase' ) ) {
			$order_id = absint( get_query_var( 'order-received' ) );
			if ( $order_id > 0 ) {
				$order = wc_get_order( $order_id );
				if ( $order instanceof WC_Order && in_array( $order->get_status(), array( 'processing', 'completed', 'on-hold' ), true ) ) {
					return array(
						'type'       => 'purchase',
						'eventName'  => 'Purchase',
						'eventId'    => ATT_WooCommerce::purchase_event_id( $order ),
						'orderId'    => (string) $order->get_order_number(),
						'userData'   => $woo->user_data_from_order( $order ),
						'customData' => $woo->order_custom_data( $order ),
					);
				}
			}
		}

		return null;
	}

	/**
	 * Output the Meta Pixel base code in <head>.
	 */
	public function output_pixel_base(): void {
		if ( is_admin() || is_feed() ) {
			return;
		}
		if ( ! ATT_Settings::is_enabled( 'enable_meta_pixel' ) ) {
			return;
		}
		$pixel_id = trim( (string) ATT_Settings::get( 'meta_pixel_id' ) );
		if ( '' === $pixel_id ) {
			return;
		}
		?>
<!-- Meta Pixel Code (Ads Tracking Toolkit) -->
<script>
!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;
n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;
t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,
document,'script','https://connect.facebook.net/en_US/fbevents.js');
fbq('init', <?php echo wp_json_encode( $pixel_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>);
fbq('track', 'PageView');
</script>
<noscript><img height="1" width="1" style="display:none" src="https://www.facebook.com/tr?id=<?php echo esc_attr( rawurlencode( $pixel_id ) ); ?>&amp;ev=PageView&amp;noscript=1" alt="" /></noscript>
<!-- End Meta Pixel Code -->
		<?php
	}

	/**
	 * Output the Google tag (gtag.js) base code in <head>.
	 */
	public function output_gtag_base(): void {
		if ( is_admin() || is_feed() ) {
			return;
		}
		if ( ! ATT_Settings::is_enabled( 'enable_google_tag' ) ) {
			return;
		}
		$conversion_id = trim( (string) ATT_Settings::get( 'google_conversion_id' ) );
		if ( '' === $conversion_id ) {
			return;
		}
		$src = 'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode( $conversion_id );
		?>
<!-- Google tag (gtag.js) — Ads Tracking Toolkit -->
<script async src="<?php echo esc_url( $src ); ?>"></script>
<script>
window.dataLayer = window.dataLayer || [];
function gtag(){dataLayer.push(arguments);}
gtag('js', new Date());
gtag('config', <?php echo wp_json_encode( $conversion_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>);
</script>
		<?php
	}
}
