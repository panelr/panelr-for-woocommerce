<?php
defined('ABSPATH') || exit;

/**
 * Cart lines that mean something to Panelr: their intent, the line they
 * renew, the service they are on, whether credits pay for them. Also the
 * Panelr coupon, the invite code on the cart, and the payment method's fee
 * or discount as WooCommerce fees — so what WooCommerce charges is what
 * Panelr expects.
 */
class Panelr_Cart
{
	const COUPON_KEY = 'panelr_coupon';
	const QUOTE_KEY  = 'panelr_quote';

	/** The quote for the cart as it is now; null when Panelr could not be asked. Set by quote(). */
	private static ?array $quote_now = null;
	private static bool $quote_failed = false;
	/** Panelr's own sentence when it refused to price a cart with a product or a bundle in it. */
	private static string $quote_refusal = '';
	/** The cart state Panelr could not price on this request, so it is asked once and not on every total. */
	private static string $quote_missed = '';

	public static function init(): void
	{
		add_filter('woocommerce_add_cart_item_data',                [__CLASS__, 'add_cart_item_data'], 10, 3);
		add_filter('woocommerce_get_item_data',                     [__CLASS__, 'display_cart_item_data'], 10, 2);
		add_action('woocommerce_checkout_create_order_line_item',   [__CLASS__, 'save_order_item_meta'], 10, 4);
		add_filter('woocommerce_order_item_get_formatted_meta_data', [__CLASS__, 'hide_panelr_meta_from_display'], 10, 2);
		add_filter('woocommerce_order_item_name',                   [__CLASS__, 'append_panelr_order_context'], 10, 2);
		add_action('woocommerce_check_cart_items',                  [__CLASS__, 'validate_cart']);
		add_action('woocommerce_before_calculate_totals',           [__CLASS__, 'zero_credit_lines'], 20);
		add_action('woocommerce_cart_calculate_fees',               [__CLASS__, 'add_fees'], 20);
		add_action('woocommerce_cart_totals_before_order_total',    [__CLASS__, 'render_cart_extras']);
		add_action('woocommerce_review_order_before_order_total',   [__CLASS__, 'render_cart_extras']);
		// The block cart and block checkout never fire the totals hooks above.
		add_filter('render_block_woocommerce/cart',                 [__CLASS__, 'block_coupon_box'], 10, 2);
		add_filter('render_block_woocommerce/checkout',             [__CLASS__, 'block_coupon_box'], 10, 2);
		add_filter('woocommerce_coupons_enabled',                   [__CLASS__, 'maybe_disable_wc_coupons']);
		add_action('wp_ajax_panelr_apply_coupon',                   [__CLASS__, 'ajax_apply_coupon']);
		add_action('wp_ajax_nopriv_panelr_apply_coupon',            [__CLASS__, 'ajax_apply_coupon']);
		add_action('wp_ajax_panelr_remove_coupon',                  [__CLASS__, 'ajax_remove_coupon']);
		add_action('wp_ajax_nopriv_panelr_remove_coupon',           [__CLASS__, 'ajax_remove_coupon']);
		add_action('woocommerce_single_product_summary',            [__CLASS__, 'credits_button'], 35);
		add_action('wp_ajax_panelr_add_with_credits',               [__CLASS__, 'ajax_add_with_credits']);
		add_action('wp_ajax_nopriv_panelr_add_with_credits',        [__CLASS__, 'ajax_add_with_credits']);
		add_action('woocommerce_cart_loaded_from_session',          [__CLASS__, 'attach_plugin_ids']);
		add_action('wp_enqueue_scripts',                            [__CLASS__, 'enqueue']);
		// A renewal or a trial upgrade names one connection, so its line stays at
		// quantity 1 however plans are sold; a connection renews once per cart.
		add_filter('woocommerce_cart_item_quantity',                [__CLASS__, 'fixed_quantity'], 10, 3);
		add_filter('woocommerce_update_cart_validation',            [__CLASS__, 'refuse_quantity_change'], 10, 4);
		add_filter('woocommerce_store_api_product_quantity_editable', [__CLASS__, 'quantity_editable'], 10, 3);
	}

	// ── One connection, one line ──────────────────────────────────────────

	/** A cart line that renews or upgrades one connection. */
	public static function one_per_line(array $item): bool
	{
		return in_array((string) ($item['_panelr_intent'] ?? ''), ['renewal', 'trial_upgrade'], true);
	}

	/** True when a line renewing or upgrading this connection is already in the cart. */
	public static function renewal_in_cart(int $activation_id): bool
	{
		if (!$activation_id || !WC()->cart) return false;
		foreach (WC()->cart->get_cart() as $item) {
			if ((int) ($item['_panelr_activation_id'] ?? 0) === $activation_id && self::one_per_line($item)) return true;
		}
		return false;
	}

	private static function fixed_notice(): void
	{
		if (!function_exists('wc_add_notice')) return;
		$msg = sprintf(
			/* translators: %s: the word for a connection, lower case */
			__('A renewal covers one %s, so its quantity stays at 1.', 'panelr-for-woocommerce'),
			strtolower(Panelr_Wording::term('connection'))
		);
		if (!function_exists('wc_has_notice') || !wc_has_notice($msg, 'notice')) wc_add_notice($msg, 'notice');
	}

	public static function fixed_quantity($html, $key, $item)
	{
		return is_array($item) && self::one_per_line($item) ? '<span class="panelr-fixed-qty">1</span>' : $html;
	}

	public static function refuse_quantity_change($passed, $key, $values, $quantity)
	{
		if (is_array($values) && self::one_per_line($values) && (int) $quantity !== 1) {
			self::fixed_notice();
			return false;
		}
		return $passed;
	}

	public static function quantity_editable($editable, $product, $cart_item)
	{
		return is_array($cart_item) && self::one_per_line($cart_item) ? false : $editable;
	}


