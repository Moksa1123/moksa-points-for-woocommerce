=== Moksa Points for WooCommerce ===
Contributors: moksa0923
Tags: points, rewards, loyalty, store credit, woocommerce
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.2
WC requires at least: 10.7
WC tested up to: 10.9
Stable tag: 1.5.5
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

A value engine for WooCommerce: an idempotent points and store-credit ledger with earn rules, redemption, a checkout wallet, and Abilities/MCP.

== Description ==

Moksa Points for WooCommerce is the value engine of the Moksa platform: a single, idempotent ledger that is the one source of truth for every customer's points and store-credit balance. Companion plugins (coupons, membership) read the balance through a documented API and never store their own, so value can never drift between plugins.

Every balance change is written once through a de-duplicated ledger entry keyed by a stable reference, so a retried checkout, a double-fired hook or a concurrent request can never mint or double-spend value. Redemption and checkout debits are guarded by a per-user lock, and refunds and cancellations proportionally reverse the points and credit they originally granted.

Points is modular — enable only what you need from the plugin's own "Moksa Points → Settings" screen. On first install only the **core** is enabled: the ledger, points on purchases, using points at checkout, taking points back on refunds, the "My points" account page, the points menu and staff adjustments. Everything else stays **off until you turn it on**, including tiers, badges, the leaderboard, campaigns, store credit, cashback, gift cards, **WordPress Ability registration** and anything that **opens an outside interface** (the external MCP server, outbound webhooks, LINE notifications, the customer REST API). Sites that already run the plugin keep their own switches. The in-dashboard AI assistant is bundled but does nothing until you configure a provider in WordPress's AI Client. The plugin is HPOS and Block Checkout compatible and, on uninstall, removes only its own `moksafopoi_` prefixed data.

= Earning and spending =

* **Earn on purchase** — award points per amount spent, based on the amount actually paid, with per-product and per-category overrides and optional exclusions and a daily earn cap.
* **Bonus points** — daily check-in, product review and birthday bonuses.
* **Redeem** — let customers spend points on rewards from a catalogue, on redeem codes, or as a discount at checkout.
* **Checkout wallet** — apply points or store credit as a discount during classic or block checkout.
* **Store credit and cashback** — a top-up wallet and percentage cashback that credit real, spendable value.
* **Gift cards** — sell fixed-value gift cards that credit the recipient's balance.
* **Buy with points** — a one-click "redeem for this product" button on the product page.
* **Point transfer** — let members send points to each other, guarded against overdraft.
* **Referral rewards** — reward a member when a friend they referred completes a qualifying order.
* **Points packs** — sell points for money, exactly like a gift card sells store credit. Purchased points are spendable but do not raise a member's tier unless you opt in.
* **Per-payment-method bonus** — extra points for paying with the method that costs your store less.
* **WooCommerce Subscriptions** — renewals can be excluded from earning or given their own multiplier, and a renewal never counts as a first purchase.
* **Multi-currency** — per-currency earn and redeem rates for stores selling in more than one currency, falling back to your currency plugin's own exchange rate. Earning uses the order's own currency, so historical orders keep the rate they were placed under.

= Display, engagement and admin =

* **Live earn preview** — show "you will earn N points" on product pages and in the cart, classic or block, and in the Checkout block.
* **My Points page** — a WooCommerce My Account tab with the balance, tier, quests, how-to-earn guide, rewards mall, history and redeem codes.
* **Tier ladder** — show a member's current tier and the distance to the next one ("2,400 points to Gold"). Tiers are reached on lifetime points earned, so spending never demotes anyone; when a membership plugin is installed its tiers are used instead.
* **Quests** — missions such as "complete 3 orders" or "leave a review" that pay out once when finished, with progress shown to the member.
* **Leaderboard and badges** — optional gamification for top earners.
* **Editor blocks** — the balance, tier, quests, how-to-earn guide, leaderboard and redemption mall as Gutenberg blocks.
* **Expiry** — optional FIFO point expiry (the oldest unused batch is consumed first) with a scheduled reminder email before points lapse.
* **Campaigns** — time-boxed earn multipliers, including recurring schedules (every weekend, the 5th of every month, an annual sale) with a daily time window.
* **Ledger browser** — an admin ledger with filters and a CSV export.
* **Reports** — an issued / redeemed / expired / outstanding overview, plus a liability and breakage forecast with reward-pricing suggestions derived from real member balances.
* **CSV balance import** — seed existing balances when migrating from another plugin. Idempotent per batch code, with a preview that writes nothing.
* **Ledger compaction preview** — count how many very old entries could be replaced by one opening-balance row per member. Only the preview is available for now; no entry is changed or deleted.
* **Outbound webhooks** — push points events to an ESP, CRM or automation platform. Signed, queued, and never blocking checkout.
* **LINE notifications** — push earned / redeemed / expiring messages over the LINE Messaging API to members who have linked their LINE account.
* **Customer REST API** — read-only endpoints for a headless storefront or app. They serve the logged-in customer only; there is no user_id parameter, so one member can never read another.

