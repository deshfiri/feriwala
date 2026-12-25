# Mobile API: partner websites

A partner's own storefront website: requesting it, paying for it, setting it up, choosing what it
sells, and handling its orders.

Base URL: `{APP_URL}/api/mobile/v1`. Every call needs `Authorization: Bearer <token>`, and the
business account must be activated (otherwise every endpoint here is closed).

Full request and response shapes are in the generated docs: `{APP_URL}/docs/mobile` and
`{APP_URL}/docs/mobile.json`.

## Test access

Banij gives the app developer a dedicated **test partner account** that already owns a test
website. Use only that account; never a real partner's login or a staff login.

You receive:

- the base URL, for example `https://hub.banij.co/api/mobile/v1`;
- the test account's email and password: sign in with `POST /auth/login`
  (`{ "email": "...", "password": "..." }`) and use the token it returns;
- optionally the test website's `id`. `GET /websites` returns it too.

Every endpoint is scoped to the signed-in account, so the test account sees only its own test
website. The website may still be in `setup_pending`; settings, logo, banner, categories and
products can be managed in that state. Do not place real orders or payments with the test
account. When testing is over, Banij suspends the account or changes its password.

## Rules that apply everywhere

- **Identifiers.** `{website}`, `{selection}`, `{category}`, `{order}`, `{charge}` and `{return}` are
  the `id` values the API returns (26-character strings). Never use a database number.
- **Your own data only.** A website, order or product that is not this account's returns `404`,
  never `403`.
- **Permissions.** Check the `can` object in responses (`can.pay`, `can.manage`,
  `can.cancel`, `can.request_return`) and hide what is `false`. Doing it anyway returns `403`.
- **Money.** Send amounts as decimal Taka strings, for example `"1250.00"`. Display the money
  objects the server returns; never calculate prices, totals or profit in the app.
- **Errors.** `422` carries `errors.<field>` messages ready to show the person.
- **Partners never create products.** They select products from the central catalogue.

## Step 1. See the websites and the allowance

`GET /websites`

| Key                   | Meaning                                                         |
| --------------------- | --------------------------------------------------------------- |
| `data`                | The account's websites                                          |
| `allocations`         | The website slots the package includes, set up or still waiting |
| `entitlement`         | `allowed`, `limit`, `used`, `remaining`, `expired`              |
| `can.create`          | Always `false`: Banij sets websites up (D125)                   |
| `can.contact_support` | Whether this person may open a support ticket (show "Contact")  |

## Step 2. Banij sets the website up

A partner never asks for a website (D125). Banij staff set it up from the admin panel, against
the partner's package. Until they have, `data` is empty and the package's slot in `allocations`
is `pending_setup`: show "Setup pending" and that Banij sets it up. Its only button is "Contact",
shown when `can.contact_support` is `true`, which opens a new support ticket
(`/support/tickets`, see the generated docs).

A website has an address only once Banij has set its domain up: until then `host` and `url` are
`null` (show "Not set up yet"). There is no `feriwala.shop` fallback address any more.

`GET /websites/create` and `POST /websites` are deprecated: both always answer `403` with the code
`website_set_up_by_banij` and a `message` to show. Remove "Request a website" from the app.

## Step 3. Pay the website's charges (from the wallet)

1. `GET /websites/{website}` returns `data.charges`, `wallet.available` and `can.pay`.
2. For each unpaid charge, call `POST /websites/{website}/charges/{charge}/payment` with no body.
   The server decides the amount.
3. If the wallet is short (`422`), top up first with `POST /wallet/top-up`. See
   [MOBILE_PAYMENTS.md](MOBILE_PAYMENTS.md).

When the last charge is paid, the website moves to `development` by itself. If the wallet could not
cover the charges, it waits in `deposit_pending` until they are paid. Platform staff build and
connect the storefront, so the app only shows the status:

`setup_pending` → (`deposit_pending`, only while waiting for money) → `development` →
(`api_connection_pending`, staff may skip it) → `active`

