# Changelog

## 2.0.10

For a Panelr with ways to watch and player codes. On an older Panelr the store works as it did on 2.0.9. No database change, no new setting.

- Ways to watch. A connection's Details in My Account shows the ways to watch set up in Panelr, each in its own box.
- Each box lists the devices it works on and where to get the app on each: a link or a Downloader code with a Copy button.
- The steps sit behind "How it works". Bold text and links show as marked in Panelr, and steps you laid out yourself show exactly as written.
- Ways to watch take the place of the "How to connect" block, so customers see the instructions once.
- Player codes. A connection's player code shows in its box with a Copy button.
- A customer whose connection has no code yet sees "Create My Code". One press creates the code and opens its steps.
- Only a first code is created, and only for a connection on the customer's own account.
- If the player app does not answer, the customer sees Panelr's message and can try again.
- Wording. The "Ways to watch" heading, "How it works", "Create My Code" and the sentence shown when there is no code yet can be changed on the Wording page.
- Tested with WordPress 7.2 and WooCommerce 11.3.

## 2.0.9

Pairs with Panelr 2.0.56 or later for physical products and bundles. A store that sells only plans works exactly as on 2.0.8, on any Panelr; nothing in it changes. No database change, no new setting.

- Products that ship. The products Panelr sells show in the shop after a sync, with Panelr's name, description, picture, category and price.
- Bundles. Panelr's bundles show in the shop as one item at one price, with what is in them listed on the page and in the cart.
- Plans with a product. A product sold with a plan asks for the service, then the plan, on its page. One sold only with a plan cannot be added without it.
- Stock. Panelr counts the stock. The shop shows in stock or sold out and is kept current between syncs.
- Shipping. Panelr prices the shipping. It shows as one Shipping line, and only the countries Panelr ships to can be chosen.
- Totals. The cart and the checkout charge exactly what Panelr prices, shipping included. A change in price or stock is shown before the payment is taken.
- Orders from Panelr's site. An order with a product or a bundle that is paid on the store arrives with the same items, shipping and address.
- Order pages. Each item shows where it stands: being set up, getting ready to ship, shipped with its tracking number. What could not be filled shows its refund.
- A WooCommerce order with something to ship is marked completed once the parcel has gone.
- Products tab. Products and bundles are listed with a For sale switch once Panelr has some.

## 2.0.8

No database change. One new option (`panelr_plan_quantities`, off by default). Pairs with Panelr 2.0.37 or later for extra-line bundles. Works unchanged against older Panelr.

