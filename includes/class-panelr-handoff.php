<?php
defined('ABSPATH') || exit;

/**
 * Panelr's checkout hands an order to this store to be paid.
 *
 * The customer chose their plans and a payment method on Panelr; Panelr
 * created the order (coupon, credits, fee and invite code already settled)
 * and sent them here with ?panelr_ref and ?panelr_token. This page rebuilds
 * the WooCommerce cart from that order — same product ids, Panelr's prices —
 * fills in their details, locks the gateway to the method they chose, and
 * sends them to checkout. No sign-in: the token is the door to one order.
 *
 * When payment completes, Panelr_Checkout completes the existing order with
 * the token instead of creating a new one.
 */
class Panelr_Handoff
{
	const SESSION_KEY = 'panelr_handoff';

	public static function init(): void
	{
		add_shortcode('panelr_checkout', [__CLASS__, 'render']);
		add_action('template_redirect', [__CLASS__, 'receive'], 5);
		add_action('woocommerce_before_calculate_totals', [__CLASS__, 'apply_prices'], 25);
		add_action('woocommerce_cart_emptied', [__CLASS__, 'forget']);
		// The cart is the order Panelr priced: nothing is added, taken out or
		// resized here. What Panelr expects to be paid is what gets paid.
		add_action('woocommerce_before_calculate_totals', [__CLASS__, 'restore_lines'], 20);
		// An emptied cart never reaches calculate_totals, so removal is caught on its own.
		add_action('woocommerce_cart_item_removed', [__CLASS__, 'restore_after_removal'], 10, 2);
		add_action('woocommerce_cart_loaded_from_session', [__CLASS__, 'restore_lines'], 20);
		add_filter('woocommerce_cart_item_remove_link', [__CLASS__, 'no_remove_link'], 10, 2);
		add_filter('woocommerce_cart_item_quantity', [__CLASS__, 'fixed_quantity'], 10, 3);
		add_filter('woocommerce_store_api_product_quantity_editable', [__CLASS__, 'block_quantity_editable'], 10, 3);
		add_filter('woocommerce_update_cart_validation', [__CLASS__, 'refuse_quantity_change'], 10, 4);
		add_filter('woocommerce_add_to_cart_validation', [__CLASS__, 'refuse_add'], 10, 2);
		add_action('woocommerce_checkout_update_order_review', [__CLASS__, 'keep_customer_details']);
	}

	// ── State ─────────────────────────────────────────────────────────────

	/** @return array|null {ref, token, method_id, order_total, coupon, adjustment, email, name, phone, currency} */
	public static function current(): ?array
	{
		$h = Panelr_Session::get(self::SESSION_KEY);
		if (!is_array($h) || empty($h['ref']) || empty($h['token'])) return null;
		// Only while the cart still carries that order's lines.
		if (WC()->cart && !WC()->cart->is_empty()) {
			foreach (WC()->cart->get_cart() as $item) {
				if (($item['_panelr_handoff_ref'] ?? '') === $h['ref']) return $h;
			}
		}
		return null;
	}

	public static function forget(): void
	{
		Panelr_Session::forget(self::SESSION_KEY);
	}

	// ── Receiver ──────────────────────────────────────────────────────────

