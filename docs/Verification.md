# Verification procedures

Use a disposable Magento copy with its own database, search index prefix, cache, media, queue and mail sink. Stop unrelated cron consumers in that copy. Never point a fixture run at a shared catalog or send messages to live addresses. Review the [installation instructions](../README.md) first.

## Automated checks

From an installation using the app/code layout, run the module's pure PHP tests with a compatible PHPUnit installation. The tests use PHPUnit attributes, PHP 8.2 or later and BCMath.

```sh
vendor/bin/phpunit --no-configuration --do-not-cache-result \
  --bootstrap app/code/KramKit/ProductAlerts/Test/bootstrap.php \
  app/code/KramKit/ProductAlerts/Test/Unit
```

The following command runs transactional checks with the module enabled and the alert table empty. Substitute a valid store view and a simple product ID. The test verifies confirmation, replay, cancellation, claim ownership, expiry, report scoping, stale send handling and request limiting. It does not invoke an email transport.

```sh
STORE_ID=1 PRODUCT_ID=1 php -r '
require "app/bootstrap.php";
require "app/code/KramKit/ProductAlerts/Test/Integration/StateChecks.php";
$om = Magento\Framework\App\Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(Magento\Framework\App\State::class)->setAreaCode("frontend");
$om->get(KramKit\ProductAlerts\Test\Integration\StateChecks::class)
    ->verify((int)getenv("STORE_ID"), (int)getenv("PRODUCT_ID"));
echo "State checks passed\n";
'
```

## Synthetic catalog

The fixture requires one enabled configurable product with at least two active children on the given website. The command **creates products and downloadable test files**. Use a dedicated search index and destroy the disposable copy after testing. The existing configurable is read only during fixture creation.

```sh
WEBSITE_ID=1 php -r '
require "app/bootstrap.php";
require "app/code/KramKit/ProductAlerts/Test/Integration/CatalogFixture.php";
$om = Magento\Framework\App\Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(Magento\Framework\App\State::class)->setAreaCode("adminhtml");
$om->get(Magento\Store\Model\StoreManagerInterface::class)->setCurrentStore(0);
print_r((new KramKit\ProductAlerts\Test\Integration\CatalogFixture($om))->create((int)getenv("WEBSITE_ID")));
'
php bin/magento indexer:reindex
```

## Storefront and scheduler

Use a unique synthetic destination per condition, verify consent and confirmation, and keep captured messages private. The product page must show **Get product alerts**. The review page should never be served from the full-page cache. For each change, refresh the inventory and price indexes before allowing the scheduled check. Run the check a second time and verify that the number of messages is unchanged.

| Scenario | Expected result |
| --- | --- |
| All six Open Source types | For each type, request a restock while unavailable. Confirm. Restore the selected SKU. Repeat with an available selection and a price reduction. Expect one matching message per request |
| Simple at 19.95 | A 17.95 target waits at 17.96 and qualifies at 17.95 |
| Virtual at 12.50 | A lower price is held until the virtual product becomes purchasable |
| Configurable | Restoring a different child leaves the selection waiting. The intended child produces a message naming its attributes and linking to the parent |
| Grouped | An unrelated product ID fails validation. An associated item has its own price independent of siblings |
| Dynamic bundle | 19.95 plus 12.50 gives 32.45. A 10% request waits if a required component is unavailable at a new total of 28.95. Restore the component for one notification |
| Fixed bundle | A base of 50 plus two 2.50 components and 10% of the base gives 60. One available unit of the twice-required SKU must fail the quantity check |
| Downloadable | Selecting both links adds 3 and 4 to 24. A base decrease to 22.50 yields 29.50. Reject a link from another product |
| Lifecycle | Missing consent, stale review, expired token and a second confirmation produce no new active request. Opening a link alone never changes state. Cancellation before a match prevents handoff |
| Admin | Group counts and reasons match exact selections. A filtered store cannot contribute another store's requests. No recipient, token or customer identifier is rendered |

Check disabled sends, product removal, store and group changes, two workers racing for one row and indeterminate mail acceptance before any production pilot. A successful handoff to the local sink is evidence of rendering and routing only.

## Control quotes and customer management

Use store view 2 for the catalog fixture checks. The fixture must be assigned to its website. Save the six returned IDs from `CatalogFixture::create` as a JSON object in `CATALOG_IDS`. The checks temporarily change purchase limits, a bundle selection quantity setting and an optional priced engraving, then restore them. Use an isolated shop with cron stopped throughout.

