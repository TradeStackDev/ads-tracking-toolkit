<?php
/**
 * HTTP client that sends events to the Python event server and records delivery status.
 *
 * @package AdsTrackingToolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ATT_Client {

	/**
	 * Singleton instance.
	 *
	 * @var ATT_Client|null
	 */
	private static ?ATT_Client $instance = null;

	/**
	 * Get the shared client.
	 *
	 * @return ATT_Client
	 */
	public static function instance(): ATT_Client {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Build the full events endpoint URL from the configured base URL.
	 *
	 * @return string
	 */
	public function endpoint(): string {
		$base = rtrim( (string) ATT_Settings::get( 'event_server_url' ), '/' );
		if ( '' === $base ) {
			return '';
		}
		if ( str_ends_with( $base, '/events' ) ) {
			return $base;
		}
		return $base . '/events';
	}

	/**
	 * Send an event payload to the event server and log the outcome locally.
	 *
	 * Payload keys: event_name, event_id, event_source_url, action_source,
	 * user_data (raw canonical fields), custom_data, test_event_code (optional).
	 *
	 * @param array<string, mixed> $payload Event payload.
	 * @param int                  $timeout HTTP timeout in seconds.
	 * @return array<string, mixed> Result summary.
	 */
	public function send_event( array $payload, int $timeout = 12 ): array {
		$event_name = isset( $payload['event_name'] ) ? sanitize_text_field( (string) $payload['event_name'] ) : '';
		$event_id   = isset( $payload['event_id'] ) ? sanitize_text_field( (string) $payload['event_id'] ) : '';
		$order_id   = '';

		if ( isset( $payload['order_id'] ) && '' !== (string) $payload['order_id'] ) {
			$order_id = sanitize_text_field( (string) $payload['order_id'] );
		} elseif ( isset( $payload['custom_data']['order_id'] ) ) {
			$order_id = sanitize_text_field( (string) $payload['custom_data']['order_id'] );
		}

		if ( '' === $event_name || '' === $event_id ) {
			return array(
				'success' => false,
				'status'  => 'failed',
				'error'   => 'event_name and event_id are required',
			);
		}

		$payload['event_name'] = $event_name;
		$payload['event_id']   = $event_id;
		if ( '' !== $order_id ) {
			$payload['order_id'] = $order_id;
		}
		if ( empty( $payload['action_source'] ) ) {
			$payload['action_source'] = 'website';
		}
		if ( empty( $payload['user_data'] ) || ! is_array( $payload['user_data'] ) ) {
			$payload['user_data'] = array();
		}
		if ( empty( $payload['custom_data'] ) || ! is_array( $payload['custom_data'] ) ) {
			$payload['custom_data'] = array();
		}

		$existing = ATT_Log::get_by_event_id( $event_id );
		if ( $existing ) {
			ATT_Log::update_by_event_id(
				$event_id,
				array(
					'event_name'    => $event_name,
					'order_id'      => '' !== $order_id ? $order_id : null,
					'status'        => 'pending',
					'meta_status'   => 'pending',
					'google_status' => 'pending',
					'error_message' => null,
					'payload'       => wp_json_encode( $payload ),
				)
			);
		} else {
			ATT_Log::insert(
				array(
					'event_name' => $event_name,
					'event_id'   => $event_id,
					'order_id'   => '' !== $order_id ? $order_id : null,
					'status'     => 'pending',
					'payload'    => $payload,
				)
			);
		}

		$endpoint = $this->endpoint();
		if ( '' === $endpoint ) {
			$result = array(
				'success' => false,
				'status'  => 'failed',
				'error'   => 'Event server URL is not configured',
			);
			$this->record_result( $event_id, $result );
			return $result;
		}

		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		);
		$secret  = (string) ATT_Settings::get( 'event_server_secret' );
		if ( '' !== $secret ) {
			$headers['X-ATT-Secret'] = $secret;
		}

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout'     => max( 1, $timeout ),
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => wp_json_encode( $payload ),
				'data_format' => 'body',
			)
		);

		if ( is_wp_error( $response ) ) {
			$result = array(
				'success' => false,
				'status'  => 'failed',
				'error'   => 'Event server request failed: ' . $response->get_error_message(),
			);
			$this->record_result( $event_id, $result );
			return $result;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 || ! is_array( $body ) ) {
			$message = is_array( $body ) && isset( $body['detail'] ) ? (string) $body['detail'] : wp_remote_retrieve_response_message( $response );
			$result  = array(
				'success'    => false,
				'status'     => 'failed',
				'http_code'  => $code,
				'error'      => sprintf( 'Event server returned HTTP %d: %s', $code, $message ),
				'response'   => is_array( $body ) ? $body : array(),
			);
			$this->record_result( $event_id, $result );
			return $result;
		}

		$status        = isset( $body['status'] ) ? sanitize_text_field( (string) $body['status'] ) : 'pending';
		$meta_status   = isset( $body['meta_status'] ) ? sanitize_text_field( (string) $body['meta_status'] ) : 'pending';
		$google_status = isset( $body['google_status'] ) ? sanitize_text_field( (string) $body['google_status'] ) : 'pending';
		$retry_count   = isset( $body['retry_count'] ) ? (int) $body['retry_count'] : 0;
		$error_message = isset( $body['error_message'] ) ? (string) $body['error_message'] : null;

		$result = array(
			'success'       => in_array( $status, array( 'delivered', 'partial' ), true ),
			'status'        => $status,
			'meta_status'   => $meta_status,
			'google_status' => $google_status,
			'retry_count'   => $retry_count,
			'error'         => $error_message,
			'response'      => $body,
		);

		$this->record_result( $event_id, $result );
		return $result;
	}

	/**
	 * Persist a delivery result on the local log row.
	 *
	 * @param string               $event_id Event identifier.
	 * @param array<string, mixed> $result   Result summary.
	 */
	private function record_result( string $event_id, array $result ): void {
		$status        = isset( $result['status'] ) ? sanitize_text_field( (string) $result['status'] ) : 'failed';
		$meta_status   = isset( $result['meta_status'] ) ? sanitize_text_field( (string) $result['meta_status'] ) : ( 'delivered' === $status ? 'delivered' : 'failed' );
		$google_status = isset( $result['google_status'] ) ? sanitize_text_field( (string) $result['google_status'] ) : ( 'delivered' === $status ? 'delivered' : 'failed' );
		$retry_count   = isset( $result['retry_count'] ) ? (int) $result['retry_count'] : 0;
		$error_message = isset( $result['error'] ) && '' !== (string) $result['error'] ? sanitize_textarea_field( (string) $result['error'] ) : null;

		ATT_Log::update_by_event_id(
			$event_id,
			array(
				'status'        => $status,
				'meta_status'   => $meta_status,
				'google_status' => $google_status,
				'retry_count'   => $retry_count,
				'error_message' => $error_message,
			)
		);

		if ( ATT_Settings::is_enabled( 'debug_log' ) ) {
			error_log( sprintf( '[ads-tracking-toolkit] event=%s status=%s error=%s', $event_id, $status, (string) $error_message ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
