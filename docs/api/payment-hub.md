# Banij payment hub for partner storefronts (D41)

Every partner storefront's online payment is taken by Banij — the merchant of record (D12) — through **one** gateway, the hub's default. Customers choose _Online payment_, never a provider. COD is unchanged.

```
Storefront checkout ──POST /orders (payment.method=online)──▶ Banij API
                    ◀── payment.redirect_url = https://<banij>/pay/<token>
Customer browser ──GET /pay/<token>──▶ Banij: check link → settle gateway (default, first attempt)
                                       → open hosted session → 303 to the gateway (no Banij page)
Gateway ──IPN POST /webhooks/payment/{gateway}──▶ Banij: verify with the provider's API → Paid
Gateway ──browser──▶ /website-orders/{order}/payment/{return|cancelled|failed} ──303──▶ storefront
Banij ──signed webhook payment.* / order.status_changed──▶ storefront /webhooks/banij-api
Storefront order page ──GET /orders/{id} (signed)──▶ shows "paid" only when Banij says so
```

## Switches

| Switch                     | Where                                                       | Default | Effect                                                                                                                                             |
| -------------------------- | ----------------------------------------------------------- | ------- | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| `PAYMENT_HUB_AVAILABLE`    | `.env` (`payment.storefront_hub.available`)                 | `false` | The deployment's feature flag. Set to `true` only after the gateway merchant has approved centralized collection for several partner websites.     |
| Hub enabled                | Admin → Settings → Payments → _Partner storefront payments_ | off     | New storefront online payments go through `/pay/{token}` and the default gateway. Needs a default that can take payments.                          |
| Default gateway            | same card                                                   | none    | EPS or SSLCOMMERZ (`payment.storefront_hub.gateways`). Must be switched on and credentialled. Exactly one (a single setting written under a lock). |
| Online payment per website | Website → Settings → _Online payment_ (partner or staff)    | on      | Off: the storefront offers COD only.                                                                                                               |

