<?php
defined('ABSPATH') || exit;

/**
 * What Panelr sells besides plans: products that ship, and bundles.
 *
 * A product is a simple WooCommerce product joined by _panelr_product_id and
 * marked _panelr_kind = physical. A bundle is a simple product joined by
 * _panelr_bundle_id and marked _panelr_kind = bundle. Panelr decides the
 * price, the stock, what a product may be bought with and where the store
 * ships; this class lists them, lets the customer choose, and reads every
 * figure from Panelr's quote.
 *
 * A store whose Panelr lists no products and no bundles never reaches any of
 * this: nothing is created, shown or asked.
 */
class Panelr_Shop
{
	const REFRESH_HOOK    = 'panelr_refresh_shop';
	const REFRESH_EVERY   = 15 * MINUTE_IN_SECONDS;
	const COUNT_OPTION    = 'panelr_shop_count';
	const SHIPS_TO_OPTION = 'panelr_ships_to';

	public static function init(): void
	{
		add_action(self::REFRESH_HOOK,                             [__CLASS__, 'refresh']);
		add_action('woocommerce_before_add_to_cart_button',        [__CLASS__, 'render_chooser']);
		add_action('woocommerce_single_product_summary',           [__CLASS__, 'render_bundle_contents'], 25);
		add_action('woocommerce_after_shop_loop_item_title',       [__CLASS__, 'render_bundle_contents'], 15);
		add_filter('woocommerce_add_to_cart_validation',           [__CLASS__, 'validate_add'], 10, 3);
		add_action('woocommerce_store_api_validate_add_to_cart',   [__CLASS__, 'validate_add_store_api'], 10, 2);
		add_filter('woocommerce_product_supports',                 [__CLASS__, 'card_supports'], 10, 3);
		add_filter('woocommerce_product_add_to_cart_url',          [__CLASS__, 'card_url'], 10, 2);
		add_filter('woocommerce_product_add_to_cart_text',         [__CLASS__, 'card_text'], 10, 2);
		add_action('woocommerce_before_calculate_totals',          [__CLASS__, 'apply_prices'], 22);
		add_action('woocommerce_cart_loaded_from_session',         [__CLASS__, 'attach_kinds'], 5);
	}

	// ── What is what ──────────────────────────────────────────────────────

	/** True once a sync has listed a product or a bundle. */
	public static function has_any(): bool
	{
		return (int) get_option(self::COUNT_OPTION, 0) > 0;
	}

	/** 'product', 'bundle', or '' for anything else (a plan, the store's own goods). */
	public static function kind($product): string
	{
		if (!$product instanceof WC_Product) $product = $product ? wc_get_product((int) $product) : null;
		if (!$product) return '';
		$kind = (string) $product->get_meta('_panelr_kind');
		return $kind === 'physical' ? 'product' : ($kind === 'bundle' ? 'bundle' : '');
	}

	/** Panelr's id for a product or a bundle. */
	public static function panelr_id(WC_Product $product): int
	{
		return (int) $product->get_meta(self::kind($product) === 'bundle' ? '_panelr_bundle_id' : '_panelr_product_id');
	}

	/** 'product', 'bundle', or '' for a cart line. */
	public static function item_kind(array $item): string
	{
		$kind = (string) ($item['_panelr_shop'] ?? '');
		if ($kind !== '') return $kind;
		return isset($item['data']) ? self::kind($item['data']) : '';
	}

	public static function cart_has_shop(?WC_Cart $cart = null): bool
	{
		$cart = $cart ?: WC()->cart;
		if (!$cart) return false;
		foreach ($cart->get_cart() as $item) {
			if (self::item_kind($item) !== '') return true;
		}
		return false;
	}

	/** A cart line with something on it that ships. */
	public static function item_ships(array $item): bool
	{
		return self::item_kind($item) !== '' && isset($item['data']) && $item['data'] instanceof WC_Product && $item['data']->needs_shipping();
	}

	public static function cart_ships(?WC_Cart $cart = null): bool
	{
		$cart = $cart ?: WC()->cart;
		if (!$cart) return false;
		foreach ($cart->get_cart() as $item) {
			if (self::item_ships($item)) return true;
		}
		return false;
	}

	/** The WooCommerce product for a Panelr product or bundle, any status. 0 when there is none. */
	public static function find(string $kind, int $id): int
	{
		if (!$id) return 0;
		$posts = get_posts([
			'post_type'      => 'product',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the join key between Panelr and WooCommerce
			'meta_query'     => [
				['key' => $kind === 'bundle' ? '_panelr_bundle_id' : '_panelr_product_id', 'value' => (string) $id],
				['key' => '_panelr_kind', 'value' => $kind === 'bundle' ? 'bundle' : 'physical'],
			],
		]);
		return $posts ? (int) $posts[0] : 0;
	}

	/**
	 * Every product and bundle synced from Panelr, for the settings page.
	 * @return array<int, array{wc_id:int,kind:string,panelr_id:int,name:string,price:float,status:string,sold_out:bool,removed_at:string}>
	 */
	public static function rows(): array
	{
		$posts = get_posts([
			'post_type'      => 'product',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'meta_key'       => '_panelr_kind', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a store has a handful of these
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'orderby'        => 'title',
			'order'          => 'ASC',
		]);
		$rows = [];
		foreach ($posts as $post_id) {
			$product = wc_get_product($post_id);
			$kind    = $product ? self::kind($product) : '';
			if ($kind === '') continue;
			$rows[] = [
				'wc_id'      => (int) $post_id,
				'kind'       => $kind,
				'panelr_id'  => self::panelr_id($product),
				'name'       => $product->get_name(),
				'price'      => (float) $product->get_price(),
				'status'     => $product->get_status(),
				'sold_out'   => $product->get_stock_status() === 'outofstock',
				'removed_at' => (string) $product->get_meta('_panelr_removed_at'),
			];
		}
		return $rows;
	}

	// ── Sync ──────────────────────────────────────────────────────────────

	/**
	 * Read Panelr's shop list and bring the store in line with it. Called on
	 * every sync, whether or not the list holds anything: asking is how the
	 * store tells Panelr it can take an order that ships.
	 *
	 * Null when Panelr has no shop list (an older Panelr) or could not be
	 * asked: the products the store has are left as they are.
	 *
	 * @return array{created:int,updated:int,drafted:int,gone:string[],count:int}|null
	 */
	public static function sync(bool $overwrite): ?array
	{
		$result = Panelr_API::instance()->get_shop();
		if (!$result['ok'] || !is_array($result['data'])) return null;
		$shop = $result['data'];

		$use_cats = Panelr_Helpers::bool_option('panelr_product_categories', '1');
		$created  = 0;
		$updated  = 0;
		$seen     = [];

		foreach ((array) ($shop['products'] ?? []) as $p) {
			if (empty($p['product_id'])) continue;
			[$product, $is_new] = self::write('product', $p, $overwrite, $use_cats);
			$seen[] = $product->get_id();
			$is_new ? $created++ : $updated++;
		}
		foreach ((array) ($shop['bundles'] ?? []) as $b) {
			if (empty($b['bundle_id'])) continue;
			[$product, $is_new] = self::write('bundle', $b, $overwrite, $use_cats);
			$seen[] = $product->get_id();
			$is_new ? $created++ : $updated++;
		}

		// Gone from Panelr: draft, with a note. Never deleted.
		$gone = [];
		foreach (self::rows() as $row) {
			if (in_array($row['wc_id'], $seen, true) || $row['status'] === 'draft' || $row['status'] === 'trash') continue;
			$product = wc_get_product($row['wc_id']);
			if (!$product) continue;
			$product->set_status('draft');
			$product->update_meta_data('_panelr_removed_at', current_time('mysql', true));
			$product->save();
			$gone[] = $row['name'];
		}

		$count = count($seen);
		self::set_count($count);
		self::set_ships_to((array) ($shop['ships_to'] ?? []));
		self::schedule($count > 0);

		return ['created' => $created, 'updated' => $updated, 'drafted' => count($gone), 'gone' => $gone, 'count' => $count];
	}

