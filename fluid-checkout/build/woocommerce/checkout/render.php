<?php
/**
 * Render the replaced WooCommerce checkout block.
 */

defined( 'ABSPATH' ) || exit;
?>

<div <?php echo wp_kses_data( get_block_wrapper_attributes() ); ?>>
	<?php
	// Output the shortcode-based form, or a placeholder when shortcodes are still to be processed for the content.
	echo FluidCheckout_CheckoutBlock::instance()->get_checkout_block_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	?>
</div>
