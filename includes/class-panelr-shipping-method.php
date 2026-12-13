<?php
defined('ABSPATH') || exit;

/**
 * The one shipping rate for the products Panelr ships: what Panelr's quote
 * says shipping costs. It has no settings of its own; the prices are set in
 * Panelr. Loaded only when WooCommerce loads its shipping methods.
 */
class Panelr_Shipping_Method extends WC_Shipping_Method
{
	public function __construct($instance_id = 0)
	{
		$this->id                 = Panelr_Shipping::METHOD_ID;
		$this->instance_id        = 0;
		$this->method_title       = __('Panelr shipping', 'panelr-for-woocommerce');
		$this->method_description = __('What Panelr charges to ship the products it sells. The prices are set in Panelr.', 'panelr-for-woocommerce');
		$this->title              = __('Shipping', 'panelr-for-woocommerce');
		$this->enabled            = 'yes';
		$this->supports           = [];
	}

	public function is_available($package)
	{
		return !empty($package['panelr_shipping']);
	}

	public function calculate_shipping($package = [])
	{
		$ship = $package['panelr_shipping'] ?? null;
		// No figure until Panelr knows where it is going, and none for a country the store does not ship to.
		if (!is_array($ship) || empty($ship['known']) || !empty($ship['blocked'])) return;
		$free = !empty($ship['free']) || (float) $ship['amount'] <= 0;
		$this->add_rate([
			'id'      => $this->id,
			'label'   => $free ? __('Free', 'panelr-for-woocommerce') : __('Shipping', 'panelr-for-woocommerce'),
			'cost'    => $free ? 0 : (float) $ship['amount'],
			'taxes'   => false,
			'package' => $package,
		]);
	}
}