	public static function enqueue(): void
	{
		if (is_cart() || is_checkout() || is_product()) {
			wp_enqueue_script('panelr-common');
			wp_enqueue_script('panelr-cart', PANELR_PLUGIN_URL . 'assets/js/cart.js', ['jquery', 'panelr-common'], PANELR_VERSION, true);
			wp_localize_script('panelr-cart', 'panelrCart', [
				'ajaxurl'      => admin_url('admin-ajax.php'),
				'nonce'        => wp_create_nonce('panelr_cart'),
				'cart_url'     => wc_get_cart_url(),
				'checkout_url' => wc_get_checkout_url(),
				'i18n'         => [
					'enter_code' => __('Enter a code first.', 'panelr-for-woocommerce'),
					'applying'   => __('Checking…', 'panelr-for-woocommerce'),
					'apply'      => __('Apply', 'panelr-for-woocommerce'),
				],
			]);
		}
	}

	// ── Cart item data ────────────────────────────────────────────────────

	/** Keep the Panelr keys that arrive with add_to_cart, and stamp the service on every synced product. */
	public static function add_cart_item_data(array $cart_item_data, int $product_id, int $variation_id = 0): array
	{
		// A product that ships or a bundle: its kind, and the plans chosen with it.
		$shop_product = wc_get_product($variation_id ?: $product_id);
		if ($shop_product && Panelr_Shop::kind($shop_product) !== '') {
			return Panelr_Shop::cart_item_data($cart_item_data, $shop_product);
		}

		// A plan sold as an option on its service's product is the variation.
		$panelr_id = Panelr_Helpers::panelr_product_id($variation_id ?: $product_id);
		if ($panelr_id) {
			$product = wc_get_product($variation_id ?: $product_id);
			if (empty($cart_item_data['_panelr_intent'])) {
				$cart_item_data['_panelr_intent'] = 'new_activation';
			}
			if (empty($cart_item_data['_panelr_plugin_id']) && $product) {
				$cart_item_data['_panelr_plugin_id'] = (int) $product->get_meta('_panelr_plugin_id');
			}
		}
		return $cart_item_data;
	}

	/** Old carts (v1) carry no service id; fill it from the product so the rules can run. */
	public static function attach_plugin_ids(WC_Cart $cart): void
	{
		foreach ($cart->get_cart() as $key => $item) {
			if (isset($item['_panelr_intent']) && empty($item['_panelr_plugin_id'])) {
				$product = $item['data'] ?? null;
				if ($product instanceof WC_Product) {
					$cart->cart_contents[$key]['_panelr_plugin_id'] = (int) $product->get_meta('_panelr_plugin_id');
				}
			}
		}
	}

	public static function display_cart_item_data(array $item_data, array $cart_item): array
	{
		$intent = $cart_item['_panelr_intent'] ?? '';
		if (!$intent) return $item_data;

		// A product with its plans, or a bundle: what the line holds, under its name.
		$shop_kind = Panelr_Shop::item_kind($cart_item);
		if ($shop_kind !== '') {
			foreach (Panelr_Shop::item_rows($cart_item) as [$label, $words]) {
				$item_data[] = ['key' => $label, 'value' => esc_html($words)];
			}
			return $item_data;
		}

		$plugin_id = (int) ($cart_item['_panelr_plugin_id'] ?? 0);
		if ($plugin_id && Panelr_Helpers::multi_service() && Panelr_Wording::show('service_line')) {
			$item_data[] = ['key' => Panelr_Wording::term('service'), 'value' => Panelr_Helpers::service_name($plugin_id)];
		}

		if (in_array($intent, ['renewal', 'trial_upgrade'], true)) {
			if (Panelr_Wording::show('order_type')) {
				$item_data[] = ['key' => __('Order type', 'panelr-for-woocommerce'), 'value' => Panelr_Helpers::intent_label($intent)];
			}
			$label = self::line_label_for_cart_item($cart_item);
			if ($label && Panelr_Wording::show('line_name')) {
				$item_data[] = ['key' => Panelr_Wording::term('connection'), 'value' => esc_html($label)];
			}
		}

		if (!empty($cart_item['_panelr_credits_paid'])) {
			$paid = (int) $cart_item['_panelr_credits_paid'];
			$item_data[] = ['key' => __('Payment', 'panelr-for-woocommerce'), 'value' => sprintf(
				/* translators: %s: "3 credits" */
				__('Paid with %s', 'panelr-for-woocommerce'),
				Panelr_Wording::credits($paid)
			)];
		}

		if (!empty($cart_item['_panelr_pay_with_points'])) {
			$cost = (int) ($cart_item['data']->get_meta('_panelr_referral_cost_points') ?? 0);
			$item_data[] = ['key' => __('Payment', 'panelr-for-woocommerce'), 'value' => sprintf(
				/* translators: %s: "3 credits" */
				__('Paid with %s', 'panelr-for-woocommerce'),
				Panelr_Wording::credits($cost)
			)];
		}

		return $item_data;
	}

	/** "Living Room" (the member's own label) when known, else the username. */
	private static function line_label_for_cart_item(array $cart_item): string
	{
		if (!empty($cart_item['_panelr_line_label'])) return (string) $cart_item['_panelr_line_label'];
		$activation_id = (int) ($cart_item['_panelr_activation_id'] ?? 0);
		if ($activation_id) {
			$line = Panelr_Session::line($activation_id);
			if ($line) return (string) ($line['label'] ?: $line['username']);
			$ls = Panelr_Session::line_session();
			if ($ls && (int) $ls['activation_id'] === $activation_id) return (string) $ls['username'];
		}
		return (string) ($cart_item['_panelr_username'] ?? '');
	}