With the hub **off**, storefront online payment works exactly as before this change (gateway fixed at placement, session opened at once, `redirect_url` is the gateway's own address). Switching the hub off stops only _new_ hub attempts: verification, IPN, returns, refunds and reconciliation of existing payments always run on the payment's own gateway.

Other settings: `PAYMENT_LINK_TTL` (seconds a link lives, default 900, never past the payment's own window), `payment.storefront_hub.session_reuse_seconds` (600: opening the same link again reuses the hosted checkout it opened), `payment.gateways.{name}.checkout_hosts` (the only hosts the hub redirects to).

## Gateway selection rules

- The default is resolved when the customer **first opens** the link, persisted on the payment (`gateway`, `gateway_mode`) under the payment's settlement lock, before any provider call.
- A payment already handed to a gateway keeps that gateway, mode and credentials, whatever the default becomes. Changing the default affects new attempts only.
- If the default cannot take payments (switched off, credentials missing), storefronts stop offering online payment. There is **no** automatic failover to another gateway.
- The default gateway cannot be switched off while the hub runs on it: choose another default or switch the hub off first.
- A Partner's own gateway (D36) is never replaced by the hub.
- A storefront that still sends `payment.gateway` is not refused: the hub's default is used.

## Links (`GET /pay/{token}`)

32 random bytes, base64url; only the SHA-256 is stored (`payment_link_tokens`), bound to the payment, order and website, with an expiry. Answers are `Cache-Control: no-store`, `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex`; the route is rate limited. Outcomes:

| Situation                                                                                        | Answer                                                                             |
| ------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------- |
| Valid, payment waiting                                                                           | 303 to the gateway's hosted checkout (host checked against `checkout_hosts`)       |
| Opened again within the reuse window                                                             | 303 to the same checkout (no new session)                                          |
| Paid, or being confirmed by the gateway                                                          | 303 to the storefront, `payment=return`                                            |
| Expired link                                                                                     | 303 to the storefront, `payment=expired`                                           |
| Gateway refused / unreachable / unknown host / order no longer payable                           | 303 to the storefront, `payment=fail` (the order page offers _Pay now_)            |
| Unknown token                                                                                    | 404 plain text                                                                     |
| Opened twice at once (double click, second tab, link preview, another link for the same payment) | One opening at a time per payment; the second reuses the checkout the first opened |

The storefront address is the one the shop sent with the order (`payment.return_url`, if it still belongs to the website) or its home page — never an address from the request.

## Attempts, returns and retries

- **Every attempt is matched.** EPS takes a new transaction id per attempt. Each one is kept (`payment_attempt_references`), and returns, IPNs and reconciliation match against all of them, so a customer who reopened the link but paid in the first tab is still credited.
- **The outcome is the verified one.** After the browser return is verified, the customer is sent to the storefront with `payment=return` when the payment is paid or being confirmed, whichever return address the gateway used, and `payment=fail` (or `cancel`) when the gateway said it was not paid.
- **Backing out is not the end of the order.** A storefront payment whose attempt the gateway reports cancelled or failed stays open until its window closes, and the order page's _Pay now_ starts a new attempt of the same payment. The window closing cancels it, as before.
- **Closed payments are asked once more.** A payment that closed after being sent to a gateway (window ran out, cancelled) is checked with the gateway once, 10 minutes to 48 hours after closing. A success found then never pays the cancelled order: the order moves to `refund_pending` and a refund for the customer opens by itself, which staff send (D146).
- **EPS needs the customer's own address.** For a storefront order the payer's name, mobile, email and address are the customer's, never the Partner's. Email falls back to Banij's sending address. An online order that would go to EPS without a full address (street, city, district or division, 4-digit postcode, country) is refused at `POST /orders` with `422 payer_address_incomplete` and `details.missing`.

## Storefront API (additive to v1)

- `POST /orders` and `POST /orders/{order}/payment-session` (hub on): `redirect_url` (and `payment_url`) is the Banij link; the payment-session answer also carries `payment_id`, `payment_status`, `expires_in`. No gateway is contacted until the link is opened.
- Order payload: `payment.id` and `payment.status` added beside `payment.state`.
- `GET /payments/{payment}` (`orders:read`): `{payment_id, order_id, payment_method, payment_status, gateway, amount, expires_at, paid_at, order_status}`, scoped to the website (another website's payment is 404).
- `GET /checkout/quote`: `payment.methods` includes `online` only when the website offers it and a payment can be taken; with the hub on, `gateways` is empty (the customer does not choose).

## Webhooks to storefronts

New events, through the existing signed, retried, dead-lettered outbox (same headers, HMAC of `timestamp.body`, delivery id): `payment.pending`, `payment.confirmed`, `payment.failed`, `payment.cancelled`, `payment.expired`, `payment.refunded`, `payment.partially_refunded`.

```json
{
    "event": "payment.confirmed",
    "occurred_at": "…",
    "website_id": "…",
    "data": {
        "order_id": "01…",
        "payment_id": "01…",
        "payment_method": "online",
        "payment_status": "paid",
        "gateway": "sslcommerz",
        "amount": "1600.00",
        "currency": "BDT",
        "order": {
            "id": "01…",
            "reference": "…",
            "storefront_order_reference": "…"
        }
    }
}
```

`data.order` names the order only: a status read mid-transaction could be a step behind, and deliveries are unordered, so the order's own move is told by `order.status_changed`. Cash-on-delivery payments are never announced as `payment.*`. A webhook is a hint: the storefront re-reads the order before showing _paid_. Older storefronts ignore unknown events (contract §8).

## Gateway callback URLs (register with the provider)

All on the Banij domain (`APP_URL`):

- IPN: `https://<banij>/webhooks/payment/{gateway}` (and `/webhooks/payment/{gateway}/{payment}` for Partner-owned gateways, unchanged)
- Browser return: `https://<banij>/website-orders/{order}/payment/return`, `/cancelled`, `/failed`
- Customer link: `https://<banij>/pay/{token}`

## Money and settlement (unchanged rules)

Online payment changes only how the customer pays. Payment confirmation records the customer's money; it credits no partner profit. Delivery starts the existing profit settlement: _Awaiting Payment_ for 24 hours, then _Paid_ by the existing job, with the existing ledger references preventing duplicate credits. An order paid online has a Platform fee rate of its own, 0% until it is set (D140), apart from the gateway fee. Gateway fees are recorded on the payment (`gateway_fee`) and are **not** deducted from partners (proposed policy: Banij absorbs them — pending business approval). Unpaid online orders never enter fulfilment; courier bookings of online orders carry zero cash to collect. Refunds, chargebacks and reconciliation use the existing billing module (`ProcessRefund`, `ReconcileGatewayPayments`, `ReconciliationRequired`).

## Rollout

1. Deploy Banij (migration `payment_link_tokens` is additive). Nothing changes while `PAYMENT_HUB_AVAILABLE=false`.
2. Get the gateway merchant's written approval for centralized collection across partner websites; register the callback URLs above; enter credentials (Admin → Settings → Payments → gateway), test the connection, switch the gateway on.
3. Set `PAYMENT_HUB_AVAILABLE=true`, `php artisan config:cache`.
4. Choose the default gateway and switch the hub on. Storefronts are told (`website.updated`).
5. Deploy the storefront update (order page status polling, `payment.*` handling). Older storefronts keep working: they follow `redirect_url` wherever it points.

Workers: `queue:work --queue=payments,webhooks` as before. Schedule: `model:prune` (expired links) daily.

## Rollback

Switch the hub off in the admin card (or set `PAYMENT_HUB_AVAILABLE=false`). New online payments go back to the previous flow at once; payments already started through the hub are still verified, returned and refunded on their own gateway. The migration can stay; rolling it back drops only the link table.

## Blockers and approvals

- **Merchant approval** for collecting payments for several partner websites under Banij's merchant account: not confirmed by either provider's public documentation (SSLCOMMERZ v4 docs are silent on aggregator/sub-merchant rules and registered domains; EPS publishes no public API documentation). Keep `PAYMENT_HUB_AVAILABLE=false` until it is in writing.
- **EPS**: adapter built from EPS's SDKs; IPN unconfirmed; refunds not offered by the adapter (rejected, never simulated). Needs sandbox credentials and a real transaction to confirm.
- **Gateway fee policy** (Banij absorbs, proposed) and **post-payout refund adjustment policy** need business approval; until then nothing is deducted from partners.
- No sandbox or production transactions were run in this change: tests use mocked provider responses.