= Abilities, AI and MCP (optional) =

Every read and value action is registered as a capability-checked WordPress Ability, reachable from the WordPress Abilities API, an in-dashboard AI assistant (WordPress 7.0 AI Client) and the optional Moksa MCP endpoint shared by every Moksa plugin (`/wp-json/moksa/v1/mcp`; the older `/wp-json/moksafopoi/v1/mcp` still works and lists points tools only).

Once you switch Ability registration on, an agent working inside your dashboard can read and act on the programme; every ability and REST route checks the current user's `manage_woocommerce` capability, so it can never do more than the logged-in user could do by hand. The AI assistant stays inert until you configure a provider, and the **MCP server is off entirely**. Over MCP, a change-making tool (add / deduct points, redeem, expire …) is offered only after you tick that tool in the settings; none are ticked by default, and changing settings is never offered. A ticked tool runs in two steps: the call returns a summary and a one-time token, and the change is carried out only when the AI tool sends that token back (valid for 10 minutes, usable once). Each step re-checks an administrator-level capability, changes are capped per account per hour, and every call is logged with a fingerprint of its arguments, never their content. Create the application password for AI tools on a dedicated account, and note that an AI tool set to approve tool calls automatically can confirm a ticked change by itself.

== External services ==

Out of the box this plugin connects to nothing and makes no outbound HTTP requests. Three optional features, each off by default, can contact a service you choose:

1. AI assistant (in the dashboard). When you enable it and configure a provider in WordPress's AI Client (WordPress 7.0+), the natural-language text you type in the admin is sent to the AI model provider you configured. The plugin bundles no AI SDK and includes no API keys. Which provider receives the text, and the terms and privacy policy that apply, depend entirely on the AI Client connector you set up.

2. Outbound webhooks. When you enable webhooks and enter an endpoint URL, the plugin sends a JSON POST to THAT URL — a URL you supply, not one of ours — each time a subscribed points event happens (points earned, redeemed, expiring soon, quest completed). The payload contains the customer's user ID, their balance, and the event details; their e-mail address is included only if you additionally tick "Include the member e-mail". Nothing is sent until you provide a URL and select at least one event. Because the destination is your own choice, the applicable terms and privacy policy are those of whichever service you point it at.

3. LINE notifications. When you enable LINE notifications and enter a LINE Messaging API channel access token, the plugin sends a message to the LINE Messaging API (https://api.line.me/v2/bot/message/push) for members who have linked their LINE account. The request contains the member's LINE user ID and the message text. Service: LINE Messaging API, operated by LY Corporation — terms: https://terms.line.me/line_terms/ , privacy policy: https://line.me/en/terms/policy/ . Nothing is sent until you provide a token and select at least one event, and members who have not linked LINE are skipped entirely.

== Installation ==

1. Upload the plugin to `/wp-content/plugins/moksa-points-for-woocommerce`, or install it from the Plugins screen.
2. Activate it. WooCommerce must be active.
3. Open **Moksa Points → Settings** and switch on the modules you want. A safe earning core is enabled on first install; modules that change checkout (points / store-credit redemption, cashback, gift cards) and modules that open an outside interface (external MCP, outbound webhooks, LINE notifications, the customer REST API) stay off until you enable them.

== Frequently Asked Questions ==

= Does another plugin store the balance? =

No. This plugin is the single source of truth for points and store-credit balances. Companion plugins read the balance through a documented API and never keep their own copy.

= Can the same order award points twice? =

No. Every ledger entry is written once, keyed by a stable reference, so a retried or double-fired event cannot mint or double-spend value. Redemption and checkout debits are additionally guarded by a per-user lock.

= What happens to points on a refund or cancellation? =

Refunds and cancellations proportionally reverse the points and store credit the order originally granted, and give back the same share of the points spent on it at checkout. When the customer has already spent the points that are taken back, the balance goes below zero and points earned later make up for it first.

= I updated from a version older than 1.0.5 and my redemption rewards are missing. =

Versions 1.0.5 and 1.0.6 moved the redemption catalog out of an old database table into WordPress's own storage. From 1.1.0 that one-time move is no longer included. If you update straight from 1.0.4 or older, install 1.0.6 first (from the plugin's "Advanced View" page on WordPress.org), open any admin page once so the catalog is moved, then update to the latest version. The old table itself is never deleted, so nothing is lost.

= Can I remove the old database tables? =

