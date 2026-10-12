<?php
/**
 * The Panelr discount-code box above the block cart / block checkout, where
 * WooCommerce's classic totals hooks never fire.
 *
 * @var array|null $coupon {code,label,discount}
 * @var bool       $invited
 * @var array      $bundles Panelr's bundle discounts on this cart: {name, label, discount}
 */
defined('ABSPATH') || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- this file is included inside wc_get_template(); its variables are local, not global
?>
<div class="panelr-coupon-box panelr-coupon-row">
	<span class="panelr-coupon-box__label"><?php esc_html_e('Discount code', 'panelr-for-woocommerce'); ?></span>
	<?php if ($coupon): ?>
		<span class="panelr-coupon-row__applied"><strong><?php echo esc_html(strtoupper($coupon['code'])); ?></strong> · <?php echo esc_html($coupon['label']); ?></span>
		<button type="button" class="button panelr-coupon-remove"><?php esc_html_e('Remove', 'panelr-for-woocommerce'); ?></button>
	<?php else: ?>
		<span class="panelr-coupon-row__form">
			<input type="text" class="input-text panelr-coupon-code" placeholder="<?php esc_attr_e('Code', 'panelr-for-woocommerce'); ?>" autocomplete="off">
			<button type="button" class="button panelr-coupon-apply"><?php esc_html_e('Apply', 'panelr-for-woocommerce'); ?></button>
		</span>
	<?php endif; ?>
	<span class="panelr-coupon-row__result" aria-live="polite"></span>
	<?php foreach ((array) ($bundles ?? []) as $b): if ((float) ($b['discount'] ?? 0) <= 0) continue; ?>
		<span class="panelr-coupon-box__bundle"><?php echo esc_html((string) ($b['row_name'] ?? $b['name'] ?? '')); ?> &minus;<?php echo wp_kses_post(wc_price((float) $b['discount'])); ?></span>
	<?php endforeach; ?>
	<?php if ($invited): ?>
		<span class="panelr-coupon-box__invited"><?php esc_html_e('Invited by a member — your invite code is on this order.', 'panelr-for-woocommerce'); ?></span>
	<?php endif; ?>
</div>
