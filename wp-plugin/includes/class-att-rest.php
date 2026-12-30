<?php
/**
 * REST API endpoint that accepts browser-side events and forwards them to the event server.
 *
 * Route: POST /wp-json/ads-tracking/v1/event
 * Auth:  X-ATT-Secret header (shared secret) OR X-WP-Nonce / _wpnonce (action `att_event`).
 *
 * @package AdsTrackingToolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ATT_REST {

	public const REST_NAMESPACE = 'ads-tracking/v1';

	/**
	 * Register the REST route.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the `/event` endpoint.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/event',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_event' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);
	}

	/**
	 * Allow requests carrying the shared secret or a valid `att_event` nonce.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool
	 */
	public function check_permission( WP_REST_Request $request ): bool {
		$secret = (string) ATT_Settings::get( 'event_server_secret' );
		if ( '' !== $secret ) {
			$provided = (string) $request->get_header( 'x-att-secret' );
			if ( '' !== $provided && hash_equals( $secret, $provided ) ) {
				return true;
			}
		}

		$nonce = (string) $request->get_header( 'x-wp-nonce' );
		if ( '' === $nonce ) {
			$nonce = (string) $request->get_param( '_wpnonce' );
		}

		return (bool) wp_verify_nonce( $nonce, 'att_event' );
	}

	/**
	 * Sanitize and forward a browser event.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function handle_event( WP_REST_Request $request ): WP_REST_Response {
		$payload = $this->build_payload( $request );

		if ( '' === $payload['event_name'] || '' === $payload['event_id'] ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'error'   => 'event_name and event_id are required',
				),
				400
			);
		}

		$result = ATT_Client::instance()->send_event( $payload );

		$success = ! empty( $result['success'] );
		$body    = array(
			'success'       => $success,
			'event_id'      => $payload['event_id'],
			'status'        => isset( $result['status'] ) ? (string) $result['status'] : 'failed',
			'meta_status'   => isset( $result['meta_status'] ) ? (string) $result['meta_status'] : 'skipped',
			'google_status' => isset( $result['google_status'] ) ? (string) $result['google_status'] : 'skipped',
			'error'         => isset( $result['error'] ) ? $result['error'] : null,
		);

		return new WP_REST_Response( $body, $success ? 200 : 502 );
	}

	/**
	 * Build a canonical event payload from the REST request.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return array<string, mixed>
	 */
	private function build_payload( WP_REST_Request $request ): array {
		$event_name = sanitize_text_field( (string) $request->get_param( 'event_name' ) );
		$event_id   = sanitize_text_field( (string) $request->get_param( 'event_id' ) );
		$order_id   = sanitize_text_field( (string) $request->get_param( 'order_id' ) );

		$user_data_in = $request->get_param( 'user_data' );
		$user_data_in = is_array( $user_data_in ) ? $user_data_in : array();

		$allowed_user_fields = array(
			'email',
			'phone',
			'first_name',
			'last_name',
			'city',
			'state',
			'zip',
			'country',
			'external_id',
			'fbp',
			'fbc',
			'fb_login_id',
			'gclid',
			'wbraid',
			'gbraid',
		);

		$user_data = array();
		foreach ( $allowed_user_fields as $field ) {
			if ( isset( $user_data_in[ $field ] ) && '' !== (string) $user_data_in[ $field ] ) {
				$user_data[ $field ] = sanitize_text_field( (string) $user_data_in[ $field ] );
			}
		}

		// Never trust client-supplied network metadata; always use the server's view.
		$user_data['client_ip_address'] = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		$user_data['client_user_agent'] = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		$custom_in = $request->get_param( 'custom_data' );
		$custom_in = is_array( $custom_in ) ? $custom_in : array();
		$custom    = $this->sanitize_custom_data( $custom_in, $order_id );

		$payload = array(
			'event_name'       => $event_name,
			'event_id'         => $event_id,
			'event_source_url' => esc_url_raw( (string) $request->get_param( 'event_source_url' ) ),
			'action_source'    => 'website',
			'user_data'        => $user_data,
			'custom_data'      => $custom,
		);

		if ( '' !== $order_id ) {
			$payload['order_id'] = $order_id;
		}

		$event_time = $request->get_param( 'event_time' );
		if ( null !== $event_time && '' !== $event_time ) {
			$payload['event_time'] = absint( $event_time );
		}

		$test_code = (string) ATT_Settings::get( 'meta_test_event_code' );
		if ( '' !== $test_code ) {
			$payload['test_event_code'] = $test_code;
		}

		return $payload;
	}

	/**
	 * Sanitize the custom_data object.
	 *
	 * @param array<string, mixed> $custom_in Raw custom data.
	 * @param string               $order_id  Order ID supplied at the top level.
	 * @return array<string, mixed>
	 */
	private function sanitize_custom_data( array $custom_in, string $order_id ): array {
		$custom = array(
			'currency' => strtoupper( sanitize_text_field( (string) ( $custom_in['currency'] ?? 'USD' ) ) ),
		);

		if ( isset( $custom_in['value'] ) && '' !== $custom_in['value'] ) {
			$custom['value'] = (float) $custom_in['value'];
		}

		$resolved_order_id = '' !== $order_id ? $order_id : sanitize_text_field( (string) ( $custom_in['order_id'] ?? '' ) );
		if ( '' !== $resolved_order_id ) {
			$custom['order_id'] = $resolved_order_id;
		}

		$contents = array();
		$raw_contents = isset( $custom_in['contents'] ) && is_array( $custom_in['contents'] ) ? $custom_in['contents'] : array();
		foreach ( $raw_contents as $item ) {
			if ( ! is_array( $item ) || empty( $item['id'] ) ) {
				continue;
			}
			$entry = array(
				'id'       => sanitize_text_field( (string) $item['id'] ),
				'quantity' => max( 1, isset( $item['quantity'] ) ? (int) $item['quantity'] : 1 ),
			);
			if ( isset( $item['item_price'] ) && '' !== $item['item_price'] ) {
				$entry['item_price'] = (float) $item['item_price'];
			}
			if ( ! empty( $item['title'] ) ) {
				$entry['title'] = sanitize_text_field( (string) $item['title'] );
			}
			$contents[] = $entry;
		}
		if ( ! empty( $contents ) ) {
			$custom['contents'] = $contents;
		}

		$content_ids = array();
		if ( isset( $custom_in['content_ids'] ) && is_array( $custom_in['content_ids'] ) ) {
			foreach ( $custom_in['content_ids'] as $content_id ) {
				$clean = sanitize_text_field( (string) $content_id );
				if ( '' !== $clean ) {
					$content_ids[] = $clean;
				}
			}
		} elseif ( ! empty( $contents ) ) {
			$content_ids = array_column( $contents, 'id' );
		}
		if ( ! empty( $content_ids ) ) {
			$custom['content_ids'] = $content_ids;
		}

		foreach ( array( 'content_type', 'content_name' ) as $text_field ) {
			if ( ! empty( $custom_in[ $text_field ] ) ) {
				$custom[ $text_field ] = sanitize_text_field( (string) $custom_in[ $text_field ] );
			}
		}

		if ( isset( $custom_in['num_items'] ) && '' !== $custom_in['num_items'] ) {
			$custom['num_items'] = max( 0, (int) $custom_in['num_items'] );
		} elseif ( ! empty( $contents ) ) {
			$custom['num_items'] = array_sum( array_column( $contents, 'quantity' ) );
		}

		return $custom;
	}
}