Versions before 1.0.5 created the tables `{prefix}moksafopoi_rewards` and `{prefix}moksafopoi_rules`. They are no longer used and are not removed automatically, not even on uninstall. Once your redemption catalog shows correctly, you can delete both tables with your database tool (for example phpMyAdmin). Take a backup first.

= Did older versions award too many points on orders paid partly with points? =

Yes, up to 1.0.5. When a customer used points or store credit at checkout, the purchase points were calculated on the amount before that discount. 1.0.6 fixes this for new orders and does not change past balances automatically, because customers may already have spent those points. To review past orders, look for orders with a "Points redemption" or "Store credit redemption" line: the extra points on each are roughly that line's amount times your earning rate. You can correct individual balances with the bulk or single-member adjustment in the admin.

= Does it work without the AI features? =

Yes. All points, wallet and reward features work on a standard WooCommerce store with no AI configuration. Abilities are registered only after you switch them on (each one capability-checked), and nothing reaches an AI service until you configure a provider in WordPress's AI Client, and the external MCP server is off entirely.

= Can points only be used above a certain order amount? =

Yes. Set "Minimum order" on the Redeem tab (0, the default, means no minimum). The amount compared is the cart's product subtotal including tax, before coupons and before points; shipping and fees do not count. It is set in the shop's base currency, and a cart shown in another currency is converted before comparing. Below it the cart and checkout show how much more is needed, and points already chosen are taken off.

= Can I bring my settings over from another points plugin? =

When YITH WooCommerce Points and Rewards settings are stored on the site (the plugin can be active or not), Moksa Points > Import from YITH lists its settings next to the matching settings here. Tick the ones to copy: the previous value of each copied setting is saved, and one button puts those back without touching anything else. The other plugin's settings are only read, never changed. Settings with no equivalent here, or with a value this plugin does not allow, are listed with a note and not copied.

= How do I connect an ERP or POS? =

Switch on the store system API, then open Settings > Connectors and add a connector for each outside system: give it a name, tick what it may do (read balances, add or deduct points, find members) and save. The screen shows the connector's API key once; copy it to the outside system right away, because afterwards only its last four characters are kept. No WordPress account is needed.

The outside system sends the key with every call as `Authorization: Bearer <key>` (or, on hosts that drop that header, `X-Moksa-Key: <key>`), over HTTPS only. The key only opens this plugin's `points/v1` endpoints; it signs nobody in and cannot reach the rest of WordPress or WooCommerce. Every call is checked in this order: an unknown, revoked or expired key answers 401 `moksafopoi_forbidden` (with `data.reason`), a switched-off connector answers 403 `moksafopoi_connector_disabled`, a scope that is not ticked answers 403 `moksafopoi_scope_denied`. `GET /wp-json/points/v1/health` answers 200 only when the key, its connector and scope work, so a single curl call shows that the connection is ready. The last 200 calls of each connector are listed on the same screen.

To change a key, make a new one on the connector: the normal way keeps the current key working for 24 hours so the outside system can switch over without a break; "Revoke at once" stops it immediately, for a key that may have leaked. Only a hash of each key is stored.

= I already call the store system API. Do I have to change anything? =

No. Accounts that call the API with an application password (shop managers, or accounts with the "Points API" role or its capabilities) keep working as before while "Earlier access rules" is on. It is on for every site that updates; a new install starts with it off. Updating does not change any account, role or capability. To move over: add a connector, give its API key to the outside system, check on the Connectors screen that no calls arrive the earlier way any more, then switch "Earlier access rules" off.

== Changelog ==

= 1.5.5 =
* New: the cart earning hint also shows in the Cart and Checkout blocks and follows quantities, coupons, points and store credit used. If the hint is already on in your shop, it appears there after the update.
* Change: the hint now uses the same calculation as the paid order, in the classic cart too. With a coupon, points or store credit applied it shows fewer points than before. The points customers really get have not changed.
* Change: the hint no longer shows while "Earn points on purchase" is off, because the purchase earns nothing then.
* Fix: pressing the daily check-in button did nothing; it gives the points now.
* Fix: "Earn points with coupons" works with the current Moksa coupon plugin, and the amount per coupon has its own setting. It is 0 until you set it, so nothing is given by itself. A shop that already set `moksafopoi_coupon_bonus_points` in code or uses the filter of that name starts giving those points after the update.