	public static function save_order_item_meta($item, string $cart_item_key, array $cart_item, WC_Order $order): void
	{
		if (!empty($cart_item['_panelr_intent'])) {
			$item->update_meta_data('_panelr_intent', $cart_item['_panelr_intent']);
		}
		$shop_kind = Panelr_Shop::item_kind($cart_item);
		if ($shop_kind !== '') {
			// A product that ships or a bundle: what Panelr knows it by, and what it holds.
			$row = Panelr_Shop::cart_item_row($cart_item);
			$item->update_meta_data('_panelr_shop', $shop_kind);
			$item->update_meta_data('_panelr_shop_id', (int) ($row['bundle_id'] ?? ($row['product_id'] ?? 0)));
			if (!empty($row['with_plans'])) $item->update_meta_data('_panelr_with_plans', implode(',', $row['with_plans']));
			$contents = Panelr_Shop::item_contents($cart_item);
			if ($contents) $item->update_meta_data('_panelr_contents', implode(', ', $contents));
			if (Panelr_Shop::item_ships($cart_item)) $item->update_meta_data('_panelr_ships', '1');
			return;
		}
		if (!empty($cart_item['_panelr_activation_id'])) {
			$item->update_meta_data('_panelr_activation_id', (int) $cart_item['_panelr_activation_id']);
		}
		if (!empty($cart_item['_panelr_plugin_id'])) {
			$item->update_meta_data('_panelr_plugin_id', (int) $cart_item['_panelr_plugin_id']);
		}
		if (!empty($cart_item['_panelr_pay_with_points'])) {
			$item->update_meta_data('_panelr_pay_with_points', '1');
			$item->update_meta_data('_panelr_credits', (int) ($cart_item['data']->get_meta('_panelr_referral_cost_points') ?? 0));
		}
		$label = self::line_label_for_cart_item($cart_item);
		if ($label) {
			$item->update_meta_data('_panelr_line_label', $label);
		}
		if (!empty($cart_item['_panelr_reference_code'])) {
			// Balance payment for a Panelr order (v1 flow, kept).
			$item->update_meta_data('_panelr_intent',          'balance_payment');
			$item->update_meta_data('_panelr_reference_code',  $cart_item['_panelr_reference_code']);
			$order->update_meta_data('_panelr_reference_code', $cart_item['_panelr_reference_code']);
			$order->update_meta_data('_panelr_balance_payment', '1');
			if (!empty($cart_item['_panelr_balance_amount'])) {
				$item->set_subtotal($cart_item['_panelr_balance_amount']);
				$item->set_total($cart_item['_panelr_balance_amount']);
			}
		}
	}

	// ── Order item display (old orders keep rendering) ────────────────────

	public static function hide_panelr_meta_from_display(array $formatted_meta, $order_item): array
	{
		$intent = null;
		$label  = null;
		$credits = 0;
		$plugin_id = 0;
		$shop_kind = '';
		$contents  = '';

		foreach ($formatted_meta as $key => $meta) {
			if (strpos((string) $meta->key, '_panelr_') === 0) {
				if ($meta->key === '_panelr_shop')        $shop_kind = (string) $meta->value;
				if ($meta->key === '_panelr_contents')    $contents  = (string) $meta->value;
				if ($meta->key === '_panelr_intent')      $intent    = $meta->value;
				if ($meta->key === '_panelr_line_label')  $label     = $meta->value;
				if ($meta->key === '_panelr_credits')     $credits   = (int) $meta->value;
				if ($meta->key === '_panelr_plugin_id')   $plugin_id = (int) $meta->value;
				unset($formatted_meta[$key]);
			}
		}

		// A product with its plans, or a bundle: what the line holds.
		if ($shop_kind !== '') {
			if ($contents !== '') {
				$formatted_meta[] = (object) [
					'key'           => 'panelr_contents',
					'value'         => $contents,
					'display_key'   => Panelr_Shop::contents_label($shop_kind),
					'display_value' => esc_html($contents),
				];
			}
			return $formatted_meta;
		}

		if ($intent && $intent !== 'new_activation') {
			$text = Panelr_Helpers::intent_label((string) $intent);
			if (Panelr_Wording::show('order_type')) {
				$formatted_meta[] = (object) [
					'key'           => 'panelr_order_type',
					'value'         => $text,
					'display_key'   => __('Order type', 'panelr-for-woocommerce'),
					'display_value' => esc_html($text),
				];
			}
			if (!$label) {
				$order = $order_item->get_order();
				$label = $order ? ($order->get_meta('_panelr_editor_username') ?: $order->get_meta('_panelr_xtream_username')) : '';
			}
			if ($label && Panelr_Wording::show('line_name')) {
				$formatted_meta[] = (object) [
					'key'           => 'panelr_account',
					'value'         => $label,
					'display_key'   => Panelr_Wording::term('connection'),
					'display_value' => esc_html($label),
				];
			}
		}
		if ($plugin_id && Panelr_Helpers::multi_service() && Panelr_Wording::show('service_line')) {
			$name = Panelr_Helpers::service_name($plugin_id);
			if ($name) {
				$formatted_meta[] = (object) [
					'key'           => 'panelr_service',
					'value'         => $name,
					'display_key'   => Panelr_Wording::term('service'),
					'display_value' => esc_html($name),
				];
			}
		}
		if ($credits) {
			$text = sprintf(
				/* translators: %s: "3 credits" */
				__('Paid with %s', 'panelr-for-woocommerce'),
				Panelr_Wording::credits($credits)
			);
			$formatted_meta[] = (object) [
				'key'           => 'panelr_credits',
				'value'         => $text,
				'display_key'   => __('Payment', 'panelr-for-woocommerce'),
				'display_value' => esc_html($text),
			];
		}

		return $formatted_meta;
	}

	public static function append_panelr_order_context(string $name, $item): string
	{
		if (!is_a($item, 'WC_Order_Item_Product')) return $name;
		$intent = $item->get_meta('_panelr_intent');
		if (!$intent || $intent === 'new_activation' || $item->get_meta('_panelr_shop')) return $name;

		$label = $item->get_meta('_panelr_line_label');
		if (!$label) {
			$order = $item->get_order();
			$label = $order ? ($order->get_meta('_panelr_editor_username') ?: $order->get_meta('_panelr_xtream_username')) : '';
		}
		$show_type = Panelr_Wording::show('order_type');
		$show_line = $label && Panelr_Wording::show('line_name');
		if (!$show_type && !$show_line) return $name;

		$parts = [];
		if ($show_type) $parts[] = esc_html__('Order type', 'panelr-for-woocommerce') . ': <strong>' . esc_html(Panelr_Helpers::intent_label((string) $intent)) . '</strong>';
		if ($show_line) $parts[] = esc_html(Panelr_Wording::term('connection')) . ': <strong>' . esc_html($label) . '</strong>';
		$context  = '<br><small class="panelr-order-context">' . implode(' &mdash; ', $parts);
		$context .= '</small>';
		return $name . $context;
	}