	/** ?panelr_ref&panelr_token on the checkout page → cart → WooCommerce checkout. */
	public static function receive(): void
	{
		if (is_admin() || !is_page()) return;
		$page_id = (int) get_option('panelr_page_checkout', 0);
		if (!$page_id || get_queried_object_id() !== $page_id) return;

		// The link Panelr's checkout sends the customer with: the token is the credential.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$ref   = sanitize_text_field(wp_unslash($_GET['panelr_ref'] ?? ''));
		$token = sanitize_text_field(wp_unslash($_GET['panelr_token'] ?? ''));
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ($ref === '' || $token === '') return;

		if (!Panelr_Helpers::rate_limit('handoff', 30, 15 * MINUTE_IN_SECONDS)) {
			self::fail(__('Too many tries. Please wait a few minutes.', 'panelr-for-woocommerce'));
			return;
		}

		$result = Panelr_API::instance()->get_work_order($ref, $token, null);
		if (!$result['ok']) {
			self::fail($result['status'] === 403 || $result['status'] === 404
				? __('We could not find that order. Please go back and try again.', 'panelr-for-woocommerce')
				: $result['error']);
			return;
		}
		$o = $result['data'];

		// Already paid or closed on Panelr's side. An order sent here reads as
		// "awaiting_webhook" (Panelr is waiting for this store) until it is paid.
		$status  = (string) ($o['status'] ?? '');
		$unpaid  = in_array($status, ['pending_payment', 'awaiting_webhook'], true) && (float) ($o['prev_paid'] ?? 0) <= 0;
		if (!$unpaid) {
			$existing = Panelr_Orders::order_by_reference($ref);
			if ($existing && (string) $existing->get_meta('_panelr_confirmation_token') === $token) {
				wp_safe_redirect($existing->get_checkout_order_received_url());
				exit;
			}
			$status_url = Panelr_Helpers::page_url('order_status');
			if ($status_url) {
				wp_safe_redirect(add_query_arg(['panelr_ref' => $ref, 'panelr_token' => $token], $status_url));
				exit;
			}
			self::fail(__('This order is not waiting for payment.', 'panelr-for-woocommerce'));
			return;
		}

		// The same order handed over twice while unpaid: reuse the WooCommerce order.
		$existing = Panelr_Orders::order_by_reference($ref);
		if ($existing && $existing->needs_payment() && $existing->get_meta('_panelr_confirmation_token') === $token) {
			wp_safe_redirect($existing->get_checkout_payment_url());
			exit;
		}

		$error = self::build_cart($o, $ref, $token);
		if ($error) {
			self::fail($error);
			return;
		}
		wp_safe_redirect(wc_get_checkout_url());
		exit;
	}

	private static function fail(string $message): void
	{
		Panelr_Session::set('panelr_handoff_error', $message);
	}

	/** Rebuild the cart from a get_work_order answer. Returns an error message or ''. */
	private static function build_cart(array $o, string $ref, string $token): string
	{
		if (WC()->session && !WC()->session->has_session()) {
			WC()->session->set_customer_session_cookie(true);
		}
		$cart = (array) ($o['cart'] ?? []);
		if (!$cart) return __('That order has nothing in it.', 'panelr-for-woocommerce');

		$total = (float) ($o['order_total'] ?? 0);
		if (!empty($o['has_partials'])) $total = (float) ($o['balance_due'] ?? $total);

		WC()->cart->empty_cart();
		self::forget();

		$added = 0;
		$lines = [];
		foreach ($cart as $index => $item) {
			$panelr_id = (int) ($item['product_id'] ?? 0);
			$wc_id     = Panelr_Sync::ensure_product($panelr_id);
			if (!$wc_id) {
				WC()->cart->empty_cart();
				return __('One of the plans on that order is not available on this store. Please contact us.', 'panelr-for-woocommerce');
			}
			// One cart line per Panelr line, each at quantity 1. Panelr's checkout
			// and the bots write one row per line, and a row may still carry a
			// quantity. A plan product may be sold individually, and WooCommerce
			// tells two rows of one plan apart by their item data alone: without
			// a marker per unit the second row was refused (or a quantity cut back
			// to 1), the store charged for one line and Panelr refused the short
			// payment. The order owes for every unit, so every unit is a line.
			$qty = max(1, (int) ($item['qty'] ?? 1));
			for ($unit = 0; $unit < $qty; $unit++) {
				$data = [
					'_panelr_intent'      => (string) ($item['intent'] ?? 'new_activation'),
					'_panelr_plugin_id'   => (int) ($item['plugin_id'] ?? 0),
					'_panelr_handoff_ref' => $ref,
					'_panelr_handoff_row' => $index . '.' . $unit,
					// Panelr's price for this line — what the customer saw there.
					'_panelr_price'       => !empty($item['points_paid']) ? 0.0 : (float) ($item['price'] ?? 0),
				];
				if (!empty($item['activation_id']))   $data['_panelr_activation_id'] = (int) $item['activation_id'];
				if (!empty($item['linked_username'])) $data['_panelr_line_label']    = (string) $item['linked_username'];
				if (!empty($item['points_paid']))     $data['_panelr_credits_paid']  = (int) $item['points_paid'];

				$key = Panelr_Helpers::add_plan_to_cart($wc_id, 1, $data);
				if ($key) {
					$added++;
					$lines[$key] = ['wc_id' => $wc_id, 'qty' => 1, 'data' => $data];
				}
			}
		}
		if (!$added) {
			return __('That order could not be loaded into the cart. Please contact us.', 'panelr-for-woocommerce');
		}

		$pm = $o['payment_method'] ?? null;
		Panelr_Session::set(self::SESSION_KEY, [
			'ref'         => $ref,
			'token'       => $token,
			'method_id'   => (int) ($pm['id'] ?? 0),
			'method_name' => (string) ($pm['name'] ?? ''),
			'manual'      => $pm && empty($pm['is_automated']) && (($pm['mode'] ?? '') === 'manual'),
			'order_total' => $total,
			'coupon'      => $o['coupon'] ?? null,
			'bundles'     => (array) ($o['bundles'] ?? []),
			'adjustment'  => $o['adjustment'] ?? null,
			'email'       => (string) ($o['customer_email'] ?? ''),
			'name'        => (string) ($o['customer_name'] ?? ''),
			'currency'    => (string) ($o['currency'] ?? ''),
			'lines'       => $lines,
			'at'          => time(),
		]);

		// Their details, so checkout is a matter of paying.
		if (WC()->customer) {
			$email = (string) ($o['customer_email'] ?? '');
			$name  = trim((string) ($o['customer_name'] ?? ''));
			if ($email) WC()->customer->set_billing_email($email);
			if ($name) {
				$parts = preg_split('/\s+/', $name, 2);
				WC()->customer->set_billing_first_name($parts[0]);
				WC()->customer->set_billing_last_name($parts[1] ?? '');
			}
			WC()->customer->save();
		}
		return '';
	}