= 1.5.4 =
* Fix: refunds take back the right share of the points when an order is refunded in several steps that mix refunds by item and refunds by amount only. Refunding the whole order always takes back exactly the points it earned. As before, when the products in one order earn differently (no points, fixed points or another rate), a partial refund takes points back in proportion to the amount refunded.
* Fix: an order that was partly refunded before its points are given earns points on the part that is left, also when the refund was by amount only and when the points were set on the order by another system. Example: an order worth 1,800 points, half refunded before it is completed, earns 900. When points for orders from another system are set not to be taken back on refunds, those orders still earn the points set on them.
* Change: the settings page, the refund feature and the abilities now say what a refund does when the customer has already spent the points: the balance goes below zero and points earned later make up for it first. The calculation itself has not changed.
* New: Settings > Earn points has a switch for the earning triggers (registration, first purchase, daily check-in, birthday, membership anniversary, linking LINE, product reviews) and one for per-product points. The update does not switch anything on or off.
* Fix: in the cart block, the button to remove applied points appears as soon as points are applied, without reloading the page.
* Fix: on the classic cart page, the total is updated after points or store credit are applied or removed, also when another plugin loads the WooCommerce block scripts on that page.
* Fix, for shops that imported from YITH Points and Rewards: an order from before the switch is settled once. What was refunded before the switch is left as YITH settled it, and only refunds after the switch are taken back here. Completing such an order again gives no points when YITH already gave them, and an order that was still open at the switch earns points as usual when it is completed.
* New, for the same shops: when it is not clear whether YITH already dealt with an old order, no points are given, a note is added to the order, and the order is listed on the import page so points can be added by hand.
* Change, for the same shops: points spent on old orders are read from `_ywpar_redemped_points` first and then `_ywpar_points_redeemed`; before, only the second one was read. A value set in the settings is kept.
* Fix: the buttons on the Tools page that apply an uploaded settings file and import balances can be pressed again. Applying an exported settings file leaves settings that were never saved as they are.
* Change: on the Tools page, compacting old ledger entries shows a preview only. Running it will be opened once it has been corrected.
* Change: the shared Moksa libraries are updated: admin 1.3.2, AI 1.3.16, MCP 1.1.4.

= 1.5.3 =
* Fix: importing from YITH Points and Rewards runs each page of members once, even when WP-Cron, a request to wp-cron.php and WP-CLI push the import at the same time. A stopped import stays stopped, and the count of written rows is exact.

= 1.5.2 =
* Fix: API calls are counted more accurately. Each store system API request now counts once towards the per-minute limits and the failed API key limit.

= 1.5.1 =
* Fix: when several campaigns run at the same time, a campaign that repeats every day no longer takes priority over a one-off campaign that ends sooner.
* Change: the end time of a repeating campaign (`ends_at` in `moksafopoi_active_campaign()`, the API and the abilities) is now the end of the whole run it is in, not the end of today. A Saturday-and-Sunday campaign ends on Sunday night instead of Saturday midnight. A campaign that repeats every day and has no end date reports no end time (0): it keeps running, it does not end tonight. The storefront campaign badge does not show an end time, so it looks the same as before.
* Fix: a daily time window whose end is earlier than its start, such as 22:00–02:00, now runs past midnight and ends at 02:00 the next day; before, it stopped at 23:59. The same start and end time now means the whole day. The campaign list shows such a window as "22:00–02:00 the next day".
* Change: when the member tier module is switched off, the store system API (`points/v1/users/{id}` and `moksa_points` on `wc/v3/customers`) and the customer REST API (`points/v1/me`) no longer report a tier. In the store system API `tier` is empty and `next_tier` is null; in `points/v1/me` the `tier` object is left out, as it already was when no tier ladder exists. Before, they placed every member on the starter ladder even though tiers were not in use. With the tier module on, or with tiers from the Moksa membership plugin, nothing changes. If a store system reads the tier, switch the tier module on.
* New: entries from `points/v1/me/history` carry `date_iso`, the same time in UTC with its offset. `date` is unchanged.
* Change: the shared Moksa AI library is updated to 1.3.15: admin pages no longer load the list of abilities on every page.

= 1.5.0 =
* Change: lighter on admin pages and storefront pages that are not the points screens. The settings read on most pages are loaded together in one query, and the code for a feature is loaded only when that feature runs: on a fresh install the WordPress dashboard runs about 35 fewer database queries and loads about 35 fewer files of this plugin.
* Change: the shared Moksa admin library is updated to 1.3.0 (it also loads the settings of the other Moksa plugins together, and the settings pages load less JavaScript).
* Compatibility: nothing changes in settings, balances or the API. One-time upgrade steps still run after each update until they are done.

= 1.4.1 =
* Change: the Overview's issuance sources show each source by name (sign-up bonus, cashback, manual adjustment and so on) instead of its code; a code another plugin adds is still shown as it is. My Points uses the same names.
* Change: Settings > Connectors updates the last success of a request right away when that request failed since its last success, so a request that works again no longer shows its earlier failure as the latest call.
* Change: the bundled Traditional Chinese translation drops 44 unused strings and covers the new source names.

