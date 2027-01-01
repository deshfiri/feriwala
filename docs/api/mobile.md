The API behind the Banij mobile app. JSON over HTTPS, versioned in the path (`/api/mobile/v1`).

## Authentication

Sign in with `POST /auth/login` to get a bearer token, then send it on every other call:

```
Authorization: Bearer <token>
```

If the account has two-factor authentication on, login answers `202` with a `challenge_token`; finish with `POST /auth/two-factor-challenge`. A token belongs to one device. Tokens expire (30 days by default); a `401` means sign in again. `POST /auth/logout` revokes the current token.

A login that is suspended gets `403` with `code: account_unavailable` on any call, and its token is revoked.

## Language

Send `Accept-Language: en` or `bn`. Without it the person's saved language is used. Labels and messages come back in that language; every response carries `Content-Language`.

## Money

Money is **flat Taka**, never poisha. It is always an object produced by the server, with the amount as a decimal **string** and a currency code:

```json
{ "amount": "100.50", "currency": "BDT", "formatted": "৳100.50" }
```

Do not parse it into a float, and do not compute totals in the app — show what the server sends. Amounts you submit are decimal strings exactly as typed (`"100.50"`); more than two decimal places is rejected, never rounded.

## Identifiers

Resources are addressed by a public ULID or slug (`id`), never a database id. Anything not belonging to the signed-in person answers `404`.

## Business account gate

A business account must be activated before most of the API opens (onboarding, KYC, packages, profile, security and notifications are open earlier). Until then those calls answer `403` with `code: account_not_activated`; the app should send the person to onboarding. `code: no_business_account` means the login has no business (platform staff, invitees).

## Feature restrictions (D137)

Staff may restrict single features of a business or vendor without suspending it. `GET /auth/me` (`restrictions`) and the vendor profile list them as `{feature, ends_at}`; draw a lock on those screens and keep the rest working. A restricted call answers `403` with `{ "code": "feature_restricted", "feature": "wallet_withdrawal", "ends_at": "…" | null, "message": "…" }`. Show "Access Restricted", the message, and a way to open a support ticket. The reason staff gave is never sent. Features: `wholesale_ordering`, `partner_selling`, `website_management`, `storefront_access`, `product_publishing`, `product_management`, `manual_order_creation`, `order_modification`, `my_products`, `wallet_withdrawal`, `content_library`, `coupon_management`, `team_management`; vendors: `product_submission`, `product_modification`, `price_modification`, `stock_management`, `product_supply`, `withdrawal_requests`.

## Vendor support tickets (D137)

Vendors have the same support ticket endpoints as partners, under `/supplier/support/tickets` (list, `create` form, open, show, `replies`, `close`, `reopen`, `rating`, `attachments/{id}`), open to any signed-in vendor, approved or not. A vendor's own messages have `from: vendor`; a ticket may point at a catalogue product only (`related_kind=product`, `related_id` its BPC). Notifications about a ticket carry `ticket` (its id).

A message in a ticket, a partner's or a vendor's, carries `edited_at`: when the Banij agent who wrote it last changed its words, or `null` (D157). Show "Edited" beside its time. The app cannot edit a message.

## Vendor orders that end (D131)

When Banij no longer needs the goods, it cancels the vendor's order. `GET /supplier/fulfilment/{id}` tells that apart from an order the vendor turned down itself: both have `status: cancelled` with the reason in `cancelled_reason`, and `was_declined` is `true` only when the vendor turned it down. Show "Declined" or "Cancelled" by it. A step sent after Banij cancelled the order is refused with a message to show as it is; load the order again then.

## Vendor Platform fee (D140)

What Banij pays a vendor for goods may carry a Platform fee. It is already off `net_amount` everywhere. `GET /supplier/payables`, `/supplier/payables/{id}`, `/supplier/fulfilment/{id}` and `payable` in `/supplier/allocations` carry `platform_fee`: `{ percent, base, amount }`, or `null` when there is none. Then show no line for it. A payable also carries `settled_amount` and `outstanding_amount`: what is paid and what is still to come. Until Banij pays, the fee follows the rate in force, so it can change; say it is set on payment. `payable_totals` in `/supplier/wallet` adds `platform_fees`, and its other figures are after the fee.

## Wholesale Platform fee (D140)

A wholesale order may carry a Platform fee on its products, as part of its total. `platform_fee` is `{ percent, amount }`, or `null` when there is none. Then show no line for it. It is in the cart, in `GET /wholesale/checkout` and in `totals` of an order, where `total` already includes it. Show it as the last line before the total: "Platform fee (3%)". The cart also carries `total_so_far`, the subtotal and the fee together: delivery, tax and a coupon are only known at checkout. A wallet movement (`GET /wallet/transactions/{id}`) carries `platform_fee` as Money or `null`: how much of that movement is the fee.

When the rate changed after an order was placed and before it was paid, `POST /wholesale/orders` and `POST /wholesale/orders/{id}/payment` answer `422` with `errors.platform_fee`. That order is cancelled, nothing was charged, and its products are still in the cart. Show the message, load `GET /wholesale/checkout` again for the new total, and let the person confirm and order again. When the gateway cannot say whether the order was already paid, nothing changes: paying it again answers `422` with `errors.order` (placing it again, `200` with `message`), and the person tries again in a moment. MOBILE_PAYMENTS.md, section 3, has the steps.

