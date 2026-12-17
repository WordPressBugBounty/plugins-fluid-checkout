<?php
defined( 'ABSPATH' ) || exit;

/**
 * Admin dashboard actions for add-ons.
 */
class FluidCheckout_AdminDashboardActions extends FluidCheckout {

	/**
	 * __construct function.
	 */
	public function __construct() {
		$this->hooks();
	}



	/**
	 * Initialize hooks.
	 */
	public function hooks() {
		add_action( 'wp_ajax_fc_activate_plugin', array( $this, 'ajax_activate_plugin' ), 10 );
	}



	/**
	 * Whether the current user can run dashboard add-on actions.
	 */
	public function current_user_can_manage_addons() {
		return current_user_can( 'manage_woocommerce' ) || current_user_can( 'install_plugins' );
	}



	/**
	 * Verify an AJAX dashboard action request.
	 *
	 * @param string $nonce_action Nonce action name.
	 */
	public function verify_ajax_request( $nonce_action ) {
		if ( ! $this->current_user_can_manage_addons() ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'fluid-checkout' ) ), 403 );
		}

		check_ajax_referer( $nonce_action, 'nonce' );
	}



	/**
	 * Get the plugin files that can be activated from the dashboard.
	 */
	public function get_activatable_plugin_files() {
		$plugin_files = array(
			'fluid-checkout-pro/fluid-checkout-pro.php',
			'fc-google-address-autocomplete/fc-google-address-autocomplete.php',
		);

		/**
		 * Filters the plugin files that can be activated from the dashboard.
		 *
		 * @since 5.1.1
		 *
		 * @param array $plugin_files Plugin basenames, such as `fluid-checkout-pro/fluid-checkout-pro.php`.
		 */
		return (array) apply_filters( 'fc_activatable_plugin_files', $plugin_files );
	}



	/**
	 * AJAX: activate a locally installed plugin.
	 */
	public function ajax_activate_plugin() {
		$this->verify_ajax_request( 'fc-activate-plugin' );

		$plugin = sanitize_text_field( wp_unslash( $_POST['plugin'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		// Bail if plugin file is missing
		if ( empty( $plugin ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing plugin.', 'fluid-checkout' ) ) );
		}

		// Bail if the user cannot activate this plugin
		if ( ! current_user_can( 'activate_plugin', $plugin ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to activate plugins.', 'fluid-checkout' ) ), 403 );
		}

		// Bail if the plugin is not in the list of plugins that can be activated from the dashboard
		if ( ! in_array( $plugin, $this->get_activatable_plugin_files(), true ) ) {
			wp_send_json_error( array( 'message' => __( 'This plugin cannot be activated from the dashboard.', 'fluid-checkout' ) ), 403 );
		}

		$result = activate_plugin( $plugin );

		// Bail if activation failed
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message' => __( 'Plugin activated.', 'fluid-checkout' ),
				'reload'  => true,
			)
		);
	}

}

FluidCheckout_AdminDashboardActions::instance();