= 1.4.0 =
* New: connectors for the store system API. Each outside system gets its own API key (no WordPress account needed), its own scopes (read, add or deduct points, find members) and its own rate limit, and every call is checked against it. Keys are shown once and stored only as a hash; up to two keys per connector, with a 24-hour overlap when a key is changed or "Revoke at once" for a leaked key. Settings > Connectors lists, for each connector, the last successful call of each kind and the last 200 failed calls; while the store system API is off, the page offers to switch it on.
* New: `GET points/v1/health`, which answers 200 only when the key, its connector and its scope work right now.
* New: a separate "find members" scope for looking members up by e-mail, phone or LINE ID. Accounts that could look members up before keep that right.
* New: points changed through a connector name it in the points records.
* Change: every answer from the store system API is sent with `Cache-Control: no-store, private`; answers 429 and 503 carry a Retry-After header. API keys are accepted over HTTPS only, and repeated failed key checks from one address are slowed down (a right key always passes).
* Change: the settings pages no longer show the "On this page" section list.
* Compatibility: accounts calling the API with an application password keep working the earlier way until you switch "Earlier access rules" off; updating changes no account, role or capability. Existing responses, error codes and webhooks are unchanged. Two small differences: a request that is not signed in is answered 401 before the address allow-list is checked, and a member lookup counts only against the lookup rate limit.

= 1.3.0 =
* Change: a shorter admin menu: Overview, Settings, Member points and Import, plus the redemption catalog and campaigns when those features are on. The display, tools and add / deduct screens are reached from links at the top of the screen they belong to; every screen keeps its address.
* Change: the first settings tab now holds the switches most stores need and both rates (earning and redemption); leaderboard, badges, tiers and quests have their own "Tiers and gamification" tab.
* Change: the import screen moved from WooCommerce into the points menu. Settings from YITH Points and Rewards can be copied whenever they are stored on the site, also while that plugin is inactive; the overview shows a "Bring over from YITH" card.
* Change: a new install switches on only the core (purchase points, checkout redemption, refunds, My Account, staff adjustments). Existing sites keep their switches; the overview offers a "Recommended set-up" that lists what it would switch off, asks first and can switch everything back.
* Change: the add / deduct, records, redemption catalog and campaign screens share the same card layout as the settings.
* Fix: the default notification email text showed "\n" instead of line breaks.

= 1.2.2 =
* Change: settings descriptions on the General, Redeem, Advanced, Display and Email tabs are shorter and plainer; details sit under "Read more".
* Change: if the settings save route is unavailable (for example blocked by a firewall), saving falls back to the classic form instead of failing; server errors and lost connections still offer "Try again" without sending twice.

= 1.2.1 =
* New: copy settings from YITH WooCommerce Points and Rewards on the import screen, with a side-by-side comparison, a backup taken first and a one-click restore.
* New: minimum order before points can be used (Redeem tab; 0 = no minimum, the default).

= 1.2.0 =
* New: the settings pages save only what you changed, without reloading, and show how many changes are not saved yet; the save button stays in view. If someone else saved the same setting after you opened the page, you choose whose value to keep. Without JavaScript the form still saves, with the same checks.
* New: only settings you changed are checked when saving, so a stored value that today's rules no longer accept (for example from an old import) never blocks saving the others; the page points such values out and leaves them as they are. When a change is refused, nothing is saved and each refused setting is named, linked and marked.
* New: search box and a list of the page's sections; each section shows how many of its switches are on, or whether its settings differ from the defaults, also while folded.
* New: rates and limits read as one sentence ("100 points = NT$1 off"); settings that belong to a switch sit under it and fade while it is off.
* Change: role multipliers, spend thresholds, payment-method multipliers, currency rates, tiers, badges and quests are edited as lists you add rows to and remove rows from; rows that only hold the default are not listed. Stored settings keep the same format, so nothing needs migrating.
* Change: the "Earn points" tab is ordered from rates to bonuses, referrals and limits, and the referral switch moved into the referral section.
* Change: the tools page logs and reports, and the full category list of the "Limit redeemable categories" picker, load from the plugin's REST route when opened; the admin-ajax actions for them are gone.
* Change: only administrators can choose which MCP change tools are switched on.
* Fix: importing settings keeps the "Limit redeemable categories" list, and saving the settings keeps categories in it that were deleted since.

= 1.1.3 =
* Change: when a member is busy with another request, settling an order's points or store credit (refund, cancellation, made active again) writes nothing and runs again a few minutes later, only while the order is still in that status; after five tries the order is listed on the admin screens for the shop to settle by hand.
* Change: a cancelled order made active again also gives back the cashback, gift-card credit, points-pack points and referral reward its cancellation took; what its refunds took stays taken.