	// ── Rules Panelr enforces, checked here first ─────────────────────────

	/** Renewals and trial upgrades: same service, enough connections, a line the visitor owns. */
	public static function validate_cart(): void
	{
		if (!WC()->cart) return;
		foreach (WC()->cart->get_cart() as $key => $item) {
			$intent = $item['_panelr_intent'] ?? '';
			if (!in_array($intent, ['renewal', 'trial_upgrade'], true)) continue;
			// Lines handed over by Panelr's own checkout were validated there.
			if (!empty($item['_panelr_handoff_ref'])) continue;

			$activation_id = (int) ($item['_panelr_activation_id'] ?? 0);
			$product       = $item['data'] ?? null;
			$plugin_id     = (int) ($item['_panelr_plugin_id'] ?? 0);
			$line          = $activation_id ? Panelr_Session::line($activation_id) : null;
			$line_session  = Panelr_Session::line_session();
			$upgrade       = Panelr_Session::get('panelr_upgrade');

			$owned = $line
				|| ($line_session && (int) $line_session['activation_id'] === $activation_id)
				|| (is_array($upgrade) && (int) ($upgrade['activation_id'] ?? 0) === $activation_id);

			if (!$activation_id || !$owned) {
				WC()->cart->remove_cart_item($key);
				wc_add_notice(__('Sign in to renew a connection, then add it to your cart again.', 'panelr-for-woocommerce'), 'error');
				continue;
			}

			$line_plugin = (int) ($line['plugin_id'] ?? ($line_session['plugin_id'] ?? ($upgrade['plugin_id'] ?? 0)));
			if ($line_plugin && $plugin_id && $line_plugin !== $plugin_id) {
				WC()->cart->remove_cart_item($key);
				wc_add_notice(sprintf(
					/* translators: %s: service name */
					__('That plan is on a different service. Choose a plan on %s to renew this connection.', 'panelr-for-woocommerce'),
					Panelr_Helpers::service_name($line_plugin)
				), 'error');
				continue;
			}

			$is_trial = $line ? !empty($line['is_trial']) : ($line_session ? !empty($line_session['is_trial']) : $intent === 'trial_upgrade');
			$line_conn = (int) ($line['connections'] ?? ($line_session['connections'] ?? 0));
			$plan_conn = $product instanceof WC_Product ? (int) $product->get_meta('_panelr_connections') : 0;
			if (!$is_trial && $line_conn && $plan_conn && $plan_conn < $line_conn) {
				WC()->cart->remove_cart_item($key);
				wc_add_notice(sprintf(
					/* translators: %d: number of connections */
					__('A renewal needs a plan with at least %d connections.', 'panelr-for-woocommerce'),
					$line_conn
				), 'error');
				continue;
			}
		}

		// Panelr's quote: lines it cannot price come out; no quote at all stops the checkout.
		if (self::has_panelr_items() && !Panelr_Handoff::current() && Panelr_Shop::cart_has_shop()) {
			// A cart with a product or a bundle: a plan Panelr no longer sells is
			// taken out and named; anything else Panelr refuses is said as Panelr
			// worded it, and that line stays for the customer to change.
			foreach (self::settle_shop_cart() as $problem) {
				if (!wc_has_notice($problem, 'error')) wc_add_notice($problem, 'error');
			}
		} elseif (self::has_panelr_items() && !Panelr_Handoff::current()) {
			$quote = self::quote();
			if ($quote === null) {
				wc_add_notice(__('Panelr could not be reached to price this order. Please try again in a moment.', 'panelr-for-woocommerce'), 'error');
			} elseif (empty($quote['unsupported']) && !empty($quote['dropped_which'])) {
				foreach ((array) $quote['dropped_which'] as $idx) {
					$key = $quote['keys'][(int) $idx] ?? '';
					if ($key && isset(WC()->cart->cart_contents[$key])) WC()->cart->remove_cart_item($key);
				}
				wc_add_notice(__('A plan that is no longer offered was taken out of your cart.', 'panelr-for-woocommerce'), 'notice');
			}
		}

		// Credits: the balance must cover every credit-paid line.
		$credits_needed = self::credits_in_cart();
		if ($credits_needed > 0) {
			$balance = Panelr_Session::is_signed_in() ? Panelr_Session::credits_balance() : 0;
			if ($balance < $credits_needed) {
				foreach (WC()->cart->get_cart() as $key => $item) {
					if (!empty($item['_panelr_pay_with_points'])) {
						unset(WC()->cart->cart_contents[$key]['_panelr_pay_with_points']);
					}
				}
				wc_add_notice(__('Your credits no longer cover this order, so it will be paid in money.', 'panelr-for-woocommerce'), 'notice');
			}
		}
	}

	// ── Credits ───────────────────────────────────────────────────────────

	// ── The quote: Panelr prices the cart ──────────────────────────────

