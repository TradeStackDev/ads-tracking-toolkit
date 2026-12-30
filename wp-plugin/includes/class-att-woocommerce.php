<?php
/**
 * WooCommerce event hooks: ViewContent, AddToCart, InitiateCheckout and Purchase.
 *
 * All WooCommerce events are sent server-side to the Python event server. The
 * Purchase event uses the deterministic event_id `purchase_{order_number}` so
 * the browser pixel fired on the thank-you page deduplicates against it.
 *
 * @package AdsTrackingToolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ATT_WooCommerce {

	/**
	 * Register WooCommerce hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_before_single_product', array( $this, 'on_view_content' ) );
		add_action( 'woocommerce_add_to_cart', array( $this, 'on_add_to_cart' ), 10, 6 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_initiate_checkout' ), 10, 3 );
		add_action( 'woocommerce_payment_complete', array( $this, 'on_purchase' ) );
		add_action( 'woocommerce_order_status_processing', array( $this, 'on_purchase' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_purchase' ) );
	}

	/**
	 * Deterministic ViewContent event ID shared with the browser pixel.
	 *
	 * @param int $product_id Product ID.
	 * @return string
	 */
	public static function view_content_event_id( int $product_id ): string {
		return 'view_content_' . $product_id . '_' . self::session_key();
	}

	/**
	 * Deterministic Purchase event ID shared with the browser pixel.
	 *
	 * @param WC_Order $order Order object.
	 * @return string
	 */
	public static function purchase_event_id( WC_Order $order ): string {
		return 'purchase_' . $order->get_order_number();
	}

	/**
	 * Short per-visitor key derived from the WooCommerce session customer ID.
	 *
	 * @return string
	 */
	public static function session_key(): string {
		if ( function_exists( 'WC' ) && isset( WC()->session ) && is_object( WC()->session ) && method_exists( WC()->session, 'get_customer_id' ) ) {
			$customer_id = WC()->session->get_customer_id();
			if ( $customer_id ) {
				return substr( md5( (string) $customer_id ), 0, 12 );
			}
		}
		if ( is_user_logged_in() ) {
			return 'u' . get_current_user_id();
		}
		return 'anon';
	}

	/**
	 * Build the canonical user_data block for the current visitor.
	 *
	 * @return array<string, string>
	 */
	public function current_user_data(): array {
		$data = array();
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			if ( $user && $user->ID ) {
				$data['email']       = (string) $user->user_email;
				$data['first_name']  = (string) get_user_meta( $user->ID, 'billing_first_name', true );
				$data['last_name']   = (string) get_user_meta( $user->ID, 'billing_last_name', true );
				$data['external_id'] = (string) $user->ID;
				if ( '' === $data['first_name'] ) {
					$data['first_name'] = (string) $user->first_name;
				}
				if ( '' === $data['last_name'] ) {
					$data['last_name'] = (string) $user->last_name;
				}
			}
		}

		$data = array_filter(
			$data,
			static function ( $value ) {
				return '' !== (string) $value;
			}
		);

		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( '' !== $ip ) {
			$data['client_ip_address'] = $ip;
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' !== $ua ) {
			$data['client_user_agent'] = $ua;
		}

		return $data;
	}

	/**
	 * Build the canonical user_data block from a WooCommerce order.
	 *
	 * @param WC_Order $order Order object.
	 * @return array<string, string>
	 */
	public function user_data_from_order( WC_Order $order ): array {
		$data = array(
			'email'      => (string) $order->get_billing_email(),
			'phone'      => (string) $order->get_billing_phone(),
			'first_name' => (string) $order->get_billing_first_name(),
			'last_name'  => (string) $order->get_billing_last_name(),
			'city'       => (string) $order->get_billing_city(),
			'state'      => (string) $order->get_billing_state(),
			'zip'        => (string) $order->get_billing_postcode(),
			'country'    => (string) $order->get_billing_country(),
		);

		if ( $order->get_customer_id() ) {
			$data['external_id'] = (string) $order->get_customer_id();
		}

		$data = array_filter(
			$data,
			static function ( $value ) {
				return '' !== (string) $value;
			}
		);

		$ip = (string) $order->get_customer_ip_address();
		if ( '' !== $ip ) {
			$data['client_ip_address'] = $ip;
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' !== $ua ) {
			$data['client_user_agent'] = $ua;
		}

		return $data;
	}

	/**
	 * Build custom_data for a single product.
	 *
	 * @param WC_Product $product  Product object.
	 * @param int        $quantity Quantity.
	 * @return array<string, mixed>
	 */
	public function product_custom_data( WC_Product $product, int $quantity = 1 ): array {
		$quantity = max( 1, $quantity );
		$price    = (float) $product->get_price();
		$content  = array(
			'id'         => (string) $product->get_id(),
			'quantity'   => $quantity,
			'item_price' => $price,
			'title'      => $product->get_name(),
		);

		return array(
			'currency'     => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD',
			'value'        => $price * $quantity,
			'contents'     => array( $content ),
			'content_ids'  => array( (string) $product->get_id() ),
			'content_type' => 'product',
			'content_name' => $product->get_name(),
			'num_items'    => $quantity,
		);
	}

	/**
	 * Build custom_data from all items in an order.
	 *
	 * @param WC_Order $order Order object.
	 * @return array<string, mixed>
	 */
	public function order_custom_data( WC_Order $order ): array {
		$contents    = array();
		$content_ids = array();
		$num_items   = 0;

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$quantity  = max( 1, (int) $item->get_quantity() );
			$line_total = (float) $item->get_total();
			$product_id = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
			$item_id    = (string) $product_id;

			$contents[] = array(
				'id'         => $item_id,
				'quantity'   => $quantity,
				'item_price' => $quantity > 0 ? $line_total / $quantity : $line_total,
				'title'      => $item->get_name(),
			);
			$content_ids[] = $item_id;
			$num_items    += $quantity;
		}

		return array(
			'currency'     => (string) $order->get_currency(),
			'value'        => (float) $order->get_total(),
			'order_id'     => (string) $order->get_order_number(),
			'contents'     => $contents,
			'content_ids'  => $content_ids,
			'content_type' => 'product',
			'num_items'    => $num_items,
		);
	}

	/**
	 * Send ViewContent when a single product page is rendered.
	 */
	public function on_view_content(): void {
		if ( ! ATT_Settings::is_enabled( 'send_view_content' ) ) {
			return;
		}

		global $product;
		if ( ! $product instanceof WC_Product ) {
			$product = wc_get_product( get_the_ID() );
		}
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$payload = array(
			'event_name'       => 'ViewContent',
			'event_id'         => self::view_content_event_id( $product->get_id() ),
			'event_source_url' => (string) get_permalink( $product->get_id() ),
			'action_source'    => 'website',
			'user_data'        => $this->current_user_data(),
			'custom_data'      => $this->product_custom_data( $product, 1 ),
		);

		$this->send_event( $payload, 4 );
	}

	/**
	 * Send AddToCart when an item is added to the cart.
	 *
	 * @param string $cart_item_key  Cart item key.
	 * @param int    $product_id     Product ID.
	 * @param int    $quantity       Quantity added.
	 * @param int    $variation_id   Variation ID (if any).
	 * @param array  $variation      Variation attributes.
	 * @param array  $cart_item_data Extra cart item data.
	 */
	public function on_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id = 0, $variation = array(), $cart_item_data = array() ): void {
		if ( ! ATT_Settings::is_enabled( 'send_add_to_cart' ) ) {
			return;
		}

		$target_id = $variation_id ? (int) $variation_id : (int) $product_id;
		$product   = wc_get_product( $target_id );
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$event_id = 'add_to_cart_' . sanitize_key( (string) $cart_item_key );
		if ( '' === sanitize_key( (string) $cart_item_key ) ) {
			$event_id = 'add_to_cart_' . $target_id . '_' . time();
		}

		$payload = array(
			'event_name'       => 'AddToCart',
			'event_id'         => $event_id,
			'event_source_url' => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ),
			'action_source'    => 'website',
			'user_data'        => $this->current_user_data(),
			'custom_data'      => $this->product_custom_data( $product, max( 1, (int) $quantity ) ),
		);

		$this->send_event( $payload, 4 );
	}

	/**
	 * Send InitiateCheckout when an order is created at checkout.
	 *
	 * @param int      $order_id    Order ID.
	 * @param array    $posted_data Posted checkout fields.
	 * @param WC_Order $order       Order object (provided by WC 3.0+).
	 */
	public function on_initiate_checkout( $order_id, $posted_data = array(), $order = null ): void {
		if ( ! ATT_Settings::is_enabled( 'send_initiate_checkout' ) ) {
			return;
		}

		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$payload = array(
			'event_name'       => 'InitiateCheckout',
			'event_id'         => 'initiate_checkout_' . $order->get_order_number(),
			'event_source_url' => function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/checkout/' ),
			'action_source'    => 'website',
			'order_id'         => (string) $order->get_order_number(),
			'user_data'        => $this->user_data_from_order( $order ),
			'custom_data'      => $this->order_custom_data( $order ),
		);

		$this->send_event( $payload, 4 );
	}

	/**
	 * Send Purchase once per order (guarded by `_att_purchase_tracked` order meta).
	 *
	 * Hooked to payment_complete, processing and completed because different
	 * gateways transition orders in different orders.
	 *
	 * @param int $order_id Order ID.
	 */
	public function on_purchase( $order_id ): void {
		if ( ! ATT_Settings::is_enabled( 'send_purchase' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( 'yes' === (string) $order->get_meta( '_att_purchase_tracked' ) ) {
			return;
		}

		// Persist the guard before the remote call so concurrent hooks cannot double-send.
		$order->update_meta_data( '_att_purchase_tracked', 'yes' );
		$order->save_meta_data();

		$payload = array(
			'event_name'       => 'Purchase',
			'event_id'         => self::purchase_event_id( $order ),
			'event_source_url' => (string) $order->get_checkout_order_received_url(),
			'action_source'    => 'website',
			'order_id'         => (string) $order->get_order_number(),
			'user_data'        => $this->user_data_from_order( $order ),
			'custom_data'      => $this->order_custom_data( $order ),
		);

		$this->send_event( $payload, 12 );
	}

	/**
	 * Send an event and swallow unexpected errors so tracking never breaks the storefront.
	 *
	 * @param array<string, mixed> $payload Event payload.
	 * @param int                  $timeout HTTP timeout.
	 */
	private function send_event( array $payload, int $timeout ): void {
		try {
			ATT_Client::instance()->send_event( $payload, $timeout );
		} catch ( \Throwable $e ) {
			if ( ATT_Settings::is_enabled( 'debug_log' ) ) {
				error_log( '[ads-tracking-toolkit] ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}
}