= 1.1.2 =
* New: redesigned "My points" page: summary tiles (points, what they are worth at checkout, store credit, leaderboard place, tier progress, points expiring soon) and tabs for using points, history, ways to earn, and tier and badges. Works with any theme, on phones, with the keyboard and without JavaScript.
* Change: points expiry counts calendar months, and a sweep only ever burns points that have expired and that the member still holds.
* Change: refunds and cancellations settle in proportion: partial refunds take back the same share of earned points, the first-purchase gift, cashback, gift cards and points packs, measured on the goods refunded; anything refunded before the points or credit were paid is left out of them.
* Change: a cancelled or failed order made active again gets back the points its cancellation took and spends again the points and store credit it gave back; a failed payment gives the points and store credit back at once, and placing the order again spends them again.
* Change: orders paid with points (points-only purchases and gift redemptions) give the points back when cancelled or refunded, and earn no points.
* Change: settling an order always books against the member who paid, even if the order's customer was changed.
* Change: the first-purchase referral reward runs the same checks as the sign-up reward, and only the order that earned a referral reward takes it back.
* Change: campaign multipliers follow the time the order was placed; category multipliers below 1 apply; the leaderboard counts earned points on the shop's calendar.
* Change: store credit covers only what the points discount leaves, is used only in the shop's base currency, and gift cards bought in another currency are credited in the base currency.
* Change: the CSV balance import writes every row of a member and reads dates in the shop's timezone; the ledger browser no longer reverses rows that belong to an order, and reversing earned points lowers the tier total.
* Change: refused admin requests answer 403; the tools page loads logs and reports when opened.

= 1.1.1 =
* New: birthday field for members on My Account → Account details, and optionally at checkout (classic and block checkout) and on the admin user screen. It is saved in the birthday user meta key the birthday gift reads. Choose whether a filled-in birthday can still be changed; a member who changes it gets no birthday gift for the rest of that year, and a newly entered birthday earns the gift only from 30 days after it was entered. Hidden when Moksa Member already collects birthdays.
* New: each tier can have a picture from the media library and a colour, shown on "My points"; achievement badges can have a picture too (JPEG, PNG, GIF or WebP). The import screen can copy the pictures and colours of the previous plugin's tiers.
* New: completed profile bonus, paid once per member the first time the fields you pick are filled in, by default only after a completed order; if that order is later cancelled or refunded and no completed order is left, the bonus is taken back. A phone number needs at least 8 digits to count. Members the previous plugin already paid are recorded as paid on import.
* New: referral sign-up reward for the referrer, recorded as pending at registration and paid after the friend's first order is completed and the return period (default 7 days) has passed without a refund. Self-referrals are refused, there is a monthly limit per referrer, and a refund afterwards takes the reward back. The referral block shows each friend's registration date and status, never their name. The existing first-purchase reward is unchanged.
* New: Moksa Points takes part in WordPress's personal-data export and erasure (birthday, referral status, the hashes used against self-referral) and suggests privacy-policy text, including the two cookies.

