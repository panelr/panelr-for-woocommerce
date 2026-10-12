<?php
defined('ABSPATH') || exit;

/**
 * Updates the WordPress way.
 *
 * A small manifest in Panelr's download folder says what the newest version
 * is and where its zip lives. WordPress does the rest: the Plugins page, the
 * Dashboard count, "View details", "Update now", and its own per-plugin
 * auto-update switch. Nothing here installs anything on its own.
 *
 * The manifest is a static file, not GitHub's API: unauthenticated GitHub
 * calls are rate limited per IP, and shared hosts put many stores behind one.
 */
class Panelr_Updates
{
	const MANIFEST_URL = 'https://cloud.panelr.app/downloads/panelr-for-woocommerce.json';
	const SLUG         = 'panelr-for-woocommerce';
	const TRANSIENT    = 'panelr_update_manifest';
	const TTL          = 12 * HOUR_IN_SECONDS;
	const RETRY_AFTER  = HOUR_IN_SECONDS;

	public static function init(): void
	{
		add_filter('pre_set_site_transient_update_plugins', [__CLASS__, 'inject_update']);
		add_filter('plugins_api',                            [__CLASS__, 'plugin_information'], 10, 3);
		add_filter('auto_update_plugin',                     [__CLASS__, 'auto_update'], 10, 2);
		add_action('admin_init',                             [__CLASS__, 'maybe_check_now']);
		add_action('upgrader_process_complete',              [__CLASS__, 'after_upgrade'], 10, 2);
	}

	public static function basename(): string
	{
		return plugin_basename(PANELR_PLUGIN_FILE);
	}

	/** Where the manifest is read from; PANELR_UPDATE_URL in wp-config.php points it elsewhere (a test server). */
	public static function manifest_url(): string
	{
		return defined('PANELR_UPDATE_URL') && PANELR_UPDATE_URL ? (string) PANELR_UPDATE_URL : self::MANIFEST_URL;
	}

	// ── The manifest ──────────────────────────────────────────────────────

	/**
	 * The manifest: version, download_url, requires, requires_php, tested,
	 * last_updated, sections{description, changelog}. Cached 12 hours; an
	 * hour when it could not be read. Null when it cannot be read.
	 */
	public static function manifest(bool $fresh = false): ?array
	{
		if (!$fresh) {
			$cached = get_transient(self::TRANSIENT);
			if (is_array($cached) && array_key_exists('data', $cached)) {
				return is_array($cached['data']) ? $cached['data'] : null;
			}
		}
		$data     = null;
		$response = wp_remote_get(self::manifest_url(), [
			'timeout' => 10,
			'headers' => ['Accept' => 'application/json'],
		]);
		if (!is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200) {
			$json = json_decode(wp_remote_retrieve_body($response), true);
			if (is_array($json) && !empty($json['version']) && !empty($json['download_url'])
				&& preg_match('/^\d+(\.\d+)*$/', (string) $json['version'])) {
				$data = $json;
			}
		}
		set_transient(self::TRANSIENT, ['data' => $data, 'at' => time()], $data ? self::TTL : self::RETRY_AFTER);
		return $data;
	}

	/** When the manifest was last read (or last failed to read), as a timestamp; 0 when never. */
	public static function last_checked(): int
	{
		$cached = get_transient(self::TRANSIENT);
		return is_array($cached) ? (int) ($cached['at'] ?? 0) : 0;
	}

	/** The newer version the manifest offers, or '' when this install is current. */
	public static function available(): string
	{
		$m = self::manifest();
		return $m && version_compare((string) $m['version'], PANELR_VERSION, '>') ? (string) $m['version'] : '';
	}

	/** Forget the manifest, read it again and re-run WordPress's own check. */
	public static function check_now(): void
	{
		delete_transient(self::TRANSIENT);
		self::manifest(true);
		// Re-saving the update transient runs inject_update() again without a
		// trip to WordPress.org for every other plugin.
		$current = get_site_transient('update_plugins');
		set_site_transient('update_plugins', is_object($current) ? $current : new stdClass());
	}

	// ── WordPress hooks ───────────────────────────────────────────────────

	/** The update, when the manifest's version is newer than this one. */
	public static function inject_update($transient)
	{
		if (!is_object($transient)) $transient = new stdClass();
		if (!isset($transient->response) || !is_array($transient->response))     $transient->response  = [];
		if (!isset($transient->no_update) || !is_array($transient->no_update))   $transient->no_update = [];

		$file = self::basename();
		$m    = self::manifest();
		if ($m && version_compare((string) $m['version'], PANELR_VERSION, '>')) {
			$transient->response[$file] = self::update_object($m);
			unset($transient->no_update[$file]);
		} else {
			unset($transient->response[$file]);
			// Listed as current, so the Plugins page offers WordPress's auto-update switch.
			$transient->no_update[$file] = self::update_object(['version' => PANELR_VERSION, 'download_url' => '']);
		}
		return $transient;
	}

