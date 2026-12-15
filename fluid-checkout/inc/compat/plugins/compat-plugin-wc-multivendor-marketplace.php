<?php
defined( 'ABSPATH' ) || exit;

/**
 * Compatibility with plugin: WCFM - WooCommerce Multivendor Marketplace (by WC Lovers).
 */
class FluidCheckout_WCFMMultiVendorMarketplace extends FluidCheckout {

	/**
	 * Field keys of the delivery location fields added by WCFM.
	 *
	 * @var array
	 */
	private $delivery_location_field_keys = array(
		'wcfmmp_user_location',
		'wcfmmp_user_location_lat',
		'wcfmmp_user_location_lng',
	);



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
		// Late hooks
		add_action( 'init', array( $this, 'late_hooks' ), 100 );

		// Register assets
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_replace_plugin_scripts' ), 5 );

		// Delivery location fields
		add_filter( 'woocommerce_checkout_fields', array( $this, 'maybe_move_delivery_location_fields' ), 100 );
		add_filter( 'woocommerce_checkout_fields', array( $this, 'maybe_set_delivery_location_field_optional' ), 110 ); // Run after moving the fields
		add_filter( 'woocommerce_form_field_args', array( $this, 'maybe_change_delivery_location_field_args' ), 10, 2 );
		add_filter( 'fc_hide_optional_fields_skip_list', array( $this, 'add_optional_fields_skip_fields' ), 10 );
		add_action( 'fc_checkout_after_step_shipping_fields_inside', array( $this, 'maybe_output_delivery_location_fields' ), 40 );

		// Shipping address substep review text
		add_filter( 'fc_substep_text_display_value_wcfmmp_user_location', '__return_empty_string', 10 );
		add_filter( 'fc_substep_text_display_value_wcfmmp_user_location_lat', '__return_empty_string', 10 );
		add_filter( 'fc_substep_text_display_value_wcfmmp_user_location_lng', '__return_empty_string', 10 );
		add_filter( 'fc_substep_shipping_address_text_lines', array( $this, 'add_substep_text_lines_shipping_address' ), 10 );

		// Shipping address substep state
		add_filter( 'fc_is_substep_complete_shipping_address', array( $this, 'maybe_set_substep_incomplete_shipping_address' ), 10 );