= 1.1.0 =
* New: import from YITH Points and Rewards (WooCommerce → Import points). Preview, import in the background, reconcile every member, undo. Balances come over with their own expiry dates, tier totals and history are kept, and bonuses already paid there (tier, this year's birthday, registration) and store-system references already booked are never paid or booked again. YITH itself is only read.
* New: orders placed before the switch: one the previous plugin already paid earns nothing again; refunds take back what it paid and give back what was spent there.
* New: tiers can pay a one-off bonus the first time a member reaches them (up to 10 tiers). Tier totals count earned points and, by default, manual additions; points given back on a refund no longer count.
* New: birthdays can be read from any user meta key (several date formats), with the gift on the day or on the first of the month.
* New: choose whether orders earn points when processing or only when completed.
* New: store system API: look up a member by e-mail or LINE id, sync every entry since a given id, history including imported entries, the Idempotency-Key header, a schema endpoint, a dedicated "Points API" role, an optional address allow-list and rate limits.
* New: webhooks carry an event id and a signature over the time and body, are retried after 1, 5 and 30 minutes, and can announce every balance change and tier change. A signing secret is now required.
* New: LINE notifications read the Moksa for LINE binding by default; optional points for linking LINE (Moksa for LINE 1.2.0+).
* New hooks: moksafopoi_ledger_entry_created, moksafopoi_tier_changed, moksafopoi_member_points_data, moksafopoi_resolve_member.
* Change: checkout redemption and store credit are taken in full when the order is placed, or the order is not placed.
* Change: gift cards bought with cash on delivery, bank transfer or cheque are credited when the order is completed; a fixed face value is reduced by the share paid with points or store credit; taking a gift card or points pack back never goes below zero.
* Change: points-for-products checks that the product is published and in stock.
* Change: the daily transfer limit and a redeem code's earn-cap check now run under the member's lock; a code the cap would only partly credit stays unused.
* Removed: the one-time move of the redemption catalog from versions before 1.0.5 (see the FAQ if you update from 1.0.4 or older); uninstall no longer drops those old tables.
* MCP: points joins the Moksa MCP endpoint shared by every Moksa plugin (`/wp-json/moksa/v1/mcp`); the older `/wp-json/moksafopoi/v1/mcp` keeps working and lists points tools only.
* MCP: change-making tools are ticked one by one (none by default) and run in two steps, a proposal with a summary and a one-time token, then the change. The old single "allow external MCP to execute changes" switch is replaced; nothing is ticked on your behalf, so re-tick the tools you want after updating.
* MCP: the call log now keeps a fingerprint of the arguments instead of their content. Earlier entries stay visible on the Tools page.
* Third-party MCP adapters are no longer offered change-making points tools.

= 1.0.6 =
* Fix: points earned on a purchase now follow the amount actually paid. Up to 1.0.5, points or store credit used at checkout were not taken off the earning base, so an order of 1000 paid 800 + 200 in points earned on 1000. Past orders are not changed; see the FAQ to find them. A new setting, on by default, controls this.
* Fix: a manual or API deduction larger than the member's balance is now refused instead of taking the balance below zero. The check runs under the member's lock.
* Fix: on a partial refund, the points spent at checkout are given back in the same proportion (before, only a full refund or cancellation gave them back).
* New: Store system API module (off by default) for an ERP or POS: read any member's balance and history, and add or deduct points with a reference that is never booked twice (a repeat returns the first result; the same reference with a different amount, or a deduction larger than the balance, returns 409). References are case-sensitive: "INV-1" and "inv-1" are two different references. The balance also appears as a `moksa_points` field in the WooCommerce customer API.
* New: orders can carry their own points in an order meta key you name (for orders created by an ERP, POS or a previous points plugin); such orders earn exactly that value.
* New: external-source orders (matched by order meta or created_via) can be set to earn or not, to claw back earned points only on real refunds (not when the status is just changed to Refunded), and to leave spent points alone.
* New: the names of the points and store-credit discount lines can be fixed in settings, with {points} / {amount} placeholders.
* Fix: the member history API now returns the order id of each entry.
* Hardening: a lock is only released by the request that holds it; first-time defaults are never written over an existing setting, even with a stale object cache; a reward is looked up by its own id only.

= 1.0.5 =
* Storage: the redemption catalog moves from its own database table to a private post type. Existing rewards are copied automatically on update, row by row, and verified field by field; per-customer redemption limits and redeem-once codes carry on unchanged. The old table is kept, so downgrading still works, and if it changes afterwards the admin is asked whether to import it again.
* Storage: referral codes are looked up through an index instead of scanning user meta (built in the background on existing sites).
* Storage: all ledger queries now go through one class with fully prepared SQL; the unused earn-rules table is no longer created.
* Security: request input and admin actions are verified without suppressing coding-standard checks (nonce-signed result notices, re-verified product-save and sub-action nonces); output that mixes markup is passed through wp_kses.
* Fix: ledger compaction could restore points spent (or remove points earned) by a member at the same moment; it now replaces exactly the rows it summed, under a lock, and keeps redemption rows.
* Fix: editing a reward through an old (pre-migration) id could overwrite an unrelated post with that ID.
* Fix: the automatic refund of a failed points transfer could be capped or refused by the earn rules.
* Fix: text fields in the ledger CSV export are protected against spreadsheet formula injection.
* Uninstall removes everything through the WordPress options / metadata APIs.

= 1.0.4 =
* Fix: when several customers redeemed the last units of a limited reward at the same moment, all of them could succeed (the stock check ran outside any lock and stock was taken only after the reward was issued). One unit is now reserved atomically before points are spent, and handed back if the redemption fails.
* Fix: a redemption that failed and was refunded no longer counts toward the per-customer redemption limit.
* Fix: rewards of type "coupon" now work with Moksa Coupons for WooCommerce from WordPress.org (the plugin looked for the coupon plugin under its pre-release name and reported it as inactive).

= 1.0.3 =
* Security fix: when the same customer sent several point spends at the same moment (checkout redemption, store credit, reward redemption, transfer, buy with points), each request could read a stale cached balance inside the per-customer lock and all of them could pass the balance check, driving the balance negative. The cached balance is now reloaded from the database once the lock is held.

= 1.0.2 =
* Fix: the block-editor script for the six points blocks was missing from the 1.0.1 package. It is included again.
* Fix: on the WordPress plugin-update screen the AI assistant button appeared a second time inside the update progress frame. It is no longer loaded inside admin iframes.
* Fix: attributes in the AI assistant panel are now escaped as attributes, not only as text.
* Settings screens use a wider layout (up to 1500px).

= 1.0.1 =
* Daily check-in script is now enqueued through wp_enqueue_script() / wp_add_inline_script() instead of being printed inline.
* Shortcode and block render callbacks pass their returned markup through wp_kses_post().
* Redemption-code transients now carry the plugin prefix.
* Translation files removed from the package; translations are served from translate.wordpress.org.

= 1.0.0 =
* Initial release.
* Ledger: idempotent points and store-credit entries, per-user locks on every debit, proportional reversal on refund and cancellation, an admin browser with CSV export, and a liability / breakage forecast computed from the rows.
* Earning: per-amount rules with a daily cap and per-product / per-category overrides, sign-up, first-order, check-in, review, birthday and anniversary bonuses, referral rewards, per-payment-method multipliers, and WooCommerce Subscriptions awareness.
* Spending: redemption catalogue with stock and per-customer limits, checkout wallet (classic and block), buy-with-points, redeem codes, cashback, gift cards, points packs and member-to-member transfer.
* Members: My Points page, tier ladder, quests, leaderboard, badges, a how-to-earn guide, a shareable achievement card and six editor blocks.
* Operations: FIFO expiry with reminder e-mails, recurring campaign schedules, per-currency rates for multi-currency stores, CSV balance import, ledger compaction, outbound webhooks, LINE Messaging API notifications and a customer-scoped REST API.
* Abilities registered by default, every one capability-checked; the AI assistant is inert until a provider is configured; external MCP is off, and when enabled it adds an administrator-level capability gate, an hourly rate limit and an audit log of every tool call.
* Fully internationalised; translations are served from translate.wordpress.org.

== Upgrade Notice ==

= 1.5.5 =
The cart earning hint now also shows in the Cart and Checkout blocks and matches the points really given; with a coupon it shows fewer than before. Fixes the check-in button and points for coupons.

= 1.5.4 =
Fixes the number of points taken back when an order is refunded in several steps or before its points are given. Compacting old ledger entries shows a preview only. Nothing is switched on or off.

= 1.5.3 =
The YITH import now processes each page once when several cron runners push it together. Nothing else changes.

= 1.5.2 =
API calls are counted more accurately against the per-minute limits. Nothing else changes.

= 1.5.1 =
Campaign fixes. A saved daily window that ends before it starts now runs into the next day; one with the same start and end runs all day. With the tier module off and no membership plugin tiers, the APIs report no tier: switch it on if a store system reads tiers.

= 1.5.0 =
Fewer database queries and less code loaded on admin and storefront pages. Nothing else changes.

= 1.4.1 =
Readable source names on the Overview and in My Points, and a call log that shows when a failed request works again. Nothing else changes.

= 1.4.0 =
Connectors for the store system API, each with its own API key, scopes, call log and a health check. Existing API accounts keep working; see the FAQ to move them over to keys.

= 1.3.0 =
A shorter admin menu, a first settings tab with the everyday switches, and the YITH import inside the points menu. Your settings and switches stay as they are.

= 1.2.2 =
Clearer settings descriptions, and saving still works when the settings REST route is blocked. Your settings stay as they are.

= 1.2.1 =
Copy settings from YITH Points and Rewards, and an optional minimum order for using points. Nothing changes until you use them.

= 1.2.0 =
New settings pages: save only what changed, search, section list, row lists for tables. Your settings stay as they are.

= 1.1.1 =
Adds a birthday field, tier and badge pictures, a completed profile bonus and a referral sign-up reward. All are off until you switch them on.

= 1.1.0 =
Import from YITH Points and Rewards, one-off tier bonuses, and a fuller store system API. Webhooks now need a signing secret and MCP change tools must be ticked again. If you update from 1.0.4 or older, read the FAQ first.

= 1.0.6 =
Purchase points now follow the amount actually paid (points or store credit used at checkout are no longer counted), and deductions can no longer take a balance below zero. Past orders are not changed; see the FAQ.

= 1.0.5 =
Moves the redemption catalog to a post type (copied and verified automatically on update) and fixes ledger compaction, transfer refunds and the CSV export. Back up before updating, as with any update that moves data.

= 1.0.4 =
Fixes overselling of limited rewards under concurrent redemptions, refunded redemptions counting toward per-customer limits, and coupon rewards with the WordPress.org coupon plugin. Update recommended.

= 1.0.3 =
Security fix: prevents concurrent point spends from overdrawing a customer's balance. Update recommended.

= 1.0.2 =
Restores the missing block-editor script for the points blocks, plus small fixes to the AI assistant button and a wider settings layout.

= 1.0.1 =
Hardening pass: scripts are enqueued, block and shortcode output is escaped, and transient keys are prefixed.

= 1.0.0 =
Initial release.
