# Back in Stock & Price Alerts

> [Guided demo](https://kramkit.com/extensions/product-alerts/#demo) · [Screenshots](https://kramkit.com/extensions/product-alerts/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/product-alerts/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=product-alerts)

## 1.0.2-rc.1 · Staging release

The stock alert index writes the quantities from each batch together and skips empty updates.

Test on a staging copy before production use. Use the normal Magento deployment process and clean the affected caches.

**Release 1.0.1.** Verified on isolated Magento Open Source 2.4.8-p5 with PHP 8.4.29, the Adobe JWT provider `magento/magento-jwt-framework:2.0.3`, and the applicable Adobe security patches. Audit your own platform dependency lock before installing.

**KramKit_ProductAlerts · 1.0.1 · Magento Open Source**

A shopper can follow a size, a set of downloads or an entire kit by email. A request must be confirmed within 24 hours. It stays active for up to 90 days and ends after one matching notification. A price drop waits for the selected items to be available. The module never reserves stock or subscribes the shopper to a newsletter.

This release targets Magento Open Source with Magento Inventory Management. The qualified Composer installation used Magento 2.4.8-p5, PHP 8.4.29, MariaDB 11.8 and OpenSearch 3.10. Use a Magento-supported PHP version with BCMath. See the [manifest](composer.json) for dependencies and the [verification guide](docs/Verification.md) for deployment checks. Magento Open Source needs no Adobe Commerce license or Gift Card module.

## Install and enable

1. Start on a test storefront with an isolated mail sink. Install the package from the Magento root with `composer require kramkit/module-product-alerts:1.0.2-rc.1`. For archive installation, the module root is `app/code/KramKit/ProductAlerts`.
2. From the Magento root, run the following commands as the filesystem owner. Adjust static content deployment for the installed themes and locales.

```sh
php bin/magento module:enable KramKit_ProductAlerts
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f en_US
php bin/magento cache:clean
php bin/magento kramkit:product-alerts:migration:audit
```

3. Confirm inventory sources, indexers, Magento cron, email identity, HTTPS base URLs and the visibility of out-of-stock products. The module starts disabled. Follow the [native alert cutover procedure](docs/Operations.md) before enabling overlapping channels. Existing native requests remain in Magento.
4. Open **Stores → Configuration → KramKit → Back in Stock & Price Alerts**. Choose a store view, enable product alerts and choose stock, price or both. Select confirmation, notification and optional reminder templates. Configure delivery limits per website.
5. Choose **Get product alerts** on a product page. Review the exact choice and quantity. A signed-in shopper uses their account address. A guest supplies an address. Accept the email request and press **Confirm product alert** on the page linked from the confirmation email.
6. Check **Catalog → Inventory → Product Alert Demand**. Change stock or price, update the relevant indexes, and check **Product Alert Operations** after cron. Confirm the expected message arrives once in the sink. An accepted handoff alone cannot establish inbox delivery.

## Choose a condition

| Condition | At a starting subtotal of EUR 20 |
| --- | --- |
| Back in stock | Wait until the unavailable selection qualifies for the requested quantity |
| Any price drop | EUR 19.99 qualifies. EUR 20 does not |
| Target amount | A target of EUR 16 includes EUR 16 |
| Percentage drop | A threshold of 10% includes EUR 18 |

The comparison uses the exact catalog subtotal in the website base currency, the original customer group and the store's catalog tax basis. The baseline must be positive for price alerts. A target of zero and a 100% decrease are allowed. Monetary comparisons use four decimal places. Cart discounts, shipping and checkout tax adjustments are excluded.

## Product and storefront coverage

The six Magento Open Source types are simple, virtual, downloadable, configurable, grouped and bundle. The [catalog guide](docs/Catalog.md) explains variant identity, grouped quantities, fixed and dynamic kits, customizable options, access checks, Gift Card constraints and custom product adapters. Adobe Commerce also offers a Gift Card product type. Its optional adapter follows a configured denomination or the lowest available amount. A change in that amount does not imply a discount on a card of the same face value. Native Commerce behavior is unverified.

Products requiring file uploads cannot be followed. Unknown product types need an adapter. Shops using restricted or personalized pricing must verify their access policy before enabling alerts.

The product link uses the `alert.urls` layout container. A server-rendered form includes sold-out variants. JavaScript can carry public choices from the purchase form and restore them from the email link on compatible themes. Personalized inputs must be re-entered at purchase. Category and wishlist links target simple and virtual products without options where the theme renders the standard action containers. Custom themes should verify these containers and the purchase widget.

Use [My Alerts and guest controls](docs/Management.md) to pause, resume, edit, set one optional expiry reminder or remove an alert. An edit requires fresh email confirmation. Headless storefronts can use the [GraphQL workflow](docs/Management.md#requesting-an-alert).

## Availability and delivery

- The default cron group runs `kramkit_product_alerts` every minute. Inventory saves, reservations and product changes can advance eligible requests. Periodic reconciliation checks other changes. Due rows are ordered by next check, then confirmation time and ID. Waiting requests are normally revisited after five minutes.
- One worker processes up to 200 pages of 500 requests. It stops starting new checks after 45 seconds. Each potential send is revalidated. The run also evaluates up to 100 reminders. Watch the oldest overdue request on large or highly varied catalogs.
- Default website limits are 100 invitations per fixed five-minute UTC window, six per recipient per UTC day, one invitation per salable unit and no safety buffer. A SKU budget is shared across products and websites using the same stock. It resets 60 minutes after its first committed invitation by default. The required quantities count for every selected SKU. Magento reservations are read only.
- **Wait for positive stock** is on by default. Disable it to follow Magento backorder eligibility when the safety buffer is zero. Unmanaged products use Magento availability without a physical SKU budget. Replenishment limits apply to price alerts too.
- A transport preparation failure can retry after 5, 10 and 20 minutes. The fourth failure ends the request. An unknown provider result or a worker interrupted after claiming a send requires [merchant review](docs/Operations.md). Automatic replay is blocked. Provider integrations can override `Model/Delivery/Provider` to forward the stable intent key.

## Privacy and retention

Use HTTPS and redact management and tracking query parameters at every proxy and analytics service. Magento encryption protects destinations and personalized option values. Keep the encryption key secure and include key rotation in your upgrade tests. Confirmation and removal links require a form submission. Repeated requests cannot replace an active baseline. Default request limits are 30 per network address and six per email per UTC hour. Configure trusted proxies correctly.

Purchase measurement is off by default and requires separate shopper consent. A tracked link can record one click and attribute one matching same-store order within seven days. Mail scanners can open tracked links. Sales totals are estimates. The ledger keeps the order reference and matching catalog choices for updates to cancellations and refunded amounts. Completed requests lose their destination, account reference and selection payload, then expire after seven days. The ledger expires after 90 days. Unmatched tracking identifiers are removed seven days after the click or handoff. See [operations and reporting](docs/Operations.md).

## Upgrade, rollback and removal

Back up the store database, previous code, configuration and encryption key. Pause alerts, drain active sends and review uncertain handoffs. Replace the complete module directory and repeat the installation commands. Keep the module enabled during schema upgrade. Older confirmed selections acquire SKU references on their next successful resolution. Check held requests after an identity change, especially downloads and tax settings. Invite shoppers to re-create changed selections through the normal confirmation flow.

For a quick pause, switch off **Enable product alerts** and clean configuration and page caches. Expiry cleanup and cancellation remain available while the module is installed. For rollback, restore the matching code and database snapshot in a maintenance window and reconcile provider handoffs before restarting cron. Restoring a snapshot can restore previously sent requests.

Before removal, disable new requests, finish handoffs and apply the shop's retention policy. Remove an app/code installation through the shop's deployment process after disabling the module. A subsequent schema upgrade can drop tables owned by a disabled module. Verify the backup and export any required records first. Check that scheduled jobs, layout entries and module tables are gone, then clear caches.

[Release notes](CHANGELOG.md) · [Verification](docs/Verification.md) · [MIT license](LICENSE)