- **Hand-off fix.** `Panelr_Handoff::build_cart()` makes one cart line per unit of every row (`qty` expanded), each at quantity 1 with a `_panelr_handoff_row` marker (`index.unit`) in its item data, so a sold-individually plan sits in the cart once per Panelr line instead of WooCommerce refusing the second row or cutting a quantity back to 1. The session snapshot keeps `qty` 1 per line, so `restore_lines()` and the quantity lock are unchanged. The block cart no longer offers a quantity control on a handed-off line (`woocommerce_store_api_product_quantity_editable`).
- **Several lines of one plan** (`panelr_plan_quantities`, Panelr → Products). On: `Panelr_Sync` creates plan products with `sold_individually` off, and `apply_quantities()` flips every synced plan product and service product to match, on save and on every sync; trial plans stay sold individually. The cart's quantity box works as WooCommerce's does; `cart_items()` already sends `qty` and Panelr makes one line per unit. Renewals and trial upgrades stay at quantity 1: `Panelr_Cart` renders a fixed quantity, refuses a change (`woocommerce_update_cart_validation`), tells the block cart the quantity is not editable, and `Panelr_Helpers::add_plan_to_cart()` (every renewal's way into the cart) pins the quantity to 1 and refuses a second line renewing a connection already in the cart. Off: identical to 2.0.7.
- **Bundle row wording.** `Panelr_Cart::bundle_row_name()` names a quote's bundle fee (and the rows in the cart totals box and the block cart box) after the matching `discount_lines[]` entry, where Panelr writes the plain-words version ("Bundle: Yearly (2 extra lines, 1 year, $5.00 off each extra line)"); `bundles[].name` is only the rule's bare name. Same wording as the hand-off checkout and Panelr's own.
- **Second-line price.** `Panelr_Cart::second_line_price()` quotes a plan at quantity 2 once (`quote_cart`; cached an hour per plan under the catalogue cache version, ten minutes after a failure, and nothing more asked in a request once Panelr fails) and returns what the second line costs when an extra-line bundle makes it cheaper. Shown on the plans grid (`plans.php`, `.panelr-plan__second`) and under the price on a simple product's page (`.panelr-second-line`), only while the setting is on. `quote_cart` answers now carry `lines` and `extra` per `bundles[]` row; absent on older Panelr and never needed by the plugin.
- **Updates.** `Panelr_Updates` reads `https://cloud.panelr.app/downloads/panelr-for-woocommerce.json` (cached 12 hours, an hour after a failure; `PANELR_UPDATE_URL` in wp-config.php overrides the address), adds the plugin to `update_plugins` through `pre_set_site_transient_update_plugins` when the manifest version is newer (and to `no_update` otherwise, so WordPress offers its auto-update switch), answers `plugins_api` for "View details", and leaves auto-updates to WordPress's own per-plugin choice; filter `panelr_auto_update` lets a host default it. Loaded before the WooCommerce check so an update still shows with WooCommerce off. Connection tab: version state, "Check for updates now" (re-reads the manifest and re-runs the check without a WordPress.org round trip), and a link to the Plugins page when a version is available. The manifest's `tested` ("7.1") is padded to the running WordPress version when it is in that series, as wordpress.org does, so the details modal shows no "not tested" warning on 7.1.x. The manifest and the zip are written by the release flow; the zip unpacks to `panelr-for-woocommerce/`.

## 2.0.7

No database change. Pairs with Panelr 2.0.9 (`quote_cart`, bundle discounts, scoped coupons, bouquet groups). Works unchanged against older Panelr.

- **Panelr prices the cart.** `Panelr_Cart::quote()` calls `quote_cart` with the cart's lines (each with the store's own `unit_price`), the applied Panelr code, the signed-in email and the mapped method id; the answer is cached in the WC session per cart hash for ten minutes. `add_fees()` adds one negative fee per bundle, then the coupon when `coupon.valid`, then the method adjustment from the quote. `validate_cart()` removes lines Panelr reports as `dropped_which` and, when Panelr cannot be reached and no cached quote exists for this cart, adds an error notice so checkout waits. `ajax_apply_coupon()` still uses `validate_coupon` for the quick rejection, then the quote decides the amount and refuses a code that does not apply to this cart.
- **Older Panelr.** A 404 "Unknown action" for `quote_cart` sets a day-long transient (`Panelr_API::unsupported()`); the store then prices carts as 2.0.6 did and an admin notice says so. Refresh on the Connection tab clears it.
- **Hand-off orders** carry `bundles` from `get_work_order` and add them as fees before the coupon.
- **Order sends** carry `unit_price` per item; `create_work_order` / `complete_order` answers stamp `_panelr_bundle_discount`, `_panelr_coupon_discount`, `_panelr_order_total`, and an order note records any difference from what the store charged (WooCommerce's own coupon discount is sent as `store_discount` and excluded from the comparison).
- Bundle rows on the order status page, the member area's orders, the cart totals box and the block cart/checkout box.
- **Channel groups in the portal.** `ajax_bouquets()` reads `groups` (top level or the service's `plugins[]` entry) and the line's `group_ids` from `get_lines`; the template lists, per section, a Groups heading, one card per group (`.panelr-bouquet-cb--group` with `data-members`; icon image, `icon_text` badge or a generic glyph; member count pill), then an Individual heading and the bouquets not covered by any group. A group is on when nothing is stored, when its id is in `group_ids`, or when every member is on. Tab counts treat a group as one item. Save sends `group_ids[]` and only the individually ticked bouquets per section; `ajax_update_bouquets()` keeps only this service's group ids. Panel-mode services are untouched.
- Wording terms `groups` and `individual`.

## 2.0.6

No database change. Two new options (`panelr_wording`, `panelr_wording_show`) and one switch (`panelr_sync_descriptions`); with none of them set the output is identical to 2.0.5.

- **Wording.** `Panelr_Wording` holds every customer-facing term (32 terms in four groups) with the plugin's own wording and a neutral alternative; `term()`, `count()`, `credits()` and `show()` are what the cart, order-line filters, portal i18n, templates and helpers now call. Panelr → Wording edits them; the sanitizer keeps only known keys, strips HTML and drops values equal to the default. Filter `panelr_wording_term` for code. Nothing sent to Panelr changes.
- **Switches:** order type on order lines, connection name on order lines, service on order lines, service under the product, connection count in plan summaries. Off means the row or phrase is omitted, on every surface that uses the same filter (`woocommerce_order_item_name`, `woocommerce_order_item_get_formatted_meta_data`, `woocommerce_get_item_data`).
- **Descriptions:** `panelr_sync_descriptions` off means a sync never writes a plan's description, new plans included.

## 2.0.5

- Admin: the Services and Products tables are fluid (inputs and selects fill their cells) and scroll inside their box instead of running past the card.

## 2.0.4

No database change. Pairs with Panelr's WooCommerce payment method (Sep 14 2026): a Panelr method that sends the customer here to pay with whatever this store accepts.

- **Hand-off cart lock.** While a Panelr order is in the cart (`Panelr_Handoff`), its lines are put back if removed or resized (`woocommerce_before_calculate_totals`), the remove link and quantity box are gone, and nothing else can be added. Panelr also refuses a completion that pays less than the order owes, so a store coupon or a dropped line no longer provisions the whole order.
- **Offline gateways.** `woocommerce_order_status_processing` / `_completed` now complete the Panelr order the same way `woocommerce_payment_complete` does, so bank transfer, cheque and cash on delivery orders reach Panelr when the shop marks them paid.

## 2.0.3

No database change.

- **Sold as.** Under Panelr → Services each service has a "Sold as" choice: "A product for each plan" (the original way, still the default) or "One product, plans as options". The second gives the service a single variable product with a `Plan` attribute, one variation per Panelr plan, carrying the same `_panelr_*` meta as a plan product does; carts, checkout, renewals, credits, the plans grid and the member area resolve a variation the same way they resolve a product. Saving the choice runs a sync: plans sold the other way are parked (their `_panelr_product_id` moves to `_panelr_product_id_was`, status draft / disabled, never deleted) and brought back if the service is switched back. Trial plans stay private products of their own.
- **Store name per plan.** The Products table's Plan column is an input, saved as you type (`panelr_rename_product`). It is kept in `_panelr_store_name`, sets the product name (or the option label), is never touched by a sync whatever the "Replace my own edits" switch says, follows the plan across a "Sold as" switch, and is what `Panelr_Helpers::plan_name()` answers for a line's plan in the member area. Empty means Panelr's name.
- Options that are switched off are left out of the Plan dropdown instead of showing as unavailable. Two plans with the same name get told apart by their connections and term.
- The member area shows a service's setup steps as written in Panelr (line breaks kept, never renumbered).
- Service categories are looked up through `meta_query`; the old `meta_key`/`meta_value` term query matched nothing, so a renamed service got a second category on the next sync.

## 2.0.2

Follows Panelr's connection details change of Sep 11 2026 (`get_lines` and `verify_login` now carry a `connection` object). No database change.

- The member area's connection details are rendered from Panelr's `connection` object when it is there: the kind of sign-in decides the fields and their labels, playlist links appear only for services that have them, and the service's setup steps and suggested apps follow underneath. Without the object (an older Panelr) the old host / username / password / MAC / M3U / EPG rows are shown as before.

## 2.0.1

Follows the Panelr API changes of Sep 6 2026 (see Panelr's API handoff, section 6). No database change.

- Credits work with the block checkout. They only worked with the classic checkout before, so on the block checkout the credits option did not appear and a credits-only cart had no way to pay.
- Orders check their status with Panelr using the account email instead of the WooCommerce billing email. When the two were different, orders never reached Completed, connection details did not appear on the thank-you page, and balance payments were not recorded.
- A renewal shows on the account page right away instead of up to five minutes later.
- An API address ending in a folder called `api` is no longer trimmed.
- Orders are filed under the Panelr account signed in at checkout (`_panelr_customer_email`), never under WooCommerce's prefilled billing email. A WordPress profile holding someone else's billing details no longer sends the lines to the wrong account.
- Registration: an email that already has an account is asked to sign in; one on file without a password is sent a link to choose one (`register_customer` now answers 409 in both cases).
- Connection rename sends the signed-in customer with the request, which `update_customer` now requires.
- "Resend confirmation" calls `update_customer_account` with `resend_verification` instead of re-registering.
- Both sign-in calls pass the visitor's address so Panelr throttles the guesser, not every visitor of the store; a 429 shows "Too many tries".
- New `processing` order status ("Being set up") while Panelr provisions.
- Welcome-credit copy: credits arrive once the email is confirmed.

## 2.0.0

Rebuilt for Panelr 2.0. Everything a store on 1.0.1 relied on keeps working; see "What changed from version 1" in README.md for the six places behaviour differs.

### Added
- Several services per store: plans synced per service with a product category each, service names on products, cart lines and orders, "Add another service" on product pages.
- Member accounts: sign in with email and password, create account, forgot / reset password, confirm email, name and email changes, password change, contact preference, sign out everywhere.
- Connections tab: every line grouped by service, rename in place, days left, trial badge, Renew (plans on the line's own service), Channels (checkboxes for editor and panel services), Details fetched on demand with reveal and copy.
- Orders tab from Panelr, Credits tab (balance, invite link with share buttons, invited people, history), Support tab and `[panelr_support]` (tickets: open, reply, close, reopen), Apps tab and `[panelr_apps]` (sections per device, downloader codes).
- Invite codes: `?ref=CODE` kept for 30 days, attached to sign-up and orders; "Invited by a member" on the cart; sign-up credits shown on the form.
- Credits: "Pay with N credits" on product pages and in renewals; a "Pay with credits" payment method for all-credits carts; mixed carts send per-item credits.
- Coupons: choose WooCommerce or Panelr as the source of discount codes; Panelr codes are checked in the cart and sent with the order.
- Order creation when WooCommerce creates the order; held orders retried every 5 minutes; polling of every sent order; Completed on provisioning; Check now on the order screen; Panelr → Orders page with "Never sent" and Send.
- Trials per service with a service picker, Cloudflare Turnstile, Panelr's screening messages, approved and pending outcomes.
- Bot hand-off confirm page; trial-upgrade page accepts `?t=` tokens and never auto-submits.
- Templates under `templates/panelr/` with theme overrides; top-level Panelr menu with tabs; API key never echoed; `wp-config.php` constants; caching, rate-limit awareness and logging in the API client; upgrade runner with `panelr_db_version`.

### Changed
- Member sign-in is the account, not a line (line credentials still work as a door).
- Manual orders reach Panelr before the thank-you page loads.
- Payment instructions come from Panelr; deep links are no longer built by the plugin.
- Passwords are passed through unchanged; visitor addresses use REMOTE_ADDR unless "behind a proxy" is on.

### Removed
- `panelr_payment_mode_map`, the "Trial product" setting, `create_activation` / `create_renewal` wrappers, cleartext credentials in the session.

## 1.0.1
- Replaced inline scripts with enqueued files; `Requires Plugins: woocommerce`.

## 1.0.0
- Initial release.