		// Checkout validation
		add_filter( 'fc_no_validation_icon_field_keys', array( $this, 'add_no_validation_icon_field_keys' ), 10 );
		add_action( 'woocommerce_checkout_process', array( $this, 'maybe_validate_delivery_location' ), 10 );
	}

	/**
	 * Add or remove late hooks.
	 */
	public function late_hooks() {
		$this->delivery_location_map_hooks();
	}

	/**
	 * Add or remove delivery location map hooks.
	 */
	public function delivery_location_map_hooks() {
		global $WCFMmp;

		// Bail if class object is not available
		if ( ! isset( $WCFMmp->frontend ) ) { return; }

		// Move the map to the shipping address substep, after the delivery location fields
		remove_action( 'woocommerce_after_checkout_billing_form', array( $WCFMmp->frontend, 'wcfmmp_checkout_user_location_map' ), 50 );
		add_action( 'fc_checkout_after_step_shipping_fields_inside', array( $this, 'maybe_output_delivery_location_map' ), 50 );
	}



	/**
	 * Maybe replace plugin scripts with modified version.
	 */
	public function maybe_replace_plugin_scripts() {
		// Bail if not at checkout
		if ( ! FluidCheckout_Steps::instance()->is_checkout_page_or_fragment() ) { return; }

		// Checkout location script
		wp_register_script( 'wcfmmp_checkout_location_js', FluidCheckout_Enqueue::instance()->get_script_url( 'js/compat/plugins/wc-multivendor-marketplace/wcfmmp-script-checkout-location' ), array( 'jquery' ), NULL, array( 'in_footer' => true, 'strategy' => 'defer' ) );

		// Add the map settings to this script, as WCFM adds them to the Google Maps script which might be removed when it is already loaded by another feature
		wp_localize_script( 'wcfmmp_checkout_location_js', 'wcfm_maps', array( 'lib' => $this->get_map_library(), 'map_type' => apply_filters( 'wcfm_google_map_type', 'roadmap' ) ) );
	}

	/**
	 * Get the map library used by WCFM, which falls back to Leaflet when the Google Maps API key is missing.
	 */
	public function get_map_library() {
		// Get WCFM marketplace options
		$options = get_option( 'wcfm_marketplace_options', array() );

		// Bail if Google Maps API key is missing
		if ( ! is_array( $options ) || empty( $options[ 'wcfm_google_map_api' ] ) ) { return 'leaflet'; }

		// Use Google Maps when no map library was chosen
		return empty( $options[ 'wcfm_map_lib' ] ) || 'google' === $options[ 'wcfm_map_lib' ] ? 'google' : 'leaflet';
	}



	/**
	 * Maybe move the delivery location fields from the billing to the shipping section.
	 *
	 * @param   array  $fields  Checkout fields.
	 */
	public function maybe_move_delivery_location_fields( $fields ) {
		// Iterate delivery location field keys
		foreach ( $this->delivery_location_field_keys as $field_key ) {
			// Skip if field is not available
			if ( ! isset( $fields[ 'billing' ][ $field_key ] ) ) { continue; }

			// Move the field to the shipping section
			$fields[ 'shipping' ][ $field_key ] = $fields[ 'billing' ][ $field_key ];
			unset( $fields[ 'billing' ][ $field_key ] );
		}

		// Maybe display the location field after all other shipping fields, next to the map
		if ( isset( $fields[ 'shipping' ][ 'wcfmmp_user_location' ] ) ) {
			$fields[ 'shipping' ][ 'wcfmmp_user_location' ][ 'priority' ] = 999;
		}

		return $fields;
	}

	/**
	 * Maybe set the delivery location field as optional when local pickup is selected.
	 *
	 * @param   array  $fields  Checkout fields.
	 */
	public function maybe_set_delivery_location_field_optional( $fields ) {
		// Bail if delivery location field is not available
		if ( ! isset( $fields[ 'shipping' ][ 'wcfmmp_user_location' ] ) ) { return $fields; }

		// Save whether the field is required for delivery, as the shipping method can still change after the fields are loaded
		$fields[ 'shipping' ][ 'wcfmmp_user_location' ][ 'fc_required_for_delivery' ] = ! empty( $fields[ 'shipping' ][ 'wcfmmp_user_location' ][ 'required' ] );

		// Maybe set field as optional
		if ( $this->is_local_pickup_selected() ) {
			$fields[ 'shipping' ][ 'wcfmmp_user_location' ][ 'required' ] = false;
		}

		return $fields;
	}

	/**
	 * Maybe change the delivery location field arguments to use the shipping method selected when the field is displayed.
	 *
	 * @param   array   $args  Field arguments.
	 * @param   string  $key   Field key.
	 */
	public function maybe_change_delivery_location_field_args( $args, $key ) {
		// Bail if not the delivery location field
		if ( 'wcfmmp_user_location' !== $key ) { return $args; }

		// Set whether the field is required
		$args[ 'required' ] = $this->is_delivery_location_required();

		// Maybe hide the field when local pickup is selected
		if ( $this->is_local_pickup_selected() ) {
			$args[ 'class' ][] = 'fc-hidden';
		}

		return $args;
	}

	/**
	 * Add the delivery location fields to the list of optional fields that are always displayed without the "Add" link.
	 *
	 * @param   array  $skip_field_keys  Field keys to skip.
	 */
	public function add_optional_fields_skip_fields( $skip_field_keys ) {
		return array_merge( $skip_field_keys, $this->delivery_location_field_keys );
	}

	/**
	 * Maybe output the delivery location fields when the shipping address is not needed.
	 * The shipping fields are not displayed in this case, for example when the store only ships to the billing address.
	 */
	public function maybe_output_delivery_location_fields() {
		// Bail if shipping address is needed, as the fields are already displayed with the shipping fields
		if ( WC()->cart->needs_shipping_address() ) { return; }

		// Get shipping fields
		$fields = WC()->checkout()->get_checkout_fields( 'shipping' );

		// Iterate delivery location field keys
		foreach ( $this->delivery_location_field_keys as $field_key ) {
			// Skip if field is not available
			if ( ! isset( $fields[ $field_key ] ) ) { continue; }

			// Output the field
			woocommerce_form_field( $field_key, $fields[ $field_key ], WC()->checkout()->get_value( $field_key ) );
		}
	}

	/**
	 * Maybe output the delivery location map from WCFM, unless local pickup is selected.
	 */
	public function maybe_output_delivery_location_map() {
		global $WCFMmp;

		// Bail if local pickup is selected
		if ( $this->is_local_pickup_selected() ) { return; }

		// Output the map
		$WCFMmp->frontend->wcfmmp_checkout_user_location_map( WC()->checkout() );
	}



	/**
	 * Add delivery location lines to the shipping address substep review text.
	 *
	 * @param   array  $review_text_lines  The list of lines to show in the substep review text.
	 */
	public function add_substep_text_lines_shipping_address( $review_text_lines = array() ) {
		// Bail if not an array
		if ( ! is_array( $review_text_lines ) ) { return $review_text_lines; }

		// Get delivery location values
		$location = WC()->checkout()->get_value( 'wcfmmp_user_location' );
		$lat = WC()->checkout()->get_value( 'wcfmmp_user_location_lat' );
		$lng = WC()->checkout()->get_value( 'wcfmmp_user_location_lng' );

		// Bail if delivery location is empty
		if ( empty( $location ) ) { return $review_text_lines; }

		// Intentionally use the text domain from the WCFM plugin
		$review_text_lines[] = '<strong>' . __( 'Delivery Location', 'wc-multivendor-marketplace' ) . '</strong>';
		$review_text_lines[] = $location;

		// Maybe add coordinates on a single line
		if ( ! empty( $lat ) && ! empty( $lng ) ) {
			$review_text_lines[] = $lat . ' ' . $lng;
		}

		return $review_text_lines;
	}



	/**
	 * Maybe set the shipping address substep as incomplete when the delivery location is required and missing.
	 *
	 * @param   bool  $is_substep_complete  Whether the substep is complete or not.
	 */
	public function maybe_set_substep_incomplete_shipping_address( $is_substep_complete ) {
		// Bail if substep is already incomplete
		if ( ! $is_substep_complete ) { return $is_substep_complete; }

		// Bail if delivery location is not required
		if ( ! $this->is_delivery_location_required() ) { return $is_substep_complete; }

		// Maybe set substep as incomplete
		if ( ! $this->is_delivery_location_set() ) {
			$is_substep_complete = false;
		}

		return $is_substep_complete;
	}



	/**
	 * Add the delivery location field to the list of fields without the validation icon, as it overlaps the locate icon from WCFM.
	 *
	 * @param   array  $field_keys  Field keys without the validation icon.
	 */
	public function add_no_validation_icon_field_keys( $field_keys ) {
		$field_keys[] = 'wcfmmp_user_location';

		return $field_keys;
	}

	/**
	 * Maybe validate the delivery location when placing the order.
	 */
	public function maybe_validate_delivery_location() {
		// Bail if delivery location is not required
		if ( ! $this->is_delivery_location_required() ) { return; }

		// Bail if delivery location is set
		if ( $this->is_delivery_location_set() ) { return; }

		// Get location value
		$location = FluidCheckout_Steps::instance()->get_checkout_field_value_from_session_or_posted_data( 'wcfmmp_user_location' );

		// Bail if WooCommerce already shows the required field error, which it skips when the shipping address is not needed
		if ( empty( $location ) && WC()->cart->needs_shipping_address() ) { return; }

		// Add error notice
		wc_add_notice( __( 'Please select a delivery location on the map.', 'fluid-checkout' ), 'error' );
	}



	/**
	 * Whether the delivery location is required, which is not the case when local pickup is selected.
	 */
	public function is_delivery_location_required() {
		// Get shipping fields
		$fields = WC()->checkout()->get_checkout_fields( 'shipping' );

		// Bail if field is not required for delivery
		if ( empty( $fields[ 'wcfmmp_user_location' ][ 'fc_required_for_delivery' ] ) ) { return false; }

		return ! $this->is_local_pickup_selected();
	}

	/**
	 * Whether the delivery location and its coordinates are set.
	 */
	public function is_delivery_location_set() {
		// Iterate delivery location field keys
		foreach ( $this->delivery_location_field_keys as $field_key ) {
			// Return `false` when any of the values is missing
			if ( empty( FluidCheckout_Steps::instance()->get_checkout_field_value_from_session_or_posted_data( $field_key ) ) ) { return false; }
		}

		return true;
	}

	/**
	 * Whether local pickup is selected for all shipping packages.
	 */
	public function is_local_pickup_selected() {
		// Bail if session is not available
		if ( ! WC()->session ) { return false; }

		// Get chosen shipping methods
		$chosen_methods = array_filter( (array) WC()->session->get( 'chosen_shipping_methods', array() ) );

		// Maybe use only the current shipping packages, as the session can keep the methods of removed packages
		$packages = WC()->shipping()->get_packages();
		if ( ! empty( $packages ) ) {
			$chosen_methods = array_intersect_key( $chosen_methods, $packages );
		}

		// Bail if no shipping method is chosen
		if ( empty( $chosen_methods ) ) { return false; }

		// Iterate chosen shipping methods
		foreach ( $chosen_methods as $method_id ) {
			// Return `false` when a package does not use local pickup
			if ( 0 !== strpos( $method_id, 'local_pickup' ) ) { return false; }
		}

		return true;
	}

}

FluidCheckout_WCFMMultiVendorMarketplace::instance();