Other statuses: `low_wallet_balance`, `grace_period`, `temporarily_disabled`, `package_expired`,
`domain_renewal_pending`, `hosting_renewal_pending`, `suspended`, `maintenance`, `closed`.

Domains and hosting are not renewed in the app: show the days left (`time_left`) and "Contact Banij to
renew your domain and hosting before they expire."

## Step 4. Set up the storefront

`GET /websites/{website}/settings` returns the website, the `themes`, the `image_limits` and
`sms_verification`.

**Save the settings** with `PUT /websites/{website}/settings`. Send every field each time:

```json
{
    "name": "Nasrin Fashion",
    "tagline": "optional",
    "about": "optional, plain words",
    "theme": "classic",
    "primary_color": "#1f2937",
    "secondary_color": "#f97316",
    "contact_email": "optional",
    "contact_phone": "optional",
    "contact_address": "optional",
    "banner_link_url": "optional"
}
```

- `theme` is `classic`, `modern` or `minimal`.
- Colours are lowercase `#rrggbb`.

**Logo and banner**

| Method | Path                                               | Body                                                                  |
| ------ | -------------------------------------------------- | --------------------------------------------------------------------- |
| POST   | `/websites/{website}/settings/logo` (or `/banner`) | `multipart/form-data`, field `image`: JPEG, PNG or WebP, 2 MB at most |
| DELETE | `/websites/{website}/settings/logo` (or `/banner`) | none                                                                  |

- **No approval step.** A successful upload or removal goes live immediately; it is not sent to an
  administrator for approval. Update the screen from the website the response returns (it carries
  the new image address). Do not show a "pending approval" state.
- A new picture replaces the old one, and the old file is deleted.
- Every change is written to the audit log with who made it.
- Errors: `403` when the person may not manage the website; `422` for a file that is not an
  accepted picture, or when the website is closed (a closed website cannot be edited).
- Platform staff can also change or remove a partner's logo and banner from the admin panel, so
  always show what the server returns rather than a locally cached copy.

**COD SMS verification at checkout:** `PUT /websites/{website}/settings/sms-verification` with
`{ "enabled": true }`. If `sms_verification.locked` is true, the platform overrides the shop's
choice; show `effective`.

**Maintenance mode is Banij's (changed 2026-12-21):** only Banij's staff turn it on and off. Remove the
switch from the app. While it is on, the website's `status` is `maintenance` and
`lifecycle.maintenance_message` holds what customers read (it may be `null`). The old
`PUT /websites/{website}/maintenance` now always answers `403` with the code
`maintenance_managed_by_banij` and a `message` to show.

## Step 5. Categories (read only)

Banij manages the categories. A product's category shows on the shop by itself.

| Method | Path                             | Body |
| ------ | -------------------------------- | ---- |
| GET    | `/websites/{website}/categories` | none |

## Step 6. Choose what the website sells

There are two paths.

### A. Partner Selling products from the central catalogue

1. `GET /catalog/partner-selling` lists the products this account may sell. Each card has a `slug`.
2. `GET /catalog/partner-selling/{slug}` returns the detail, including `public_id`.

> **Renamed on 2026-12-22.** These were `/catalog/dropshipping` and `/catalog/dropshipping/{slug}`, and the field values `dropshipping` and `dropshipping_enabled` are now `partner_selling` and `partner_selling_enabled`. The old two addresses still answer for now, so an app already installed keeps working; move the app to the new ones, then tell Banij so the old ones can be removed.

3. `POST /websites/{website}/products` with `{ "product": "<public_id>" }` returns a `201` selection
   in status `selected`, not yet on sale.
4. Set the price and details with `PATCH /websites/{website}/products/{selection}`. Send only the
   keys you change:

    ```json
    {
        "price": "1250.00",
        "promotional_price": "1100.00",
        "promotion_starts_at": "2026-12-01T00:00:00+06:00",
        "promotion_ends_at": "2026-12-10T23:59:59+06:00",
        "promo_title": "optional",
        "marketing_description": "optional",
        "website_category_id": "<category id or null>",
        "display_order": 1,
        "is_featured": true
    }
    ```

    Each row's `terms` gives the price range the administrator set and `terms.locked_fields`, the
    fields the partner may not change. Disable locked fields in the form. The server returns `422`
    when:

    - the price is outside the range;
    - a locked field is sent;
    - `promotional_price` is not lower than `price`;
    - promotion dates are sent without a `promotional_price`, or the end is not after the start.
      Both dates are optional.

