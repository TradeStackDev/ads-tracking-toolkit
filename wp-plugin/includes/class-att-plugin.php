<?php
/**
 * Main plugin bootstrap: wires settings, REST, frontend, admin and WooCommerce.
 *
 * @package AdsTrackingToolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ATT_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var ATT_Plugin|null
	 */
	private static ?ATT_Plugin $instance = null;

	/**
	 * Whether init() has already run.
	 *
	 * @var bool
	 */
	private bool $initialized = false;

	/**
	 * Settings module.
	 *
	 * @var ATT_Settings|null
	 */
	private ?ATT_Settings $settings = null;

	/**
	 * REST module.
	 *
	 * @var ATT_REST|null
	 */
	private ?ATT_REST $rest = null;

	/**
	 * WooCommerce module (null when WooCommerce is not active).
	 *
	 * @var ATT_WooCommerce|null
	 */
	private ?ATT_WooCommerce $woocommerce = null;

	/**
	 * Frontend module.
	 *
	 * @var ATT_Frontend|null
	 */
	private ?ATT_Frontend $frontend = null;

	/**
	 * Admin log module.
	 *
	 * @var ATT_Admin_Log|null
	 */
	private ?ATT_Admin_Log $admin_log = null;

	/**
	 * Get the shared plugin instance.
	 *
	 * @return ATT_Plugin
	 */
	public static function instance(): ATT_Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Boot the plugin modules.
	 */
	public function init(): void {
		if ( $this->initialized ) {
			return;
		}
		$this->initialized = true;

		$this->maybe_upgrade();

		$this->settings = new ATT_Settings();
		$this->settings->register();

		$this->rest = new ATT_REST();
		$this->rest->register();

		$this->admin_log = new ATT_Admin_Log();
		$this->admin_log->register();

		$this->frontend = new ATT_Frontend();
		$this->frontend->register();

		if ( class_exists( 'WooCommerce' ) ) {
			$this->woocommerce = new ATT_WooCommerce();
			$this->woocommerce->register();
		}
	}

	/**
	 * Create / update the event log table when the stored DB version is outdated
	 * (covers plugin updates where the activation hook does not run).
	 */
	private function maybe_upgrade(): void {
		if ( get_option( 'att_db_version' ) !== ATT_Log::DB_VERSION ) {
			ATT_Log::install();
		}
	}

	/**
	 * Settings module accessor.
	 *
	 * @return ATT_Settings|null
	 */
	public function settings(): ?ATT_Settings {
		return $this->settings;
	}

	/**
	 * REST module accessor.
	 *
	 * @return ATT_REST|null
	 */
	public function rest(): ?ATT_REST {
		return $this->rest;
	}

	/**
	 * WooCommerce module accessor.
	 *
	 * @return ATT_WooCommerce|null
	 */
	public function woocommerce(): ?ATT_WooCommerce {
		return $this->woocommerce;
	}

	/**
	 * Frontend module accessor.
	 *
	 * @return ATT_Frontend|null
	 */
	public function frontend(): ?ATT_Frontend {
		return $this->frontend;
	}

	/**
	 * Admin log module accessor.
	 *
	 * @return ATT_Admin_Log|null
	 */
	public function admin_log(): ?ATT_Admin_Log {
		return $this->admin_log;
	}
}
