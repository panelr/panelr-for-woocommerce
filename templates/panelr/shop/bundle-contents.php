<?php
/**
 * What is in a bundle, on its page and on its card: one short line each.
 * Override: woocommerce/panelr/shop/bundle-contents.php
 *
 * @var array $lines each {name, service}; service is '' for something that ships
 */
defined('ABSPATH') || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- this file is included inside wc_get_template(); its variables are local, not global
?>
<ul class="panelr-bundle-items">
	<?php foreach ($lines as $line): ?>
		<li class="panelr-bundle-items__item"><?php echo esc_html($line['name']); ?><?php if ($line['service'] !== ''): ?> <span class="panelr-bundle-items__service"><?php echo esc_html($line['service']); ?></span><?php endif; ?></li>
	<?php endforeach; ?>
</ul>
