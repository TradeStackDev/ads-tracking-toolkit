<?php
/**
 * Event delivery log storage (custom database table).
 *
 * @package AdsTrackingToolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ATT_Log {

	public const DB_VERSION = '1.0.0';

	/**
	 * Full table name including the WordPress table prefix.
	 *
	 * @return string
	 */
	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'att_event_log';
	}

	/**
	 * Create / update the event log table. Hooked to plugin activation.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table           = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_name varchar(80) NOT NULL,
			event_id varchar(160) NOT NULL,
			order_id varchar(120) DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			meta_status varchar(20) NOT NULL DEFAULT 'pending',
			google_status varchar(20) NOT NULL DEFAULT 'pending',
			retry_count int(11) NOT NULL DEFAULT 0,
			error_message text DEFAULT NULL,
			payload longtext DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_id (event_id),
			KEY status (status),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql );
		update_option( 'att_db_version', self::DB_VERSION );
	}

	/**
	 * Insert a new log row. Returns the row ID (0 on failure / duplicate).
	 *
	 * @param array<string, mixed> $data Row data.
	 * @return int
	 */
	public static function insert( array $data ): int {
		global $wpdb;

		$now  = current_time( 'mysql', true );
		$row  = wp_parse_args(
			$data,
			array(
				'event_name'    => '',
				'event_id'      => '',
				'order_id'      => null,
				'status'        => 'pending',
				'meta_status'   => 'pending',
				'google_status' => 'pending',
				'retry_count'   => 0,
				'error_message' => null,
				'payload'       => null,
				'created_at'    => $now,
				'updated_at'    => $now,
			)
		);

		if ( is_array( $row['payload'] ) ) {
			$row['payload'] = wp_json_encode( $row['payload'] );
		}

		$formats = array(
			'%s',
			'%s',
			'%s',
			'%s',
			'%s',
			'%s',
			'%d',
			'%s',
			'%s',
			'%s',
			'%s',
		);

		$inserted = $wpdb->insert( self::table_name(), $row, $formats );
		return $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update a log row by event_id.
	 *
	 * @param string               $event_id Event identifier.
	 * @param array<string, mixed> $data     Columns to update.
	 */
	public static function update_by_event_id( string $event_id, array $data ): void {
		global $wpdb;
		if ( empty( $data ) ) {
			return;
		}
		$data['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( self::table_name(), $data, array( 'event_id' => $event_id ) );
	}

	/**
	 * Find a log row by event_id.
	 *
	 * @param string $event_id Event identifier.
	 * @return object|null
	 */
	public static function get_by_event_id( string $event_id ): ?object {
		global $wpdb;
		$table = self::table_name();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE event_id = %s LIMIT 1", $event_id ) );
		return $row ? $row : null;
	}

	/**
	 * Query log rows, newest first.
	 *
	 * @param int    $limit  Max rows.
	 * @param int    $offset Offset.
	 * @param string $status Optional status filter.
	 * @return array<int, object>
	 */
	public static function get_events( int $limit = 25, int $offset = 0, string $status = '' ): array {
		global $wpdb;
		$table = self::table_name();
		$limit = max( 1, min( 200, $limit ) );
		$offset = max( 0, $offset );

		if ( '' !== $status ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d",
					$status,
					$limit,
					$offset
				)
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d",
					$limit,
					$offset
				)
			);
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count log rows, optionally filtered by status.
	 *
	 * @param string $status Optional status filter.
	 * @return int
	 */
	public static function count_events( string $status = '' ): int {
		global $wpdb;
		$table = self::table_name();
		if ( '' !== $status ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", $status ) );
		}
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}
}
