<?php
defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce block editor support.
 */
class FluidCheckout_CheckoutBlock extends FluidCheckout {

	/**
	 * Placeholder prefix for deferred checkout markup.
	 */
	const CHECKOUT_MARKUP_PLACEHOLDER_PREFIX = 'fc-checkout-hold:';

	/**
	 * Hold cached values to improve performance.
	 */
	private $cached_values = array();

	/**
	 * Checkout markup to put back after the shortcodes in the content are processed, keyed by placeholder.
	 *
	 * @var array
	 */
	private $deferred_checkout_markup = array();

	/**
	 * Whether `maybe_set_is_checkout_page_or_fragment` is running, to avoid re-entering `woocommerce_is_checkout`.
	 *
	 * @var bool
	 */
	private static $is_resolving_checkout_page_or_fragment = false;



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
		// Conditionals
		add_filter( 'fc_is_checkout_page_or_fragment', array( $this, 'maybe_set_is_checkout_page_or_fragment' ), 10 );
		add_filter( 'woocommerce_is_checkout', array( $this, 'maybe_set_is_checkout_page_or_fragment' ), 10 );

		// Replace WooCommerce blocks
		// Needs to run right after the blocks are registered (priority 10).
		add_action( 'init', array( $this, 'maybe_replace_checkout_block' ), 11 );

		// Deferred checkout markup
		add_filter( 'the_content', array( $this, 'restore_deferred_checkout_markup' ), 12 ); // After `do_shortcode` (priority 11)
		add_filter( 'the_content', array( $this, 'restore_deferred_checkout_markup' ), PHP_INT_MAX ); // Fallback for markup added after priority 12
		add_filter( 'widget_block_content', array( $this, 'restore_deferred_checkout_markup' ), 12 ); // After `do_shortcode` (priority 11)
		add_filter( 'widget_block_content', array( $this, 'restore_deferred_checkout_markup' ), PHP_INT_MAX ); // Fallback for markup added after priority 12

