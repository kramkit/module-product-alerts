# Release notes

## 1.0.2-rc.1

The stock alert index writes the quantities from each batch together and skips empty updates.

Use the normal Magento deployment process and clean the affected caches. Verify this prerelease in staging.

## 1.0.1 · 2026-12-30

- Publish the reviewed 1.0.1 release candidate as a stable Composer package. The configurable variant lookup and form validation preserve subscription identities, settings and public GraphQL fields.
- Verify the package on patched Magento Open Source 2.4.8-p5 with the Adobe-maintained JWT provider. Existing installations should recompile dependency injection when upgrading.

## 1.0.1-rc.1 · 2026-12-30

- Public release candidate for evaluation in an isolated Magento store. Review the platform dependency advisories with security checks enabled before installation.
- Simplify the configurable variant lookup while retaining the same alert identity and purchase attributes.
- Validate the review and subscription forms without throwing and catching the same exception within one method.
- Use instance methods for selection parsing, access scope validation and Admin report filters. Add regression tests for invalid forms and guest and account identities.
- Keep existing subscriptions, database schema, settings and public GraphQL fields unchanged. Recompile dependency injection when upgrading.

## 1.0.0

Local release package for Magento Open Source.

- Track quantities, grouped selections, bundle components, separately priced files, customizable options and eligible customer prices. Preserve public product choices in return links.
- Add guest preferences, My Alerts, pause and resume, confirmation after edits, optional reminders and store-scoped GraphQL operations.
- Add stock-aware invitation limits, SKU change signals, bounded preparation retries, a delivery ledger and manual review of uncertain handoffs.
- Add demand filters, cron diagnostics, native provider checks and optional order attribution.
- Add extension contracts for custom types and access policies. Gift Card denomination tests use product doubles. A licensed Adobe Commerce pilot remains outstanding.

## 0.1.0-alpha.1

Initial local evaluation build.

- Add store-scoped setup, product-page entry, exact selection review and confirmed one-time email requests.
- Support restock, any price decrease, a target amount and a minimum percentage decrease.
- Resolve Magento Open Source product selections with website inventory checks, including configured bundle quantities and separately priced downloads.
- Add experimental minimum-denomination handling for Adobe Commerce gift cards. Licensed runtime verification is pending.
- Add expiring links, cancellation, bounded cron processing, destination removal and a read-only demand report.