	// ── The cart stays the order ──────────────────────────────────────────

	private static bool $restoring = false;

	/** The hand-off in the session while it is fresh, whether or not the cart still carries every line. */
	private static function session_handoff(): ?array
	{
		$h = Panelr_Session::get(self::SESSION_KEY);
		if (!is_array($h) || empty($h['ref']) || empty($h['token']) || empty($h['lines'])) return null;
		if ((int) ($h['at'] ?? 0) < time() - DAY_IN_SECONDS) return null;
		return $h;
	}

	private static function is_handoff_line(string $key): bool
	{
		$h = self::session_handoff();
		return $h && isset($h['lines'][$key]);
	}

	private static function locked_notice(): void
	{
		if (!function_exists('wc_add_notice') || !function_exists('wc_has_notice')) return;
		$msg = __('This order was priced on our site and is paid as it is. To change it, start again there.', 'panelr-for-woocommerce');
		if (!wc_has_notice($msg, 'notice')) wc_add_notice($msg, 'notice');
	}

	/** A line taken out or resized in the store cart is put back. */
	public static function restore_lines(WC_Cart $cart): void
	{
		if ((is_admin() && !defined('DOING_AJAX')) || self::$restoring) return;
		$h = self::session_handoff();
		if (!$h) return;
		self::$restoring = true;
		$contents = $cart->get_cart();
		$changed  = false;
		foreach ((array) $h['lines'] as $key => $line) {
			if (!isset($contents[$key])) {
				$new = Panelr_Helpers::add_plan_to_cart((int) $line['wc_id'], (int) $line['qty'], (array) $line['data']);
				if ($new && $new !== $key) {
					$h['lines'][$new] = $line;
					unset($h['lines'][$key]);
					Panelr_Session::set(self::SESSION_KEY, $h);
				}
				$changed = true;
			} elseif ((int) $contents[$key]['quantity'] !== (int) $line['qty']) {
				$cart->set_quantity($key, (int) $line['qty'], false);
				$changed = true;
			}
		}
		// Anything that is not the order (added by a form the filter did not
		// cover, or by the block cart) comes out again.
		foreach ($cart->get_cart() as $key => $item) {
			if (!isset($h['lines'][$key])) {
				$cart->remove_cart_item($key);
				$changed = true;
			}
		}
		self::$restoring = false;
		if ($changed) self::locked_notice();
	}

	public static function restore_after_removal($key, $cart): void
	{
		if ($cart instanceof WC_Cart && self::is_handoff_line((string) $key)) {
			self::restore_lines($cart);
		}
	}

	public static function no_remove_link($link, $key)
	{
		return self::is_handoff_line((string) $key) ? '' : $link;
	}

