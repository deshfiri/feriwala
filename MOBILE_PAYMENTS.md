# Mobile API: payments

Base URL: `{APP_URL}/api/mobile/v1`. Every call needs `Authorization: Bearer <token>`.

Full request and response shapes are in the generated docs:

- `{APP_URL}/docs/mobile` (browsable)
- `{APP_URL}/docs/mobile.json` (OpenAPI)

## How payment works

The app never collects card or mobile-wallet details itself. Every gateway payment follows the
same five steps:

1. The app calls a payment endpoint.
2. The server answers with a `redirect_url`.
3. The app opens `redirect_url` in an in-app browser (WebView or Custom Tab).
4. The person pays on the gateway's own page.
5. The gateway tells the server the result directly, then the app asks the server for the
   outcome.

Nothing the app sends back decides whether a payment succeeded. The server works out every amount;
the app only sends a gateway name and, for a top-up, the amount.

Gateway names come from the `gateways` list in the endpoint's `GET` response. Send amounts as
decimal strings in Taka, for example `"500.00"`.

## 1. Activation (registration and package fee)

| Method | Path                       | Purpose                                                                                  |
| ------ | -------------------------- | ---------------------------------------------------------------------------------------- |
| GET    | `/checkout`                | Breakdown, total and gateways. Add `?coupon=CODE` to preview a discount.                 |
| POST   | `/checkout/coupon`         | Check a coupon: `{ "code": "..." }`                                                      |
| POST   | `/checkout`                | Pay: `{ "gateway": "...", "coupon": "optional" }` returns `{ redirect_url, payment_id }` |
| GET    | `/checkout/payment`        | Status of the latest payment. Poll while `is_open` is true.                              |
| POST   | `/checkout/payment/verify` | Ask the gateway now instead of waiting.                                                  |

- `409 no_package_selected`: choose a package first.
- `422` on `gateway`: the gateway is unavailable.
- `422` on `address.*`: this gateway needs a postal address. See `payer_address` in the
  `GET /checkout` response.
- `429` on `/checkout/coupon` (and the wholesale `PUT /wholesale/checkout/coupon`): more than 10
  codes tried in a minute. Wait a minute, then let the partner try again.
- With no `coupon` sent, the checkout shows the best coupon that applies itself:
  `coupon.automatic` is `true`. When the partner removes it, send `skip_automatic=1` with
  `GET /checkout` and `POST /checkout` so it stays off. `POST /checkout/coupon` with an empty code
  also returns the checkout without one.
- `given_coupons` lists the codes Banij gave this partner (`code`, `name`). Show them under the
  coupon box; tapping one sends that code.
- Renewals (`GET/POST /subscription/renew`) and upgrades (`GET/POST /subscription/change`) take
  the same `coupon` and `skip_automatic`. On `GET /subscription/change` each option has its own
  `coupon` outcome, because a code can fit one package and not another. A move down takes no
  coupon.
- Wholesale checkout: `coupon` is also set for a coupon Banij applied on its own
  (`automatic: true`). `coupon.delivery` is true for a delivery coupon, whose `discount` comes
  off delivery: `delivery` is what is paid after it and `delivery_discount` what it took off.
  `DELETE /wholesale/checkout/coupon` also keeps automatic coupons off until a code is sent.

## 2. Wallet top-up (account must be activated)

| Method | Path             | Purpose                                                                              |
| ------ | ---------------- | ------------------------------------------------------------------------------------ |
| GET    | `/wallet/top-up` | Minimum amount, suggested amount and gateways                                        |
| POST   | `/wallet/top-up` | `{ "amount": "500.00", "gateway": "..." }` returns `{ redirect_url, payment, plan }` |
| GET    | `/wallet`        | Balance. The top-up appears once the gateway confirms it.                            |

## 3. Wholesale order payment

| Method | Path                                          | Purpose                                                      |
| ------ | --------------------------------------------- | ------------------------------------------------------------ |
| POST   | `/wholesale/orders/{order}/payment`           | Pay the order. Optional body: `{ "payment_method": "..." }`. |
| POST   | `/wholesale/orders/{order}/payment/return`    | The gateway sent the person back after paying.               |
| POST   | `/wholesale/orders/{order}/payment/failed`    | The gateway reported a failure.                              |
| POST   | `/wholesale/orders/{order}/payment/cancelled` | The person cancelled at the gateway.                         |

- **Paying:** the response is the order plus `redirect_url`. If the order was paid from the
  wallet, there is no URL and the order is already paid.
- **Coming back:** forward the gateway's return query parameters as the body of the `return`,
  `failed` or `cancelled` call.
- **Result:** `return` answers with `outcome`, which is one of `paid`, `held`, `reconciling`,
  `checking` or `failed`. `failed` and `cancelled` change nothing by themselves.
- **Gateway down:** `503 gateway_unavailable`.

## 4. Website charges and renewals (paid from the wallet, no gateway)

| Method | Path                                             |
| ------ | ------------------------------------------------ |
| POST   | `/websites/{website}/charges/{charge}/payment`   |
| POST   | `/websites/{website}/domains/{domain}/renewal`   |
| POST   | `/websites/{website}/hostings/{hosting}/renewal` |

- `403`: this person may not spend the account's money.
- `422`: the wallet cannot cover the charge.

## Recommended app flow for a gateway payment

1. Call the payment endpoint and keep `redirect_url`.
2. Open `redirect_url` in an in-app browser.
3. When the browser closes, or reaches the return address, check the outcome:
    - for activation or a top-up, call `GET /checkout/payment` (or `/verify`);
    - for a wholesale order, call `POST .../payment/return` with the gateway's parameters.
4. While the status is still open or `checking`, poll for a short while. The gateway's own
   notification may arrive a few seconds later.
