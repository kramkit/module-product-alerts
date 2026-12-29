# Catalog selections and comparison amounts

Product Alerts saves a selection and reconstructs it in the original store using the shopper's current eligible customer group. A relationship, product, quantity or selection that is no longer valid prevents delivery. Availability includes the exact quantity needed of each selected stock SKU on the website. Each required SKU must be purchasable before a price alert can qualify.

| Product type | Selection |
| --- | --- |
| Simple and virtual | A quantity of the exact product. A blank quantity uses the smallest purchase quantity allowed by the current minimum and increment. |
| Downloadable | Included files or a nonempty set of separately sold links. Changes to the selected link records or their content references change the tracked identity. Website link price changes can qualify as price changes. |
| Configurable | One linked variant with its current configurable attribute values. The resolver confirms that the native buy request identifies that same variant. |
| Grouped | One or more associated products, each with its own quantity. The comparison amount is the sum of the selected lines. |
| Bundle | One purchase configuration, including required options, single or multiple selections, fixed quantities, changeable component quantities and the number of bundles. Shared component SKUs contribute their combined required quantity. |
| Gift card | The current lowest configured denomination or an explicit fixed or open denomination. Website availability, configured open bounds and the gift card type are checked where Adobe Commerce supplies the product type. Recipient data and gift messages are outside the selection. |

Customizable select options are validated against the selected product. Text and date options accept the values permitted by the alert form. An alert requires choices for required options. Products with a required file upload have no valid alert selection. An optional file upload may be omitted. The alert label includes the titles of text and date options. The form handles their contents as private shopper input, and return links use only validated numeric selection data.

## Comparison basis

The comparison is the subtotal for the complete selection and quantity in the website base currency. It uses Magento catalog final prices, including the applicable customer group, tier and catalog rule prices, supported option surcharges and the configured bundle price model. It follows the store's catalog price tax setting. Cart discounts, shipping, destination tax recalculation, display currency conversion and checkout rounding can still change the final order total.

Changing base currency prevents a comparison with an earlier baseline. Changing the catalog tax inclusion setting changes the selection identity. Earlier download requests and gift cards can also acquire a different identity because more of their configuration is now verified. Recreate held alerts after reviewing their current selections.

## Selection integration

Use a trusted product ID, store scope, customer group and authenticated customer ID. Use a null customer ID for a guest. Send shopper selections as an array to `Catalog::resolve($productId, $selection, $groupId, $customerId)`.

| Key | Value |
| --- | --- |
| `pick` | List of Magento child IDs, bundle selection IDs or download link IDs. |
| `qty` | Quantity of standalone products, the selected variant, bundles or gift cards. |
| `quantities` | Map of selected grouped child IDs or bundle selection IDs to their quantities. Bundle values are quantities per bundle. |
| `options` | Map of Magento customizable option IDs to a value ID, list of value IDs, text or an ISO form value. Date values use `YYYY-MM-DD`, `YYYY-MM-DDTHH:mm` or `HH:mm`. |
| `giftcard_amount` | Explicit configured or open gift card amount. Omit it to follow the lowest configured denomination. |

Quantities and gift card amounts use a period and up to four decimal places. A plain list of selection IDs is accepted for existing integrations and uses the original unit defaults. Persist `Offer::selection` for re-resolution. It may contain private customization values. `Offer::buyRequest` contains the numeric options that may safely populate a product return link. `Offer::quantities` contains aggregate amounts keyed by stock SKU. `Offer::components` lists those SKU strings.

## Access and adapter contracts

Module-specific catalog decisions run on the visible product and its exact component products in the trusted store and shopper context. KramKit Catalog Permissions is evaluated directly when enabled. Magento minimum advertised price and authorized access policies can suppress the comparison amount. When a policy denies viewing or purchasing, the selection is unavailable for alerts.

Register an implementation of `Api/AccessPolicyInterface` in the `policies` argument of `Model/Catalog/Access`, keyed by the module it covers. A policy receives the intended store, customer group and customer ID even in a scheduled process. Return `canSeePrice` only when the exact catalog comparison price can be calculated and disclosed in that context. Access policy errors prevent delivery. Magento Catalog Permissions, Shared Catalog, Negotiable Quote and active KramKit Customer Specific Pricing require an explicit policy. Register additional restricted catalog modules through the `restrictedModules` argument and provide their policies before enabling alerts for those integrations. Confirm restriction behavior for guests and signed-in shoppers at review and again at dispatch.

Register an `Api/ProductTypeAdapterInterface` in the `adapters` argument of `Model/Catalog/Catalog`, keyed by Magento product type code. Return groups using the storefront chooser schema, validate the submitted IDs and current component access, and return a re-resolvable `Offer` with a stable selection key, price in website base currency, the store's catalog tax basis and actual stock SKU quantities. Provide purchasability checks and a buy request equivalent to the configuration that was validated. Product Alerts applies the parent permissions and uses the native parent product URL. Validate your adapter with unavailable stock, reassignment, hidden prices and a successful purchase configuration before enabling it for shoppers.

## Verification

The [verification procedures](Verification.md) describe the disposable Magento catalog fixture. `Test/Integration/CatalogChecks.php` accepts its product IDs and compares the six Open Source types against unsaved Magento control quotes in store 2. It exercises minimums, increments, multiple grouped lines, variable bundle quantities, separately priced download links and a priced custom option. Use licensed Adobe Commerce to verify physical, virtual and combined gift cards, including website-specific fixed values and open bounds.