## Wholesale delivery charge (D160)

A wholesale order that is delivered pays by the zone of its delivery address and its weight, at the same rates as a customer order. `GET /wholesale/checkout` says how the charge was reached:

- `delivery`: what is paid, after any delivery coupon. `0.00` while `delivery_priced` is `false`: show no price then.
- `delivery_priced`: `false` until there is a delivery address the charge can be worked out for. The order cannot be confirmed before that.
- `delivery_area`: the zone's name, to show beside the charge, or `null`.
- `delivery_free`: delivery to this zone is free.
- `delivery_weight`: `{ grams, included_grams, extra_kg, per_kg, charge }` when the weight added something, already in `delivery`, or `null`.
- `delivery_problem`: why it cannot be priced, to show the person, or `null`.

Confirming or placing an order whose delivery has no price answers `422` with `errors.addresses`. Use a saved address: it carries its area. An address typed in words is found only by the exact names of its district and area.

## Exchanging an order the partner took (D144)

An order a partner took by hand can be exchanged for any product they may sell, not only what their storefront publishes. `replacements` in `GET /cases/request/{order}` then holds the first 100, the storefront's own first. For the rest, search with `GET /cases/request/{order}/products?search=…`: up to 40 products as `{ sku, label, price, image, stock }`. It works for a storefront's own orders too, with what that storefront publishes.

## Package offers

A package may be sold at an offer price for a while (D156). Every total the API returns has it in already; the app only shows it, and works out no price or percentage itself.

An offer may be for new registrations, for upgrades, or both, with a different discount for each; each address below only carries the one that applies to it.

- `GET /packages` (new registrations): `fee` is the regular price. `offer` is `null`, or `{ price, percent_off, ends_at, ends_label }` while an offer runs: show `price`, with `fee` struck through and "`percent_off`% OFF". `ends_at` is `null` when it has no end date; `ends_label` is its last day, ready to show beside the discount.
- `GET /subscription/change` (upgrades): each option carries the same `offer`, worked out on what is left to pay after the credit for the current package. `payable` is what the upgrade costs and `regular_payable` what it would cost without the offer (`null` when there is none): show `payable`, with `regular_payable` struck through. An offer or a coupon never brings an upgrade to 0.
- **Quotes:** a line sold on offer carries `regular` and `percent_off`. Both are `null` on every other line. In an upgrade's quote the offer is a `discount` line of its own, after the credit.
- **Paying** (`POST /checkout`, `POST /subscription/change`): send `shown_total`, the total on the screen, as `quote.total.amount`. If the offer or a coupon has ended meanwhile, the answer is `422` and nothing is taken: load the quote again and show the new total. Without `shown_total` today's price is charged.

## Errors

| Status | Meaning                                                                       |
| ------ | ----------------------------------------------------------------------------- |
| `401`  | Missing, expired or revoked token.                                            |
| `403`  | Not allowed. Check `code` (`account_not_activated`, `feature_restricted`, …). |
| `404`  | Does not exist, or is not yours.                                              |
| `422`  | Validation failed. `errors` maps each field to its messages.                  |
| `429`  | Too many requests. Wait `Retry-After` seconds.                                |

Validation errors look like `{ "message": "…", "errors": { "field": ["…"] } }`.

## Pagination

List endpoints take `page` and `per_page` and return `data`, `links` and `meta` (`current_page`, `last_page`, `per_page`, `total`).

## Rate limits

120 requests per minute per signed-in person. Failed logins are throttled separately: 5 per minute per email and 30 per quarter-hour per address.

## KYC: typed answers that are dates

In a KYC form (`GET /kyc`, `GET /supplier/kyc`), a slot with `evidence: "value"` may carry `format: "date"` (D106): a date of birth, or a document's issue or expiry date. Show a date picker for it and send the date as `YYYY-MM-DD` to `kyc/evidence/value`; `DD/MM/YYYY` is accepted too, and anything that is not a real date between 1900 and 2100 answers `422`. Its `current` then holds `date` (`YYYY-MM-DD`) and `value_preview` as the date written out ("25 Mar 1990"). A slot without `format`, or with `format: "text"`, is a text box as before.

## KYC: sections sent on their own

Each group of a KYC form (`batch.groups[]`, such as Identity Verification and Business Verification) carries `section` (D110): `status` (`open`, `submitted`, `approved`), `editable`, `submitted_at`, `sent_back` with the reviewer's `note`, and `missing` (what it still needs). Show a Submit at the foot of each open section, enabled once `missing` is empty, and send `POST kyc/submit` (or `supplier/kyc/submit`) with `confirm: true` and `section: <group key>`. A sent section cannot be changed until staff send it back. Without `section`, every ready section is sent and then the whole round, as before.

`GET /supplier/kyc` also carries `verify_again` (D114): `{ instructions }` when Banij asked an active Vendor to verify part of their KYC again (a document expired, or became required), else `null`. Show the instructions above the form. The round asks only for what was named, the Vendor stays active while they answer, and it is sent with the same `supplier/kyc/submit`.