	/**
	 * The cart's lines in Panelr's item shape, each with the price this store
	 * charges for it, keyed by cart item key.
	 * @return array<string, array>
	 */
	public static function cart_items(WC_Cart $cart): array
	{
		$items = [];
		$shop  = [];   // what a product or bundle row is => the cart line that carries it
		foreach ($cart->get_cart() as $key => $item) {
			$product = $item['data'] ?? null;
			if (!$product instanceof WC_Product) continue;
			// A product by itself, a product with its plans, a bundle. Panelr
			// takes each once with its quantity, so two lines of one are sent as one.
			$shop_row = Panelr_Shop::cart_item_row($item);
			if ($shop_row !== null) {
				$same = Panelr_Shop::row_key($shop_row);
				if (isset($shop[$same])) {
					$items[$shop[$same]]['qty'] += $shop_row['qty'];
				} else {
					$shop[$same] = $key;
					$items[$key]  = $shop_row;
				}
				continue;
			}
			$panelr_id = Panelr_Helpers::panelr_product_id($product->get_id());
			if (!$panelr_id) continue;
			$intent = (string) ($item['_panelr_intent'] ?? 'new_activation');
			if ($intent === 'balance_payment') continue;
			$row = [
				'product_id' => $panelr_id,
				'intent'     => $intent,
				'qty'        => max(1, (int) $item['quantity']),
				'unit_price' => round((float) $product->get_price(), 2),
			];
			if (!empty($item['_panelr_activation_id'])) $row['activation_id'] = (int) $item['_panelr_activation_id'];
			if (!empty($item['_panelr_pay_with_points'])) $row['pay_with_points'] = true;
			$items[$key] = $row;
		}
		return $items;
	}

	/**
	 * Ask Panelr what this cart costs: bundles, the applied code, the chosen
	 * method's fee. Cached in the session per cart state, so a page render
	 * asks once. Null when Panelr could not be reached (the last good answer
	 * for the same cart is kept for ten minutes). ['unsupported' => true]
	 * when Panelr is too old to quote.
	 */
	public static function quote(bool $fresh = false): ?array
	{
		if (!WC()->cart || Panelr_Api::unsupported('quote_cart')) return ['unsupported' => true];
		$items = self::cart_items(WC()->cart);
		if (!$items) return null;

		$code   = self::coupon_mode() === 'panelr' ? (string) (self::applied_coupon()['code'] ?? '') : '';
		$email  = Panelr_Session::email() ?: (WC()->customer ? (string) WC()->customer->get_billing_email() : '');
		$gw     = WC()->session ? (string) WC()->session->get('chosen_payment_method') : '';
		$method = ($gw && $gw !== Panelr_Credits_Gateway::ID) ? (int) Panelr_Helpers::mapped_method_id($gw) : 0;
		// With a product or a bundle in the cart, where it ships is part of the price.
		$has_shop = Panelr_Shop::cart_has_shop();
		$ship     = $has_shop ? Panelr_Shop::ship_country() : '';
		$hash     = md5(wp_json_encode($has_shop
			? [array_values($items), $code, strtolower($email), $method, $ship]
			: [array_values($items), $code, strtolower($email), $method]));
		if ($has_shop && !$fresh && self::$quote_missed === $hash) {
			self::$quote_now = null;
			return null;
		}

		$cached = Panelr_Session::get(self::QUOTE_KEY);
		if (!$fresh && is_array($cached) && ($cached['hash'] ?? '') === $hash && (int) ($cached['at'] ?? 0) > time() - 10 * MINUTE_IN_SECONDS) {
			self::$quote_now = $cached['data'];
			return $cached['data'];
		}

		$body = ['items' => array_values($items)];
		if ($code)   $body['coupon_code']       = $code;
		if ($email)  $body['customer_email']    = $email;
		if ($method) $body['payment_method_id'] = $method;
		if ($ship !== '') $body['ship_country'] = $ship;
		$result = Panelr_API::instance()->quote_cart($body);
		self::$quote_refusal = '';

		if (!$result['ok']) {
			if (Panelr_Api::unsupported('quote_cart')) return ['unsupported' => true];
			if ($has_shop) {
				// Sold out, fewer left, a plan missing: Panelr's answer about this
				// cart, kept to show. No earlier price stands in for it.
				if ((int) $result['status'] === 422) self::$quote_refusal = Panelr_Shop::customer_sentence((string) $result['error']);
				self::$quote_missed = $hash;
				self::$quote_failed = true;
				self::$quote_now    = null;
				return null;
			}
			// Panelr is down: the last good quote for this exact cart still stands.
			if (is_array($cached) && ($cached['hash'] ?? '') === $hash) {
				self::$quote_now = $cached['data'];
				return $cached['data'];
			}
			self::$quote_failed = true;
			self::$quote_now = null;
			return null;
		}
		$data = is_array($result['data']) ? $result['data'] : [];
		// The cart keys, in the order the items were sent, so a dropped index maps back.
		$data['keys'] = array_keys($items);
		Panelr_Session::set(self::QUOTE_KEY, ['hash' => $hash, 'data' => $data, 'at' => time()]);
		self::$quote_now = $data;
		self::$quote_failed = false;
		self::$quote_missed = '';
		return $data;
	}

	/** Panelr's own sentence when it refused to price the cart on this request ('' when it did not). */
	public static function quote_refusal(): string
	{
		return self::$quote_refusal;
	}

	/**
	 * A cart with a product or a bundle in it, settled against Panelr's quote.
	 *
	 * A plan Panelr no longer sells (it names such a line "product <number>"
	 * under `dropped`) is taken out of the cart, and the customer is told
	 * which one by its name. The cart is then priced again without it. What
	 * is left to say comes back: everything else that stops the order.
	 *
	 * $placing: the order is being placed, so Panelr is asked afresh.
	 * @return string[] sentences for the customer; empty when nothing stops the order
	 */
	public static function settle_shop_cart(bool $placing = false): array
	{
		$quote = self::quote($placing);
		$said  = [];
		if (is_array($quote) && empty($quote['unsupported']) && WC()->cart) {
			$gone = [];
			foreach ((array) ($quote['dropped'] ?? []) as $name) {
				if (preg_match('/^product (\d+)$/', (string) $name, $m)) $gone[(int) $m[1]] = true;
			}
			foreach ($gone ? WC()->cart->get_cart() : [] as $key => $item) {
				$product = $item['data'] ?? null;
				if (!$product instanceof WC_Product || Panelr_Shop::item_kind($item) !== '') continue;
				if (!isset($gone[Panelr_Helpers::panelr_product_id($product->get_id())])) continue;
				$said[] = sprintf(
					/* translators: %s: the plan's name */
					__('%s is no longer offered and was taken out of your cart.', 'panelr-for-woocommerce'),
					$product->get_name()
				);
				WC()->cart->remove_cart_item($key);
			}
			if ($said) {
				WC()->cart->calculate_totals();
				$quote = self::quote();
			}
		}
		return array_merge($said, self::shop_problems($quote, $placing));
	}