5. Put it on sale with `PUT /websites/{website}/products/{selection}/publication` and
   `{ "published": true }`. Send `false` to take it off sale.
6. Stop selling it with `DELETE /websites/{website}/products/{selection}`. The catalogue product is
   untouched.

**Listing:** `GET /websites/{website}/products?search=&status=&category=&page=`, 20 per page.

- `status` is `selected`, `published` or `unpublished`.
- `publishing` gives the package's limit on products on sale (`limit`, `used`, `remaining`;
  `limit: null` means unlimited).

### B. Products the account already bought

1. `GET /my-products` lists the products the account bought.
2. `PUT /my-products/{slug}/websites/{website}` with `{ "published": true, "price": "1250.00" }`
   publishes the product (`price` is optional and checked against the range). Send
   `{ "published": false }` to unpublish; the price is kept.

`422` here means the price is outside the range, there is no stock left, the package limit is
reached, or KYC is needed.

## Step 7. Website orders

Customers order on the storefront. The app lets the owner see and manage those orders.

| Method | Path                                                               | Purpose                                                                                                       |
| ------ | ------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------- |
| GET    | `/websites/{website}/orders?search=&status=&page=`                 | Newest first, 20 per page. `statuses` lists the filter values.                                                |
| GET    | `/websites/{website}/orders/{order}`                               | Full order: customer, lines, totals, payment, parcels and tracking, `history`, `returnable`, `returns`, `can` |
| POST   | `/websites/{website}/orders/{order}/cancellation`                  | Cancel an **unpaid** order only (show when `can.cancel`). A paid order is refunded, not cancelled.            |
| POST   | `/websites/{website}/orders/{order}/returns`                       | Ask for a return for the customer (show when `can.request_return`)                                            |
| POST   | `/websites/{website}/orders/{order}/returns/{return}/cancellation` | Withdraw a return before goods come back (show when that return's `can_cancel`)                               |

**Return request body:**

```json
{
    "reason": "damaged",
    "lines": { "SKU-001": 1, "SKU-002": 0 },
    "note": "optional",
    "idempotency_key": "a-new-uuid-per-return"
}
```

- `reason` is one of `damaged`, `wrong_item`, `not_as_described`, `missing_parts`, `changed_mind` or
  `other`.
- `lines` maps each SKU to a quantity. Use `returnable.lines` from the order detail.
- Generate `idempotency_key` once per return attempt and reuse it on retry. A repeat returns `200`
  with the same return; a new return returns `201`.

## Step 8. Storefront connection (read-only, plus two actions)

| Method | Path                                              | Purpose                                                                                                                    |
| ------ | ------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------- |
| GET    | `/websites/{website}/integration`                 | API credentials (key id and a hint only; a secret is never returned), recent calls, webhook, deliveries, failed deliveries |
| POST   | `/websites/{website}/deliveries/{delivery}/retry` | Resend a failed webhook. `{delivery}` is its `event_id`.                                                                   |
| POST   | `/websites/{website}/sync`                        | Push the catalogue and stock to the storefront now. Once a minute; a second press inside the minute returns `422`.         |

Platform staff issue credentials and set up webhooks. The app cannot create or rotate them.

## Recommended screen flow

1. **Websites list:** `GET /websites`. With no website yet, show "Setup pending" (Banij sets it
   up); never a request button.
2. **Website detail:** `GET /websites/{website}`. Show the status, unpaid charges with Pay buttons
   (when `can.pay`), and renewals.
3. **Manage** (when `can.manage`): Settings, Categories, Products, Orders and Integration tabs, as
   in steps 4–8.
4. After a write, refresh the screen from the object it returns; there is no need to refetch. A
   `DELETE` returns `204` with no body, so remove that item from the list.
