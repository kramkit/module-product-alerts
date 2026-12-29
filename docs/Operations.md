# Product alert operations

In Magento Admin, open **Catalog > Inventory > Product Alert Demand** to see retained requests. Give merchants the **View Product Alert Demand Across Stores** role permission for this report. It includes all websites the installation hosts. Give the **View Product Alert Operations Across Stores** permission only to staff who can see the delivery ledger, cron diagnostics, migration audit and attribution totals. **Review Uncertain Product Alert Deliveries** is required in addition to Operations access for the review action.

## Demand

Filter by website and store view, product ID, exact product or selection SKU, alert condition, request creation dates, whole days since confirmation and latest decision. The date range includes both endpoints in UTC. Each age filter requires a confirmation timestamp. The selection SKU matches each selected variant or kit component recorded on new requests. For an older configurable or grouped request, the report can look up the child's current SKU from the original catalog ID when the child still exists. Older unindexed kit requests can be found by parent product or SKU.

Totals count all retained requests that match the filters. The status selector controls which groups appear below the totals. Groups share a store, product, selection, condition and decision. Each group shows the oldest confirmation, most recent check, and earliest next check. A request may remain pending until confirmation, wait for eligibility after confirmation, or be paused by the shopper. Sending means the worker claimed the request. Sent denotes a handoff to the mail transport. Uncertain means the worker could not establish the outcome. Failed means the safe preparation attempts were exhausted.

Inspect the last decision to distinguish stock holds, catalog or access changes, price thresholds, limits, disabled channels and evaluation errors. Delivery status records the handoff outcome. Inbox status comes from the mail provider.

## Diagnostics and uncertain handoffs

Open **Catalog > Inventory > Product Alert Operations**. Check the latest cron schedule and the last successful completion, then compare with the due backlog and its oldest check. Confirm that Magento cron is configured if expected runs are missing, failed or delayed. Check deployment and application logs when delivery attempts or the backlog accumulate.

The ledger shows the first attempt, latest update and attempt count. Retry applies to failures known to have occurred before handoff. An interrupted worker or unknown handoff calls for a review. Filter **Ledger status** to **Delivery uncertain**, compare the alert ID and timestamps with provider logs, and select **I reviewed the handoff** before choosing **Mark reviewed**. The review changes only the ledger status and update time. It keeps the original reason and neither sends nor schedules email. A concurrent or repeated review leaves the existing outcome intact. Legacy requests from before the delivery ledger can appear as uncertain in Demand while they remain retained.

The ledger retains up to 90 days of attempt cohorts, and completed request records remain in Demand for up to seven days. Delivery and attribution dates filter cohorts by their first ledger attempt in UTC. Status totals and attribution use all ledger rows matching the selected cohort and stores. Clicks count alerts with a recorded click. One eligible order can be credited once within seven days of its click. Canceled orders, full refunds and partial refunds have separate counts. Net credited amounts are reported per website base currency. These totals describe recorded activity for participating alert requests.

## Native Magento alert cutover

Use the dry run to review native stock and price subscriptions before changing a provider. Run the audit again immediately before and after cutover.

```sh
bin/magento kramkit:product-alerts:migration:audit
bin/magento kramkit:product-alerts:migration:audit --json
```

The audit counts pending native stock subscriptions and recurring native price subscriptions. Previously processed one-time stock alerts appear in native history. A missing or mismatched store assignment counts under Unmapped store. The report lists the effective store flags and the configured KramKit stores by website and channel. Magento watches the default store view for scheduling. KramKit holds the matching channel when native alerts are enabled in any store view on the website.

1. Leave KramKit disabled for the channel. Disable the matching native alert setting across the website, including inherited settings and store overrides. Refresh configuration according to the deployment workflow.
2. Wait for all scheduled native publisher work and previously queued or in-flight native messages to finish. Verify the `product_alert` consumer and its queue in the application's actual broker. A cron setting change does not clear work that was already queued. If the broker or worker cannot be verified, keep KramKit delivery disabled.
3. Run the readiness check for the website ID and channel after verifying the queue. The command checks store configuration and records the operator's queue confirmation in the command output. It does not inspect the broker.

```sh
bin/magento kramkit:product-alerts:migration:check-cutover 1 stock --confirm-native-drained
```

4. Enable the KramKit channel, run the audit again, and verify one new confirmed alert on a controlled selection. Native subscriptions stay in Magento. Shoppers request and confirm each new KramKit alert under its own consent and exact selection. Neither CLI command transfers subscriptions, sends messages or changes configuration.
5. For rollback, disable KramKit for the channel and verify in-flight handoffs have finished before re-enabling native alerts. Review uncertain handoffs through the ledger. Native stored subscriptions can become eligible again when Magento's own alert provider is enabled.
