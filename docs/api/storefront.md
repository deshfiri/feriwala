The API a partner's website uses to read the catalogue and place orders (`/api/storefront/v1`). **Frozen at v1:** fields may be added, nothing is removed or renamed without a v2. The full contract is `requirements/05-storefront-api-contract.md`; this page is its reference form.

## Authentication

There are no tokens. Every request is signed with the website's credential:

```
Authorization: Banij-HMAC-SHA256 Credential=<key_id>, Signature=<hex>
X-Banij-Timestamp: <unix seconds>
X-Banij-Nonce: <uuid v4>
```

The earlier names (`Feriwala-HMAC-SHA256`, `X-Feriwala-*`) are still accepted from stores not updated yet, and webhooks carry both names. The signed content does not depend on the names.

The signature is `HMAC-SHA256(secret, canonical_request)`, where the canonical request is the method, the path plus sorted query string, the timestamp, the nonce and the hex SHA-256 of the raw body, one per line. HTTPS is required. A timestamp more than 300 seconds from server time, or a nonce seen in the last 600 seconds, answers `401`. Each credential carries scopes (`catalog:read`, `inventory:read`, `orders:read`, `orders:write`, `customers:write`, `returns:write`); a call outside them answers `403`. The credential identifies the website, so no call names one.

The signing string and header names are specified in contract §3.2 — the Swagger "Authorize" button cannot compute a signature, so use the contract's sample code to test.

## Idempotency

Every write must carry `Idempotency-Key: <uuid v4>`. The same key is answered once with the same bytes however many times it arrives.

## Money

Flat Taka. Amounts are in the additive `amount` field as a decimal string. The legacy `minor_units` key survives only through the compatibility adapter in contract §4.1.

## Rate limits

Separate budgets for reads, writes and other calls, per credential and per website. A `429` carries `Retry-After`.

## Messages

`POST /messages` (`customers:write`, idempotent) sends email or SMS for the website, so the storefront needs no mail server or SMS gateway of its own. Two kinds only:

