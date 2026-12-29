# Managing your product alerts

## Storefront

- Sign in and open **My Account → My Alerts**. The list belongs to the current store view. Switch store views to manage alerts you requested elsewhere.
- For a guest request, use **Manage product alert** in the confirmation email. You can also open **Open alert preferences** from a guest cancellation link while the request is current. Opening a link only displays a page. Submitting the form applies the action.
- **Pause alert** stops eligibility checks while the alert is paused. **Resume alert** schedules a new check. Each action preserves the original condition and expiration.
- Save a new condition under **Change alert condition**. Review the current comparison price when the form provides one. The new condition applies to the same product selection and needs email confirmation within 24 hours. Confirmation activates the edited alert for 90 days, including an alert that was paused before editing. Use the links in the new email to manage the updated request.
- Choose **Email me once before this alert expires**, then save the reminder preference. You can turn it off from the same form. An active alert can receive one reminder during its final 72 hours. The reminder is separate from the notification that matches the alert condition. Re-enabling the preference after a reminder is processed does not schedule another reminder for that expiry.
- **Remove alert** deletes the request and prevents a future send. During the **Sending** state, a message may be entering transport and the alert cannot be changed. Completed and expired alerts leave the management list.

If the catalog selection, price access, currency or customer group has changed, the page may hide the condition amount and prevent editing. You can still pause or remove an alert before it enters the send queue. A confirmation link for an already confirmed, removed or expired request cannot activate it again.

## GraphQL account management

Use a Magento customer bearer token and the appropriate `Store` request header. Results belong to the authenticated customer in that store view. Pass the most recently returned `revision` with each change. If it has changed, refresh the list before retrying. The list has a maximum page size of 25.

```graphql
query MyProductAlerts {
  kramkitProductAlerts(pageSize: 10, currentPage: 1) {
    total_count
    page_info {
      current_page
      page_size
      total_pages
    }
    items {
      id
      revision
      label
      condition
      status
      remind
      expires_at
      edit_review
      edit_kinds
      comparison_price
      currency
    }
  }
}
```

```graphql
mutation PauseProductAlert($id: ID!, $revision: Int!) {
  updateKramkitProductAlert(input: { id: $id, revision: $revision, action: PAUSE }) {
    id
    revision
    status
  }
}
```

The `RESUME` action uses the same fields as `PAUSE`. For `REMINDER`, add `remind: true` or `remind: false`. For `EDIT`, provide one of the returned `edit_kinds` as `kind` and echo `edit_review` as `review`. Set `threshold` to a decimal string for `target` and `percent`. A successful edit returns `pending` until the revised request is confirmed by email.

```graphql
mutation RemoveProductAlert($id: ID!, $revision: Int!) {
  cancelKramkitProductAlert(id: $id, revision: $revision)
}
```

The account API exposes catalog labels for the selection. Customer addresses, management links and shopper-entered option text and dates stay private. Manage guest requests from their storefront links.

## Requesting an alert

Send GraphQL requests over HTTPS using POST and the storefront's `Store` header. The selection string is JSON in the [catalog format](Catalog.md). Replace the example product ID and child ID with a matching pair in that store. Show the returned selection and subtotal to the shopper and obtain explicit consent before submitting the mutation. Treat the review digest as opaque. Refresh the preview if the details have changed. Use variables for private inputs and exclude them from query logs.

```graphql
query ReviewAlert($product: Int!, $selection: String!) {
  kramkitAlertPreview(product_id: $product, selection: $selection) {
    label
    price
    currency
    salable
    stock_enabled
    price_enabled
    review
  }
}
```

```json
{
  "product": 42,
  "selection": "{\"pick\":[43],\"qty\":2}"
}
```

```graphql
mutation RequestStockAlert(
  $product: Int!
  $selection: String!
  $review: String!
  $consent: Boolean!
  $email: String
) {
  requestKramkitAlert(
    product_id: $product
    selection: $selection
    review: $review
    kind: "stock"
    consent: $consent
    email: $email
    remind: false
  )
}
```

Use `stock` only when `stock_enabled` is true. When `price_enabled` is true, use `drop`, or pass `threshold` as a decimal string for `target` or `percent`. Do not send a threshold for `stock` or `drop`. Signed-in requests use the account email. Guests must supply their own address. A successful response is deliberately the same for a duplicate or rate-limited request. Email confirmation is still required. Preview requests have a separate network limit of 180 per UTC hour.