	/**
	 * How many products and bundles Panelr lists. The first one switches the
	 * shipping rate on, and WooCommerce keeps a count of its shipping methods:
	 * that count is started over so the cart asks for an address straight away.
	 */
	private static function set_count(int $count): void
	{
		$was = (int) get_option(self::COUNT_OPTION, 0);
		// A store that has never had a product or a bundle keeps no record of it.
		if ($count > 0 || get_option(self::COUNT_OPTION, null) !== null) update_option(self::COUNT_OPTION, $count, true);
		if (($was > 0) !== ($count > 0) && class_exists('WC_Cache_Helper')) {
			WC_Cache_Helper::get_transient_version('shipping', true);
		}
	}

	/** Keep prices and stock current between syncs, or stop once the store has nothing from the shop. */
	private static function schedule(bool $on): void
	{
		if (!function_exists('as_next_scheduled_action')) return;
		$next = as_next_scheduled_action(self::REFRESH_HOOK, [], 'panelr');
		if ($on && !$next) {
			as_schedule_recurring_action(time() + self::REFRESH_EVERY, self::REFRESH_EVERY, self::REFRESH_HOOK, [], 'panelr');
		} elseif (!$on && $next) {
			as_unschedule_all_actions(self::REFRESH_HOOK, [], 'panelr');
		}
	}

	/**
	 * Between syncs: the price and the stock of what is already listed, and
	 * where the store ships. Nothing is added or set to draft here; that is
	 * the store owner's Sync.
	 */
	public static function refresh(): void
	{
		if (!self::has_any()) return;
		$result = Panelr_API::instance()->get_shop();
		if (!$result['ok'] || !is_array($result['data'])) return;
		foreach (['product' => 'products', 'bundle' => 'bundles'] as $kind => $list) {
			foreach ((array) ($result['data'][$list] ?? []) as $row) {
				$wc_id   = self::find($kind, (int) ($row[$kind === 'bundle' ? 'bundle_id' : 'product_id'] ?? 0));
				$product = $wc_id ? wc_get_product($wc_id) : null;
				if (!$product) continue;
				$sold   = $kind === 'product' ? self::clean_sold_with((array) ($row['sold_with'] ?? [])) : null;
				$before = [(string) $product->get_regular_price('edit'), (string) $product->get_sale_price('edit'), $product->get_stock_status('edit'), $product->get_meta('_panelr_sold_with')];
				self::write_price_and_stock($product, $kind, $row);
				if ($sold !== null) $product->update_meta_data('_panelr_sold_with', $sold);
				$after  = [(string) $product->get_regular_price('edit'), (string) $product->get_sale_price('edit'), $product->get_stock_status('edit'), $sold ?? $before[3]];
				// Saved only when something changed, so a quiet shop is not rewritten every few minutes.
				if (wp_json_encode($before) !== wp_json_encode($after)) $product->save();
			}
		}
		self::set_ships_to((array) ($result['data']['ships_to'] ?? []));
	}

	/**
	 * Create or update the WooCommerce product for one entry of the shop list.
	 * @return array{0: WC_Product, 1: bool} the saved product, and whether it is new
	 */
	private static function write(string $kind, array $row, bool $overwrite, bool $use_cats): array
	{
		$id      = (int) $row[$kind === 'bundle' ? 'bundle_id' : 'product_id'];
		$wc_id   = self::find($kind, $id);
		$product = $wc_id ? wc_get_product($wc_id) : null;
		$is_new  = !$product;
		if ($is_new) {
			$product = new WC_Product_Simple();
			$product->set_status('publish');
			$product->set_catalog_visibility('visible');
		}

		$name  = (string) ($row['name'] ?? '');
		$short = (string) ($row['description'] ?? '');
		$long  = (string) ($row['long_description'] ?? '');

		// The store owner's own edits stay, as for plans, unless they chose to
		// have a sync replace them. The price is the exception: it is Panelr's.
		$last_name = (string) $product->get_meta('_panelr_synced_name');
		if ($name !== '' && ($is_new || $overwrite || $last_name === '' || $product->get_name() === $last_name)) {
			$product->set_name($name);
		}
		if (Panelr_Helpers::bool_option('panelr_sync_descriptions', '1')) {
			$last_short = (string) $product->get_meta('_panelr_synced_description');
			$last_long  = (string) $product->get_meta('_panelr_synced_long_description');
			if ($short !== '' && ($is_new || $overwrite || $product->get_short_description() === $last_short)) $product->set_short_description($short);
			if ($long !== '' && ($is_new || $overwrite || $product->get_description() === $last_long)) $product->set_description($long);
		}

		self::write_price_and_stock($product, $kind, $row);
		$product->set_sold_individually(false);

		if ($kind === 'bundle') {
			$items = self::clean_bundle_items((array) ($row['items'] ?? []));
			$product->set_virtual(!array_filter($items, fn($i) => $i['ships']));
			$product->update_meta_data('_panelr_bundle_id', $id);
			$product->update_meta_data('_panelr_kind', 'bundle');
			$product->update_meta_data('_panelr_bundle_items', $items);
		} else {
			$product->set_virtual(false);
			$product->update_meta_data('_panelr_product_id', $id);
			$product->update_meta_data('_panelr_kind', 'physical');
			$product->update_meta_data('_panelr_sold_with', self::clean_sold_with((array) ($row['sold_with'] ?? [])));
			$product->update_meta_data('_panelr_free_shipping', !empty($row['free_shipping']) ? '1' : '0');
		}

		// Brought back by Panelr after being set to draft here.
		if ($product->get_meta('_panelr_removed_at')) {
			$product->delete_meta_data('_panelr_removed_at');
			if ($product->get_status() === 'draft') $product->set_status('publish');
		}

		if ($use_cats) self::file_under_category($product, (string) ($row['category'] ?? ''));
		self::write_picture($product, (string) ($row['image'] ?? ''), $is_new || $overwrite);

		$product->update_meta_data('_panelr_synced_name', $name);
		$product->update_meta_data('_panelr_synced_description', $short);
		$product->update_meta_data('_panelr_synced_long_description', $long);
		$product->update_meta_data('_panelr_synced_at', current_time('mysql', true));
		$product->save();
		return [$product, $is_new];
	}