	/**
	 * What stops a cart with a product or a bundle in it from being bought as
	 * it is, each in a sentence for the customer. Empty when nothing does.
	 * @return string[]
	 */
	public static function shop_problems(?array $quote, bool $placing = false): array
	{
		if ($quote === null) {
			return [self::$quote_refusal !== '' ? self::$quote_refusal : __('Panelr could not be reached to price this order. Please try again in a moment.', 'panelr-for-woocommerce')];
		}
		if (!empty($quote['unsupported'])) {
			return [__('This order cannot be priced right now. Please contact us.', 'panelr-for-woocommerce')];
		}
		return Panelr_Shop::quote_problems($quote, $placing);
	}

	/** True when Panelr could not price the cart on this request. */
	public static function quote_failed(): bool
	{
		return self::$quote_failed;
	}

	// ── The second line of a plan ─────────────────────────────────────────

	/** Set once Panelr has failed to answer a plan quote in this request; nothing more is asked. */
	private static bool $second_line_paused = false;

	/**
	 * What a second line of this plan costs when an extra-line bundle makes
	 * it cheaper than the first, or null when it costs the same (no such
	 * bundle, an older Panelr, Panelr not reachable, or quantities off).
	 * One quote_cart call per plan at quantity 2, kept an hour under the
	 * catalogue cache version (so Refresh and a sync start over), ten
	 * minutes after a failure.
	 */
	public static function second_line_price(int $panelr_id, float $unit_price): ?float
	{
		if (!$panelr_id || $unit_price <= 0 || !Panelr_Helpers::plan_quantities() || Panelr_API::unsupported('quote_cart')) return null;
		$unit   = round($unit_price, 2);
		$key    = 'panelr_line2_' . (int) get_option('panelr_cache_version', 1) . '_' . $panelr_id;
		$cached = get_transient($key);
		if (is_array($cached) && (float) ($cached['unit'] ?? -1) === $unit) {
			return $cached['second'] === null ? null : (float) $cached['second'];
		}
		if (self::$second_line_paused) return null;

		$result = Panelr_API::instance()->quote_cart(['items' => [[
			'product_id' => $panelr_id,
			'intent'     => 'new_activation',
			'qty'        => 2,
			'unit_price' => $unit,
		]]]);
		if (!$result['ok']) {
			self::$second_line_paused = true;
			set_transient($key, ['unit' => $unit, 'second' => null], 10 * MINUTE_IN_SECONDS);
			return null;
		}
		$second = null;
		foreach ((array) ($result['data']['bundles'] ?? []) as $b) {
			// A bundle counting services needs two; one counting lines of this plan is the only kind left.
			if ((int) ($b['services'] ?? 1) > 1) continue;
			$off = (float) ($b['discount'] ?? 0);
			if ($off > 0) {
				$second = max(0.0, round($unit - $off, 2));
				break;
			}
		}
		set_transient($key, ['unit' => $unit, 'second' => $second], HOUR_IN_SECONDS);
		return $second;
	}

	/** "Add a second connection for $50.00" */
	public static function second_line_text(float $second): string
	{
		return sprintf(
			/* translators: 1: the word for a connection, lower case; 2: price */
			__('Add a second %1$s for %2$s', 'panelr-for-woocommerce'),
			strtolower(Panelr_Wording::term('connection')),
			wc_price($second)
		);
	}

	/** Credits every credit-paid line in the cart needs. */
	public static function credits_in_cart(): int
	{
		if (!WC()->cart) return 0;
		$sum = 0;
		foreach (WC()->cart->get_cart() as $item) {
			if (!empty($item['_panelr_pay_with_points']) && $item['data'] instanceof WC_Product) {
				$sum += (int) $item['data']->get_meta('_panelr_referral_cost_points') * max(1, (int) $item['quantity']);
			}
		}
		return $sum;
	}

	public static function all_lines_credit_paid(): bool
	{
		if (!WC()->cart || WC()->cart->is_empty()) return false;
		foreach (WC()->cart->get_cart() as $item) {
			if (empty($item['_panelr_pay_with_points'])) return false;
		}
		return true;
	}

	public static function has_panelr_items(): bool
	{
		if (!WC()->cart) return false;
		foreach (WC()->cart->get_cart() as $item) {
			if (!empty($item['_panelr_intent']) && $item['_panelr_intent'] !== 'balance_payment') return true;
		}
		return false;
	}

	/** A credit-paid line costs no money. */
	public static function zero_credit_lines(WC_Cart $cart): void
	{
		if (is_admin() && !defined('DOING_AJAX')) return;
		foreach ($cart->get_cart() as $item) {
			if (!empty($item['_panelr_pay_with_points']) && $item['data'] instanceof WC_Product) {
				$item['data']->set_price(0);
			}
		}
	}

	/** "Pay with N credits" under the add-to-cart button for a member whose balance covers it. */
	public static function credits_button(): void
	{
		global $product;
		if (!$product instanceof WC_Product) return;
		$cost = (int) $product->get_meta('_panelr_referral_cost_points');
		if (!$cost || !Panelr_Session::is_signed_in()) return;
		if ($product->get_meta('_panelr_is_trial') === '1') return;
		$balance = Panelr_Session::credits_balance();
		if ($balance < $cost) return;
		Panelr_Template::output('credits-button', [
			'product' => $product,
			'cost'    => $cost,
			'balance' => $balance,
		]);
	}