	public static function fixed_quantity($html, $key, $item)
	{
		return self::is_handoff_line((string) $key) ? '<span class="panelr-handoff-qty">' . (int) ($item['quantity'] ?? 1) . '</span>' : $html;
	}

	/** The block cart offers no quantity control on a handed-off line either. */
	public static function block_quantity_editable($editable, $product, $cart_item)
	{
		return self::is_handoff_line((string) ($cart_item['key'] ?? '')) ? false : $editable;
	}

	public static function refuse_quantity_change($passed, $key, $values, $quantity)
	{
		if (self::is_handoff_line((string) $key) && (int) $quantity !== (int) ($values['quantity'] ?? 0)) {
			self::locked_notice();
			return false;
		}
		return $passed;
	}

	public static function refuse_add($passed, $product_id)
	{
		if (self::$restoring) return $passed;
		$h = self::session_handoff();
		if (!$h) return $passed;
		// The order's own plans pass (the cart is re-validated from the session
		// through this same filter); anything else does not.
		foreach ((array) $h['lines'] as $line) {
			$own = wc_get_product((int) $line['wc_id']);
			if (!$own) continue;
			if ((int) $product_id === $own->get_id() || (int) $product_id === (int) $own->get_parent_id()) return $passed;
		}
		self::locked_notice();
		return false;
	}

	/** Block/classic checkout may re-save the customer; keep the handed-off email in place. */
	public static function keep_customer_details($post_data): void
	{
		$h = self::current();
		if (!$h || !WC()->customer || !$h['email']) return;
		if (!WC()->customer->get_billing_email()) {
			WC()->customer->set_billing_email($h['email']);
		}
	}

	// ── Prices and fees ───────────────────────────────────────────────────

	/** Each handed-off line costs what Panelr said it costs. */
	public static function apply_prices(WC_Cart $cart): void
	{
		if (is_admin() && !defined('DOING_AJAX')) return;
		foreach ($cart->get_cart() as $item) {
			if (isset($item['_panelr_price']) && $item['data'] instanceof WC_Product) {
				$item['data']->set_price((float) $item['_panelr_price']);
			}
		}
	}

	/** The order's own coupon and fee, as WooCommerce fees, so the total equals Panelr's. */
	public static function add_fees(WC_Cart $cart, array $h): void
	{
		foreach ((array) ($h['bundles'] ?? []) as $b) {
			if ((float) ($b['discount'] ?? 0) > 0) {
				$cart->add_fee((string) ($b['label'] ?? $b['name'] ?? __('Bundle', 'panelr-for-woocommerce')), -(float) $b['discount'], false);
			}
		}
		$coupon = $h['coupon'] ?? null;
		if ($coupon && (float) ($coupon['discount'] ?? 0) > 0) {
			$cart->add_fee(sprintf(
				/* translators: %s: coupon code */
				__('Coupon %s', 'panelr-for-woocommerce'),
				strtoupper((string) $coupon['code'])
			), -(float) $coupon['discount'], false);
		}
		$adj = $h['adjustment'] ?? null;
		if ($adj && (float) ($adj['amount'] ?? 0) > 0) {
			$cart->add_fee(
				(string) ($adj['label'] ?: ucfirst((string) $adj['direction'])),
				$adj['direction'] === 'fee' ? (float) $adj['amount'] : -(float) $adj['amount'],
				false
			);
		}
	}

	/** Gateways mapped to the method the customer chose on Panelr. Empty = no restriction. */
	public static function allowed_gateways(array $h): array
	{
		$method_id = (int) ($h['method_id'] ?? 0);
		if (!$method_id) return [];
		$out = [];
		foreach (Panelr_Helpers::payment_map() as $gateway => $mapped) {
			if ((int) $mapped === $method_id) $out[] = (string) $gateway;
		}
		return $out;
	}

	// ── Shortcode ─────────────────────────────────────────────────────────

	/** Shown only when the receiver did not redirect: an error, or a bare visit. */
	public static function render($atts = []): string
	{
		wp_enqueue_script('panelr-common');
		$error = Panelr_Session::get('panelr_handoff_error');
		Panelr_Session::forget('panelr_handoff_error');
		return Panelr_Template::render('checkout-landing', [
			'error'      => is_string($error) ? $error : '',
			'panelr_url' => Panelr_API::instance()->base_url(),
			'shop_url'   => wc_get_page_permalink('shop'),
		]);
	}
}