		// Cart Redirect
		add_action( 'template_redirect', array( $this, 'maybe_redirect_empty_cart_checkout' ), 10 );
	}



	/**
	 * Undo hooks.
	 */
	public function undo_hooks() {
		// Conditionals
		remove_filter( 'fc_is_checkout_page_or_fragment', array( $this, 'maybe_set_is_checkout_page_or_fragment' ), 10 );
		remove_filter( 'woocommerce_is_checkout', array( $this, 'maybe_set_is_checkout_page_or_fragment' ), 10 );

		// Replace WooCommerce blocks
		// Needs to run right after the blocks are registered (priority 10).
		remove_action( 'init', array( $this, 'maybe_replace_checkout_block' ), 11 );

		// Intentionally keep the deferred checkout markup hooks.
		// Required since the checkout block stays replaced and still needs its markup restored.
	}



	/**
	 * Maybe redirect to the cart page when visiting the checkout with an empty cart.
	 */
	public function maybe_redirect_empty_cart_checkout() {
		global $wp;

		// When on the checkout with an empty cart, redirect to cart page.
		// Intentionally using `is_checkout()` as it then allows to use multiple checkout pages.
		if ( ( is_checkout() || is_page( wc_get_page_id( 'checkout' ) ) ) && wc_get_page_id( 'checkout' ) !== wc_get_page_id( 'cart' ) && WC()->cart->is_empty() && empty( $wp->query_vars['order-pay'] ) && ! isset( $wp->query_vars['order-received'] ) && ! is_customize_preview() && apply_filters( 'woocommerce_checkout_redirect_empty_cart', true ) ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}
	}



	/**
	 * Maybe set the current request as a checkout page or fragment when the checkout block is present.
	 */
	public function maybe_set_is_checkout_page_or_fragment( $is_checkout_page_or_fragment ) {
		global $wp;

		// Use query vars only. `is_checkout_pay_page()` and `is_order_received_page()` call `is_checkout()`, which re-applies this filter and causes infinite recursion.
		if ( ! empty( $wp->query_vars['order-received'] ) || ! empty( $wp->query_vars['order-pay'] ) ) {
			return $is_checkout_page_or_fragment;
		}

		// Bail if already resolving checkout context for this request.
		if ( self::$is_resolving_checkout_page_or_fragment ) {
			return $is_checkout_page_or_fragment;
		}

		self::$is_resolving_checkout_page_or_fragment = true;

		// Get values from cache
		$cache_handle = 'is_checkout_page';
		$return_value = $is_checkout_page_or_fragment;

		// Try to return value from cache
		if ( array_key_exists( $cache_handle, $this->cached_values ) ) {
			// Return value from cache
			$return_value = $this->cached_values[ $cache_handle ];
		}
		// Check whether page has the checkout block in the contents
		else if ( function_exists( 'has_block' ) && has_block( 'woocommerce/checkout' ) ) {
			$return_value = true;

			// Set cache
			// once detected a request to the checkout page.
			$this->cached_values[ $cache_handle ] = $return_value;
		}

		self::$is_resolving_checkout_page_or_fragment = false;

		return $return_value;
	}



	/**
	 * Replace checkout block.
	 */
	public function maybe_replace_checkout_block() {
		// Bail if block functions are not available.
		if ( ! function_exists( 'unregister_block_type' ) ) { return; }

		// Remove default checkout block.
		$block_name = 'woocommerce/checkout';

		// Maybe deregister block.
		if ( WP_Block_Type_Registry::get_instance()->is_registered( $block_name ) ) {
			unregister_block_type( $block_name );
		}

		// Register block replacement.
		register_block_type( self::$directory_path . 'build/woocommerce/checkout' );
	}



	/**
	 * Get the checkout markup for the replaced checkout block.
	 *
	 * Returns a placeholder while the content still has to pass through do_shortcode(), so text typed by customers is not run as shortcodes.
	 *
	 * @return  string
	 *
	 * @since   5.1.1
	 */
	public function get_checkout_block_markup() {
		// Get checkout markup
		$markup = do_shortcode( '[woocommerce_checkout]' );

		// Bail if shortcodes will not be processed again for this content
		if ( ! $this->is_shortcode_rescan_pending() ) { return $markup; }

		return $this->defer_checkout_markup( $markup );
	}

	/**
	 * Whether the content being rendered will still pass through do_shortcode().
	 *
	 * @return  boolean
	 *
	 * @since   5.1.1
	 */
	public function is_shortcode_rescan_pending() {
		return doing_filter( 'the_content' ) || doing_filter( 'widget_block_content' );
	}

	/**
	 * Store the checkout markup to be restored later, and get the placeholder for it.
	 *
	 * @param   string  $markup  Checkout markup.
	 * @return  string
	 *
	 * @since   5.1.1
	 */
	public function defer_checkout_markup( $markup ) {
		// Define placeholder
		$token = wp_generate_password( 16, false, false );
		$placeholder = '<!--' . self::CHECKOUT_MARKUP_PLACEHOLDER_PREFIX . $token . '-->';

		// Store the markup for the placeholder
		$this->deferred_checkout_markup[ $placeholder ] = $markup;

		return $placeholder;
	}

	/**
	 * Restore the deferred checkout markup into the content.
	 *
	 * @param   string  $content  Content with placeholders.
	 * @return  string
	 *
	 * @since   5.1.1
	 */
	public function restore_deferred_checkout_markup( $content ) {
		// Bail if the content is not text
		if ( ! is_string( $content ) ) { return $content; }

		// Iterate deferred checkout markup
		foreach ( $this->deferred_checkout_markup as $placeholder => $markup ) {
			// Skip placeholders that are not in this content
			if ( false === strpos( $content, $placeholder ) ) { continue; }

			// Filter images as WordPress does for the content at priority 12, which only had the placeholder
			$markup = wp_filter_content_tags( $markup );

			// Replace the placeholder with the checkout markup
			$content = str_replace( $placeholder, $markup, $content );
			unset( $this->deferred_checkout_markup[ $placeholder ] );
		}

		return $content;
	}

}

FluidCheckout_CheckoutBlock::instance();