	/** Panelr's price and whether there is any left. The store keeps no count of its own. */
	private static function write_price_and_stock(WC_Product $product, string $kind, array $row): void
	{
		$price   = round((float) ($row['price'] ?? 0), 2);
		$regular = $kind === 'bundle' ? round((float) ($row['regular_price'] ?? 0), 2) : 0.0;
		if ($regular > $price) {
			// A bundle that costs less than its parts: both prices, the way a store shows a saving.
			$product->set_regular_price((string) $regular);
			$product->set_sale_price((string) $price);
		} else {
			$product->set_regular_price((string) $price);
			$product->set_sale_price('');
		}
		$product->set_manage_stock(false);
		$product->set_backorders('no');
		$product->set_stock_status(!empty($row['sold_out']) ? 'outofstock' : 'instock');
		$product->update_meta_data('_panelr_synced_price', (string) $price);
	}

	/** Put the product in the category Panelr names (made on first use), and take it out of the one it named before. */
	private static function file_under_category(WC_Product $product, string $category): void
	{
		$last    = (int) $product->get_meta('_panelr_category_id');
		$term_id = 0;
		$category = trim($category);
		if ($category !== '' && taxonomy_exists('product_cat')) {
			$existing = term_exists($category, 'product_cat');
			if ($existing && !is_wp_error($existing)) {
				$term_id = (int) (is_array($existing) ? $existing['term_id'] : $existing);
			} else {
				$made    = wp_insert_term($category, 'product_cat');
				$term_id = is_wp_error($made) ? 0 : (int) $made['term_id'];
			}
		}
		if ($term_id === $last) return;
		$cats = array_map('intval', (array) $product->get_category_ids());
		if ($last) $cats = array_values(array_diff($cats, [$last]));
		if ($term_id && !in_array($term_id, $cats, true)) $cats[] = $term_id;
		$product->set_category_ids($cats);
		$product->update_meta_data('_panelr_category_id', $term_id);
	}

	/**
	 * Panelr's picture, copied into the media library once and again only when
	 * Panelr's picture changes. A picture the store owner chose themselves stays.
	 */
	private static function write_picture(WC_Product $product, string $url, bool $replace): void
	{
		if ($url === '' || $url === (string) $product->get_meta('_panelr_synced_image')) return;
		$ours    = (int) $product->get_meta('_panelr_image_id');
		$current = (int) $product->get_image_id();
		if ($current && $current !== $ours && !$replace) {
			// Their own picture: remember Panelr's so it is not fetched on every sync.
			$product->update_meta_data('_panelr_synced_image', $url);
			return;
		}
		$image_id = self::fetch_picture($url, $product->get_name());
		if (!$image_id) return;
		$product->set_image_id($image_id);
		$product->update_meta_data('_panelr_image_id', $image_id);
		$product->update_meta_data('_panelr_synced_image', $url);
	}

	/** Download a picture into the media library. 0 when it could not be fetched or is not a picture. */
	private static function fetch_picture(string $url, string $title): int
	{
		$path = (string) wp_parse_url($url, PHP_URL_PATH);
		$ext  = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
		if (!in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) return 0;

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = download_url($url, 20);
		if (is_wp_error($tmp)) {
			wc_get_logger()->warning('Could not fetch the picture ' . $url . ': ' . $tmp->get_error_message(), ['source' => Panelr_API::LOG_SOURCE]);
			return 0;
		}
		$file = ['name' => sanitize_file_name(basename($path)), 'tmp_name' => $tmp];
		$id   = media_handle_sideload($file, 0, $title);
		if (is_wp_error($id)) {
			wp_delete_file($tmp);
			wc_get_logger()->warning('Could not keep the picture ' . $url . ': ' . $id->get_error_message(), ['source' => Panelr_API::LOG_SOURCE]);
			return 0;
		}
		return (int) $id;
	}

	/** How a product is sold, kept on the product so its page needs no call to Panelr. */
	private static function clean_sold_with(array $sold): array
	{
		$mode = (string) ($sold['mode'] ?? 'alone');
		if (!in_array($mode, ['alone', 'allowed', 'required'], true)) $mode = 'alone';
		$services = [];
		foreach ((array) ($sold['services'] ?? []) as $svc) {
			$plans = [];
			foreach ((array) ($svc['plans'] ?? []) as $pl) {
				if (empty($pl['product_id'])) continue;
				$plans[] = [
					'id'     => (int) $pl['product_id'],
					'name'   => sanitize_text_field((string) ($pl['name'] ?? '')),
					'detail' => sanitize_text_field((string) ($pl['detail'] ?? '')),
					'price'  => round((float) ($pl['price'] ?? 0), 2),
					'with'   => round((float) ($pl['price_with_product'] ?? ($pl['price'] ?? 0)), 2),
				];
			}
			if (!$plans) continue;
			$services[] = [
				'id'       => (int) ($svc['plugin_id'] ?? 0),
				'name'     => sanitize_text_field((string) ($svc['name'] ?? '')),
				'required' => !empty($svc['required']),
				'plans'    => $plans,
			];
		}
		if (!$services) $mode = $mode === 'required' ? 'required' : 'alone';
		return ['mode' => $mode, 'one_from_each' => !empty($sold['one_from_each']), 'services' => $services];
	}

	private static function clean_bundle_items(array $items): array
	{
		$out = [];
		foreach ($items as $i) {
			$out[] = [
				'id'      => (int) ($i['product_id'] ?? 0),
				'name'    => sanitize_text_field((string) ($i['name'] ?? '')),
				'qty'     => max(1, (int) ($i['qty'] ?? 1)),
				'ships'   => !empty($i['ships']),
				'service' => sanitize_text_field((string) ($i['service'] ?? '')),
			];
		}
		return $out;
	}

	/** @return array<string,string> two-letter code => name */
	private static function clean_countries(array $countries): array
	{
		$out = [];
		foreach ($countries as $code => $name) {
			$code = strtoupper((string) $code);
			if (strlen($code) === 2) $out[$code] = sanitize_text_field((string) $name);
		}
		return $out;
	}

	/** Where Panelr says the store ships. Kept only once there is something to keep. */
	private static function set_ships_to(array $countries): void
	{
		$countries = self::clean_countries($countries);
		if ($countries || get_option(self::SHIPS_TO_OPTION, null) !== null) update_option(self::SHIPS_TO_OPTION, $countries, true);
	}

	/** The countries Panelr says the store ships to. Empty: no shipping areas set, nothing is narrowed. */
	public static function ships_to(): array
	{
		$list = get_option(self::SHIPS_TO_OPTION, []);
		return is_array($list) ? $list : [];
	}

