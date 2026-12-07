# TorobPay CPG

Implementation follows the supplied TorobPay CPG v1.3.31 document:
https://storage.torobpay.com/backend/cpg_documents/TorobPayCPG.pdf

## Deployment

1. Deploy backend and frontend together. Run `php artisan migrate` before serving the new checkout.
   Gateway ID **5** is reserved for TorobPay. The migration deliberately stops if that ID already exists;
   inspect the existing row and resolve the allocation before deployment, never overwrite historical gateway IDs.
2. Set `TOROBPAY_CLIENT_ID`, `TOROBPAY_CLIENT_SECRET`, `TOROBPAY_USERNAME`, and `TOROBPAY_PASSWORD` in the server environment.
   `TOROBPAY_API_BASE_URL` defaults to `https://cpg.torobpay.com`. `TOROBPAY_ENABLED` is an optional kill switch (defaults to true).
3. Set `TOROBPAY_CALLBACK_URL` to the public backend URL ending in `/api/v1/payment/torobpay` and register it with TorobPay.
   If omitted, the URL is built from `APP_URL`. The callback must accept form POST without customer authentication.
4. Rebuild Laravel's configuration cache (`php artisan config:cache`) and restart persistent workers.
5. The gateway is created **disabled**, and all products start with TorobPay disabled and a zero percentage.
   Enable it in **Admin > Gateways**, then use **Products > Bulk status changes** to enable the intended products and set
   **TorobPay fee percentage** (integer 0-100). Existing selections survive both operations.
6. Ensure the existing Laravel scheduler runs every minute (`php artisan schedule:run` from cron).
   `torobpay:reconcile` recovers recent unpaid TorobPay orders when the buyer does not return to the callback.
7. Complete a merchant-approved sandbox/live acceptance payment, callback, decrease and cancellation before rollout.
   Automated tests use fake HTTP responses; no merchant credentials or live payment were used in development.

## Behavior

- Offers are checked on each checkout entry, for the current payable amount. Disabled, unconfigured, ineligible or failed
  offers are hidden. Every product in the cart must be explicitly enabled; this is also enforced on the server.
- Both regular checkout and approved held-order checkout support TorobPay. Credit payment cannot be combined with wallet funds.
- Like the existing SnappPay flow, credit prices use the regular product price, paid warranty and the configured percentage.
  The fee is rounded per unit in toman, frozen in `order_items.torobpay_fee`, and included in `final_price`.
  Sending, shipping and coupon amounts are converted once from toman to integer rial.
- Customer address, postal code, city, province, full name, recipient mobile and registration mobile are sent to the token API.
- The callback is bound to the saved merchant attempt, provider token and expected amount. Only remotely confirmed and
  settled payments finalize the order. Repeated callbacks do not repeat stock deductions, transactions or notifications.
- Provider status is used to reconcile ambiguous verification/settlement responses. Existing pending token URLs are reused.
- Admin order item decreases/deletions call `update`; increases, non-settled orders and orders with a coupon are rejected.
  Cancellation calls `cancel` for settled purchases and `revert` before settlement. API failures roll back local admin edits.
- **Orders > TorobPay report** uses the existing gateway report/date filter. TorobPay is included in order gateway filters.
- Credentials, bearer tokens, payment tokens and customer details are excluded from request-log bodies.

## Endpoints

- `POST /api/v1/payment/torobpay/eligible` (authenticated, amount in toman)
- `POST /api/v1/payment/torobpay` (provider callback)
- `PATCH /api/v1/admin/product/group-change-torobpay` (`ids`, `torobpay`: 0 or 1)
- `PATCH /api/v1/admin/product/group-change-torobpay-percent` (`ids`, `percent`: 0-100)
- `POST /api/v1/admin/order/torobpay-calc` (existing report date DTO)

Payment initiation, held-order checkout, gateway administration, order cancellation and item changes use the existing endpoints.

## Validation

`php artisan test --filter=TorobPayTest` exercises an isolated in-memory SQLite database and fake provider responses,
including auth, availability, payload totals, fee rounding, held-order retries, callback idempotency, settlement failure,
amount mismatch, coupon/update restrictions, cancellation, and migration rollback. Do not run these tests against a production database.
