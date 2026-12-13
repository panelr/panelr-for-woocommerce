<?php
defined('ABSPATH') || exit;

/**
 * Shipping for what Panelr sells: Panelr prices it, WooCommerce shows it as
 * one shipping line.
 *
 * The products Panelr ships travel in a package of their own whose only
 * rate is the figure from Panelr's quote (or from the order, when Panelr
 * handed one over). The store's own shipping zones and rates are not offered
 * for that package; anything else in the cart keeps them. Where Panelr says
 * the store ships is where such a cart can be sent.
 *
 * None of this is switched on until a sync has listed a product or a bundle.
 */
class Panelr_Shipping
{
	const METHOD_ID = 'panelr_shipping';

	public static function init(): void
	{
		add_action('woocommerce_shipping_init',               [__CLASS__, 'load_method']);
		add_filter('woocommerce_shipping_methods',            [__CLASS__, 'register_method']);
		add_filter('woocommerce_cart_shipping_packages',      [__CLASS__, 'packages'], 20);
		add_filter('woocommerce_package_rates',               [__CLASS__, 'only_ours'], 100, 2);
		add_filter('woocommerce_countries_shipping_countries', [__CLASS__, 'shipping_countries'], 20);
		add_filter('woocommerce_no_shipping_available_html',      [__CLASS__, 'not_shipped_there']);
		add_filter('woocommerce_cart_no_shipping_available_html', [__CLASS__, 'not_shipped_there']);
		add_filter('woocommerce_shipping_may_be_available_html',  [__CLASS__, 'not_shipped_there']);
	}

	/**
	 * Where the cart and the checkout would say "no shipping options": the
	 * plain reason, when it is that Panelr does not ship to that country.
	 * The form stays open, so the customer can choose another one.
	 */
	public static function not_shipped_there($html)
	{
		if (!self::cart_ready() || !Panelr_Shop::cart_ships() || Panelr_Handoff::current()) return $html;
		return empty(self::figures()['blocked']) ? $html : esc_html(Panelr_Shop::not_shipped_there());
	}

	public static function load_method(): void
	{
		if (Panelr_Shop::has_any()) {
			require_once PANELR_PLUGIN_DIR . 'includes/class-panelr-shipping-method.php';
		}
	}

	public static function register_method($methods)
	{
		if (!Panelr_Shop::has_any() || !class_exists('WC_Shipping_Method')) return $methods;
		// The first product may have been listed after WooCommerce loaded its shipping methods.
		if (!class_exists('Panelr_Shipping_Method')) self::load_method();
		$methods[self::METHOD_ID] = 'Panelr_Shipping_Method';
		return $methods;
	}

	/** True once the cart can be read on this request. */
	private static function cart_ready(): bool
	{
		return Panelr_Shop::has_any() && did_action('woocommerce_cart_loaded_from_session') && WC()->cart;
	}

	/**
	 * What Panelr ships goes in a package of its own, carrying the figures it
	 * is charged by. Anything else that needs shipping stays in a package the
	 * store's own rates apply to.
	 */
	public static function packages($packages)
	{
		if (!is_array($packages) || !self::cart_ready()) return $packages;
		$out = [];
		foreach ($packages as $package) {
			$ours = [];
			$rest = [];
			foreach ((array) ($package['contents'] ?? []) as $key => $item) {
				if (Panelr_Shop::item_ships($item)) $ours[$key] = $item; else $rest[$key] = $item;
			}
			if (!$ours) {
				$out[] = $package;
				continue;
			}
			$mine                    = $package;
			$mine['contents']        = $ours;
			$mine['contents_cost']   = array_sum(wp_list_pluck($ours, 'line_total'));
			$mine['panelr_shipping'] = self::figures();
			$out[] = $mine;
			if ($rest) {
				$theirs                  = $package;
				$theirs['contents']      = $rest;
				$theirs['contents_cost'] = array_sum(wp_list_pluck($rest, 'line_total'));
				$out[] = $theirs;
			}
		}
		return $out;
	}

	/**
	 * What shipping costs, from Panelr.
	 * @return array{amount:float,free:bool,known:bool,blocked:bool}
	 */
	public static function figures(): array
	{
		$handoff = Panelr_Handoff::current();
		if ($handoff) {
			$amount = (float) ($handoff['shipping_amount'] ?? 0);
			return ['amount' => $amount, 'free' => $amount <= 0, 'known' => true, 'blocked' => false];
		}
		$quote = Panelr_Cart::quote();
		$ship  = is_array($quote) && empty($quote['unsupported']) ? (array) ($quote['shipping'] ?? []) : [];
		return [
			'amount'  => round((float) ($ship['amount'] ?? 0), 2),
			'free'    => !empty($ship['free']),
			'known'   => !empty($ship['known']),
			'blocked' => !empty($ship['blocked']),
		];
	}

	/** The package Panelr ships is offered Panelr's rate and no other. */
	public static function only_ours($rates, $package)
	{
		if (!is_array($rates)) return $rates;
		if (!empty($package['panelr_shipping'])) {
			return array_intersect_key($rates, [self::METHOD_ID => true]);
		}
		unset($rates[self::METHOD_ID]);
		return $rates;
	}

	/** With something Panelr ships in the cart, only the countries Panelr ships to can be chosen. */
	public static function shipping_countries($countries)
	{
		if (!is_array($countries) || (is_admin() && !wp_doing_ajax()) || !self::cart_ready() || !Panelr_Shop::cart_ships()) return $countries;
		// An order handed over by Panelr already has its address.
		if (Panelr_Handoff::current()) return $countries;
		$all = WC()->countries->get_countries();
		$out = [];
		foreach (Panelr_Shop::ships_to() as $code => $name) {
			if (isset($all[$code])) $out[$code] = $all[$code];
		}
		return $out ?: $countries;
	}
}