```sh
php -r '
require "app/bootstrap.php";
require "app/code/KramKit/ProductAlerts/Test/Integration/CatalogChecks.php";
$om = Magento\Framework\App\Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(Magento\Framework\App\State::class)->setAreaCode("frontend");
$ids = json_decode(getenv("CATALOG_IDS"), true, 8, JSON_THROW_ON_ERROR);
print_r((new KramKit\ProductAlerts\Test\Integration\CatalogChecks($om))->verify($ids));
'
```

Start with an empty alert table for the management checks. Prepare two separate synthetic accounts on the selected website. Export their numeric IDs in `OWNER_ID` and `OTHER_ID`. Set `STORE_ID`, `OTHER_STORE_ID` and a visible simple product in `PRODUCT_ID`. Enable price alerts, use an isolated email sink and run the following in a new process.

```sh
php -r '
require "app/bootstrap.php";
require "app/code/KramKit/ProductAlerts/Test/Integration/ManagementChecks.php";
$om = Magento\Framework\App\Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(Magento\Framework\App\State::class)->setAreaCode("graphql");
$om->configure($om->get(Magento\Framework\ObjectManager\ConfigLoaderInterface::class)->load("graphql"));
$om->get(Magento\Store\Model\StoreManagerInterface::class)->setCurrentStore((int)getenv("STORE_ID"));
(new KramKit\ProductAlerts\Test\Integration\ManagementChecks($om))->verify(
    (int)getenv("STORE_ID"), (int)getenv("OWNER_ID"), (int)getenv("OTHER_ID"),
    (int)getenv("PRODUCT_ID"), (int)getenv("OTHER_STORE_ID")
);
'
```

Verify guest management and the public preview and request operations separately through HTTP. Test an inert GET, confirmation by POST, pause, stale revision, resume, edit, expired management token, reconfirmation and cancellation. Verify a second customer and an unrelated store view cannot manage the alert.

## Reproducible queue profile

The following fixture **persists active synthetic requests**. Use an empty, disposable database with Magento cron stopped and a transport that captures only local test messages. Never run it on a live store. Use a sold-out product with a known SKU. Set `SELECTION` to the JSON choice, for example `{"pick":[],"qty":1}` for a simple product. Run each profile on a fresh database snapshot with empty budgets, request and ledger tables.

```sh
COUNT=100000 php -r '
require "app/bootstrap.php";
require "app/code/KramKit/ProductAlerts/Test/Integration/QueueFixture.php";
$om = Magento\Framework\App\Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(Magento\Framework\App\State::class)->setAreaCode("frontend");
$om->get(Magento\Store\Model\StoreManagerInterface::class)->setCurrentStore((int)getenv("STORE_ID"));
$om->get(KramKit\ProductAlerts\Test\Integration\QueueFixture::class)->seed(
    (int)getenv("PRODUCT_ID"), json_decode(getenv("SELECTION"), true, 8, JSON_THROW_ON_ERROR), (int)getenv("COUNT")
);
'
time php -r '
require "app/bootstrap.php";
$om = Magento\Framework\App\Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(Magento\Framework\App\State::class)->setAreaCode("crontab");
$om->get(Magento\Store\Model\StoreManagerInterface::class)->setCurrentStore(0);
$om->get(KramKit\ProductAlerts\Cron\Process::class)->execute();
'
```

With no stock change, inspect the number checked, outstanding due count, elapsed time, recorded reason and captured messages. Repeat the worker until all 100,000 are checked. Expect zero sends. This measures coalescing of one common selection. Vary products, stores, quantities and groups separately for capacity planning.

Repeat with 100 one-unit requests and defaults. Restore ten units and append a reservation of minus five through Magento on the mapped stock. Start two workers together. Expect the five oldest requests to send, with 95 held. Repeat immediately and verify no duplicate. Compensate the five reserved units and verify five additional invitations after the inventory signal. Also mix grouped, simple and bundle requests sharing one component and verify the same budget applies. Destroy the test copy after verification.

For each theme, test the product link, keyboard-only review, a narrow viewport, restored selections and quantities, and both full-page cache states. Verify stock-managed, backordered and unmanaged products, a second website with separate inventory, account pricing, hidden prices and tax configuration changes. Before enabling a Commerce-only product or custom product adapter, compare native purchase selection, salability and subtotal on that edition with a matching test cart.