	public static function ajax_add_with_credits(): void
	{
		check_ajax_referer('panelr_cart', 'nonce');
		$wc_id = absint(wp_unslash($_POST['product_id'] ?? 0));
		$product = $wc_id ? wc_get_product($wc_id) : null;
		if (!$product || !Panelr_Session::is_signed_in()) {
			wp_send_json_error(['message' => __('Sign in to pay with credits.', 'panelr-for-woocommerce')]);
		}
		$cost = (int) $product->get_meta('_panelr_referral_cost_points');
		if (!$cost || Panelr_Session::credits_balance() < $cost + self::credits_in_cart()) {
			wp_send_json_error(['message' => __('Your credits do not cover this plan.', 'panelr-for-woocommerce')]);
		}
		$key = Panelr_Helpers::add_plan_to_cart($wc_id, 1, [
			'_panelr_intent'          => 'new_activation',
			'_panelr_plugin_id'       => (int) $product->get_meta('_panelr_plugin_id'),
			'_panelr_pay_with_points' => 1,
		]);
		if (!$key) {
			wp_send_json_error(['message' => __('That plan could not be added to the cart.', 'panelr-for-woocommerce')]);
		}
		wp_send_json_success(['checkout_url' => wc_get_checkout_url()]);
	}

	// ── Fees: the Panelr coupon and the mapped method's fee or discount ──

	public static function add_fees(WC_Cart $cart): void
	{
		if (is_admin() && !defined('DOING_AJAX')) return;
		if (!self::has_panelr_items()) return;

		// An order handed over by Panelr carries its own coupon and fee.
		$handoff = Panelr_Handoff::current();
		if ($handoff) {
			Panelr_Handoff::add_fees($cart, $handoff);
			return;
		}

		// Panelr prices the cart: bundles, then the code on what is left, then
		// the method's fee, each as its own line. The store shows and charges
		// exactly what Panelr will record.
		$quote = self::quote();
		if ($quote === null) return;   // unreachable: no discount rows; validate_cart stops the checkout
		if (empty($quote['unsupported'])) {
			foreach ((array) ($quote['bundles'] ?? []) as $b) {
				if ((float) ($b['discount'] ?? 0) > 0) {
					$cart->add_fee(self::bundle_row_name($quote, $b), -(float) $b['discount'], false);
				}
			}
			$c = $quote['coupon'] ?? null;
			if (is_array($c) && !empty($c['valid']) && (float) ($c['discount'] ?? 0) > 0) {
				$cart->add_fee(sprintf(
					/* translators: %s: coupon code */
					__('Coupon %s', 'panelr-for-woocommerce'),
					strtoupper((string) $c['code'])
				), -(float) $c['discount'], false);
			}
			$adj = $quote['adjustment'] ?? null;
			if (is_array($adj) && (float) ($adj['amount'] ?? 0) > 0) {
				$cart->add_fee((string) ($adj['label'] ?: ucfirst((string) $adj['direction'])), $adj['direction'] === 'fee' ? (float) $adj['amount'] : -(float) $adj['amount'], false);
			}
			return;
		}

		// An older Panelr without quote_cart: the store's own maths, as before.
		$money = 0.0;
		foreach ($cart->get_cart() as $item) {
			if (empty($item['_panelr_pay_with_points'])) {
				$money += (float) $item['line_total'];
			}
		}

		// Panelr coupon (one source of discount per order).
		if (self::coupon_mode() === 'panelr') {
			$coupon = self::applied_coupon();
			if ($coupon && $money > 0) {
				$discount = min($money, (float) $coupon['discount']);
				if ($discount > 0) {
					$cart->add_fee(sprintf(
						/* translators: %s: coupon code */
						__('Coupon %s', 'panelr-for-woocommerce'),
						strtoupper($coupon['code'])
					), -$discount, false);
					$money -= $discount;
				}
			}
		}

		// Payment method fee / discount, from the mapped Panelr method's settings.
		$gateway_id = WC()->session ? (string) WC()->session->get('chosen_payment_method') : '';
		if ($gateway_id && $gateway_id !== Panelr_Credits_Gateway::ID) {
			$pm = Panelr_Helpers::mapped_method($gateway_id);
			if ($pm) {
				$adj = Panelr_Helpers::method_adjustment($pm, max(0.0, $money));
				if ($adj['amount']) {
					$cart->add_fee($adj['label'], $adj['direction'] === 'fee' ? $adj['amount'] : -$adj['amount'], false);
				}
			}
		}
	}

	/**
	 * What a bundle's row is called. Panelr writes the plain-words version
	 * ("Bundle: Yearly (2 extra lines, 1 year, $5.00 off each extra line)") on
	 * the quote's discount_lines row for the bundle; bundles[].name is the
	 * rule's bare name. The written one when it is there, the name otherwise.
	 */
	public static function bundle_row_name(array $quote, array $b): string
	{
		$id = (int) ($b['id'] ?? 0);
		if ($id) {
			foreach ((array) ($quote['discount_lines'] ?? []) as $line) {
				if (!empty($line['bundle']) && (int) ($line['bundle_id'] ?? 0) === $id && (string) ($line['name'] ?? '') !== '') {
					return (string) $line['name'];
				}
			}
		}
		return (string) ($b['name'] ?? __('Bundle', 'panelr-for-woocommerce'));
	}

	// ── Coupons ───────────────────────────────────────────────────────────

	public static function coupon_mode(): string
	{
		return get_option('panelr_coupon_source', 'woocommerce') === 'panelr' ? 'panelr' : 'woocommerce';
	}

	public static function maybe_disable_wc_coupons(bool $enabled): bool
	{
		if (is_admin() && !defined('DOING_AJAX')) return $enabled;
		if (Panelr_Handoff::current()) return false;
		return self::coupon_mode() === 'panelr' ? false : $enabled;
	}

	/** @return array{code:string,label:string,discount:float}|null */
	public static function applied_coupon(): ?array
	{
		$c = Panelr_Session::get(self::COUPON_KEY);
		return (is_array($c) && !empty($c['code'])) ? $c : null;
	}

