<?php
/**
 * Admin dashboard and event log screen.
 *
 * @package AdsTrackingToolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ATT_Admin_Log {

	/**
	 * Register admin hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Add the top-level "Ads Tracking" menu and the "Event Log" submenu.
	 */
	public function menu(): void {
		add_menu_page(
			__( 'Ads Tracking', 'ads-tracking-toolkit' ),
			__( 'Ads Tracking', 'ads-tracking-toolkit' ),
			'manage_options',
			'ads-tracking',
			array( $this, 'render_dashboard' ),
			'dashicons-chart-line',
			58
		);

		add_submenu_page(
			'ads-tracking',
			__( 'Event Log', 'ads-tracking-toolkit' ),
			__( 'Event Log', 'ads-tracking-toolkit' ),
			'manage_options',
			'ads-tracking-log',
			array( $this, 'render_log' )
		);
	}

	/**
	 * Enqueue admin styles on plugin screens.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue( $hook ): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $page, array( 'ads-tracking', 'ads-tracking-log', 'ads-tracking-settings' ), true ) ) {
			return;
		}
		wp_enqueue_style( 'att-admin', ATT_PLUGIN_URL . 'assets/css/admin.css', array(), ATT_VERSION );
	}

	/**
	 * Render a coloured status badge.
	 *
	 * @param string $status Status slug.
	 * @return string HTML.
	 */
	private function badge( string $status ): string {
		$labels = array(
			'delivered' => __( 'Delivered', 'ads-tracking-toolkit' ),
			'partial'   => __( 'Partial', 'ads-tracking-toolkit' ),
			'failed'    => __( 'Failed', 'ads-tracking-toolkit' ),
			'pending'   => __( 'Pending', 'ads-tracking-toolkit' ),
			'skipped'   => __( 'Skipped', 'ads-tracking-toolkit' ),
		);
		$status = strtolower( $status );
		$label  = isset( $labels[ $status ] ) ? $labels[ $status ] : ucfirst( $status );
		$class  = preg_replace( '/[^a-z]/', '', $status );
		return '<span class="att-badge att-badge-' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Render the dashboard screen.
	 */
	public function render_dashboard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$counts = array(
			'total'     => ATT_Log::count_events(),
			'delivered' => ATT_Log::count_events( 'delivered' ),
			'partial'   => ATT_Log::count_events( 'partial' ),
			'failed'    => ATT_Log::count_events( 'failed' ),
			'pending'   => ATT_Log::count_events( 'pending' ),
		);
		$recent = ATT_Log::get_events( 10, 0 );
		?>
		<div class="wrap att-admin">
			<h1><?php esc_html_e( 'Ads Tracking', 'ads-tracking-toolkit' ); ?></h1>
			<p>
				<?php esc_html_e( 'Server-side conversion tracking for Meta Conversions API and Google Ads Enhanced Conversions.', 'ads-tracking-toolkit' ); ?>
			</p>

			<div class="att-stats">
				<div class="att-stat">
					<span class="att-stat-value"><?php echo esc_html( number_format_i18n( $counts['total'] ) ); ?></span>
					<span class="att-stat-label"><?php esc_html_e( 'Total events', 'ads-tracking-toolkit' ); ?></span>
				</div>
				<div class="att-stat att-stat-delivered">
					<span class="att-stat-value"><?php echo esc_html( number_format_i18n( $counts['delivered'] ) ); ?></span>
					<span class="att-stat-label"><?php esc_html_e( 'Delivered', 'ads-tracking-toolkit' ); ?></span>
				</div>
				<div class="att-stat att-stat-partial">
					<span class="att-stat-value"><?php echo esc_html( number_format_i18n( $counts['partial'] ) ); ?></span>
					<span class="att-stat-label"><?php esc_html_e( 'Partial', 'ads-tracking-toolkit' ); ?></span>
				</div>
				<div class="att-stat att-stat-failed">
					<span class="att-stat-value"><?php echo esc_html( number_format_i18n( $counts['failed'] ) ); ?></span>
					<span class="att-stat-label"><?php esc_html_e( 'Failed', 'ads-tracking-toolkit' ); ?></span>
				</div>
				<div class="att-stat att-stat-pending">
					<span class="att-stat-value"><?php echo esc_html( number_format_i18n( $counts['pending'] ) ); ?></span>
					<span class="att-stat-label"><?php esc_html_e( 'Pending', 'ads-tracking-toolkit' ); ?></span>
				</div>
			</div>

			<p class="att-actions">
				<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=ads-tracking-log' ) ); ?>"><?php esc_html_e( 'View event log', 'ads-tracking-toolkit' ); ?></a>
				<a class="button" href="<?php echo esc_url( admin_url( 'options-general.php?page=ads-tracking-settings' ) ); ?>"><?php esc_html_e( 'Settings', 'ads-tracking-toolkit' ); ?></a>
			</p>

			<h2><?php esc_html_e( 'Recent events', 'ads-tracking-toolkit' ); ?></h2>
			<?php if ( empty( $recent ) ) : ?>
				<p class="att-empty"><?php esc_html_e( 'No events recorded yet.', 'ads-tracking-toolkit' ); ?></p>
			<?php else : ?>
				<table class="widefat striped att-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Event', 'ads-tracking-toolkit' ); ?></th>
							<th><?php esc_html_e( 'Order ID', 'ads-tracking-toolkit' ); ?></th>
							<th><?php esc_html_e( 'Status', 'ads-tracking-toolkit' ); ?></th>
							<th><?php esc_html_e( 'Meta', 'ads-tracking-toolkit' ); ?></th>
							<th><?php esc_html_e( 'Google', 'ads-tracking-toolkit' ); ?></th>
							<th><?php esc_html_e( 'Timestamp (UTC)', 'ads-tracking-toolkit' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $recent as $event ) : ?>
							<tr>
								<td><strong><?php echo esc_html( (string) $event->event_name ); ?></strong></td>
								<td><?php echo esc_html( (string) ( $event->order_id ? $event->order_id : '—' ) ); ?></td>
								<td><?php echo $this->badge( (string) $event->status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
								<td><?php echo $this->badge( (string) $event->meta_status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
								<td><?php echo $this->badge( (string) $event->google_status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
								<td><?php echo esc_html( (string) $event->created_at ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the Event Log screen with filters and pagination.
	 */
	public function render_log(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$allowed_status = array( '', 'delivered', 'partial', 'failed', 'pending' );
		$status         = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( (string) $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $status, $allowed_status, true ) ) {
			$status = '';
		}
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page = 25;
		$total    = ATT_Log::count_events( $status );
		$pages    = (int) ceil( $total / $per_page );
		$events   = ATT_Log::get_events( $per_page, ( $paged - 1 ) * $per_page, $status );

		$tabs = array(
			''          => __( 'All', 'ads-tracking-toolkit' ),
			'delivered' => __( 'Delivered', 'ads-tracking-toolkit' ),
			'partial'   => __( 'Partial', 'ads-tracking-toolkit' ),
			'failed'    => __( 'Failed', 'ads-tracking-toolkit' ),
			'pending'   => __( 'Pending', 'ads-tracking-toolkit' ),
		);
		?>
		<div class="wrap att-admin">
			<h1><?php esc_html_e( 'Event Log', 'ads-tracking-toolkit' ); ?></h1>

			<ul class="subsubsub att-tabs">
				<?php
				$tab_index = 0;
				foreach ( $tabs as $tab_status => $tab_label ) :
					$tab_url = admin_url( 'admin.php?page=ads-tracking-log' . ( '' !== $tab_status ? '&status=' . rawurlencode( $tab_status ) : '' ) );
					$count   = ATT_Log::count_events( $tab_status );
					?>
					<li>
						<a href="<?php echo esc_url( $tab_url ); ?>" class="<?php echo $status === $tab_status ? 'current' : ''; ?>">
							<?php echo esc_html( $tab_label ); ?> <span class="count">(<?php echo esc_html( number_format_i18n( $count ) ); ?>)</span>
						</a>
						<?php echo ( $tab_index < count( $tabs ) - 1 ) ? ' |' : ''; ?>
					</li>
					<?php
					$tab_index++;
				endforeach;
				?>
			</ul>

			<table class="widefat striped att-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Event / Event ID', 'ads-tracking-toolkit' ); ?></th>
						<th><?php esc_html_e( 'Order ID', 'ads-tracking-toolkit' ); ?></th>
						<th><?php esc_html_e( 'Status', 'ads-tracking-toolkit' ); ?></th>
						<th><?php esc_html_e( 'Meta Status', 'ads-tracking-toolkit' ); ?></th>
						<th><?php esc_html_e( 'Google Status', 'ads-tracking-toolkit' ); ?></th>
						<th><?php esc_html_e( 'Timestamp (UTC)', 'ads-tracking-toolkit' ); ?></th>
						<th><?php esc_html_e( 'Retry Count', 'ads-tracking-toolkit' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $events ) ) : ?>
						<tr>
							<td colspan="7" class="att-empty"><?php esc_html_e( 'No events found.', 'ads-tracking-toolkit' ); ?></td>
						</tr>
					<?php else : ?>
						<?php foreach ( $events as $event ) : ?>
							<tr>
								<td>
									<strong><?php echo esc_html( (string) $event->event_name ); ?></strong><br />
									<code class="att-event-id"><?php echo esc_html( (string) $event->event_id ); ?></code>
									<?php if ( ! empty( $event->error_message ) ) : ?>
										<div class="att-error" title="<?php echo esc_attr( (string) $event->error_message ); ?>"><?php echo esc_html( (string) $event->error_message ); ?></div>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( (string) ( $event->order_id ? $event->order_id : '—' ) ); ?></td>
								<td><?php echo $this->badge( (string) $event->status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
								<td><?php echo $this->badge( (string) $event->meta_status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
								<td><?php echo $this->badge( (string) $event->google_status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
								<td><?php echo esc_html( (string) $event->created_at ); ?></td>
								<td><?php echo esc_html( (string) (int) $event->retry_count ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<?php if ( $pages > 1 ) : ?>
				<div class="tablenav">
					<div class="tablenav-pages">
						<?php
						$page_args = array(
							'page'  => 'ads-tracking-log',
							'paged' => '%#%',
						);
						if ( '' !== $status ) {
							$page_args['status'] = $status;
						}
						$links = paginate_links(
							array(
								'base'      => add_query_arg( $page_args, admin_url( 'admin.php' ) ),
								'format'    => '',
								'current'   => max( 1, $paged ),
								'total'     => $pages,
								'prev_text' => '&laquo;',
								'next_text' => '&raquo;',
								'type'      => 'plain',
							)
						);
						if ( $links ) {
							echo wp_kses_post( $links );
						}
						?>
					</div>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}
}