	/**
	 * The WooCommerce product for an item of an order Panelr handed over,
	 * made on the spot when the store has not synced it. A product Panelr no
	 * longer lists is made from the order's own row and kept out of the shop.
	 * 0 when it cannot be made.
	 */
	public static function ensure(string $kind, int $id, array $row = []): int
	{
		$wc_id = self::find($kind, $id);
		if ($wc_id) return $wc_id;

		$overwrite = Panelr_Helpers::bool_option('panelr_sync_overwrite_edits', '0');
		$use_cats  = Panelr_Helpers::bool_option('panelr_product_categories', '1');
		// Asked once per request, however many items the store has not synced.
		static $result = null;
		if ($result === null) $result = $id ? Panelr_API::instance()->get_shop() : null;
		if ($result && $result['ok'] && is_array($result['data'])) {
			foreach ((array) ($result['data'][$kind === 'bundle' ? 'bundles' : 'products'] ?? []) as $entry) {
				if ((int) ($entry[$kind === 'bundle' ? 'bundle_id' : 'product_id'] ?? 0) !== $id) continue;
				[$product] = self::write($kind, $entry, $overwrite, $use_cats);
				self::set_count(max(1, (int) get_option(self::COUNT_OPTION, 0)));
				self::schedule(true);
				return $product->get_id();
			}
		}

		// Sold on Panelr, not listed any more (or the order names no id): a
		// product for this order only, never shown in the shop.
		$name = (string) ($row['name'] ?? '');
		if ($name === '') return 0;
		$ships   = $kind === 'product' || (bool) array_filter((array) ($row['parts'] ?? []), fn($p) => !empty($p['ships']));
		$key     = md5($kind . '|' . $id . '|' . $name . '|' . ($ships ? '1' : '0'));
		$posts   = get_posts(['post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => 1, 'fields' => 'ids', 'no_found_rows' => true, 'meta_key' => '_panelr_order_only', 'meta_value' => $key]); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one hidden product
		if ($posts) return (int) $posts[0];
		$product = new WC_Product_Simple();
		$product->set_name($name);
		$product->set_status('private');
		$product->set_catalog_visibility('hidden');
		$product->set_virtual(!$ships);
		$product->set_regular_price((string) round((float) ($row['price'] ?? 0), 2));
		$product->set_manage_stock(false);
		$product->update_meta_data('_panelr_order_only', $key);
		$product->save();
		return $product->get_id();
	}

	// ── The product page ──────────────────────────────────────────────────

	/** How a product is sold: mode, one_from_each, services (each with its plans). */
	public static function sold_with(WC_Product $product): array
	{
		$sold = $product->get_meta('_panelr_sold_with');
		if (!is_array($sold) || empty($sold['services'])) return ['mode' => is_array($sold) ? (string) ($sold['mode'] ?? 'alone') : 'alone', 'one_from_each' => false, 'services' => []];
		return $sold;
	}

	/** A plan of a product's choices, with its service: [plan, service], or null. */
	private static function plan_choice(array $sold, int $plan_id): ?array
	{
		foreach ($sold['services'] as $svc) {
			foreach ($svc['plans'] as $pl) {
				if ((int) $pl['id'] === $plan_id) return [$pl, $svc];
			}
		}
		return null;
	}

	/** The plans the customer chose on the product page, checked against how the product is sold. */
	private static function check_plans(WC_Product $product, array $plan_ids)
	{
		$sold = self::sold_with($product);
		$plan_ids = array_values(array_unique(array_filter(array_map('intval', $plan_ids))));
		if ($sold['mode'] === 'alone' || !$sold['services']) {
			if ($sold['mode'] === 'required') return new WP_Error('panelr_plan', __('This is sold only with a plan, and none is on offer right now.', 'panelr-for-woocommerce'));
			return [];
		}

		$by_service = [];
		foreach ($plan_ids as $plan_id) {
			$choice = self::plan_choice($sold, $plan_id);
			if (!$choice) return new WP_Error('panelr_plan', __('That plan is not offered with this. Please choose again.', 'panelr-for-woocommerce'));
			$sid = (int) $choice[1]['id'];
			if (isset($by_service[$sid])) {
				return new WP_Error('panelr_plan', sprintf(
					/* translators: %s: service name */
					__('Choose one plan on %s.', 'panelr-for-woocommerce'),
					self::service_label($choice[1])
				));
			}
			$by_service[$sid] = $plan_id;
		}
		if (!$sold['one_from_each'] && count($by_service) > 1) {
			return new WP_Error('panelr_plan', __('This goes with one plan. Please choose one.', 'panelr-for-woocommerce'));
		}
		if ($sold['mode'] === 'required') {
			$must = array_filter($sold['services'], fn($svc) => !empty($svc['required']));
			foreach ($must as $svc) {
				if (!isset($by_service[(int) $svc['id']])) {
					return new WP_Error('panelr_plan', sprintf(
						/* translators: %s: service name */
						__('Choose a plan on %s.', 'panelr-for-woocommerce'),
						self::service_label($svc)
					));
				}
			}
			if (!$by_service) return new WP_Error('panelr_plan', __('Choose a plan to go with this.', 'panelr-for-woocommerce'));
		}
		sort($plan_ids);
		return $plan_ids;
	}

	/** The name this store shows for a service of a product's choices. */
	private static function service_label(array $svc): string
	{
		return Panelr_Helpers::service_name((int) $svc['id']) ?: (string) $svc['name'];
	}

	/** The plans sent with the product page's form. */
	private static function posted_plans(): array
	{
		// WooCommerce's add-to-cart form carries no nonce; this only reads which plans were chosen, and keeps them as whole numbers.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
		return isset($_REQUEST['panelr_plan']) ? wp_parse_id_list(wp_unslash($_REQUEST['panelr_plan'])) : [];
	}

	public static function validate_add($passed, $product_id, $quantity = 1)
	{
		if (!$passed) return $passed;
		$product = wc_get_product((int) $product_id);
		if (!$product || self::kind($product) !== 'product') return $passed;
		// An order handed over by Panelr was checked there.
		if (Panelr_Handoff::restoring()) return $passed;
		$plans = self::check_plans($product, self::posted_plans());
		if (is_wp_error($plans)) {
			wc_add_notice($plans->get_error_message(), 'error');
			return false;
		}
		return $passed;
	}

	/** The block shop's own "Add to cart" cannot carry a plan: a product sold only with one is bought from its page. */
	public static function validate_add_store_api($product, $request): void
	{
		if (!$product instanceof WC_Product || self::kind($product) !== 'product') return;
		if (self::sold_with($product)['mode'] !== 'required') return;
		$message = __('Choose a plan to go with this on its own page.', 'panelr-for-woocommerce');
		if (class_exists('\Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('panelr_plan_required', esc_html($message), 400);
		}
		throw new \Exception(esc_html($message));
	}

	/** What a cart line of this product carries: its kind, and the plans chosen with it. */
	public static function cart_item_data(array $data, WC_Product $product): array
	{
		$kind = self::kind($product);
		if ($kind === '') return $data;
		$data['_panelr_shop']   = $kind;
		$data['_panelr_intent'] = 'purchase';
		if ($kind === 'product' && !isset($data['_panelr_with_plans'])) {
			$plans = self::check_plans($product, self::posted_plans());
			$data['_panelr_with_plans'] = is_wp_error($plans) ? [] : $plans;
		}
		return $data;
	}

	/** A cart kept from before its lines were marked: mark them from the product. */
	public static function attach_kinds(WC_Cart $cart): void
	{
		if (!self::has_any()) return;
		foreach ($cart->get_cart() as $key => $item) {
			if (!empty($item['_panelr_shop']) || !isset($item['data'])) continue;
			$kind = self::kind($item['data']);
			if ($kind === '') continue;
			$cart->cart_contents[$key]['_panelr_shop']   = $kind;
			$cart->cart_contents[$key]['_panelr_intent'] = 'purchase';
		}
	}

	/** A product sold with a plan is chosen on its own page, not added from a shop card. */
	private static function needs_choice($product): bool
	{
		return $product instanceof WC_Product && self::kind($product) === 'product' && self::sold_with($product)['mode'] === 'required' && $product->is_in_stock();
	}

	public static function card_supports($supports, $feature, $product)
	{
		return $feature === 'ajax_add_to_cart' && self::needs_choice($product) ? false : $supports;
	}

	public static function card_url($url, $product)
	{
		return self::needs_choice($product) ? $product->get_permalink() : $url;
	}

	public static function card_text($text, $product)
	{
		return self::needs_choice($product) ? sprintf(
			/* translators: %s: the word for a plan, lower case */
			__('Choose a %s', 'panelr-for-woocommerce'),
			strtolower(Panelr_Wording::term('plan'))
		) : $text;
	}

	/** "Monthly · 1 month · 1 connection" for a plan of a product's choices. */
	private static function plan_label(array $pl): string
	{
		$name = Panelr_Helpers::plan_name((int) $pl['id'], (string) $pl['name']);
		return $pl['detail'] !== '' && stripos($name, (string) $pl['detail']) === false ? $name . ' · ' . $pl['detail'] : $name;
	}

	/** A price as plain text, for a dropdown option or a line of words. */
	public static function plain_price(float $amount, string $currency = ''): string
	{
		return html_entity_decode(wp_strip_all_tags(wc_price($amount, $currency !== '' ? ['currency' => $currency] : [])), ENT_QUOTES, 'UTF-8');
	}

	/** The plan boxes on a product sold with a plan: a service box, then a plan box. */
	public static function render_chooser(): void
	{
		global $product;
		if (!$product instanceof WC_Product || self::kind($product) !== 'product') return;
		$sold = self::sold_with($product);
		if ($sold['mode'] === 'alone' || !$sold['services']) return;

		$services = [];
		foreach ($sold['services'] as $svc) {
			$plans = [];
			foreach ($svc['plans'] as $pl) {
				$text = self::plan_label($pl) . ': +' . self::plain_price((float) $pl['with']);
				if ((float) $pl['with'] < (float) $pl['price']) {
					$text .= ' ' . sprintf(
						/* translators: %s: price */
						__('(%s by itself)', 'panelr-for-woocommerce'),
						self::plain_price((float) $pl['price'])
					);
				}
				$plans[] = ['id' => (int) $pl['id'], 'text' => $text];
			}
			$services[] = ['id' => (int) $svc['id'], 'name' => self::service_label($svc), 'required' => $sold['mode'] === 'required' && !empty($svc['required']), 'plans' => $plans];
		}
		$fixed    = array_values(array_filter($services, fn($s) => $s['required']));
		$optional = array_values(array_filter($services, fn($s) => !$s['required']));
		// Sold only with a plan and no service is a must: the one box has to be filled.
		$must_pick = $sold['mode'] === 'required' && !$fixed;
		// One plan in all: a service marked as a must leaves nothing else to add.
		if (!$sold['one_from_each'] && $fixed) $optional = [];

		wp_enqueue_script('panelr-shop', PANELR_PLUGIN_URL . 'assets/js/shop.js', [], PANELR_VERSION, true);
		Panelr_Template::output('shop/chooser', [
			'fixed'     => $fixed,
			'optional'  => $optional,
			'must_pick' => $must_pick,
			'more'      => $sold['one_from_each'] && count($optional) > 1,
			'plan_word' => Panelr_Wording::term('plan'),
			'posted'    => self::posted_plans(),
		]);
	}

	/** What is in a bundle, one short line each, on its page and on its card. */
	public static function render_bundle_contents(): void
	{
		global $product;
		if (!$product instanceof WC_Product || self::kind($product) !== 'bundle') return;
		$items = $product->get_meta('_panelr_bundle_items');
		if (!is_array($items) || !$items) return;
		Panelr_Template::output('shop/bundle-contents', ['lines' => self::bundle_lines($items)]);
	}

	/** @return array<int, array{name:string,service:string}> */
	private static function bundle_lines(array $items): array
	{
		$lines = [];
		foreach ($items as $i) {
			$name = empty($i['ships']) ? Panelr_Helpers::plan_name((int) ($i['id'] ?? 0), (string) $i['name']) : (string) $i['name'];
			if ((int) ($i['qty'] ?? 1) > 1) $name = (int) $i['qty'] . ' × ' . $name;
			$lines[] = ['name' => $name, 'service' => empty($i['ships']) ? (string) ($i['service'] ?? '') : ''];
		}
		return $lines;
	}

	// ── The cart ──────────────────────────────────────────────────────────

	/**
	 * A cart line in the shape Panelr takes it, or null for a plan:
	 *   {"product_id": 12, "qty": 1}                        a product by itself
	 *   {"product_id": 12, "qty": 1, "with_plans": [5, 9]}  a product with its plans
	 *   {"bundle_id": 7, "qty": 1}                          a bundle
	 */
	public static function cart_item_row(array $item): ?array
	{
		$kind = self::item_kind($item);
		if ($kind === '' || !isset($item['data']) || !$item['data'] instanceof WC_Product) return null;
		$id  = (int) ($item['_panelr_shop_id'] ?? 0) ?: self::panelr_id($item['data']);
		$qty = max(1, (int) ($item['quantity'] ?? 1));
		if ($kind === 'bundle') return ['bundle_id' => $id, 'qty' => $qty];
		$row   = ['product_id' => $id, 'qty' => $qty];
		$plans = array_values(array_filter(array_map('intval', (array) ($item['_panelr_with_plans'] ?? []))));
		if ($plans) $row['with_plans'] = $plans;
		return $row;
	}

	/** Does anything on this order ship? */
	public static function order_ships(WC_Order $order): bool
	{
		foreach ($order->get_items() as $item) {
			if (is_a($item, 'WC_Order_Item_Product') && $item->get_meta('_panelr_ships') === '1') return true;
		}
		return false;
	}

	/**
	 * Where an order ships, as Panelr takes it, or null when nothing on it
	 * ships. The postal code is sent as WooCommerce collected it: empty where
	 * the country has none.
	 */
	public static function order_address(WC_Order $order): ?array
	{
		if (!self::order_ships($order)) return null;
		$from = $order->get_shipping_country() !== '' ? 'shipping' : 'billing';
		$get  = fn(string $field) => trim((string) $order->{'get_' . $from . '_' . $field}());
		return [
			'street'  => trim($get('address_1') . ' ' . $get('address_2')),
			'city'    => $get('city'),
			'state'   => $get('state'),
			'zip'     => $get('postcode'),
			'country' => strtoupper($get('country')),
		];
	}

	/** The same shape from an order's line, or null for a plan. */
	public static function order_item_row(WC_Order_Item_Product $item): ?array
	{
		$kind = (string) $item->get_meta('_panelr_shop');
		if ($kind === '') return null;
		$id  = (int) $item->get_meta('_panelr_shop_id');
		$qty = max(1, (int) $item->get_quantity());
		if (!$id) return null;
		if ($kind === 'bundle') return ['bundle_id' => $id, 'qty' => $qty];
		$row   = ['product_id' => $id, 'qty' => $qty];
		$plans = array_values(array_filter(array_map('intval', explode(',', (string) $item->get_meta('_panelr_with_plans')))));
		if ($plans) $row['with_plans'] = $plans;
		return $row;
	}

	/** One name for a row, so the same thing sent twice is told apart from two different things. */
	public static function row_key(array $row): string
	{
		if (!empty($row['bundle_id'])) return 'b' . (int) $row['bundle_id'];
		return 'p' . (int) $row['product_id'] . ':' . implode(',', (array) ($row['with_plans'] ?? []));
	}

	/** Where the cart ships: the customer's shipping country as soon as WooCommerce has one. */
	public static function ship_country(): string
	{
		if (!WC()->customer) return '';
		$country = strtoupper((string) WC()->customer->get_shipping_country());
		return strlen($country) === 2 ? $country : '';
	}

	/** Each line of a product or a bundle costs what Panelr's quote says it costs. */
	public static function apply_prices(WC_Cart $cart): void
	{
		if (is_admin() && !defined('DOING_AJAX')) return;
		if (!self::cart_has_shop($cart) || Panelr_Handoff::current()) return;
		$quote = Panelr_Cart::quote();
		foreach ($cart->get_cart() as $item) {
			if (self::item_kind($item) === '' || !$item['data'] instanceof WC_Product) continue;
			$price = is_array($quote) ? self::quoted_price($quote, $item) : null;
			$item['data']->set_price($price ?? self::listed_price($item));
		}
	}

	/** What one of this line costs in Panelr's quote, or null when the quote does not name it. */
	public static function quoted_price(array $quote, array $item): ?float
	{
		$row = self::cart_item_row($item);
		if ($row === null || !empty($quote['unsupported'])) return null;

		// Panelr names each row of the quote: a bundle by its id, a product by
		// its id and the plans bought with it. That is the match when it is there.
		$want_plans = array_map('intval', (array) ($row['with_plans'] ?? []));
		sort($want_plans);
		foreach ((array) ($quote['items'] ?? []) as $r) {
			if (!is_array($r) || !array_key_exists('bundle_id', $r) || !array_key_exists('product_id', $r)) continue;
			if (!empty($row['bundle_id'])) {
				if ((string) ($r['kind'] ?? '') === 'bundle' && (int) $r['bundle_id'] === (int) $row['bundle_id']) return round((float) $r['price'], 2);
				continue;
			}
			if ((int) $r['product_id'] !== (int) $row['product_id']) continue;
			$has_plans = array_map('intval', (array) ($r['with_plans'] ?? []));
			sort($has_plans);
			if ((string) ($r['kind'] ?? '') === ($want_plans ? 'product_with_plans' : 'product') && $has_plans === $want_plans) return round((float) $r['price'], 2);
		}

		// A Panelr whose rows carry no ids (or a row it could not name): the
		// row is found by what it holds and what it is called, as before.
		if (empty($row['bundle_id']) && empty($row['with_plans'])) {
			// By itself a product costs its own price, on whichever line carries it.
			foreach ((array) ($quote['lines'] ?? []) as $line) {
				if ((int) ($line['product_id'] ?? 0) === (int) $row['product_id'] && (string) ($line['intent'] ?? '') === 'purchase') return round((float) $line['price'], 2);
			}
			return null;
		}

		$rows = array_filter((array) ($quote['items'] ?? []), fn($r) => (string) ($r['kind'] ?? '') === (empty($row['bundle_id']) ? 'product_with_plans' : 'bundle'));
		if (empty($row['bundle_id'])) {
			$want = $row['with_plans'];
			sort($want);
			foreach ($rows as $r) {
				$device = 0;
				$plans  = [];
				foreach ((array) ($r['parts'] ?? []) as $part) {
					if (!empty($part['ships'])) $device = (int) $part['product_id']; else $plans[] = (int) $part['product_id'];
				}
				sort($plans);
				if ($device === (int) $row['product_id'] && $plans === $want) return round((float) $r['price'], 2);
			}
			return null;
		}

		// A bundle's row names what is in it and what it is called, not its id.
		$name  = (string) $item['data']->get_meta('_panelr_synced_name');
		$parts = self::parts_key(array_map(fn($i) => ['product_id' => $i['id'], 'qty' => $i['qty']], (array) $item['data']->get_meta('_panelr_bundle_items')));
		$by_name = null;
		$by_parts = null;
		foreach ($rows as $r) {
			$same_name  = $name !== '' && (string) ($r['name'] ?? '') === $name;
			$same_parts = $parts !== '' && self::parts_key((array) ($r['parts'] ?? [])) === $parts;
			if ($same_name && $same_parts) return round((float) $r['price'], 2);
			if ($same_name && $by_name === null) $by_name = round((float) $r['price'], 2);
			if ($same_parts && $by_parts === null) $by_parts = round((float) $r['price'], 2);
		}
		return $by_name ?? $by_parts;
	}

	private static function parts_key(array $parts): string
	{
		$out = [];
		foreach ($parts as $p) {
			if (empty($p['product_id'])) continue;
			$out[] = (int) $p['product_id'] . 'x' . max(1, (int) ($p['qty'] ?? 1));
		}
		sort($out);
		return implode('|', $out);
	}

	/** The price from the last sync: what the line costs until the quote says. */
	public static function listed_price(array $item): float
	{
		$product = $item['data'];
		$sale    = (string) $product->get_sale_price('edit');
		$price   = (float) ($sale !== '' ? $sale : $product->get_regular_price('edit'));
		if (self::item_kind($item) === 'product' && !empty($item['_panelr_with_plans'])) {
			$sold = self::sold_with($product);
			foreach ((array) $item['_panelr_with_plans'] as $plan_id) {
				$choice = self::plan_choice($sold, (int) $plan_id);
				if ($choice) $price += (float) $choice[0]['with'];
			}
		}
		return round($price, 2);
	}

	/** What a line holds, in words: a product's plans, or what is in a bundle. */
	public static function item_contents(array $item): array
	{
		$kind = self::item_kind($item);
		if ($kind === '' || !isset($item['data']) || !$item['data'] instanceof WC_Product) return [];
		if (!empty($item['_panelr_parts']) && is_array($item['_panelr_parts'])) {
			// Handed over by Panelr: the order's own words.
			return array_values(array_filter(array_map('strval', $item['_panelr_parts'])));
		}
		if ($kind === 'bundle') {
			$out = [];
			foreach (self::bundle_lines((array) $item['data']->get_meta('_panelr_bundle_items')) as $line) {
				$out[] = $line['service'] !== '' ? $line['name'] . ' (' . $line['service'] . ')' : $line['name'];
			}
			return $out;
		}
		$out  = [];
		$sold = self::sold_with($item['data']);
		foreach ((array) ($item['_panelr_with_plans'] ?? []) as $plan_id) {
			$choice = self::plan_choice($sold, (int) $plan_id);
			$out[]  = $choice
				? Panelr_Helpers::plan_name((int) $plan_id, (string) $choice[0]['name']) . ' (' . self::service_label($choice[1]) . ')'
				: Panelr_Helpers::plan_name((int) $plan_id, '');
		}
		return array_values(array_filter($out));
	}

	/**
	 * What a cart line holds, as the rows shown under its name: a bundle is
	 * one row ("Includes: A, B"); a product bought with plans has one row
	 * for each plan, named by its service ("Demo Panel: Monthly"), the way
	 * it was chosen on the product's page.
	 * @return array<int, array{0: string, 1: string}> label, words
	 */
	public static function item_rows(array $item): array
	{
		$kind = self::item_kind($item);
		if ($kind === '' || !isset($item['data']) || !$item['data'] instanceof WC_Product) return [];
		if ($kind === 'bundle') {
			$contents = self::item_contents($item);
			return $contents ? [[self::contents_label('bundle'), implode(', ', $contents)]] : [];
		}
		$rows = [];
		if (!empty($item['_panelr_plan_rows']) && is_array($item['_panelr_plan_rows'])) {
			// Handed over by Panelr: the order's own plans and services.
			foreach ($item['_panelr_plan_rows'] as $row) {
				$rows[] = [(string) ($row[0] ?? '') !== '' ? (string) $row[0] : self::contents_label('product'), (string) ($row[1] ?? '')];
			}
			return $rows;
		}
		$sold = self::sold_with($item['data']);
		foreach ((array) ($item['_panelr_with_plans'] ?? []) as $plan_id) {
			$choice = self::plan_choice($sold, (int) $plan_id);
			$name   = Panelr_Helpers::plan_name((int) $plan_id, $choice ? (string) $choice[0]['name'] : '');
			if ($name === '') continue;
			$rows[] = [$choice ? self::service_label($choice[1]) : self::contents_label('product'), $name];
		}
		return $rows;
	}

	/** The word in front of a line's contents: "Plan" under a product, "Includes" under a bundle. */
	public static function contents_label(string $kind): string
	{
		return $kind === 'bundle' ? __('Includes', 'panelr-for-woocommerce') : Panelr_Wording::term('plan');
	}

	// ── What Panelr's quote says about a cart with a product or a bundle ──

	/**
	 * Everything in the quote that stops this cart from being bought as it
	 * is, each in a sentence for the customer: something sold out or short
	 * and, when the order is being placed, a country the store does not
	 * ship to. (On the cart and checkout pages that last one is said where
	 * the shipping is shown, so the form stays open to choose another country.)
	 * @return string[]
	 */
	public static function quote_problems(array $quote, bool $placing = false): array
	{
		if (!empty($quote['unsupported'])) return [];
		$out = [];
		// WooCommerce's shipping is switched off on this store, so it would ask
		// for no address: an order that ships is not taken (the owner is told why).
		if (self::cart_ships() && !wc_shipping_enabled()) {
			$out[] = __('We cannot take an order that ships right now. Please contact us.', 'panelr-for-woocommerce');
		}
		foreach ((array) ($quote['notes'] ?? []) as $note) {
			if (is_string($note) && $note !== '') $out[] = $note;
		}
		// What Panelr could not sell. One it names only by number (a plan it no
		// longer has) is never shown as a number: the cart check takes that line
		// out by name, and anything left of the kind gets a plain sentence.
		$dropped  = array_filter(array_map('strval', (array) ($quote['dropped'] ?? [])));
		$numbered = array_filter($dropped, fn($d) => (bool) preg_match('/^product \d+$/', $d));
		$dropped  = array_diff($dropped, $numbered);
		if ($numbered) {
			$out[] = __('Something in your cart is no longer offered. Please take it out to continue.', 'panelr-for-woocommerce');
		}
		if ($dropped) {
			$out[] = sprintf(
				/* translators: %s: what cannot be sold, as Panelr names it */
				__('Part of your order cannot be sold as it is: %s.', 'panelr-for-woocommerce'),
				implode('; ', $dropped)
			);
		}
		$ship = (array) ($quote['shipping'] ?? []);
		if ($placing && !empty($ship['needed']) && !empty($ship['blocked'])) {
			$out[] = self::not_shipped_there();
		}
		return $out;
	}

	/** "We do not ship to Japan." */
	public static function not_shipped_there(): string
	{
		return sprintf(
			/* translators: %s: country name */
			__('We do not ship to %s.', 'panelr-for-woocommerce'),
			self::country_name(self::ship_country())
		);
	}

	public static function country_name(string $code): string
	{
		$code = strtoupper($code);
		$all  = WC()->countries ? WC()->countries->get_countries() : [];
		return (string) ($all[$code] ?? (self::ships_to()[$code] ?? $code));
	}

	/** Panelr's own sentence, without the "Item 2:" it puts in front for whoever sent the list. */
	public static function customer_sentence(string $error): string
	{
		$error = trim((string) preg_replace('/^Item \d+:\s*/', '', $error));
		return $error === '' ? '' : ucfirst($error);
	}

	// ── The order pages ───────────────────────────────────────────────────

	/**
	 * An order from get_work_order or get_work_orders the way its page shows
	 * it, or null for an order with nothing from the shop on it (which is
	 * shown exactly as before).
	 *
	 * @return array{rows: array<int, array>, shipping: ?float, refund_due: float, refunded: float, discounts: array}|null
	 */
	public static function order_view(array $order): ?array
	{
		$items = $order['order_items'] ?? null;
		if (!is_array($items) || !$items) return null;

		$items    = array_values($items);
		$status   = (string) ($order['status'] ?? '');
		$ship     = is_array($order['shipping'] ?? null) ? $order['shipping'] : null;
		$currency = (string) ($order['currency'] ?? get_woocommerce_currency());

		// What the store could not fill. Panelr says which row each one is
		// (order_item); one it did not place, and every one from a Panelr
		// that does not say, is placed by its product as before.
		$placed   = [];   // row => what was not filled on it
		$unplaced = [];   // product id => what was not filled
		foreach ((array) ($order['unfilled'] ?? []) as $u) {
			if (isset($u['order_item']) && is_numeric($u['order_item']) && isset($items[(int) $u['order_item']])) {
				$placed[(int) $u['order_item']][] = $u;
			} else {
				$unplaced[(int) ($u['product_id'] ?? 0)][] = $u;
			}
		}

		$rows = [];
		foreach ($items as $index => $it) {
			$kind  = (string) ($it['kind'] ?? 'plan');
			$parts = (array) ($it['parts'] ?? []);
			$ships = $kind === 'product' || (bool) array_filter($parts, fn($p) => !empty($p['ships']));
			$plans = $kind === 'plan' || (bool) array_filter($parts, fn($p) => empty($p['ships']));

			$out = $placed[$index] ?? [];
			$ids = $parts ? array_map(fn($p) => (int) ($p['product_id'] ?? 0), $parts) : [(int) ($it['product_id'] ?? 0)];
			foreach ($ids as $pid) {
				if (!empty($unplaced[$pid])) $out[] = array_shift($unplaced[$pid]);
			}

			$note = [];
			if ($parts) {
				$note[] = self::parts_line($parts);
			} elseif ($kind === 'plan') {
				$service = Panelr_Helpers::service_name((int) ($it['plugin_id'] ?? 0));
				if ($service !== '' && Panelr_Helpers::multi_service()) $note[] = $service;
				$intent = (string) ($it['intent'] ?? '');
				if ($intent !== '' && $intent !== 'new_activation') $note[] = Panelr_Helpers::intent_label($intent);
			}

			// Where the item stands: Panelr's own word for it when it sends one,
			// worked out from the order's status and its shipping when it does not.
			$told = is_array($it['status'] ?? null) && in_array((string) ($it['status']['state'] ?? '-'), ['done', 'waiting', 'not_filled', ''], true) ? $it['status'] : null;
			if ($told !== null) {
				$state = self::told_state($told, $kind, $parts, $ship);
			} elseif ($out) {
				$state = ['key' => 'out', 'label' => $ships && !$plans ? __('Could not be sent', 'panelr-for-woocommerce') : ($ships ? __('Could not be filled', 'panelr-for-woocommerce') : __('Could not be set up', 'panelr-for-woocommerce'))];
			} else {
				$state = self::item_state($status, $ships, $plans, $ship);
			}

			if ($state['key'] === 'shipped' && $ship) {
				$sent = trim((string) ($ship['carrier'] ?? '') . ' ' . (string) ($ship['tracking_number'] ?? ''));
				if ($sent !== '') $note[] = $sent;
			} elseif ($state['key'] === 'waiting' && $ship && (string) ($ship['waiting_note'] ?? '') !== '') {
				$note[] = (string) $ship['waiting_note'];
			}
			foreach ($out as $u) {
				$line = (string) ($u['reason'] ?? '');
				if ((float) ($u['refund'] ?? 0) > 0) {
					$money = self::plain_price((float) $u['refund'], $currency);
					$line  = trim($line . ($line !== '' ? ' · ' : '') . (!empty($u['refunded_at'])
						/* translators: %s: amount */
						? sprintf(__('%s refunded', 'panelr-for-woocommerce'), $money)
						/* translators: %s: amount */
						: sprintf(__('%s refund on its way', 'panelr-for-woocommerce'), $money)));
				}
				if ($line !== '') $note[] = $line;
			}

			$rows[] = [
				'name'  => (string) ($it['name'] ?? ''),
				'qty'   => max(1, (int) ($it['qty'] ?? 1)),
				'price' => (float) ($it['price'] ?? 0),
				'state' => $state,
				'note'  => implode(' · ', array_filter($note)),
			];
		}

		return [
			'rows'       => $rows,
			'shipping'   => array_key_exists('shipping_amount', $order) && ((float) $order['shipping_amount'] > 0 || $ship) ? (float) $order['shipping_amount'] : null,
			'refund_due' => (float) ($order['refund_due'] ?? 0),
			'refunded'   => (float) ($order['refunded'] ?? 0),
			// A product bundle's own price is inside its row already; only real discounts are rows of their own.
			'discounts'  => array_values(array_filter((array) ($order['bundles'] ?? []), fn($b) => (int) ($b['bundle_id'] ?? 0) > 0 && (float) ($b['discount'] ?? 0) > 0)),
		];
	}

	/** The words of a status without what follows the first " · " (Panelr adds the refund there). */
	private static function status_words(array $status): string
	{
		return trim(explode(' · ', (string) ($status['label'] ?? ''))[0]);
	}

	/**
	 * What is in a row, in one line. When Panelr says where each part stands
	 * and they do not all stand the same, each part carries its own word.
	 */
	private static function parts_line(array $parts): string
	{
		$words = array_map(fn($p) => is_array($p['status'] ?? null) ? self::status_words($p['status']) : '', $parts);
		$mixed = count(array_unique($words)) > 1;
		$out   = [];
		foreach (array_values($parts) as $i => $p) {
			$name  = ((int) ($p['qty'] ?? 1) > 1 ? (int) $p['qty'] . ' × ' : '') . (string) ($p['name'] ?? '');
			$out[] = $mixed && $words[$i] !== '' ? $name . ' (' . $words[$i] . ')' : $name;
		}
		return implode(', ', $out);
	}

	/**
	 * A row's status as Panelr sends it ({state: done | waiting | not_filled | '', label}),
	 * with the picture that goes with it. The words are Panelr's.
	 */
	private static function told_state(array $told, string $kind, array $parts, ?array $ship): array
	{
		$state = (string) ($told['state'] ?? '');
		$label = self::status_words($told);
		if ($state === '' || $label === '') return ['key' => '', 'label' => ''];
		if ($state === 'not_filled') return ['key' => 'out', 'label' => $label];

		// A bundle's or a product-with-plans' status is that of one of its parts:
		// a parcel or a plan. That part decides the picture.
		$parcel = $kind === 'product';
		foreach ($parts as $p) {
			$of = is_array($p['status'] ?? null) ? $p['status'] : null;
			if ($of && (string) ($of['state'] ?? '') === $state && (string) ($of['label'] ?? '') === (string) ($told['label'] ?? '')) {
				$parcel = !empty($p['ships']);
				break;
			}
		}
		if ($state === 'done') return ['key' => $parcel ? 'shipped' : 'active', 'label' => $label];
		if (!$parcel) return ['key' => 'setup', 'label' => $label];
		return ['key' => $ship && !empty($ship['waiting_stock']) ? 'waiting' : 'ready', 'label' => $label];
	}

	/**
	 * Where one item stands, from the order's status and its shipping.
	 * key: active | setup | ready | waiting | shipped | '' (nothing to say yet)
	 */
	private static function item_state(string $status, bool $ships, bool $plans, ?array $ship): array
	{
		$none = ['key' => '', 'label' => ''];
		if (in_array($status, ['pending', 'pending_payment', 'payment_failed', 'canceled', 'cancelled'], true)) return $none;
		$paid_not_done = in_array($status, ['payment_submitted', 'awaiting_webhook', 'queued', 'processing'], true);

		if ($plans && $paid_not_done && $status !== 'payment_submitted') {
			return ['key' => 'setup', 'label' => __('Being set up', 'panelr-for-woocommerce')];
		}
		if ($ships && $ship) {
			$state = (string) ($ship['state'] ?? '');
			if ($state === 'shipped') return ['key' => 'shipped', 'label' => __('Shipped', 'panelr-for-woocommerce')];
			if ($state === 'to_ship') {
				return !empty($ship['waiting_stock'])
					? ['key' => 'waiting', 'label' => __('Waiting for stock', 'panelr-for-woocommerce')]
					: ['key' => 'ready', 'label' => __('Getting ready to ship', 'panelr-for-woocommerce')];
			}
			return $none;
		}
		if ($plans && $status === 'completed') return ['key' => 'active', 'label' => __('Active', 'panelr-for-woocommerce')];
		return $none;
	}

	/** A small picture for an item's status, drawn in the text's own color. */
	public static function state_icon(string $key): string
	{
		$paths = [
			'active'  => '<path d="M3 8.5l3.2 3.2L13 5" />',
			'setup'   => '<circle cx="8" cy="8" r="5.5" /><path d="M8 5v3l2 1.5" />',
			'ready'   => '<path d="M2 5.5l6-3 6 3v5l-6 3-6-3z" /><path d="M2 5.5l6 3 6-3M8 8.5v5" />',
			'waiting' => '<circle cx="8" cy="8" r="5.5" /><path d="M8 5v3l2 1.5" />',
			'shipped' => '<path d="M1.5 4h8v6.5h-8zM9.5 6.5h3l2 2v2h-5z" /><circle cx="4.5" cy="11.5" r="1.3" /><circle cx="11.5" cy="11.5" r="1.3" />',
			'out'     => '<path d="M4 4l8 8M12 4l-8 8" />',
		];
		if (!isset($paths[$key])) return '';
		return '<svg class="panelr-item-status__icon" width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths[$key] . '</svg>';
	}

	/** An item's status for a template: the picture and the words, or nothing. */
	public static function state_html(array $state): string
	{
		if (($state['key'] ?? '') === '' || ($state['label'] ?? '') === '') return '';
		return '<span class="panelr-item-status panelr-item-status--' . esc_attr($state['key']) . '">' . self::state_icon($state['key']) . ' ' . esc_html($state['label']) . '</span>';
	}

	/** The tags state_html() uses, for wp_kses. */
	public static function state_kses(): array
	{
		return [
			'span'   => ['class' => true],
			'svg'    => ['class' => true, 'width' => true, 'height' => true, 'viewbox' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'aria-hidden' => true, 'focusable' => true],
			'path'   => ['d' => true],
			'circle' => ['cx' => true, 'cy' => true, 'r' => true],
		];
	}
}