	public static function ajax_apply_coupon(): void
	{
		check_ajax_referer('panelr_cart', 'nonce');
		if (self::coupon_mode() !== 'panelr') {
			wp_send_json_error(['message' => __('Codes are handled by WooCommerce on this store.', 'panelr-for-woocommerce')]);
		}
		$code = strtoupper(sanitize_text_field(wp_unslash($_POST['code'] ?? '')));
		if ($code === '') {
			wp_send_json_error(['message' => __('Enter a code first.', 'panelr-for-woocommerce')]);
		}
		if (!Panelr_Helpers::rate_limit('coupon', 15, 15 * MINUTE_IN_SECONDS)) {
			wp_send_json_error(['message' => __('Too many tries. Please wait a few minutes.', 'panelr-for-woocommerce')]);
		}

		$money = 0.0;
		if (WC()->cart) {
			foreach (WC()->cart->get_cart() as $item) {
				if (empty($item['_panelr_pay_with_points'])) {
					$money += (float) $item['line_total'];
				}
			}
		}
		$email  = Panelr_Session::email() ?: (WC()->customer ? WC()->customer->get_billing_email() : '');
		$result = Panelr_API::instance()->validate_coupon($code, $money, $email);

		if (!$result['ok']) {
			wp_send_json_error(['message' => $result['error']]);
		}
		if (empty($result['data']['valid'])) {
			wp_send_json_error(['message' => $result['data']['reason'] ?? __('That code does not work right now.', 'panelr-for-woocommerce')]);
		}

		Panelr_Session::set(self::COUPON_KEY, [
			'code'     => (string) ($result['data']['code'] ?? $code),
			'label'    => (string) ($result['data']['label'] ?? ''),
			'discount' => (float) ($result['data']['discount'] ?? 0),
		]);
		$label = (string) ($result['data']['label'] ?? '');

		// The quote says what the code is worth on this cart (a scoped code,
		// or a bundle that does not allow one on top).
		$quote = self::quote(true);
		if ($quote === null) {
			Panelr_Session::forget(self::COUPON_KEY);
			wp_send_json_error(['message' => __('Panelr could not be reached to price this order. Please try again in a moment.', 'panelr-for-woocommerce')]);
		}
		if (empty($quote['unsupported'])) {
			$c = $quote['coupon'] ?? null;
			if (!is_array($c) || empty($c['valid'])) {
				Panelr_Session::forget(self::COUPON_KEY);
				self::quote(true);
				wp_send_json_error(['message' => (string) (($c['reason'] ?? '') ?: __('That code does not apply to this order.', 'panelr-for-woocommerce'))]);
			}
			$label = (string) ($c['label'] ?: $label);
			Panelr_Session::set(self::COUPON_KEY, ['code' => (string) $c['code'], 'label' => $label, 'discount' => (float) $c['discount']]);
		}
		wp_send_json_success(['message' => sprintf(
			/* translators: 1: coupon code, 2: discount label */
			__('%1$s applied: %2$s', 'panelr-for-woocommerce'),
			$code,
			$label
		)]);
	}

	public static function ajax_remove_coupon(): void
	{
		check_ajax_referer('panelr_cart', 'nonce');
		Panelr_Session::forget(self::COUPON_KEY);
		wp_send_json_success(['message' => __('Code removed.', 'panelr-for-woocommerce')]);
	}

	/** Panelr-mode discount box placed above the block cart / block checkout. */
	public static function block_coupon_box(string $content, array $block): string
	{
		if (is_admin() || self::coupon_mode() !== 'panelr') return $content;
		if (!WC()->cart || !self::has_panelr_items() || Panelr_Handoff::current()) return $content;
		// cart.js is already enqueued on the cart and checkout pages (enqueue()).
		$quote = self::quote();
		return Panelr_Template::render('coupon-box', [
			'coupon'  => self::applied_coupon(),
			'invited' => Panelr_Session::referral_code() !== '',
			'bundles' => self::bundle_rows($quote),
		]) . $content;
	}

	/** The coupon box (Panelr mode) and the "Invited by a member" line, in the cart totals. */
	public static function render_cart_extras(): void
	{
		if (!self::has_panelr_items() || Panelr_Handoff::current()) return;
		$quote = self::quote();
		Panelr_Template::output('cart-extras', [
			'coupon_mode' => self::coupon_mode(),
			'coupon'      => self::applied_coupon(),
			'invited'     => Panelr_Session::referral_code() !== '',
			'credits'     => self::credits_in_cart(),
			'bundles'     => self::bundle_rows($quote),
		]);
	}

	/** The quote's bundles for a template, each with the written row name under row_name. */
	private static function bundle_rows(?array $quote): array
	{
		if (!is_array($quote)) return [];
		$rows = [];
		foreach ((array) ($quote['bundles'] ?? []) as $b) {
			$b['row_name'] = self::bundle_row_name($quote, (array) $b);
			$rows[] = $b;
		}
		return $rows;
	}

	// ── Items for Panelr ──────────────────────────────────────────────────

	/** The cart lines of an order in Panelr's item shape. */
	public static function order_items(WC_Order $order): array
	{
		$items = [];
		$shop = [];   // what a product or bundle row is => its place in the list
		foreach ($order->get_items() as $item) {
			if (!is_a($item, 'WC_Order_Item_Product')) continue;
			$shop_row = Panelr_Shop::order_item_row($item);
			if ($shop_row !== null) {
				$same = Panelr_Shop::row_key($shop_row);
				if (isset($shop[$same])) {
					$items[$shop[$same]]['qty'] += $shop_row['qty'];
				} else {
					$shop[$same] = count($items);
					$items[]     = $shop_row;
				}
				continue;
			}
			$panelr_id = Panelr_Helpers::panelr_product_id($item->get_product_id());
			if (!$panelr_id) continue;
			$intent = $item->get_meta('_panelr_intent') ?: 'new_activation';
			if ($intent === 'balance_payment') continue;

			$qty = max(1, (int) $item->get_quantity());
			$row = [
				'product_id' => $panelr_id,
				'intent'     => $intent,
				'qty'        => $qty,
				// What this store charged per unit, before any discount line.
				'unit_price' => round((float) $item->get_subtotal() / $qty, 2),
			];
			$activation_id = (int) $item->get_meta('_panelr_activation_id');
			if ($activation_id) $row['activation_id'] = $activation_id;
			if ($item->get_meta('_panelr_pay_with_points') === '1') $row['pay_with_points'] = true;
			$items[] = $row;
		}
		return $items;
	}
}