	/**
	 * "7.1" in the manifest means the whole 7.1 series. WordPress compares the
	 * exact running version with it and would warn "not tested" on 7.1.3, so
	 * it is padded to the running version the way wordpress.org pads its own.
	 */
	private static function padded_tested(string $tested): string
	{
		$wp = (string) get_bloginfo('version');
		return $tested !== '' && strpos($wp, $tested . '.') === 0 ? $wp : $tested;
	}

	private static function update_object(array $m): object
	{
		$o               = new stdClass();
		$o->id           = 'cloud.panelr.app/' . self::SLUG;
		$o->slug         = self::SLUG;
		$o->plugin       = self::basename();
		$o->new_version  = (string) $m['version'];
		$o->url          = (string) ($m['homepage'] ?? 'https://github.com/panelr/panelr-for-woocommerce');
		$o->package      = (string) ($m['download_url'] ?? '');
		$o->icons        = [];
		$o->banners      = [];
		$o->banners_rtl  = [];
		$o->tested       = self::padded_tested((string) ($m['tested'] ?? ''));
		$o->requires     = (string) ($m['requires'] ?? '');
		$o->requires_php = (string) ($m['requires_php'] ?? '');
		$o->compatibility = new stdClass();
		return $o;
	}

	/** "View version x.y.z details" opens the usual modal with the changelog. */
	public static function plugin_information($result, $action, $args)
	{
		if ($action !== 'plugin_information' || !is_object($args) || (string) ($args->slug ?? '') !== self::SLUG) {
			return $result;
		}
		$m = self::manifest();
		if (!$m) return $result;

		$sections    = (array) ($m['sections'] ?? []);
		$description = (string) ($sections['description'] ?? '');
		if ($description === '') {
			$description = '<p>' . esc_html__('Connect your Panelr installation to WooCommerce: plans from every service, sign-in, renewals, trials, credits, coupons, support and apps.', 'panelr-for-woocommerce') . '</p>';
		}

		$info                 = new stdClass();
		$info->name           = 'Panelr for WooCommerce';
		$info->slug           = self::SLUG;
		$info->version        = (string) $m['version'];
		$info->author         = '<a href="https://panelr.app">Panelr</a>';
		$info->author_profile = 'https://panelr.app';
		$info->homepage       = (string) ($m['homepage'] ?? 'https://panelr.app');
		$info->requires       = (string) ($m['requires'] ?? '');
		$info->requires_php   = (string) ($m['requires_php'] ?? '');
		$info->tested         = self::padded_tested((string) ($m['tested'] ?? ''));
		$info->last_updated   = (string) ($m['last_updated'] ?? '');
		$info->download_link  = (string) $m['download_url'];
		$info->trunk          = (string) $m['download_url'];
		$info->sections       = [
			'description' => wp_kses_post($description),
			'changelog'   => wp_kses_post((string) ($sections['changelog'] ?? '')),
		];
		$info->banners  = [];
		$info->external = true;
		return $info;
	}

	/**
	 * WordPress's per-plugin auto-update choice stands. A host may default it
	 * with the panelr_auto_update filter (true to update, false to hold).
	 */
	public static function auto_update($update, $item)
	{
		if (!is_object($item) || (string) ($item->plugin ?? '') !== self::basename()) return $update;
		return apply_filters('panelr_auto_update', $update, $item);
	}

	/** "Check for updates now" on the Connection tab. */
	public static function maybe_check_now(): void
	{
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is checked right below
		if (empty($_GET['panelr_check_updates'])) return;
		if (!current_user_can('manage_options') || !check_admin_referer('panelr_check_updates')) return;
		self::check_now();
		wp_safe_redirect(admin_url('admin.php?page=panelr&tab=connection&panelr_checked=1'));
		exit;
	}

	/** Once this plugin was updated, the cached manifest is stale: forget it. */
	public static function after_upgrade($upgrader, $options): void
	{
		if (!is_array($options) || ($options['type'] ?? '') !== 'plugin') return;
		// The Plugins page updates in bulk ('plugins'); the classic update screen one at a time ('plugin').
		$plugins = (array) ($options['plugins'] ?? []);
		if (!empty($options['plugin'])) $plugins[] = (string) $options['plugin'];
		if (($options['action'] ?? '') === 'update' && !in_array(self::basename(), $plugins, true)) return;
		delete_transient(self::TRANSIENT);
	}
}