- `{"type":"password_reset","to":{"email"|"mobile"},"name","url","expires_minutes","locale"}` sends the reset link to the customer who asked: by email, or by SMS (under the `storefront_password_reset` switch). `url` must be on the website's own address, or the call answers `422 url_not_this_website`.
- `{"type":"contact_message","from":{"name","email","phone"},"subject","message","locale"}` is kept in Banij (the shop reads it under its website's _Contact messages_) and emailed to the website's `contact_email` when it has one, with the customer as the reply-to. The answer's `channel` is `email`, or `stored` when there was no address to send it to.

`202 {"status":"accepted","channel":"email"|"sms"|"stored"}` means queued, not delivered. Each recipient gets at most 5 messages an hour from one website, and a website can forward 30 contact messages an hour; past that, the call answers `429 too_many_messages`. SMS switched off answers `409 channel_unavailable`.

## Site content kept in Banij

`GET /site` also carries (additive): `branding.favicon_url`; `pages` — `about` (the website's own text) and `privacy_policy`, `terms_of_service`, `delivery_return_policy`, each `{"en", "bn"}`: one wording for every website, set by Banij staff under _Settings → Storefront policies_, rich text as cleaned HTML (`p`, `br`, `strong`/`b`, `em`/`i`, `u`, `h2`–`h4`, `ul`/`ol`/`li`, `a` with an http(s), mailto, tel or `/path` address, `blockquote`, `hr`; nothing else, no attributes but `href`) with `:shop` and `:contact` for the storefront to fill in, null for its standard text — a page saved earlier as plain text comes back as paragraphs, and a storefront should clean it again before printing it; and `social` — `{network: https address}` for `facebook`, `messenger`, `instagram`, `youtube`, `tiktok`, `whatsapp`, `x`, `linkedin`, `pinterest`, `telegram`. `branding.slides` — the home page slider, shown slides only, in the shop's order: each `{image_url, link_url, title}` (the picture is 1280 × 400; `link_url` may be null; `title` is the picture's alt text, null for none); ten at most, and an empty list means the storefront shows `banner_url` as before. Adding, changing, arranging or removing a slide sends `website.updated`. `branding.about_html` — the shop's About text with its formatting, cleaned HTML of the same kind as the policies (null for none; `branding.about` and `pages.about` stay plain words, for storefronts that print text); clean it again before printing it. `GET /categories` lists Banij's categories that hold a product on sale on the website, each with its `image_url` (or null) and `parent` (`{id, slug, name}` or null). Saving the policies sends every website `website.updated`.

Webhooks: new stores are registered at `https://<shop>/webhooks/banij-api`; stores connected earlier keep `https://<shop>/webhook/banij-api` or `https://<shop>/webhooks/feriwala` (never rewritten). Every storefront answers both addresses with the same signed payload and the same `X-Banij-*` signature headers.

## Product descriptions

`GET /products` also takes `page` (1 and up; additive): that numbered page instead of a cursor, with `meta.page`, `meta.per_page`, `meta.total` and `meta.last_page` beside `has_more` (`next_cursor` is null). A page past the last is an empty list. Without `page` the list pages by cursor exactly as before.

**Customer accounts (D53, additive).** Accounts are per website: the same number or email on another website is another account. `POST /customers/verification-codes` `{channel: "mobile"|"email", to}` sends a 6-digit code (5 minutes, 5 tries; `202 {"sent":true,"resend_after":60}`; `429 code_too_soon` with `error.details.retry_after` and `Retry-After`). `POST /customers` and `PATCH /customers/{id}` take `verification: {channel, code}` for the number or email in the same body (or the record's own); a wrong code is `422 verification_failed` and nothing is saved; their answers are `{id, registered_at, mobile_verified, email_verified}`. `is_guest:false` marks the customer registered. A proven number may set its record's name, email and `storefront_customer_reference`; changing the number or email without a code un-proves it; a proven email already proven by another account on the website is `409 customer_email_taken`. `GET /customers/{id}/orders?page=N&limit=20` lists the account's orders (the order objects of `GET /orders/{id}`, newest first) with `meta.page`, `per_page`, `total`, `last_page`, `has_more` and `verified {mobile, email}`: the orders placed while signed in (`is_guest:false` with the account's reference), and — only when proven — every order on the website placed with the number, and with the email. `POST /customers/verification-codes/check` `{channel, to, code}` checks a code without opening or changing an account (what a storefront asks before setting a new password, with a code sent by SMS or, for an account with an email, by email): `200 {"verified":true,"customer":{id, registered_at, mobile_verified, email_verified}|null}` — the code is used up, and a proven number is marked verified on this website's customer who holds it; a wrong or expired code is `422 verification_failed`. Customer codes and password-reset SMS are charged to the website's owner (D53).

A product's `description` is plain words (blocks separated by a blank line, list items on their own lines), as it always was. Additive: `description_html` carries the same description with its formatting from Banij's product editor — headings (`h2`–`h4`), paragraphs, bold, italic, underline, strikethrough, sub- and superscript, lists, quotes, dividers, links (http(s), mailto, tel or `/path`; external ones with `target="_blank"` and `rel="noopener noreferrer nofollow"`) and tables (`th`/`td` with `colspan`/`rowspan`) — as cleaned HTML whose only style is `text-align: center|right|justify` on a paragraph, heading or cell; null for none. A Partner's own marketing description replaces both (as paragraphs in `description_html`). Clean `description_html` again before printing it.

## Where an order goes, and what delivery costs

`GET /delivery/districts`, then `GET /delivery/district-areas?district=<id>`, give the District → Area list. Send the area's `id` as `delivery.area_id` in the quote and `shipping_address.area_id` in the order. Banij works out the zone (Inside Dhaka, Sub-Dhaka, Outside Dhaka), the charge and any weight charge, and refuses an order whose total does not match. `GET /delivery/zones` lists the zones and their charges. `GET /delivery/areas` (division → district → upazila) still works for storefronts made before this. Contract §5.5.

## Cancelling an order

`POST /orders/{order}/cancellation` (`orders:write`, idempotent) is the customer cancelling on the storefront, until a courier is booked for the order (D77); after that it answers `409 order_not_cancellable`. Stock held for the order is released. An unpaid order answers with `status: "cancelled"`; a paid one with `status: "refund_pending"`, where the refund process takes over. Once dispatched it answers `409 order_not_cancellable` and follows the return process instead.

## Fraud protection (D47, additive)

`POST /orders` takes an optional `client` object for the customer's browser: `ip`, `user_agent`, `device_id` (a random code kept in the shop's own HttpOnly cookie, 16 to 64 letters, digits, `-` or `_`). Values that are not valid are ignored, and nothing is kept while protection is off. Leave `ip` out if the shop is behind a proxy it does not trust.

| Answer                   | Meaning                                   | What to tell the customer |
| ------------------------ | ----------------------------------------- | ------------------------- |
| `422 order_not_accepted` | Blocked customer, device or address       | Contact the shop          |
| `409 repeated_order`     | Same customer, same products, minutes ago | It was already ordered    |
| `422 too_many_orders`    | More orders than allowed in the time      | Try again later           |

Do not retry these. An order may answer `status: "on_hold"` (also after its code is confirmed): somebody is checking it. `order.status_changed` is sent when it goes on or is cancelled.

## Marketing and conversion tracking

Each website sets up Google, Meta and TikTok under _Websites → Marketing & tracking_. Server-side tokens (GA4 API secret, Conversions API token, Events API token) stay encrypted in Banij; no storefront call ever returns one.

- `GET /site` carries `tracking`: `consent_mode` (`granted`|`ask`), `cod_purchase_trigger` (`placed`|`confirmed`|`delivered`), and for each platform the shop switched on, its public ids and switches only — `google {gtm_container_id, sgtm_url, ga4_measurement_id, ads_conversion_id, ads_conversion_label, search_console_verification, browser_tags: gtag|gtm, enhanced_conversions, feed, server_events}`, `meta {pixel_id, domain_verification, browser_tags: pixel|gtm, feed, server_events}`, `tiktok {pixel_id, browser_tags, feed, server_events}`.
- `POST /orders` takes an optional `tracking` object: the visit behind the order — `page_url`, `landing_url`, `referrer`, `consent {ad_storage, analytics_storage, ad_user_data, ad_personalization: granted|denied}`, `client {ip, user_agent, fbp, fbc, ttp, ttclid, ga_client_id, ga_session_id, gclid, gbraid, wbraid, fbclid}`, `utm {source, medium, campaign, term, content}`. Unknown keys are dropped.
- `POST /tracking/events` (`catalog:read`, own rate class `tracking`): up to 25 browser events `{event, event_id, event_time, currency, value, search_term, items[{id, name, price, quantity}], user{em, em_google, ph, ph_e164, external_id: SHA-256 hex}}` plus a shared `context` (as above). Only `view_item, search, add_to_wishlist, add_to_cart, begin_checkout, add_payment_info, sign_up, contact, generate_lead` are taken; they go to Meta's Conversions API and TikTok's Events API with the browser's `event_id` (deduplicated there), never to GA4. `202 {"queued": n}`.
- `POST /tracking/feeds` `{platform, item_count}`: the storefront's product feed was fetched; shown as the feed's sync status.

Order conversions are sent by Banij from the order itself: `purchase` once per order (online: when paid; cash on delivery: at the shop's trigger), event id `purchase.{storefront_order_reference}` — the one the storefront's browser tag uses — plus `order_confirmed`, `order_dispatched`, `order_delivered`, `order_cancelled`, `order_returned`, and GA4 `refund` when a purchased order is cancelled or refunded. Google Ads offline click conversions are served as a CSV at `/tracking/{website}/google-ads-offline.csv?key=…` for a scheduled upload.

**Payment hub (D41, additive).** When Banij's payment hub is on, an online order's `payment.redirect_url` (and the payment-session answer's `redirect_url` / `payment_url`) is a Banij link `https://<banij>/pay/{token}` — follow it as before; it redirects to the gateway. The payment-session answer also carries `payment_id`, `payment_status`, `expires_in`; the order payload `payment.id` and `payment.status`. `GET /payments/{payment}` (`orders:read`) answers one payment's status, scoped to the website. New webhook events: `payment.pending`, `payment.confirmed`, `payment.failed`, `payment.cancelled`, `payment.expired`, `payment.refunded`, `payment.partially_refunded` (`data`: `order_id`, `payment_id`, `payment_method`, `payment_status`, `gateway`, `amount`, `currency`, `order{id, reference, storefront_order_reference}`) — hints; read the order back before showing it paid. With the hub on, `checkout.gateways` in `GET /site` is empty: the customer chooses only _Online payment_. Full details: `docs/api/payment-hub.md`.

**Cancellation reason (additive).** `POST /orders/{order}/cancellation` takes an optional `reason`: one of `changed_mind`, `ordered_by_mistake`, `found_better_price`, `delivery_too_slow`, `wrong_item_or_size`, `payment_problem`, `other` (`StorefrontCancellationReason`). It is written into the order's cancellation record for staff. Any other value is ignored, never refused; a request without one cancels exactly as before.
