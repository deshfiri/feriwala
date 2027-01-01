# 04 — Approved Decisions

**Status: APPROVED — 2026-09-01.** This is the authoritative implementation direction. It
supersedes my recommendations in [99-open-questions.md](99-open-questions.md), which is now
historical. Nothing here changes without explicit written instruction.

Items marked 🔒 are **architecture-locked**: per your final direction, any future change to them
must be raised for approval _before_ implementation, because they affect the whole system.

---

## D1 — Account & staff structure (was Q1)

Repurpose the starter kit's Teams as **staff management under one Account**.

- Business layer renames Team → **Account / Organization**.
- The registered, activated Banij user is the **Account Owner**. 🔒
- Staff are sub-users under the same Account, with **their own login credentials**.
- Staff are **not** separate Banij business accounts. 🔒
- Package **Staff Limit** caps how many staff an owner may add.
- Staff access is governed by roles and permissions.
- **Remove `{current_team}` from authenticated ERP URLs**; resolve account context from session.
- A solo user with no staff must never see any trace of the team concept.

## D2 — RBAC (was Q2)

**`spatie/laravel-permission`.** No hand-rolled RBAC.

- Two scopes kept strictly apart: **platform roles** (admin side) and **account staff roles**.
- A staff role in one account must never affect another account.
- Permission caching on; cache cleared whenever roles or permissions change.
- Sensitive actions still require the §32.2 confirmation/approval escalation on top of permissions.

## D3 — Queue monitoring (was Q3)

**Laravel Horizon**, gated behind the `system.monitoring` permission, never publicly reachable.
Monitor failures, retries, throughput, worker status. In production, add network-level restriction
on top of auth/authorization.

## D4 — Currency (was Q4) — **AMENDED 2026-09-23 by D26**

**BDT base and operational currency for v1.**

- Every financial table carries a **`currency_code`** column, default `BDT`.
- Fixed-precision decimal. **Never floating point.** 🔒 The "or integer minor units" alternative
  this decision originally permitted is **withdrawn** — see D26, which settles the representation
  as flat Taka in `NUMERIC(19,2)` throughout.
- Schema and ledger stay multi-currency-ready; no exchange-rate accounting in v1.
- Stripe and PayPal implement the same driver contract but may stay **disabled** until valid
  merchant accounts and supported currency flows exist.
- If an international gateway ever settles in another currency, record **original currency,
  original amount, and settlement information** — never silently rewrite the BDT base ledger. 🔒

### Amendment — administrator-set exchange rates (approved 2026-10-15)

A Taka payment may be taken through a gateway that cannot accept Taka (Stripe, PayPal). 🔒

- **The rate is the administrator's, entered by hand** under Admin → Payments → Exchange rates:
  Taka per one unit of USD, EUR or GBP. Nothing fetches a rate. With no rate set, such a gateway is
  not offered for a Taka payment, exactly as before.
- **BDT stays the obligation and the ledger.** `payments.amount` and every posting, invoice and
  wallet credit remain Taka. The conversion is a quote kept beside the charge
  (`charge_amount`, `charge_currency_code`, `fx_rate`, `fx_quoted_at`) — never a rewrite.
- **Charging rounds up** to the cent, so the platform is never short; **refunding rounds down**,
  so partial refunds can never total more than was charged. A refund is converted at the rate the
  payment was quoted at, not the current one.
- **The quote is fixed once per charge currency** for the life of the payment, so a retry is
  charged the same and an earlier attempt that completes late still matches.
- **Verification is against the quoted figure.** A gateway reporting any other amount or currency
  does not settle the payment. The provider's own settlement stays in `settled_amount` with its
  own currency, as before.
- Only Taka converts into a foreign currency; a foreign payment is never converted into another.
- Changing a rate is audited (`payment.exchange_rates_updated`) and affects new payments only.

## D5 — Local environment (was Q5) — **AMENDED 2026-09-01, confirmed 2026-09-03**

**Native services in WSL Ubuntu. No Docker.**

Confirmed on 2026-09-03 as settled rather than provisional: PHP, PostgreSQL, Redis and Node all run
natively in WSL, and the application is served by `php artisan serve`. **Docker and Sail must not
become a requirement for local development** — not for a service, not for a test run, not for a
one-off tool. Production architecture stays container-ready and load-balancer-ready (D10); that is a
deployment concern and does not reach back into how the machine in front of you runs.

| Component  | Version       | Source                                        |
| ---------- | ------------- | --------------------------------------------- |
| PostgreSQL | **18.6**      | Ubuntu 26.04 apt                              |
| Redis      | **8.0.5**     | Ubuntu 26.04 apt                              |
| PHP        | 8.5.4         | already installed                             |
| pgAdmin 4  | not installed | optional; a Windows client works equally well |

Setup is scripted at [scripts/setup-dev-environment.sh](../scripts/setup-dev-environment.sh).

### Why this supersedes the original decision

The original D5 specified Docker/Sail with PostgreSQL 16 and Redis 7. Two findings changed it:

1. **Redis 7 does not exist for Ubuntu 26.04 "resolute".** Neither Ubuntu's apt (8.0.5) nor
   Redis's own repository (8.8+) packages it. The Redis 7 pin was unsatisfiable natively.
2. **You chose native over Docker** on 2026-09-01: "no docker need, build everything in this wsl".

**Redis is therefore pinned to 8, not 7**, across development, CI, and `compose.yaml`. Redis 8 is
backward compatible with everything Banij uses it for — cache, sessions, queues, rate limiting,
temporary tokens, and locks. A pin the development machine cannot satisfy is not a pin; it is a
divergence waiting to cause a bug that only appears in one environment.

**PostgreSQL moved from 16 to 18** (2026-09-01, second amendment). The environment was installed
from Ubuntu's apt rather than the PGDG repository, giving **18.6**. Rather than leave development
on 18 while `compose.yaml` and CI claimed 16 — the exact divergence that makes a bug appear in one
environment only — the pin moved to 18 everywhere. Nothing in the schema depends on a 16-only
behaviour; the audit-log triggers, `jsonb` columns, and plpgsql functions were all verified working
on 18.6.

### Tests use a schema, not a database

Tests run against a **`testing` schema inside the `feriwala` database**, selected by
`DB_SEARCH_PATH` in `phpunit.xml`, rather than a separate `testing` database.

The application role owns its database and can create schemas, but has no `CREATEDB` privilege.
Requiring one would mean every developer and every CI runner needing elevated database rights just
to run the suite. Schema isolation gives the same separation — `RefreshDatabase` cannot reach
development data — with none of that. Verified: 81 feature tests pass against it.

### What did not change

`compose.yaml` is kept and updated to match (PostgreSQL 18, Redis 8). It is **not** a development
path and nothing may come to depend on it; it remains the reference for production parity and for
any machine that does use containers. CI runs the same pinned versions.

**Everything in D10 still holds.** Running services natively is a local convenience, not a licence
to change the architecture: sessions, cache, and queues remain on Redis, the application stays
stateless, and no local-only persistent files are introduced.

## D6 — Brand & visual direction (was Q6)

Existing Banij logo and brand identity as the foundation.

- Neutral grey / off-white SaaS surface; **Banij orange** as the single primary accent;
  near-black for primary text and navigation; restrained colour overall.
- Clean, professional, data-focused. Quality references: Stripe Dashboard, Shopify Admin.
- **Custom Banij design system** — must not read as a generic admin template or AI-generated
  dashboard.
- Compact and data-dense on desktop; comfortable and simplified on mobile.
- **English default, with a Bangla/English toggle.** SMS templates in both languages.

**Gate:** before building the full screen set, deliver a visual direction sample containing
sidebar · header · dashboard cards · data table · form · modal or drawer · wallet summary ·
order details · mobile view. The approved sample becomes the design system foundation.

## D7 — Payment gateways (was Q7)

**SSLCommerz first**, behind a driver/adapter contract that admits EPS, SurjoPay, AmarPay, bKash,
Nagad, Stripe, and PayPal without touching core payment logic.

SSLCommerz scope: combined registration + package payment · callback · IPN/webhook verification ·
payment verification · refund where supported · transaction logging · reconciliation · duplicate
payment prevention.

**No hardcoded credentials, ever.** Sandbox credentials supplied when available.

## D8 — Couriers (was Q8)

Driver contract + **manual courier workflow first**, then **Steadfast**, then **Pathao**. RedX,
eCourier, Paperfly, Sundarban later through the same interface.

Manual workflow must capture: courier name · tracking number · delivery charge · COD amount ·
order status · delivery status · return charge · notes · manual reconciliation.

Provider API work starts when valid merchant credentials and documentation exist.

## D9 — Domain & hosting (was Q9)

**Manual provisioning in v1.** The ERP tracks domain/hosting information, calculates and deducts
charges, stores purchase and renewal dates, sends expiry reminders, records renewal status, and
suspends or restores websites per configured rules. An admin performs the actual registration and
records the result. Registrar/host APIs must be addable later without redesigning the schema.

## D10 — Deployment (was Q10) — **AMENDED 2026-10-12 by D30**

Initial target is a **single well-configured VPS**, built horizontally scalable and
load-balancer-ready from day one: stateless app servers · Redis sessions, cache, queues ·
shared or **S3-compatible object storage** · environment-based configuration · separate queue
workers · health-check endpoints · reverse-proxy and load-balancer readiness · no local-only
persistent files.

**D30 adds** the shared storefront to the same deployment model: one Next.js container serving
every partner domain, behind **Caddy** with on-demand TLS that asks the ERP before issuing any
certificate. Docker and Caddy are production concerns only; D5 still holds for local development.

## D11 — Storefront architecture (was Q11) 🔒 — **AMENDED 2026-10-12 by D30**

> **D30 settles how the last bullet is built:** one shared Next.js application and one deployment
> serve every partner website. Each website keeps **its own** credentials (§3.1 of the contract) —
> there is no shared platform credential — and the storefront picks a website's credential only
> from a domain the ERP has verified and activated. Everything below still holds as written.

**Separate deployable storefront application consuming the ERP API.**

- ERP stays private and authenticated; storefront is customer-facing.
- Communication only over secure APIs and webhooks.
- Product, stock, price, availability flow outward from the ERP; orders, customers, payments,
  returns, refunds sync back.
- Storefronts get **no unrestricted database or ERP access**, only scoped API credentials.
- Storefronts scale independently.
- A storefront compromise must not reach KYC documents, wallets, or the financial ledger. 🔒
- One storefront codebase serving many partner websites via multi-tenant / configuration-based
  architecture.

---

# Specification ambiguities — resolved

## D12 — Partner Selling money flow (was A1) 🔒 **the most load-bearing decision in the project** — **AMENDED 2026-10-12 by D30**

> **D30 amends step 4 only.** Banij stays merchant of record, and payment verification, COD
> reconciliation, refunds' approval and execution, the ledger, and supplier payables stay with
> Banij. What changes is who runs the **operational** steps of a website order: the owner of the
> website may now operate every order that came from their own websites (confirmation, processing,
> fulfilment, courier, delivery, returns, and asking for a refund), subject to supplier fulfilment
> ownership. Platform staff keep every capability across all websites. See D30 §7. Not yet built.

> **PARTIALLY SUPERSEDED 2026-11-02 by D36.** D12 stands unchanged as **Model A** (Platform
> gateway). D36 adds **Model B** (Partner-owned gateway) and supersedes only these parts of D12, for
> Model B orders only: step 2's "Banij-controlled gateway", the rule that "Partner websites must not
> use the partner's own gateway credentials in v1", and "the customer payment is still collected and
> settled through Banij". The text below is the historical decision and is not edited.

**Banij is the merchant of record for Partner Selling orders.**

Approved flow:

1. Customer orders on a partner's dedicated website.
2. Customer pays through a **Banij-controlled gateway**, or selects COD.
3. Order syncs to the ERP.
4. Banij controls payment verification, inventory, fulfillment, courier, COD reconciliation.
5. Once eligible, the user's **earning** is calculated.
6. Earning is credited to the user's wallet.
7. User withdraws from the ERP.

**Partner websites must not use the partner's own gateway credentials in v1.** 🔒

Earning may be configured as: fixed commission · percentage commission · product-specific ·
package-specific · **retail margin derived from the permitted selling price** · campaign-specific.

Even when the earning is a retail margin, the **customer payment is still collected and settled
through Banij**, and the calculated earning is then credited to the user's wallet. COD likewise
flows to Banij for courier reconciliation before eligible earnings release.

_Design consequence I am taking from this:_ "retail margin" becomes a **calculation base on the
commission rule**, not a separate money path. One earnings engine, several calculation bases.

## D13 — Wholesale fulfillment (was A2)

Wholesale uses the **same** central warehouse, fulfillment, and courier pipeline, distinguished by
order source `erp_wholesale`. It supports stock reservation, warehouse assignment, picking,
packing, courier assignment, tracking, delivery, return, refund, and financial reconciliation.

The admin may apply **different fulfillment rules, charges, or approval requirements by order
source**.

## D14 — Joining reward (was A3)

**The joining reward and the new-user referral reward are the same reward.** No independent
joining bonus for every activated user.

Paid to the new user only when: a valid referral exists · qualification rules are met ·
registration complete · KYC approved · package selected and paid · account activated.

Ledger transaction types: **`referee_reward_credit`** and **`referrer_reward_credit`**.

A standalone promotional signup bonus may arrive later as a separate campaign feature; it is not
in current core scope.

## D15 — Warehouse selection (was A4)

**Admin-configurable warehouse priority with manual override.** Default: assigned default
warehouse → verify available stock → fall through configured priority → authorized user may
override → **every assignment and reassignment recorded in the audit log**. Architecture stays
ready for nearest-warehouse or cost-based selection later.

## D16 — Downgrade with excess published products (was A5)

**Block the downgrade** until the user is within the lower package's publishing limit. Show
current published count, new limit, and how many must be unpublished; let **the user choose which**
to unpublish. Never auto-remove products without confirmation. An authorized user may override only
with a recorded reason and the right permission.

## D17 — Fee refundability (was A6)

- Registration fee: **non-refundable by default**.
- Package fee: **non-refundable after activation** by default; may be refundable **before**
  activation with admin approval.
- Wallet deposits follow their own configured refundability rules (§24.4).
- All refundability rules admin-configurable.
- Every refund decision recorded in the **financial ledger and audit log**.

Public refund policy to be finalised before production launch.

## D18 — Data after account or website closure (was A7)

> **Amended by [D148](#d148--an-account-can-be-closed-and-reopened-by-staff-2026-12-29).** A closed account may be
> reopened by authorised staff. Everything else here stands.

No immediate deletion.

- Set account/website to **Closed or read-only**; stop new orders; disable public storefront
  access where required.
- **Preserve** orders, payments, wallet entries, audit logs, financial records.
- Let the user **export permitted self-scoped data before final closure**.
- Apply an **admin-configurable retention period**; after it, personal data may be **anonymised**
  per the approved privacy and legal policy.
- Financial and audit records remain for the legally required period.
- **Permanent deletion requires explicit administrative approval** and must never remove legally
  required financial or audit records. 🔒

## D19 — Tax model (was A8)

Build a **configurable tax/VAT engine**. v1 defaults: BDT base · **tax-exclusive by default** ·
admin-configurable rates · product-specific, category-specific, and fee-specific rules ·
tax-exempt configuration · effective dates · **tax breakdown on invoices** · separate tax ledger
and report fields. Support both inclusive and exclusive pricing; exclusive is the default.

**No statutory rate is hardcoded on assumption.** Final Bangladesh VAT rates, Mushak requirements,
and invoice format to be confirmed with your accountant/tax consultant before production launch.

## D20 — Notification preferences (was A9)

Users control **optional marketing and informational** notifications only.

Users **cannot disable** mandatory operational notifications: security alerts · login alerts ·
payment success/failure · KYC status · account status · package expiry · wallet balance warnings ·
withdrawal status · order-critical · domain and hosting expiry · website suspension · legal or
policy notices.

The admin may control SMS globally and per event, but **mandatory dashboard notifications remain
available regardless**.

## D21 — Permitted resale channels (was A10)

**No technical enforcement in v1.** Handled via terms and conditions, product restrictions, brand
restrictions, account agreements, and administrative action on reported misuse. The ERP may record
an **optional intended resale channel** for reporting only — it does not track or block where
independently purchased wholesale stock is sold.

## D22 — Activation review outcomes and readiness (2026-09-03)

> **Amended by [D27](#d27--activation-is-automatic-once-its-conditions-are-met-2026-09-27).** The
> three reviewer outcomes below, the permissions, the concurrency rules and `approval_pending_at`
> all stand. What changed is that reaching `ApprovalPending` no longer _waits_ for a reviewer on the
> normal path: the platform activates the account itself once every §5.1 condition is met. Manual
> activation remains, for accounts explicitly held for review.

Refinements to the activation gate, approved after the first implementation of the approval queue.

### No generic Reject

Three outcomes, and no fourth. §5.3 gives `ApprovalPending` exactly these moves that a reviewer may
take, and each means something different to the applicant:

| Outcome                      | Target status             | Requires                                              | Permission        |
| ---------------------------- | ------------------------- | ----------------------------------------------------- | ----------------- |
| **Activate**                 | `Active`                  | every §5.1 condition, re-checked under a row lock     | `account.approve` |
| **Request KYC resubmission** | `KycResubmissionRequired` | an internal reason **and** applicant-visible feedback | `account.approve` |
| **Suspend**                  | `Suspended`               | an internal reason                                    | `account.reject`  |

A generic `Reject` status must not be introduced at this stage. Each outcome is its own domain
action — `ActivateAccount`, `RequestKycResubmission`, `SuspendAccount` — with its own validation,
notification, audit entry and permission check. A single `DeclineActivation` taking an outcome
parameter was built first and **removed**: it let two decisions with different consequences share one
permission, and a route named `decline` invites a fourth outcome nobody designed.

**Suspension is not permanent denial.** It stays reversible. Permanent closure and final denial
belong to the closure and retention workflow (D18), which carries its own retention rules — and
suspension must never become a quiet substitute for it.

### ApprovalPending is canonical

`EvaluateActivationReadiness` is the orchestration that keeps the status honest. It runs whenever any
activation requirement moves — KYC approved or withdrawn, activation payment settled, refunded or
reversed, package selected or changed — and, under a per-account lock:

- moves a fully-qualified account to `ApprovalPending` and stamps `approval_pending_at`;
- clears that stamp when a requirement is reversed, so the account leaves the queue;
- does nothing when the account is already in the right place, so a repeated webhook does not
  produce repeated status changes.

`approval_pending_at` exists because "oldest first" has to mean _waiting longest for us_. Ordering by
registration would put someone who signed up in March above someone who completed everything last
week — inverting the queue exactly where it matters.

The queue reads that state. Its condition-based branch is a **compatibility net** for accounts that
qualified before the orchestration existed, or whose readiness event was lost; it is expected to
match nothing in steady state. `ActivationRequirements` remains the authority, and `ActivateAccount`
re-checks every requirement inside its transaction before activating — the queue is a view, the
action is the decision.

### Concurrency

Every decision runs inside one transaction with `lockForUpdate` on the account, and the status
machine is the arbiter. Two reviewers deciding at once resolve to one winner; the loser writes
nothing — no status change, no history row, no audit entry, no subscription change.

## D23 — User identity vs Business Account (2026-09-03) 🔒

**Approved, not yet implemented.** Amends D1. Supersedes the single-status model on `users`.

The problem it fixes: `users.status` was answering two different questions at once — "may this
person sign in" and "may this business trade". So a Banij staff member had to complete commercial
KYC, choose a package and pay an activation fee before they could open the admin panel, and an
invited staff member would have had to do the same to join someone else's workspace.

### The two boundaries

|                                                 | Governs                                            | Gates                                                                   |
| ----------------------------------------------- | -------------------------------------------------- | ----------------------------------------------------------------------- |
| `User.identity_status`                          | login-level suspension, security blocking, closure | **everything**, administration included                                 |
| `BusinessAccount.status` (the 22 §5.3 statuses) | the commercial lifecycle                           | Partner Selling, wholesale, wallet, orders, websites — the business ERP |
| Platform permissions                            | what a staff member may administer                 | admin routes                                                            |

### Rules

- `User` is a human login identity. `BusinessAccount` is the commercial workspace.
- A user may **own at most one** business account; the database enforces it.
- An invited staff user is a **member** of the owner's account and completes no KYC, no package
  selection and no activation payment of their own.
- A platform staff user may reach permitted admin routes **without owning a business account**.
- A commercially suspended account loses business ERP access, **and so do its members**.
- A globally suspended user loses everything, admin included.
- One person who is both an owner and platform staff keeps admin access when their business is
  suspended — unless their identity is suspended too.

A broad `admin.*` bypass is explicitly **not** an acceptable substitute: it would leave a suspended
staff member holding the panel.

### Naming

`BusinessAccount` internally, however the UI labels it. `Account` alone reads as "the thing I log
into", which is the confusion the split exists to end.

## D24 — Multi-level referral commission (2026-09-19) 🔒

**Approved in writing by the Project Owner on 2026-09-19** as the change-control approval that §45
and the rule below require. **Supersedes** every statement that the referral system is single-level
or not MLM: §25's opening, §25.1's "no second-level, third-level or downline commission", the
"multi-level commission" item of §25.5, §44's "will remain Single-Level and will not be MLM", and
§45's "Direct Single-Level Referral System". Everything else in §25 stands, and **D14 stands**: the
joining reward is the new user's referral reward, never an independent bonus.

### The hierarchy

- Referral is a relation between **business accounts** (D23). Each account has **at most one direct
  referrer**, captured at registration from the owner's referral code. No separate MLM account and
  no second account system: the existing account is the node.
- No self-referral, no cycle, no account as its own ancestor — refused in the application **and**
  by the database, which serialises every hierarchy write and walks the chain before accepting it.
- A referrer is never changed silently. Before any qualifying event or commission it may be
  attached or changed by an authorised person, with a reason, audited; after one, never.

### Configuration

- A global switch, **off by default**, and **plan versions** that are opened and closed, never
  edited: a plan version names an optional package (package-specific beats the global default),
  its effective dates, the triggering event, the commission base, the joining reward, a holding
  period, the account states that qualify, a **maximum payable depth**, and a rule for **every
  level up to it**. Depth and rewards are data, not code; changing either is a new version.
- Each level is **fixed** (minor units) or **percentage** (basis points of the commission base),
  may carry a cap, may be switched off, and may require the beneficiary to hold one of a set of
  packages or a minimum number of active direct referrals.

### Calculation

- **Trigger (initial):** successful **account activation after the verified combined activation
  payment** — the §25.2 qualification path ends there. The event is recorded once per account ever,
  so a retry, a duplicate callback or a second activation cannot pay again. The design keeps the
  trigger an enum so order-based commissions can be added later.
- **Commission base:** declared on the plan version — the package fee, the registration fee, or both
  — taken from the activation payment's own allocations, net of discount and excluding tax and
  deposits.
- Ancestors are resolved from level 1 to the plan's depth. **Each level is decided on its own**: an
  ancestor who is missing, suspended, unqualified or on a switched-off level is recorded as skipped
  with the reason, and the ancestors above it **keep their own level** — nothing shifts.
- Integer arithmetic only. A percentage reward is `floor(base × basis points ÷ 10 000)`: rounding is
  always down to the poisha, so the platform never pays a fraction it did not have. A level never
  exceeds its cap or the base, and the whole chain, joining reward included, never exceeds the base;
  a level that would is reduced to what remains and marked capped.

### Money

- Every calculated reward is a `referral_commissions` row written **in the activation's own
  transaction** — the outbox — holding the beneficiary, source account, event, level, the plan
  version and a **snapshot of the level rule**, the base, the rate or fixed amount, currency and
  amount. It is paid to the wallet through `WalletService` with an idempotency key of its own, when
  its holding period has passed and the beneficiary still qualifies to be paid.
- Reversal is only ever a compensating `referral_reward_reversal` entry: on a settled refund of the
  qualifying payment, or by an authorised person with a reason. A reward not yet paid is cancelled
  with no ledger entry. A reversal the wallet cannot cover is recorded as owed and retried, never
  taken into a negative balance.
- Level rewards post as `referral_reward_credit`; the new user's joining reward as
  `joining_reward_credit`.

### Visibility

- Staff: separate permissions to **view** the configuration (`referral.view_settings`), **edit** it
  (`referral.manage_settings`), view platform-wide referral and commission records
  (`referral.view`), and reverse (`referral.reverse_transaction`).
- An account sees **only its own**: its code and link, its **direct** referrals, and its own
  earnings with level, status and date. No downline beyond level 1, no other account's KYC, wallet
  or private data.

### Compliance note

Multi-level commission paid from joining or package fees is regulated in many jurisdictions and
licensed in Bangladesh. The system ships with MLM commission **switched off**; switching it on, and
the plan it runs, are the operator's decision to take with legal advice.

---

# Final direction

- Proceed **phase by phase** using the decisions above.
- The landing page **may ship early** for marketing.
- These must be **finalised before dependent modules are built**: ERP architecture · financial
  ledger · product catalog · account activation flow · **storefront API contracts**.

> _Roadmap consequence:_ storefront API contract design moves **from Phase 5 up into Phase 0**, so
> the contract is frozen before anything depends on it. Recorded as task P0-53.

## D25 — Separate Supplier Account domain (2026-09-21) 🔒

**Approved and instructed directly by the Project Owner on 2026-09-21.** This is the change-control
approval D1/D23's "single account structure" lock requires, given in the same message as the
implementation instruction. It **supersedes** every statement that all platform identities share one
account domain: requirements.txt §5 ("Single Account structure... every user will register... the
same Account"), §5's "There will be no separate: Customer Account / Partner Account..." list, and
§45's listing of "Single Account System" as unchangeable **as applied to Suppliers** — that
protection continues to mean exactly what it always meant for the Client/Partner domain, and D1/D23
are otherwise untouched. requirements.txt carries an inline amendment marker at both spots rather
than being silently rewritten.

### The two domains

Banij now has **two account domains that never merge and never convert into one another**:

1. **Client/Partner**, exactly as D1 and D23 describe it: one `User` identity, at most one owned
   `BusinessAccount`, staff as members of it, platform roles for Banij staff.
2. **Supplier**, wholly new and wholly separate: its own identity model, its own authentication
   guard and session boundary, its own KYC and approval lifecycle, its own portal.

A Supplier is **not** a role, a permission, or a capability reachable from a Client/Partner account,
and a Client/Partner identity is not reachable from a Supplier one. There is no shared login, no
account-type flag that switches a `User` into a Supplier, and no conversion path. Someone who is both
a business owner and runs a supplying business holds two entirely separate logins, exactly as two
unrelated people would.

### Authentication boundary — what "separate" means in practice

A new Eloquent model, `App\Domain\Supplier\Models\Supplier`, is authenticated through a **second
Laravel guard** (`supplier`, provider `suppliers`) rather than by extending `User` or by adding a
guard column to the existing `users` table. This is the standard multi-guard mechanism Laravel ships
with — not a hand-rolled parallel session system — chosen because it gives every one of the separate
concerns the batch asks for (registration, login/logout, password reset, email/mobile verification,
session) without inventing new primitives for problems Laravel already solves:

- **Separate identity**: a distinct model, distinct table, distinct primary key space. A Supplier's
  `id` and a `User`'s `id` are never comparable and nothing casts between them.
- **Separate authentication**: `Auth::guard('supplier')`, a distinct Eloquent provider, a distinct
  password-reset broker and token table. `php artisan make:auth`-style controllers are **not**
  reused from Fortify, which is bound to the `users` provider; Supplier auth is hand-rolled against
  the guard directly, in `App\Http\Controllers\Supplier\Auth`.
- **Separate authorization boundary**: every Supplier route sits behind `auth:supplier` and every
  Client/Partner or staff route behind `auth` (unchanged). A request authenticated on one guard is
  simply not authenticated on the other — `Auth::guard('web')->check()` is false for a Supplier
  session and `Auth::guard('supplier')->check()` is false for a Client/Partner session — and this is
  asserted by tests that hit the other guard's routes with each kind of session and require a
  redirect or 403, never a 200.
- **Session**: both guards share Laravel's normal session mechanism (Redis-backed, D5), which
  namespaces each guard's login under its own key inside the session array — this is Laravel's
  documented multi-auth behaviour, not a gap. A browser _could_ therefore hold both a Client/Partner
  login and a Supplier login in one session at once, exactly as it could hold two logins in two
  different browser profiles. What the requirement — "a Supplier session must never gain access to
  Client/Partner, Partner Website or staff resources" — actually rules out is **authorization**, and
  that is enforced at the route/middleware boundary regardless of what else the session holds. A
  fully separate cookie name was considered and rejected for this batch as unnecessary complexity
  that does not change what is actually being guaranteed; if the Project Owner wants literal
  cookie-level separation later, it is a small, isolated follow-up (a dedicated session driver
  namespace on the `supplier/*` route group), not an architecture change.
- **Separate KYC and approval lifecycle**: Supplier KYC is its own lean, purpose-built submission and
  document model (`SupplierKycSubmission`, `SupplierKycDocument`), not the generic KYC engine built
  for Client/Partner `BusinessAccount`s under §7. The generic engine is tightly bound to
  `BusinessAccount` — its `KycSubmission.business_account_id` foreign key cannot point at a Supplier
  without an incompatible schema change, and D1/D23's single-account structure is exactly what that
  binding protects. A parallel, smaller model keeps both untouched. The two are visually and
  procedurally similar on purpose (the same "submit, review, approve/reject/request-correction"
  shape the Client/Partner KYC engine already established) but share no table and no foreign key.

### Product ownership stays with Banij

D1 and D23 are unaffected: only Banij's central catalogue (`App\Domain\Catalog\Models\Product`)
is ever sold to Client/Partner accounts, and only Admin or an Authorized User creates or publishes a
product — §12 continues to hold exactly as it always has. A Supplier's **listing request** is a
proposal that may be connected to an existing central product or used as the basis for Admin to
create a new one through the existing product architecture; a Supplier never writes to `products`
directly, and submitting a listing request never publishes anything.

### Supplier Rate confidentiality

A Supplier's own rate for what they supply (`SupplierOffer.supplier_rate`) is commercially
sensitive in the ordinary sense a wholesale cost price always is, and is treated with the same
severity §12 and D12 already give wholesale cost data: it is visible only to that Supplier and to
staff holding `supplier_pricing.view`, and it must never reach a Client/Partner Inertia prop, a
Partner Website API response, an export, a log, or a notification. The **Platform Rate** — what
Banij actually charges — is the only figure a Client/Partner ever sees, exactly as a partner
never sees `Product.base_cost` today. This is not a new policy; it is the existing wholesale-
price confidentiality boundary extended to a second source of cost data.

## D26 — Flat Taka throughout the system (2026-09-23) 🔒

**Instructed directly by the Project Owner on 2026-09-23.** This is the change-control approval the
"financial ledger" lock requires. It **supersedes** D4's permission to store integer minor units,
and it **replaces** the minor-unit boundary architecture that had been implemented up to this point.

### The rule

Banij has **no poisha or minor-unit convention at any layer**. A monetary value means Taka
wherever it appears:

| Layer       | `100` means | `100.50` is stored/carried as |
| ----------- | ----------- | ----------------------------- |
| Form input  | BDT 100     | `100.50`                      |
| Database    | BDT 100     | `100.50`                      |
| API payload | BDT 100     | `100.50`                      |
| Calculation | BDT 100     | `100.50`                      |
| Display     | `৳100.00`   | `৳100.50`                     |

Nothing multiplies or divides by 100 to cross a boundary. The previously-approved position — that
authoritative storage is integer minor units and Taka appears only at human-facing edges — is
withdrawn in full.

### Why this replaces the minor-unit boundary

The minor-unit boundary was internally consistent but put a translation step between what a person
means and what the system stores, and that step is the only reason a 100-times error can exist at
all. Every money field, every payload key and every cast then had to be individually audited for
which side of the boundary it sat on — and the audit that preceded this decision found real gaps:
11 money columns bypassed `MoneyCast` entirely, 4 had no cast at all, and `Money::multipliedBy()`
and `Money::percentage()` were themselves routing every tax, gateway charge and percentage
commission through binary floating point. Removing the conversion removes the class of defect.

### Representation

- **Storage** is `NUMERIC(19,2)` with an explicit scale, beside the existing `currency_code`
  column, which is unchanged. Range is ±10¹⁷ Taka.
- **Scale** for BDT is 2 decimal places unless the specification proves a particular value must be
  whole Taka.
- **In PHP**, `Money` holds an exact decimal Taka string and computes through bcmath. `float`,
  `double`, `round()` and `number_format()` are prohibited for financial values. Percentages state
  their rounding explicitly; allocation across lines reconciles to the exact total.
- **On the wire**, decimal strings. `Money::jsonSerialize()` returns flat Taka.
- **Naming** drops minor-unit terminology: `amount_minor` → `amount`, `price_minor` → `price`,
  `supplier_rate_minor` → `supplier_rate`, `platform_rate_minor` → `platform_rate`,
  `*_minimum_minor` → `*_minimum_amount`, `*_maximum_minor` → `*_maximum_amount`.

### Stored data

125 columns across 47 tables were `BIGINT` poisha. They convert by `value::numeric / 100` —
`10050` → `100.50`, `1` → `0.01`, `0` → `0.00`, `-2550` → `-25.50` — in corrective migrations that
are transactional, guarded against running twice, and exactly reversible by `× 100`. Committed
historical migrations are not rewritten.

Two mechanical facts govern how those migrations are written, both verified against an isolated
PostgreSQL schema rather than assumed:

1. **`ALTER TABLE` does not fire row triggers.** The immutable ledgers convert with
   `ledger_entries_no_update`, `supplier_ledger_entries_no_update` and the append-only guards
   fully armed. **No immutability exception is needed and none may be introduced.**
2. **`ALTER COLUMN … TYPE` is refused on any column named in a trigger definition**
   (`cannot alter type of a column used in a trigger definition`), so the seven
   `BEFORE UPDATE OF …` guards naming money columns must be dropped and recreated around the
   conversion. They **must be recreated with the new column names**: the guard function resolves
   its arguments as strings (`to_jsonb(OLD) -> locked_column` from `TG_ARGV`), and PostgreSQL does
   not rewrite those string literals on rename, so a guard left pointing at `amount_minor` **fails
   open silently** — verified — leaving a financial identity column writable with no error.

CHECK constraint expressions and `BEFORE UPDATE OF` column lists do follow renames automatically;
only constraint names need correcting. No index, generated column or view touches a money column.

### Frozen Storefront API

The v1 contract carried `{minor_units, currency, decimal}`. It gains a flat-Taka `amount` field as
a **non-breaking addition**, which §8's compatibility rules permit into v1. The legacy
`minor_units` key survives inbound and outbound only through an explicit compatibility adapter for
a documented period; no new internal code reads or writes it. Tests prove a legacy-shaped payload
cannot produce a 100-times overcharge or undercharge. The migration strategy is written into
[05-storefront-api-contract.md](05-storefront-api-contract.md) §4.1 rather than the contract being
silently changed.

## D27 — Activation is automatic once its conditions are met (2026-09-27) — **SUPERSEDED 2026-11-25 by D39**

> **Superseded by [D39](#d39--partner-onboarding-v2-pay-first-then-kyc-details-and-business-every-account-reviewed-2026-11-25).**
> Every new account is now reviewed and approved by a person. The holds, the requirement re-check
> and the idempotency described below still stand; only the automatic activation itself is gone.

**Instructed directly by the Project Owner on 2026-09-27**, as a beta-critical correction. Amends
[D22](#d22--activation-review-outcomes-and-readiness-2026-09-03). Does not touch any
change-controlled area: who decides an activation is not the account structure, the ledger, or the
direction money moves.

### The rule

An account becomes **Active automatically** — with no second manual approval — the moment all of
the following hold:

1. KYC is approved.
2. The selected package is still valid and available.
3. A payment for the exact server-calculated amount and currency has settled.
4. That payment belongs to this account and this activation attempt.
5. The payment is not expired, duplicated, reversed, or under reconciliation.
6. Every other onboarding prerequisite is complete (owner email and mobile verified).
7. There is **no explicit hold, risk or manual-review flag** on the account.

Conditions 1–6 are the §5.1 requirements that `ActivationRequirements` has always checked; D22
already required them to be re-checked under a row lock, and they still are. Nothing has been
relaxed. Condition 7 is new, and is the whole of what replaces the old manual step.

### What changed, and why

D22 left `ApprovalPending` as a queue an account **waited in**. In practice, by the time an account
reached it there was nothing left for a reviewer to weigh: a person had already approved the KYC,
and the payment had already been verified server-side against the exact amount owed. The approval
click added no judgement — it added office hours. An applicant who did everything right on a Friday
evening could not trade until Sunday, and every such account sat in a queue whose only real function
had become latency.

So the decision moves to where the evidence is. `ActivateAccountAutomatically` re-evaluates
readiness, and on a ready, unheld account calls the existing `ActivateAccount` with **no approver**.
It is the same transaction, the same per-account lock, the same requirements re-check, the same
wallet, deposit obligation, subscription activation and referral commissions. There is no second
activation path; there is one path, now reachable without a human in front of it.

### Holds preserve authorized manual review

A hold is the exception, made explicit: `activation_hold_reason`, `activation_held_at` and
`activation_held_by` on `business_accounts`, all three present or all three null, enforced by a
CHECK. Setting one requires a named member of staff and a reason, and is audited as sensitive.

A hold turns off the **automatic** path only. A held account still reaches `ApprovalPending` and
still appears in the review queue — more prominently, since a person now has to look at it — and a
reviewer with `account.approve` can still activate it through the ordinary manual route. The hold
returns the decision to a person; it does not take it away from everyone. The first time the
platform would have activated a held account and did not, it says so once in the audit trail, so a
held account is distinguishable afterwards from one that was merely unlucky in a queue.

`ActivationRequirements` deliberately does **not** know about holds. Those are the conditions §5.1
requires of the account itself, and a reviewer must be able to satisfy themselves and activate
without first unpicking the requirement list.

### Idempotency and concurrency

The same settlement is announced by the gateway's IPN, by the browser returning, and by the
reconciliation sweep — three callers for one event, which may arrive at once. Whichever reaches the
per-account lock first activates; the rest find an account that is already active and do nothing.
Activation can therefore never run twice, and never produces a second wallet, deposit obligation,
subscription term or referral commission.

The automatic path never throws. It runs after the payment has committed, and a failure to
activate — a notification queue down, a lock contended past its wait — must never roll back money
that genuinely arrived. Such an account stays at the gate, where a reviewer can activate it in a
moment.

### Known gap

An activation quote reduced to zero by a 100% discount never creates a payment at all, so it can
never settle and can never trigger this path. Such an account still requires manual activation.
Recorded rather than silently worked around; see [TODO.md](TODO.md).

## D28 — `user_addresses` and `shared_addresses` stay separate; no name-based backfill (2026-09-28)

**Instructed directly by the Project Owner on 2026-09-28**, as a correction during the Location
Directory + Shared Address batch. Does not touch any change-controlled area.

### The rule

`user_addresses` and `shared_addresses` are **not** two competing implementations of the same
feature. They answer different questions, for different owners, and neither is migrated into the
other:

- **`user_addresses`** — a `User`'s own present/permanent address (§5.2, collected at registration,
  currently unwired — see the existing gap noted below) and the billing/shipping address a Wholesale
  order is placed against (`SaveCheckoutAddress`, `PriceCheckout`,
  `WholesaleCheckoutController`). Free-text `city`/`district`, no structured geography. An order's own
  `billing_address`/`shipping_address` snapshot (on `Order` itself) is downstream of this, not of
  `shared_addresses`.
- **`shared_addresses`** — a `BusinessAccount`'s business/operational address book, or a Supplier's
  registered/pickup/return address book (`app/Http/Controllers/{Erp,Supplier}/AddressController`,
  `resources/js/pages/{erp,supplier}/addresses`). Structured against `bd_locations`
  (Division/District/Upazila/optional Union), both at the database and the HTTP boundary.

No screen and no order flow reads from both for the same purpose today. Wholesale checkout has never
been touched by the Address Directory batch and continues to use `user_addresses` exactly as before.

### Why no backfill

Backfilling `user_addresses.city`/`district` into `shared_addresses`' structured
division/district/upazila/union columns would require matching free-text strings against
`bd_locations` names — "Dhaka", "dhaka city", "Dhk", or a misspelling, against one of 504 upazilas
and 4,964 unions with overlapping and repeated names across the country. **A name match is a guess**,
explicitly ruled out. A wrong automatic mapping would silently misfile a real address against the
wrong Upazila, and nothing downstream would notice until a shipment went to the wrong Thana.

An adapter is equally unsafe for the same reason: any translation from free text to a `bd_locations`
row id still has to resolve the mapping somehow, and every resolution path bottoms out in matching a
name.

The safe path is therefore **neither** of the two offered: not an automatic backfill, and not a
compatibility adapter that silently guesses on read. `user_addresses` rows are left exactly as
written — no deletion, no rewriting, no reinterpretation.

### If `user_addresses` needs structured geography later

That is a separate, future decision, not a consequence of this one: a human-supervised backfill tool
that shows a staff member or the account holder each free-text address next to its best-guess
`bd_locations` match and asks for confirmation before writing anything — never an unattended migration.
Out of scope here and not started.

## Change control 🔒

Any future change affecting **merchant of record · financial ledger · payment direction ·
storefront separation · single account structure · product ownership · wallet settlement ·
referral rewards** must be raised for approval **before** implementation. (Referral rewards were
changed under this rule on 2026-09-19 — see D24.)

I will treat a request touching any of these as a stop-and-confirm point rather than an
instruction to proceed.

**Implementation status: complete and verified, 2026-09-24.** A coding session applying this
decision was interrupted mid-work on 2026-09-23; the recovery that carried it to completion is
recorded in [TODO.md](TODO.md)'s revision log under that date. Every layer in the table above —
form input, database, API payload, calculation, display — was confirmed against the shipped code by
static analysis, the full Pest and Vitest suites, and a bounded live-browser pass, with no
regression to the D4/D24-frozen boundaries this decision does not touch.

## D29 — External store connections: partner-merchant orders, mirrored read-only (2026-10-11) 🔒 — **AMENDED 2026-10-12 by D30**

> **D30 retires the owner's self-service connection** (decision 4 below, and the `store:manage`
> permission's use in the Owner Panel). Partner websites are now served by Banij's own shared
> storefront and take orders through the native Storefront API, so they are never connected through
> this mirror. The tables, the records, the imported orders, the webhook endpoint and the code all
> stay; nothing is deleted, and existing orders remain in All orders and Customers. Whether the
> mirror is later reopened, and by whom, is a separate decision.

**Approved by the Project Owner on 2026-10-11.** Extends D11 and D12 for one new order source; it
changes nothing about any existing one.

### What was approved

Partners may connect stores they run on other platforms (first: DFCOMMERCE) and follow those
stores' orders in the Owner Panel beside their Banij orders. Four decisions settle it:

1. **A separate, read-only mirror.** External orders live in their own tables (`external_orders`,
   `external_order_items`, `external_order_events`, `external_customers`), not in `orders`.
   `order_items` is bound to Banij's catalogue and `orders` to its status machine, stock, payment
   and earnings workflows; none of that may see an order Banij did not sell.
2. **The store is the source of truth.** Banij records what the store reports — by sync and by
   signed webhook — and changes nothing at the store. No status, refund, payment or shipment is
   pushed back. Banij's own status vocabulary is never applied to these orders.
3. **Partner-merchant, with no Banij money path.** The partner collects payment and fulfils.
   Amounts are stored for display only: no payment, wallet, ledger, commission, settlement, refund
   or fulfilment row is ever written for an external order.
4. **A package feature with a per-package limit.** `external_store_access` and
   `external_store_limit`, off and zero by default. Only someone holding the account permission
   `store:manage` (the owner by default) connects a store; `order:view` reads orders and customers.

### What it does not change

- **D11 still holds for Banij-hosted storefronts.** They remain the only storefronts that consume
  the ERP API; an external store is never given ERP credentials — Banij calls it.
- **D12 still holds for every existing order source.** Website and wholesale orders keep Banij as
  merchant of record exactly as before.

### Invariants the code enforces

- One live connection per store address across all accounts (partial unique index); which account
  holds it is never disclosed.
- Credentials and the webhook secret are encrypted at rest, hidden from serialisation, never in a
  page prop, log or error; disconnecting forgets them and keeps the orders.
- Calls to a store go only to HTTPS addresses whose every resolved IP is public, pinned to the
  checked address, with redirects off and short timeouts.
- Webhooks are verified by HMAC over the raw body, require the store's event id, and are recorded
  once per store and event id.
- An external order is never deleted; its history is append-only; an older copy never overwrites a
  newer one; money is parsed from the store's text without passing through a float (D26).

## D30 — Shared multi-tenant storefront; per-website credentials; owner operations (2026-10-12) 🔒 — **SUPERSEDED 2026-10-13 by D32**

> **Superseded by D32.** The shared multi-tenant deployment (§1), automatic credential
> provisioning to a shared registry (§2, last bullet), the shared Caddy/VPS hosting model as the
> default (§4) and the P3–P8 rollout order (§10) no longer apply. What D32 keeps from D30 is listed
> there. The text below is kept as the record of what was decided on 2026-10-12.

**Approved by the Project Owner on 2026-10-12.** Amends D10, D11, D12 (step 4 only) and D29, and
adds to the frozen Storefront API contract without breaking it. The DFCOMMERCE Laravel project is a
read-only design and feature reference; none of its backend, database, payment engine or OMS is
reused.

### 1. One storefront, many websites

- **One** Next.js (App Router, TypeScript) codebase and **one** deployment serve every partner
  website. Each website has its own domain, branding, published products, customers, orders and
  configuration. The ERP is the only operational backend.
- The storefront repository is a separate project, built after the ERP foundations below (phase
  P3 onward). Nothing in it may become a requirement for running the ERP.

### 2. Credentials: per website, never shared

- **Each website keeps its own Storefront API credentials** (contract §3.1): independently
  issued, rotated and revoked. There is **no** shared platform credential and no host-bound
  platform signing scheme.
- Credentials live only on servers. No secret, gateway credential or internal key ever reaches a
  browser or a client bundle.
- The storefront chooses which credential to sign with **only** from a domain-to-website mapping
  the ERP has verified and activated (§3). It never takes a `website_id`, an `account_id` or a
  credential identifier from a request, a cookie or a query string.
- **The ERP checks the pairing independently.** A storefront request may state the host it is
  serving in `X-Feriwala-Storefront-Host`; when present, the ERP resolves that host itself and
  refuses the request unless it belongs to the website that owns the credential. Forged `Host` and
  `X-Forwarded-Host` headers therefore cannot move a request to another website: the credential is
  still the tenancy boundary (§3.5 of the contract) and the host can only narrow it.
- **Provisioning** (phase P3, not yet built): credentials are issued in the ERP by staff and
  delivered to the storefront's server-side registry over an authenticated, encrypted channel,
  keyed by website. Adding a website or rotating a secret updates the registry; it never needs a
  new deployment. Until that channel exists, credentials are not handed to the shared deployment.

### 3. Domains: verified before they serve

- A website always answers on its subdomain, `{subdomain}.{storefront domain}`, which the ERP
  allocates and guarantees unique.
- A custom domain serves only when it is **verified and active**. Verification is real evidence: a
  DNS TXT record at `_banij-verify.{domain}` holding the token the ERP generated for that
  domain, checked by the ERP. The ERP never marks a domain verified on anybody's say-so.
  **Clarified 2026-10-12 (D7):** the record name is `_banij-verify`, not the earlier draft's
  `_feriwala-verify`. No domain had been verified under the old name — the routing columns had
  never reached production — so nothing needed migrating.
- Routing state is separate from the registration record staff already keep (D9): **unverified →
  verified → active ⇄ suspended**, and back to unverified when the token is reissued. Activation
  needs a verified domain whose registration is running and a website that is not closed. Every
  transition is audited.
- A domain is held by at most one website while it is verified, active or suspended, enforced by a
  partial unique index, so nobody else can claim it — including after the first owner's
  registration lapses, until that row leaves those states.
- One domain is the website's primary address; any other active domain is an alias. Aliases are
  expected to redirect to the primary.

### 4. Hosting and TLS

- Production runs on a **self-hosted VPS with Docker and Caddy**. Caddy issues certificates on
  demand, and **asks the ERP first**. The ERP's answer is yes only for a website's subdomain or an
  active custom domain of a website that is not closed; every other name is refused, so an
  attacker cannot make Caddy fetch certificates for domains they point at the server.
- The ask endpoint is authenticated by a token in its address, may additionally be restricted to
  Caddy's network addresses, and is rate-limited. The first authorisation of each custom domain is
  audited.
- Dangling DNS: a domain whose registration lapses or whose website closes stops resolving to a
  website at once, so a certificate cannot be renewed for it and the storefront serves nothing.
- **Clarified 2026-10-12 (D6): a suspended website keeps HTTPS.** Its subdomain and its active
  custom domains still receive certificate authorisation, so the storefront can show its
  "unavailable" page over HTTPS. It accepts **no** orders and no checkout: order submission
  requires a live website, and a suspended website's credentials are refused by the Storefront API
  altogether. This is about a suspended _website_. A suspended, unverified or lapsed _domain_
  receives no new authorisation, and a closed website receives none at all. Nothing else about
  website or domain suspension changes.

### 5. Caching and sessions

- Every cache key and tag in the storefront carries the resolved website. Pages and API calls that
  depend on a customer — cart, checkout, account, order, payment — are never cached.
- Customer sessions use host-only cookies (no `Domain` attribute), so a session from one website's
  domain is never sent to another.
- Customers are **website-bound**: the same phone number on two websites is two customers, as the
  `(website_id, mobile)` uniqueness already makes it.

### 6. Orders, payments and publishing

- **One order path.** Every storefront order becomes exactly one native website order through the
  existing `POST /orders` (contract §6.1), with the website and owner taken from the credential,
  idempotency keys, and the `(website_id, storefront_order_reference)` uniqueness. The read-only
  external-store mirror (D29) is never used for these websites.
- **Payments go through Banij's gateway** from launch, using its payment sessions; the
  storefront can never declare an order paid (contract §6.1). Stock reservation, ledger and
  settlement rules are unchanged. Banij stays merchant of record (D12).
- **Publishing** reuses the existing website product selection: a product the owner is eligible for
  appears in My Products; _Connect to Website_ adds it to one or more of the owner's own websites,
  subject to package limits, website status, pricing rules and stock. The storefront shows only that
  website's published products.

### 7. Who operates a website order

- The website's owner may operate **every order that came from their own websites** —
  confirmation, processing, fulfilment, courier, delivery, returns — and may **request** a refund.
  Lines a supplier fulfils keep the supplier's own controls.
- Platform staff keep every capability across all websites.
- Owners may never verify payments, reconcile COD, approve or execute refunds, post ledger entries,
  or change supplier payables. Every operational action is authorised and audited.
- Built in a later phase through account-level permissions and a website-order policy. The
  platform `order.*` permissions stay platform-only.

### 8. Customer accounts and launch catalogue

- Guest checkout, and full customer accounts signed in by a **phone OTP the ERP issues**: profile,
  addresses, order history and tracking, all bound to one website.
- At launch: categories, search, sorting and filtering, best sellers, flash deals. Reviews, coupons
  and landing pages wait.

### 9. Website capacity

- The package's **Websites** limit is the number of websites an owner may have, read from the
  subscription's own terms: 0 means none, 1 means one, 2 means two, and so on; no limit is
  hard-coded. Each permitted website has its **own allocation slot**, with its own domain and
  hosting entitlement. A slot already written for a confirmed purchase is kept and still
  counts, so an older subscription never loses a website it was given.
- A closed website frees its slot. Renewals and package changes continue each slot's own period,
  so no term is shortened or restarted.

### 10. Rollout, migration and rollback

- All schema changes are additive. Existing allocations become slot 1; existing domain records
  start unverified, so nothing begins serving without verification. No record is rewritten.
- Order: ERP foundations (P1) → ERP commerce APIs: search, delivery areas and quote, customer OTP
  (P2) → storefront skeleton and credential registry (P3) → checkout (P4) → customer accounts (P5)
  → Connect to Website (P6) → owner order operations (P7) → go-live hardening (P8).
- Each phase is reversible on its own: the new columns and tables can be dropped by their
  migrations without touching what existed before them.
- Security review gates go-live: tenant isolation across hosts, certificate refusal for
  unverified names, credentials absent from client bundles, and DNS takeover cases.

## D31 — Controlled commerce API (P2) (2026-10-12) 🔒

**Approved by the Project Owner on 2026-10-12** as decisions H1–H9 of the P2 brief. Adds to the
frozen Storefront API contract (§5.1.1–§5.1.3, §5.5, §6.0, §6.1, §7.1, §7.2) and makes two v1
compatibility corrections. Merchant of record, the ledger, payment direction, supplier payables and
stock reservation are unchanged.

| #   | Decision                                                                                                                                                                                                                                |
| --- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| H1  | A checkout quote is **advisory**. `POST /orders` prices the cart again with zero tolerance and refuses any difference with `price_mismatch`.                                                                                            |
| H2  | A quote **never reserves or deducts stock** and writes nothing. Its `reservable` answer applies the placement rules read-only.                                                                                                          |
| H3  | Delivery stays the **flat per-package** website delivery fee. The weight and area engine is not switched on. **Amended 2026-11-21 by D37:** customer orders pay an Inside Dhaka or Outside Dhaka amount.                                |
| H4  | Delivery areas come from the **BdLocation** directory, under stable natural-key identifiers.                                                                                                                                            |
| H5  | Best sellers: a rolling **30-day** window of paid online orders and confirmed COD orders, excluding cancelled and refunded ones. Details approved later the same day — see below.                                                       |
| H6  | **Owners** set promotional windows on their own selections, within the administrator's limits: the window is locked wherever the promotional price is.                                                                                  |
| H7  | Search is **escaped `ILIKE`**, as a bound parameter. No `pg_trgm`.                                                                                                                                                                      |
| H8  | A payment return address must be HTTPS on port 443, with no credentials or fragment, within a length limit, to the website's subdomain or a **verified, active** domain or alias — checked when the order is taken and again on return. |
| H9  | A trashed or ineligible product is **never listed** on any catalogue endpoint.                                                                                                                                                          |

### v1 compatibility corrections

Both narrow behaviour that was a defect, not a documented promise; no field is removed or renamed.

- **Stricter return addresses (H8).** A `return_url` on a domain that is recorded on the website
  but not verified and active is now `422 return_url_not_allowed`. Orders already taken keep their
  stored address; the redirect revalidates it and sends the customer to the website's home page if
  it no longer passes. Payment settlement is server-side and unaffected.
- **Eligibility-based listing (H9).** The catalogue lists only what order pricing accepts, so a
  product that would have been refused at checkout is no longer listed.

### Also recorded

- `website.updated` tells a storefront to re-read `GET /site` after branding, contact, image,
  serving-host or payment-method changes. A gateway change that turns online payment on or off in
  a currency is announced, on the queue, to every served website in that currency with a webhook
  endpoint — one pending event per website; a change that flips nothing announces nothing.
  Cash-on-delivery terms have no writer yet: whatever comes to change them must announce through
  the same mechanism (`AnnouncePaymentMethodsChanged` for a platform-wide change,
  `AnnounceWebsiteUpdated` for one website). `website.suspended` is aligned with the code — low
  balance and grace are not suspension.
- Webhook endpoints are resolved at registration and before every attempt, every address must be
  public, each attempt is pinned to the checked address, and redirects are never followed.

### Best-seller semantics (H5) — approved 2026-10-13

- **Window:** orders placed in the last 30 days.
- **A sale:** a paid online order (its payment names a gateway and the order has `paid_at`), or a
  cash-on-delivery order the customer confirmed — its payment names no gateway and its status
  history holds the move to `confirmed` with source `storefront`, which only `ConfirmCodOrder`
  writes. The current status alone never counts as confirmation.
- **Excluded:** orders now `cancelled`, `refund_pending`, `partially_refunded` or `refunded`.
- **Net units:** line quantity less the quantities received on `received` or `refunded` returns,
  summed per line before joining so no return is deducted twice; never below zero.
- **Ranking:** net units, then distinct orders still carrying a unit, both descending, then the
  selection id. A selection with no sales follows all that sold, in selection order.
- **Freshness:** a derived summary (`website_product_sales`) rebuilt every fifteen minutes in one
  serialised transaction; the storefront reads it by key and never aggregates orders per request.

## D32 — One independently installed storefront per Owner (P3) (2026-10-13) 🔒

**Approved by the Project Owner on 2026-10-13.** Supersedes D30 §1, §2 (automatic provisioning),
§4 and §10; amends D10 and D11 again. The Storefront API contract (`05`) stays frozen at v1 and the
Central Banij ERP stays authoritative for catalogue, prices, stock, orders, payments, customers and
money. Architecture-locked: changes need approval before implementation.

### 1. One installation per Owner

- Each Owner's website is served by **its own installation** of the storefront: separate source
  code, hosting and domain, built from one reusable **Master Storefront Template**.
- A shared multi-tenant Next.js deployment is **not** the default. Nothing in the ERP may assume
  that two websites share a deployment, a host or a credential store.

### 2. Credentials: generated in the ERP, entered by hand

- **Only the Super Admin** generates, rotates and revokes a website's Storefront API credentials,
  each scoped to one website.
- The secret is shown **once**, as a ready-to-paste `.env` block, and an Admin enters it into the
  storefront's **server-side** environment by hand. There is **no automatic provisioning** — no
  registry, push or retrieval channel — and a secret never reaches a browser or client bundle.
- The website is still taken only from the credential (contract §3.5); the ERP still resolves a
  stated `X-Feriwala-Storefront-Host` itself and refuses a host that is not the website's.

### 3. Who manages what

| Super Admin (ERP)                                                           | Owner Panel (ERP)                                                        |
| --------------------------------------------------------------------------- | ------------------------------------------------------------------------ |
| API credentials, installation status, connection, activation and suspension | The website's business data: branding, contact, products, prices, orders |

### 4. Kept from D30

Per-website credentials and the ERP's independent host check (§2, except automatic provisioning);
domain verification by DNS TXT before a domain counts as the website's (§3) — now the evidence for
return-URL and host checks rather than for shared TLS; caching and session rules (§5), now the
template's obligation; one order path through `POST /orders` with Banij's gateway and Banij as
merchant of record (§6); owner order operations (§7); customer accounts (§8); website capacity (§9);
additive, reversible migrations (§10, first bullet).

### 5. ERP work in P3

ER-1 Super Admin-only integration permissions · ER-2 storefront installation records and the Admin
Storefront tab · ER-3 one-time credential display as an `.env` block · ER-4 safe rotation and
emergency revocation · ER-7 a checkout-quote scope and credential presets · ER-9 existing ERP
integration prerequisites · ER-11 order-specific authorisation tokens for order reads and per-order
actions. Their contract details (`.env` names, token transport, scope names) are agreed with the
storefront session before implementation.

### Option P1 — Admin-controlled provisioning (2026-10-14, approved by the Project Owner)

Implements §2 and §3 above without changing them.

- **Who.** Issuing, rotating and revoking a website's Storefront API credentials, and setting,
  rotating and switching off its webhook endpoint and signing secret, require
  `website.manage_integrations`. Only the Super Admin holds it by default; another staff role has it
  only if it is deliberately granted. The Owner Panel shows credentials and the webhook read-only,
  by identifier and last four characters, and keeps retrying deliveries and synchronising.
- **How a secret travels.** Once, in the JSON response that issued it, marked `no-store`. A
  credential comes as the storefront's three `.env` lines (`BANIJ_ERP_BASE_URL`,
  `BANIJ_CREDENTIAL_KEY_ID`, `BANIJ_CREDENTIAL_SECRET`); a webhook secret is shown raw. No secret
  goes into the session, a flash message, a page prop, an audit entry, a log or browser storage.
- **Scopes.** A new credential needs scopes chosen explicitly. There is no default grant; presets
  only fill in the choice.
- **Existing secrets.** Credentials and webhook secrets issued before this change are kept and are
  not rotated by it. Revoking a credential always needs a stated reason.
- **Nothing is pushed.** An operator enters the values into the storefront installation by hand,
  as §2 already requires.

## D33 — The activity log can be cleared, through one guarded path (2026-10-13) 🔒

> **Numbering note (2026-10-14).** This decision was recorded on `main` on 2026-10-13 as **D29**.
> That number already records _External store connections_ above (2026-10-11), so it was
> renumbered **D33** when `origin/main` was merged into `external-stores`. Its meaning and text are
> unchanged; they follow verbatim. The copy on `main` also ended with a truncated repeat of this
> heading and its first sentence, which added nothing and is not carried over. Code and comments
> that cite "D29" for the activity-log purge (8 files) still read D29 until a separately approved
> cleanup.

**Approved by the Project Owner on 2026-10-13**, deliberately and including financial and security
entries. This amends §36.2 ("ordinary administrative users must not edit or delete audit logs") and
the append-only rule for audit logs in CLAUDE.md. Ledger entries are untouched.

- **Who:** `audit.delete` clears the log and `audit.manage_settings` sets how long it is kept. Admin
  holds both; any other role gets them only if granted. A business identity is refused whatever it
  holds.
- **How:** one action, `PurgeAuditLogs`. A manual clear takes a reason of at least 10 characters and
  the person's own password, for everything or for one staff member (or the system), optionally only
  entries older than some days. A nightly sweep (`audit-log-retention`, 03:30) clears entries older
  than the retention setting (`audit.log_retention_days`, default 0 = keep forever).
- **What stays true:** UPDATE and TRUNCATE are still refused. The database refuses every DELETE
  except inside the transaction the action opens (`feriwala.purge_audit_logs`, the same technique as
  product force delete), and refuses to delete an `audit.logs_purged` record under any
  circumstance. Every clearing writes that record — who, when, scope, how many, why — and it is
  permanent. Changing the retention setting is itself audited.
- **Cost, accepted:** once cleared, history including wallet, withdrawal, payment and permission
  changes cannot be recovered or investigated. The Project Owner chose this over protecting those
  categories.

### Restriction (2026-10-14, approved by the Project Owner)

Narrows **Who** above; nothing else in D33 changes. Clearing the log and changing its retention are
the **Super Admin's alone**: the Admin role keeps `audit.view_audit_logs` and no longer holds
`audit.delete` or `audit.manage_settings`, and both actions also require the Super Admin role, so a
custom role given either permission is still refused (`App\Domain\Audit\AuditLogAuthority`).
Automatic retention stays off (`audit.log_retention_days` unset, entries kept forever) until the
Super Admin sets it. The guarded database path, the permanent `audit.logs_purged` record and the
refusal of UPDATE and TRUNCATE are unchanged, as is the immutability of ledger entries.

## D30 — KYC verification batches are versioned templates (2026-10-14)

**Instructed by the Project Owner on 2026-10-14.** One system for Partners and Suppliers; no second
KYC. D25 stands: Partner and Supplier submissions, evidence, reviews, guards and permissions stay
in their own tables. Only the **catalogue** — batches, requirements, slots — is shared, as the
document-type catalogue and `KycAudience` already were.

- **Shape.** `kyc_batches` (the existing table) becomes the template header: bilingual name, live
  selfie mode (`disabled`/`optional`/`required`) with an explicit upload fallback flag, and a default
  flag (one per audience, enforced by a partial unique index). A batch holds **groups**; a group has
  a completion rule — `all`, `any`, or `min` with a count — and holds **requirements** (the existing
  `kyc_document_types`); a requirement holds **evidence slots** (file, image, PDF, typed value,
  declaration) with their own labels in English and Bangla, formats, size, sensitivity and order.
- **Versioning.** Editing changes only the live structure. **Publishing** freezes it into an
  append-only `kyc_batch_versions` row (full definition + checksum); an unchanged republish returns
  the same version. A round points at one version and reads its structure from that alone, so a
  later edit cannot reach an open or judged round. A batch no one could complete — an empty group,
  a minimum above the options, a requirement with nothing required — is refused at publish.
- **Legacy compatibility.** New migrations only. Existing criteria are mapped mechanically, not
  guessed: each gets one file slot if it asked for a file and one value slot if it asked for a typed
  value; each existing batch gets one "all required" group holding exactly its criteria with their own
  required/optional flag; criteria outside any batch go into a "legacy ungrouped" batch per audience
  rather than being dropped. A batch never published gets version 1 the first time a round needs it,
  from that unchanged structure. Rounds already open keep their own requirement snapshot rows and are
  read through an adapter that presents them in the same shape as a versioned round. Approved
  accounts, submitted evidence, decisions and audit history are not touched.
- **Evidence** records the slot it fills; a file uploaded before slots existed is the `file` slot of
  its requirement. After submission a replaced file is marked superseded and kept, never deleted.
  Per-slot verdicts are append-only rows; the latest is current.
- **Previews.** KYC files are encrypted by the application before they reach storage, so a storage
  temporary URL would hand out ciphertext. Previews stay on the authorised streaming path
  (permission checked, access recorded, no-store); no raw path or permanent URL exists.

## D34 — ERP wholesale is always paid in full; storefront selling is the Non-Conditional route (2026-10-26) 🔒

**Instructed by the Project Owner on 2026-10-26.** This replaces the earlier "D-new" rule — cited in
code comments but never recorded in this file — under which a Non-Conditional Partner's ERP
wholesale order was charged the delivery charge only, with the product cost recovered later from
the COD amount collected at delivery.

**The rule.** The ERP wholesale checkout is only for a Partner buying Products for themself or
their own stock. For every new order, Conditional or Non-Conditional:

- The full server-calculated payable amount is paid, through an enabled gateway (EPS, SSLCommerz,
  SurjoPay, AmarPay, bKash, Nagad, Stripe, PayPal) or, where the wallet is on offer, from the wallet
  for the whole total. There is no delivery-only wallet behaviour.
- A zero delivery charge never makes an order paid. A payment of nothing on a new order is refused,
  not settled. A client-submitted total is never trusted.
- No `resale_amount` is asked for, accepted or kept: the cart and checkout no longer carry one, and
  there is no "buying for myself / Partner Selling for a customer" choice. One wholesale checkout.
- Gateway verification, payment ownership, exact amount and currency matching, idempotency and
  reconciliation are unchanged.

**Non-Conditional selling happens only through the Partner's published Storefront Products.** For
those orders (D12, D32 unchanged):

- The Partner pays no Product cost upfront. "Free to the Partner" means no upfront purchase is
  needed; it does not mean the Product has no financial value.
- The Store customer pays by the Store's configured method, including COD where enabled. The order
  belongs to that exact Store and Partner.
- Banij retains the snapshotted suggested selling price. Partner profit is the Store selling price
  minus that snapshot, credited as withdrawable only after successful delivery and confirmed
  collection. Cancellation, return, refund and chargeback use the existing idempotent reversals.
- Storefront availability uses the approved platform supply source; a Non-Conditional Storefront
  order does not require Partner-owned stock. A completed ERP wholesale purchase may credit
  Partner-owned stock under the existing Partner stock rules. The two are never mixed.

**Existing orders are not rewritten.** `orders.wholesale_payment_model` is stamped `full` on every
order placed after this change and is column-locked by trigger. Orders placed before it have no
value and are deliberately not backfilled: they keep their original snapshots (account type, line
`resale_amount`, payment amount) and settlement behaviour, identified by what they stored and never
by the Partner's current account type. A pending legacy order with a zero payment still settles
without a gateway, as it always did; `OrderItem::defersProductCost()` is true for a legacy
Non-Conditional line and false for a `full` order.

## D35 — Returns, exchanges and damages: one case workflow (2026-11-16 to 2026-11-18) 🔒

**Instructed by the Project Owner, built in five units.** This records what is implemented and what
is deliberately not. Where this file says _final policy_, the rule is in force and tested; where it
says _not supported_, the system refuses it or says so on screen rather than pretending.

### The case workflow

A **case** is a return, an exchange or a damage. Returns and exchanges share `order_returns`
(`case_type` = `return` | `exchange`, `workflow_version` = 2); a damage is its own record
(`order_damages`). Returns placed before this workflow have `workflow_version` = 1, are listed in
the unified queue marked as earlier, and still finish on the old screen with their old rules; nothing
about them was rewritten.

**Return and exchange statuses** (every move goes through `transitionTo()` / `moveTo()` and writes a
history row; there is no way to pick a status):

`requested → approved → waiting_for_parcel → parcel_received → under_inspection →
inspection_approved → settlement_pending → completed`, with three early exits: `rejected` (refusing
the request), `inspection_rejected` (refusing the goods) and `cancelled` (before goods are back).
Approving writes `approved` and `waiting_for_parcel` as two history rows so no stage is skipped.

**Damage statuses:** `reported → (awaiting_receipt | received | under_inspection) → received →
under_inspection → liability_review → approved → financial_posting_pending → finalized →
dispatch_requested → dispatched → received_by_partner`, with `rejected` from any stage before the
decision. An inspection that finds nothing damaged ends the case with no loss.

**Nothing moves before inspection.** No stock, refund, charge or ledger entry is made for a case
until a person has inspected the goods and approved them (a damage: until it is inspected and its
responsibility decided). A request, an approval and a parcel arriving are only statuses.

### Who may do what

Staff permissions are `return.*`, `exchange.*` and `damage.*`: `view`, `review` (approve, reject, and
change who bears a return), `receive`, `inspect`, `refund` (settle), and for damages `assign_liability`,
`finalize`, `dispatch`. An exchange has only `view`, `create` and `review`; its parcel, inspection
and settlement are the return's permissions. Each step is a different permission on purpose: the
person who decides who bears a loss cannot post it unless they also hold the right to post.

A Partner is never given these. The ordered `Gate::before` refuses every `return.`, `exchange.` and
`damage.` ability to a business identity; a Partner reaches cases through **their own account** — a
query scope, not a permission — and needs the right to read orders to read a case and the right to
manage the store to ask for one. Another Partner's case, damage, Order or evidence is a 404.

A Partner can ask for a return or exchange, report a damaged item, withdraw an unactioned request,
add evidence to their own request, ask for a held damaged item to be delivered, and mark it received.
A Partner **cannot** say who is responsible, send an amount, change a status, or finalize anything.

### Charge responsibility

| Charge                    | When it is made                                       | Partner bears                                                | Banij bears                       |
| ------------------------- | ----------------------------------------------------- | ------------------------------------------------------------ | --------------------------------- |
| **Original delivery**     | History. Never charged again.                         | —                                                            | —                                 |
| **Return charge**         | At settlement, after inspection approved              | Half the original delivery charge, debited from the wallet   | Recorded in Banij accounting only |
| **Exchange delivery**     | At settlement of an exchange                          | One new delivery (the delivery-charge service's figure)      | Recorded in Banij accounting only |
| **Damage loss**           | When a damage is finalized                            | Up to snapshotted suggested selling price × damaged quantity | Recorded in Banij accounting only |
| **Damaged-item delivery** | When the Partner asks for the item to be sent to them | Always the Partner's: it is requested by them                | Never                             |

A case **begins as the Partner's** responsibility. It can never begin as Banij's: only staff, with a
reason, can say Banij is responsible, and every change writes a responsibility-history row that is
never rewritten. Changing it after a charge was posted reverses that charge and posts it again to the
new party — one compensating pair per charge under a key of its own revision; nothing already written
is edited, and a completed case's attribution may still be corrected the same way.

The **return charge** is half the order's frozen delivery charge, rounded half away from zero to the
poisha (so ৳75.00 gives ৳37.50), computed with bcmath from a locked column. A free delivery has no
return charge. It is snapshotted when the case is opened, so what a Partner is shown at the start is
what is charged at the end — and it is an estimate until staff finally decide who bears it.

**Damage valuation** is `snapshotted suggested selling price × damaged quantity`, read from the order
line (never the Partner's own store price, never today's price), allocated unit by unit with
`Money::allocate()` where only a whole-line share was frozen. A line with no frozen figure has a
maximum of nothing and can only be written off, with a reason. Staff may approve any loss from zero up
to that maximum; the server refuses more.

### Refund trigger

A refund is opened **only** by settlement, after inspection approved the goods and a person with
`return.refund` settles the case. It is worked out from the order's immutable line snapshots plus any
adjustment staff approve with a reason, never from a figure a screen sent, and goes through the
existing refund machinery (D17): gateway orders follow its approval workflow; a cash-on-delivery order
is settled by hand and says so. What a customer is owed is the Partner's commercial matter; what Banij
records is the Partner's liability. A cheaper exchange replacement is refunded; a dearer one's extra
amount is collected by the Partner and **recorded** (who, how), never taken by the system.

### Exchange Orders

An exchange is a return that also sends a replacement. The replacement is an ordinary Order
(`source = exchange`) created at the request in `pending_confirmation` — **no stock is held** — and
released to fulfilment (stock reserved and committed from the Partner's own units first, central stock
only for a Non-Conditional account) only as inspection approves the returned goods, in the same
transaction, so an approval is refused if the replacement cannot be sent. A refused or cancelled
exchange sends nothing. One Order detail serves every source: an Exchange Order shows which case sent
it and which Order it replaces goods of. Admin and Partner screens link original Order, case,
Exchange Order and the previous and next exchange, each only where the reader may open it.

**EX display numbers:** `EX-{original order number}` for the first exchange of an original order, then
`-2`, `-3`, … counting **every** exchange ever asked for against that original, refused and cancelled
ones too, because a number that was shown is never reused. The original is always the root: an
exchange of a replacement is still `EX-ORD-…-2` and remembers the case it follows. Allocated under a
row lock on the original, with unique indexes on `(original_order_id, exchange_sequence)` and on the
number as the guarantee underneath; the internal id is never the number.

### Customer-retained products

A damage reported on a delivered item is either **sent back** (a parcel is expected, staff receive it
into a warehouse, and inspect it) or **stays with the customer** (`parcel_expected = false`). A
retained item has no parcel, no receipt, no warehouse and no delivery action; its only disposition is
_damaged_ and **no stock is moved**. Units held by Banij as damaged are never sellable, whatever
happens to them afterwards: held, on the way to the Partner or with the Partner, they are described
that way and never as back on sale.

### My Damages and damaged-item delivery

`My Products › My Damages` lists what the Partner **bears** once decided, and their own reports while
they are looked at (or if refused). A damage Banij bears is not in it at all; the Partner is told it
was covered. Once the loss is posted a Partner may ask for the held units to be delivered to one of
**their own saved addresses** (copied as it stood). The delivery charge is the delivery-charge
service's figure for the item's own logistics and the damaged quantity — the request carries only the
address — and is debited at once; a wallet that cannot cover it **refuses the request** (a Partner
cannot run up a debt by asking for their own goods). One dispatch per damage by unique index.

### Evidence

Evidence is a row over the shared `stored_files` (private visibility, MIME judged from the file's own
bytes, JPG/JPEG/PNG/WebP/PDF, configurable size and count limits): a Partner uploads **drafts** while
writing a request and may remove them until it is sent; staff add evidence to a case that exists, at
receipt, inspection or responsibility review, under the matching permission. Sent evidence is history
— never deleted, never moved to another case. Every open is policy-checked and goes through a signed,
short-lived address with no-store headers; no path or credential ever reaches a screen; audit rows
carry the case reference and purpose only. Draft evidence can only be removed by its uploader.

### Typed wallet behaviour and ledger reversal

A Partner debit is made through `WalletService`, which spends **platform credit first and withdrawable
money after**, remembers the exact split, writes its immutable ledger entry in the same transaction
and refuses to overdraw. A case **never forces a balance negative**: a loss or charge the wallet
cannot cover is an **outstanding liability**, shown as owed and collected when the money is there. A
reversal returns exactly the kinds of money the debit took — platform credit is not turned into
withdrawable money by being refunded — through a new credit that points at the entry it answers. The
original entry, its transaction and the charge row are never edited. A Banij-borne charge or one that
was only owed moved nothing in a wallet and is reversed in the accounting alone.

### Idempotency and concurrency

Every financial effect has a key naming the case, the kind and the attribution revision, unique on the
charge row, the wallet transaction and the ledger entry; a retry finds the first and two identical
requests racing are settled by the index. Cases and orders are read under `lockForUpdate` while
quantities are counted, so two requests cannot each see the last unit as free; a request's own
idempotency key makes a double click one case; exchange numbers are allocated under a lock on the
original; a damage has one live case per returned line and one dispatch. Every step re-checks its
permission and its stage itself — a screen's buttons are a convenience, never the boundary.

### Notifications

In-app only (database channel; the existing Reverb hook makes the bell move live), wording rendered
in the reader's language, a **deterministic id** per recipient so a retried job or a case reaching a
stage twice writes one row, sent **after the surrounding transaction commits**, and a failure to
notify is reported and never undoes the step.

_Staff_ are told when something arrives or a step is waiting, and only staff holding the permission to
act (plus Super Admins; never a business identity): a return (`return.view`), an exchange
(`exchange.view`) or a Partner-reported damage (`damage.view`) is asked for; the parcel arrives
(`return.inspect` / `damage.inspect`); responsibility needs deciding (`damage.assign_liability`); a
loss is ready to post (`damage.finalize`); a held item's delivery was requested (`damage.dispatch`); a
refund needs approval (the existing refund queue). _The Partner_ — the account's owner — is told:
request approved or refused, cancelled by staff, parcel received, inspection finished, who bears it
decided or corrected, a charge or refund posted, the replacement created and sent, a damage
finalized, the delivery accepted, the item sent and marked received. A notification carries an
outcome, a kind, a reference and a public id — never a customer's detail, an evidence name or path, or
a staff note — and its link is worked out for the reader when they open the bell and is plain text
unless they can open it.

### Account erasure

Erasing a Partner keeps every case, its status history, charges, ledger links, stock movements and the
audit trail, and removes what identified the people behind them: the customer's note, legacy
evidence references, the Partner's description of a damage, every evidence **file** (drafts are
deleted outright; sent evidence keeps its row but loses its file, original name and note).
Sent evidence stays immutable; migration `2026_11_18_100000` adds one **narrow, one-way** database
guard in place of the old column lock: `display_name` may only become the fixed value `[redacted]`,
`note` may only become null or `[redacted]` (never appear where there was none), neither can change
again once redacted, and the stored file may be detached **once** — `stored_file_id` to null in the
same statement that stamps `file_erased_at`. The case, account, order, purpose, uploader, upload time
and submission stay locked, and sent evidence is still never deleted. **Retained and reported:** the
address snapshot on a damaged-item dispatch (locked by a database guard as the record of where goods
went) and staff reasons on decisions. A Supplier's erasure never touches a Partner's case data.

### Not supported (so the system refuses or says so)

- **Supplier-supplied items.** Damage or return stock movement for a line allocated to a Supplier is
  not supported. The report action refuses it, the Partner form lists the line with the reason and no
  way to report it, and staff see a warning. Nothing is half-done.
- A damaged-item delivery request is accepted or refused **at once** by the wallet check; there is no
  staff step that rejects one afterwards.
- Notifications go to the account **owner** only, and are in-app only: no email, SMS or push.
- Evidence **sent** cannot be removed by anyone; a mistaken upload is answered with a new file and a
  note, not a deletion.
- The extra amount a dearer replacement costs is recorded, never collected by the system.
- A refund through a gateway is bounded by that gateway's own refund machinery (D17), unchanged.

## D36 — Partner-owned payment gateways: Model B (2026-11-02) 🔒 — **partially supersedes D12**

**Instructed by the Project Owner on 2026-11-02.** D12 is not rewritten; Model A below _is_ D12,
unchanged. Only the parts of D12 listed under "What this supersedes" no longer hold, and only for
Model B orders.

> **Chronology note.** This decision is dated 2026-11-02, the actual date it was taken. D35 (dated
> 2026-11-16 to 18) and some migrations (for example `2026_11_07_100000`) carry later dates because of
> an existing repository chronology inconsistency. Those files are historical and are preserved
> unchanged. D36's migrations are named after the latest existing migration so that they run last.

### Context and reason

D12 fixed Banij as merchant of record for every Partner Selling order and forbade a Partner website
from using the Partner's own gateway credentials in v1. The Project Owner has instructed that, where
Admin allows it, a Partner may collect a Storefront customer's payment into the Partner's own gateway
account. That is a second **payment direction**, so it is recorded here rather than treated as a
setting.

### What this supersedes (Model B orders only)

- "Customer pays through a **Banij-controlled gateway**" (D12 step 2).
- "**Partner websites must not use the partner's own gateway credentials in v1.**"
- "The customer payment is still collected and settled through Banij."

Everything else in D12 stands: Banij controls inventory, fulfilment, courier and supplier payables;
"retail margin" is a calculation base, not a separate money path.

### Two payment models

**Model A — Platform gateway (unchanged).** The customer pays a gateway Banij configures and owns.
Banij is merchant of record and controls verification, collection, settlement, refund and ledger
effects. Banij never debits the Partner Wallet for an amount already retained from that payment.

**Model B — Partner-owned gateway.** Admin may allow a Partner to configure approved providers for the
Partner's own Storefront. The customer's payment goes directly to the Partner's gateway account; for
that transaction the **Partner is the payment recipient** and is responsible for the customer-facing
collection and refund. Banij remains the platform, catalogue, order, stock, courier and service
provider, and recovers its **platform receivable** from the Partner's Banij Wallet. The Store Order
continues only once that receivable is collected in full.

|                           | Model A             | Model B                                                                                   |
| ------------------------- | ------------------- | ----------------------------------------------------------------------------------------- |
| Receives customer payment | Banij               | Partner                                                                                   |
| Verifies the payment      | Banij (its gateway) | Banij, server-side, with the Partner's frozen credentials version                         |
| Refunds the customer      | Banij               | Partner, through the Partner's gateway; Banij records it only after provider verification |
| Chargeback / dispute risk | Banij               | Partner                                                                                   |
| Provider (gateway) fees   | Existing behaviour  | Borne by the Partner; outside Banij's ledger                                              |

Banij never records that it received or refunded the customer's gross payment in Model B. The
standard refund process, which asks a gateway to refund through Banij's own credentials, refuses a
Partner-owned payment and points to the external-refund workflow.

### Eligibility (Model B v1)

A Store Order is eligible only when **all** hold: the account is Non-Conditional; the Storefront and
Partner are allowed to override (Admin allow-list and global switch); every line has a frozen
`platform_retained_amount` or the existing canonical fallback (`product_cost`); every line is filled
from central/platform stock; the currency is supported by the configured Partner gateway; and the whole
order has one payment owner. Otherwise Partner-gateway checkout is **refused before any payment is
created**, with a clear message, and the customer may use the Platform gateway. A zero product
receivable is never calculated silently for an undefined line.

**Non-goals for v1:** Partner-owned or Partner-sourced stock; Supplier-supplied lines with an undefined
platform entitlement; Conditional accounts; mixed-eligibility orders; ERP wholesale, package, deposit
or top-up payments; split payments.

### Gateway credentials and the ownership snapshot

Credentials are encrypted at rest in a **versioned configuration store**, scoped to one Partner's own
Storefront, write-only after saving: masked, never returned to React, never in logs, audit,
notifications or exception messages. Admin sees that a Storefront uses a Partner gateway, never the
secret. A Partner reaches only their own configuration through the own-account scope (the D35
pattern); no platform role, Super Admin included, configures it.

Each payment freezes an **ownership snapshot and a reference to the exact configuration version** it
used: ownership (`platform` | `partner`), account, website, provider, mode, currency, expected amount,
and where the collected funds went. **Credentials are never copied** into payment rows, audit logs or
snapshots. At settlement and reconciliation the frozen version is resolved; the Storefront's current
credentials are never used for an older attempt. A configuration change affects new attempts only, and
an initiated payment is never silently moved to another gateway. A payment recorded before this
decision has no ownership and keeps its existing behaviour; nothing is backfilled.

### Platform receivable

One canonical, server-side calculator, frozen once when the order is placed:

`platform receivable = Σ over lines of OrderItem::recoverableAmount() + frozen delivery charge + frozen delivery tax`

`recoverableAmount()` is `platform_retained_amount` (else `product_cost`, never both) plus the tax on
the line, so Product tax is never added again. The delivery charge and the tax charged on it are
**separate immutable component lines**, taken from the authoritative pricing breakdown and never derived
by subtracting unrelated order totals; Banij controls courier operations and remits that tax. The
snapshot identifies **product/platform recovery**, **tax** and **delivery** with component type, key,
unit amount, quantity, line amount, total, currency, rule reference and timestamp. It excludes the
selling price, Partner margin, the Supplier delivery-success fee, Supplier payables, any provider fee, a
platform commission (none exists) and any estimate of Banij's courier cost. The difference between the
customer delivery charge and the courier's actual cost remains Banij's operational gain or loss. Exact
Money arithmetic, flat Taka (D26).

Partner margin, for **reporting only**, is `externally verified gross customer payment − frozen
receivable`; it is never credited to the Wallet.

### Wallet debit and hold

- Collection is **all-or-nothing** under the receivable row lock and the Wallet row lock: never a
  partial debit, never a negative balance.
- Spend uses the existing allocation: `platform_credit` first, then withdrawable, one immutable ledger
  entry per balance type, no silent conversion. Reserved, held, pending, minimum-balance and (where
  configured) required-deposit money is unavailable.
- One deterministic reference and idempotency key per receivable.
- If the Wallet cannot cover it, the verified customer payment stays **paid**, the receivable stays
  **outstanding**, and the order is held; required, available and shortfall are recorded.

### Hold, release and the 24-hour deadline

While held the order is `OnHold` with reason `partner_wallet_insufficient`. Admin configures a hold
deadline, default **24 hours**. Within it the existing reservation is extended to the deadline; nothing
is committed, dispatched, fulfilled, booked with the courier, or made eligible as a Supplier payable.

After a Wallet credit commits (`WalletCredited`: spendable credits only, never conversions or reversals
that must not release orders), one account-scoped queued job processes that Partner's holds oldest
first (`held_at`, then id) **before the new balance becomes withdrawable**, stopping at the first it
cannot cover in full. Each step re-locks and re-checks the Wallet, the reservation and the order. A
scheduled sweep and an authorised Admin "Retry Wallet collection" call the same action. Release moves
the order through the canonical transition to the status it would otherwise have reached (today
`Paid`).

**Withdrawals.** While an active, collectable hold exists within its deadline, the Partner cannot create
or submit a withdrawal, and an unprocessed request must not consume money an older matured receivable
needs. The Wallet cannot reserve a partial amount, so no partial reservation is made. The Partner is
shown why, with a link to the held orders. Platform credit stays non-withdrawable.

**At the deadline** the reservation is released so stock is not blocked indefinitely; the order stays
held with reason `wallet_deadline_expired_refund_required`; Partner and staff are told. It is then no
longer a collectable receivable until stock can be secured again, and it does not block withdrawals. The
Partner must refund the customer through their own gateway or fund the Wallet and retry. Nothing claims
the customer was refunded and nothing is cancelled automatically: cancellation follows a verified
external refund, or an authorised staff outcome recorded with a reason and evidence. If funded later,
stock is re-reserved **atomically for every line before any debit**; if it cannot be, nothing is
debited and the order stays held. The receivable is never collected when fulfilment can no longer be
secured. Held orders have an authorised cancellation path through the canonical cancellation workflow.

### Refund and reversal policy

- **Customer refund** is the Partner's, outside Banij's ledger.
- **Cancelled before dispatch, after collection:** reverse the product/platform component in full, the
  unincurred delivery component in full, and tax proportionally. Credits go to the balance types
  originally debited, as compensating entries, exactly once per component; nothing is edited or deleted.
- **Delivery charge and its tax:** refundable before dispatch and before any courier charge is incurred;
  after courier booking alone refundable unless Banij has actually incurred a non-refundable courier
  charge; after dispatch or an incurred charge, non-refundable to the extent incurred. The reason and
  the actual incurred charge are stored, and an incurred charge is never estimated. Delivery tax is
  refunded in the same proportion as the delivery charge; if the tax service cannot represent a partial
  retention safely, the original snapshot stands and staff review it.
- **Return after dispatch:** the product/platform component and its tax are reversed pro rata for units
  physically received and accepted through the case workflow, from the immutable per-line receivable
  snapshot and never from current prices — but only once the returned goods are accepted **and** the
  Partner's customer refund is verified by the provider or recorded by an authorised staff member with a
  reason and evidence, the original receivable was actually collected, and the same units have not
  already been reversed. Until then nothing is credited, the reversal is shown as pending with what is
  missing, and Banij does not claim to have refunded the customer. Delivery charge and delivery tax stay
  non-refundable after dispatch except by an authorised correction proving Banij did not incur them.
  Exchange and damage never trigger the same reversal again.
- **Provider fee** is the Partner's and is never stored, estimated, reimbursed or included.
- **Delivery-success fee** is a Supplier-side charge: nothing to reverse before delivery, a later return
  does not reverse it, only a corrected or voided delivery-success record does.
- **Supplier payable:** cancelled before dispatch or before eligibility by a compensating status action,
  never deleted, rate snapshot and audit preserved; once eligible or paid, the existing recovery
  workflow applies.
- Cancellation before collection closes the receivable with no debit.

### Accounting and audit

Customer payment and Banij receivable are separate facts. Model B writes **no Partner-profit Wallet
credit**: the Partner already holds the cash, and the settlement is recorded with collection channel
`partner_gateway_external`. Every hold, collection attempt, release, retry, reversal and configuration
change is audited with no secrets and no customer personal data.

### Model A correction recorded with this decision

An online-paid Platform-gateway Store Order must become eligible for Partner-profit settlement from
verified payment facts. Until now only a staff action (`RecordCodCollection`) supplied the collection
fact, so such an order did not settle unless staff typed an amount. This is an existing defect. A
distinct collection channel (`cod`, `platform_gateway`, `partner_gateway_external`) is added; for
`platform_gateway` the collection fact is the verified settled payment, allocated per line as the line
total; profit still credits only at the existing delivery boundary, exactly once; COD is unchanged.

### Migration and historical orders

Additive migrations only. Existing payments have no ownership snapshot and keep Model A behaviour;
nothing is backfilled or reclassified from a Storefront's current settings. Settlement rows that exist
without a channel are treated as `cod`.

### Failure, retry, reconciliation

Duplicate callbacks, browser return with webhook, reconciliation with webhook, concurrent top-ups,
top-up with an Admin retry, two workers, release with cancellation, release with refund, release with
withdrawal, and a gateway-configuration change after initiation are serialised by the payment, order,
receivable and Wallet row locks, a unique key per receivable, per debit and per release, and the
existing `payment:settle:{id}` lock. A scheduled sweep repairs a missed event.

### Operational and compliance risks

The Partner holds customer funds, so gateway outage, chargebacks and refund conduct are outside
Banij's control and belong in the Partner terms. Verification depends on credentials the Partner can
revoke. A held order is a customer-visible delay. Providers differ in server-side verification,
non-chargeable test calls and refund-status APIs; only providers with a Verify capability may be
offered.

### Existing code this changes

`ProcessRefund`, `RequestRefund` and the return refund path refuse a Partner-owned payment. The
Storefront API contract is unchanged in v1; Model B adds no breaking field (see
[05-storefront-api-contract.md](05-storefront-api-contract.md)).

## D37 — Customer delivery charge: Inside Dhaka / Outside Dhaka (2026-11-21) — **narrowly amends D31 H3**

**Instructed by the Project Owner on 2026-11-21.** D31 H3 said customer delivery is a flat
per-package website delivery fee with the weight and area engine left off. For **customer orders
only**, that changes to exactly two admin-set amounts. Nothing else in D31 changes, and the weight,
area and courier engine (`delivery_charge_rules`, `CalculateDeliveryCharge`) stays off for checkout.

**The rule.**

- Customer orders — storefront orders and orders a Partner enters by hand — pay one delivery charge
  per order: the **Inside Dhaka** amount when the delivery address's canonical district is Dhaka,
  the **Outside Dhaka** amount for every other Bangladesh district.
- "Dhaka" is the BdLocation **district** Dhaka (natural key: `type = district`, `source_id = 26`),
  which holds Dhaka North and Dhaka South City Corporations. It is not the Dhaka division.
- The district comes from structured location data only: the address's BdLocation id resolved up its
  hierarchy (H4). Never from free text, a postcode, or a flag the client sends. An address whose
  district cannot be resolved, or that is outside Bangladesh, cannot be priced and is refused with a
  request for a valid delivery address.
- Applied once per order. Never multiplied by product, quantity or parcel.
- Both amounts are set by authorised staff under Admin → Orders → Delivery Charges, on the existing
  `fee_rules` (one fee type per area), dated and audited like every fee rule. Zero is allowed and
  shown as "Free delivery". A missing amount fails closed: an order to that area is refused with
  "Delivery charge is not configured", never charged nothing.
- No plan-specific delivery charge: the two amounts are the same for every Partner. No Partner
  override, district-by-district rate, weight, distance, parcel count, courier price or
  free-delivery threshold — each needs its own decision.
- The ERP alone calculates the charge, in the quote and again at order placement, and freezes it on
  the order with how it was reached. Orders placed before this keep the charge they were placed with.

**Fee rules.** Outside Dhaka keeps the existing `website_delivery` fee type, so a rate a deployment
already set prices Outside Dhaka from the moment this ships; Inside Dhaka is the new
`customer_delivery_inside_dhaka`. Delivery tax keeps the `website_delivery` tax scope for both.
`php artisan delivery-charges:check` fails while either rate is missing.

**Storefront API.** Still v1, through the area fields D31 already defined (`delivery.area_id` on the
quote, `shipping_address.area_id` on the order), with the owner-approved tightening this decision
needs: an order without a resolvable area is refused, and a quote without one prices the goods only
(`shipping` and `grand_total` null). See the contract, §6.1.

**Not changed.** Wholesale purchases keep one flat delivery charge (`wholesale_delivery`), set on the
same screen. _(Until 2027-01-01: they take these zones' rates, D160.)_

## D38 — Admin order revisions: an order changes only through append-only revisions (2026-11-24) 🔒 — **narrowly supersedes the "order snapshots are never rewritten" rule**

**Approved by the Project Owner on 2026-11-24**, including the architecture change it needs
(financial ledger, payment direction and product ownership are touched; nothing about merchant of
record, storefront separation, account structure, wallet settlement or referral rewards changes).

### What this supersedes

Since P6-1 an order and its lines have been snapshots the database refuses to change
(`orders_locked_columns`, `orders_delivery_snapshot_locked`, `order_items_history_guard`). That still
holds for every writer **except one**: an applied **order revision**. Authorised staff may correct an
order's customer, addresses, lines, prices and delivery — but only by writing an append-only revision
that records what the order was, what was asked for, what the server calculated, and every
compensating entry it caused. Nothing else may change those columns, and the identity of the order
never changes at all.

### Never revisable

Reference, public id, source, business account, website/storefront, storefront reference and return
URL, website customer, placement time, idempotency key, checkout fingerprint, currency, payment link,
account type, wholesale payment model, intended resale channel, exchange links — and the identities of
existing payment, ledger, stock-movement, reservation, allocation, payable and audit rows. Staff who
need a different account, storefront or source use **Replace order**: a new, correctly linked order
placed through the normal placement path, after which the original is cancelled or superseded through
its existing cancellation rules. The original's identity is never rewritten.

### How the database holds it

- **Revisable order columns** — `customer`, `billing_address`, `shipping_address`, `subtotal`,
  `discount`, `delivery`, the D37 delivery snapshot (`delivery_area`, `delivery_district_id`,
  `delivery_fee_rule_id`, `delivery_tax`, `delivery_tax_mode`), `tax`, `tax_included`, `cod_fee`,
  `total`, `coupon_code` — sit behind one trigger. A change is accepted only when `revision_number`
  rises by exactly one in the same statement **and** an applied `order_revisions` row exists for that
  order and number whose `before_snapshot.order` equals the old values and whose
  `final_snapshot.order` equals the new ones, column by column. Every other update of those columns
  is refused exactly as before. The identity columns keep `orders_locked_columns` unchanged in kind.
- **Order lines are never updated or deleted.** A revised line is _superseded_: its
  `superseded_by_revision_id` may be set once, from empty, to an applied revision of the same order
  that names the line in its own `order_revision_lines`. The corrected line is a new `order_items`
  row with `introduced_by_revision_id`. `Order::items()` reads the effective lines; the whole history
  stays in `order_items`, and `Order::allItems()` reads it.
- `order_revisions`, `order_revision_lines` and `order_revision_adjustments` are append-only by
  trigger, with no exception. A revision's follow-up (a balance-due payment, a refund request, a
  courier reconciliation) is its own record with its own state; the revision row points at it and
  never changes.

### What each revision records

Order, revision number, requested and applied actor, a required reason, an optional internal staff
note, the before snapshot (order columns and effective lines), the requested edits, the final
server-calculated snapshot, the monetary difference, the stock difference, the payment consequence,
the courier consequence, the sections it changed, timestamps, a preview fingerprint and an
idempotency key. The order page shows every revision and names the effective one.

### State rules

| Order state                                                                                               | Allowed                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| --------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Before dispatch: no non-cancelled shipment, no live courier booking, delivery `not_shipped`, not terminal | Full revision: customer, addresses, lines, prices, delivery, COD fee                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| Courier booked or assigned, not picked up                                                                 | Changes that do not reach the parcel (internal note). Anything the courier holds — name, phone, address, COD amount, contents — is **refused** while a booking is live, with instructions. Steadfast has **no cancel or update API** (requirements/06-steadfast-courier.md): staff cancel the parcel in the Steadfast merchant panel, record the attempt as not booked through the existing route, then revise and book again. A manual-courier shipment is cancelled first through its existing workflow. Banij never says Steadfast was updated. |
| Picked up, in transit, out for delivery                                                                   | No order column changes. A contact-note correction may be recorded and is labelled as **not** sent to the courier. Corrections go through recall/return and Replace order.                                                                                                                                                                                                                                                                                                                                                                         |
| Delivered or completed                                                                                    | Refused. Money corrections are refunds or charges; goods corrections are the D35 Return, Exchange and Damage workflows. The original invoice stands.                                                                                                                                                                                                                                                                                                                                                                                               |
| Cancelled, expired, returned, refunded                                                                    | Refused. Replace order where appropriate.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                          |

### Server-authoritative recalculation

The browser sends intended edits only. The server prices them with the same machinery placement uses
(`PriceWebsiteOrder` for storefront and Partner-entered orders, the wholesale resolver for wholesale
orders), re-resolves D37 delivery from the structured district, recalculates delivery tax, tax, COD
fee and totals, and re-evaluates stock, allocation, supplier payable and partner profit inputs. A
staff price override is a recorded, reasoned input that the same rules (minimum/maximum selling price
for a Non-Conditional store) still bound. The preview carries a fingerprint of the calculated result;
if prices, stock, rules or the order change before apply, apply returns `revision_changed` with a new
preview and nothing is written.

### Payments

- **Not yet paid** (payment `draft` or `initiated`, window open, not Partner-owned): the payment's
  amount and components are re-recorded under the payment's settle lock, and the old gateway attempt
  is discarded as `ChangeOrderPaymentMethod` already does, so the customer pays the new amount. A
  payment in flight at a gateway (`pending`) refuses the revision until it resolves. A COD order's
  amount follows the same path and the shop's COD limit is checked again.
- **Paid, total rises:** the original payment is untouched. A new `order_balance_due` payment is
  opened for the difference, linked to the order, and dispatch waits for it.
- **Paid, total falls:** a refund request for the exact difference goes through the existing refund
  pipeline (approval, then `ProcessRefund` with its own password, two-factor and reason controls). A
  wallet-paid order is refunded to the wallet in the kinds it was paid from. Nothing is shown as
  refunded until the gateway or the authorised manual process confirms it.
- **Partner-owned gateway (D36):** the platform receivable is frozen and append-only, and Banij
  never refunds through a Partner's gateway. Any revision that changes money or lines is refused, with
  the Partner-settlement and Replace-order instructions; a correction that leaves every amount
  unchanged is allowed.
- **Wallet:** only new debit, credit, reversal or adjustment entries, preserving platform credit vs
  withdrawable. No ledger entry is edited or deleted (non-negotiable 2).
- **Invoices** are never edited; a paid order's financial revision issues an adjustment document.
- Code that assumed `payment.amount == order.total` reads the order's settled payments net of
  refunds instead.

### Stock, allocation and payables

One transaction under a per-order distributed lock, then row locks in a fixed order: order, payment,
reservations and stock in (product, variant) order. Reservations of superseded lines are released and
new lines reserved inside that transaction, so a shortfall rolls the whole revision back and nothing
is applied; row locks are held until commit, so released units cannot be taken by another order in
between. A committed (paid) central reservation's removed quantity returns from processing through a
recorded movement; sold stock is never restored by a revision. Allocations on superseded lines are
stood down and their pending supplier payables cancelled; new lines go back to source allocation with
a stated reason. Stock movement, reservation and payable histories stay append-only.

### Permissions and confirmation

`order.edit_customer`, `order.edit_address`, `order.revise_items`, `order.revise_financials`,
`order.replace`. Granted to no role; the Super Admin has them through `Gate::before`.
`order.revise_financials` is sensitive: password confirmation on the route, two-factor through the
existing `SensitiveActionGuard` (the project's control is that the account has confirmed two-factor;
there is no per-action code re-entry anywhere in the project today), and a reason. A business identity
can never use them (the existing `order.*` refusal). Revision routes are listed in
`config/reasons.php` `required_for`, so a blank reason is refused rather than defaulted.

### Audit and notifications

Each revision writes one audit entry with references, amounts, sections and consequences, and no
customer name, phone, address, gateway secret or evidence filename. The Partner is told when their
order's total, lines, payment requirement or delivery address changes; staff holding the relevant
permission are told when payment, stock or courier follow-up is needed. Customers are told only
through an approved channel: none exists for order changes today (no SMS template, and the Storefront
contract is frozen at v1), so none is sent.

### Delivery

Seven focused commits: decision, schema and permissions; calculation and preview;
customer/address/note revision; lines, quantities and stock; payment, wallet, payable and invoice
adjustments; courier and Replace order; admin UI, translations, notifications and browser checks.

### Amendment, 2026-11-26 — the Order Details editor

**Requested by the owner on 2026-11-26.**

- **One dialog, one revision.** The tabs are Customer, Address, Items, Pricing, Payment and
  Fulfilment. One save is one applied revision with a reason (`AmendOrder`). There is no status
  control. The inline pencil edits stay as they are.
- **Priced on the server** (`PriceWebsiteOrder::requote`):
    - Kept lines stay at their frozen price unless staff set another. Added lines take the
      website's selling price today.
    - The order discount is shared across lines exactly, and tax is worked out per line.
    - The delivery charge is the order's own figure unless staff override it.
    - The preview runs the real amendment inside a transaction that always rolls back.
- **A changed line is superseded, never edited.**
    - What the old line held is released through `StockReservations`. Central units a confirmed
      order had committed, not yet dispatched, go back from processing to available through
      `StockLedger`, once, under a key.
    - The new line's stock is held the way placement holds it: the Partner's own units first
      (FIFO lots), central stock for a Non-Conditional Partner.
    - The Product Base Price per unit frozen at placement is carried to the replacement line.
- **Money follows the new total.**
    - An unpaid (Draft) payment is re-recorded at the new total, component by component. COD is
      held to the shop's COD limit.
    - A settled payment that is now too much gets a refund request for exactly the difference.
    - A settled payment never grows here; a separate order is placed for extra items.
    - An online payment that is in progress is refused.
    - A Partner-gateway order's amounts never change here (D36).
- **A price, discount or delivery change** needs `order.revise_financials`, a confirmed password
  (entered in the editor) and two-factor. Line changes need `order.revise_items`.
- **The Storefront profit is brought up to date after the commit.** Unreleased profit is
  recalculated. Released profit is compensated by the existing reversal path, which takes back the
  reduction or records it as owed, never a negative balance. In practice the state rules mean
  lines and prices change only before dispatch, so a profit is never released when the editor
  runs.
- **Courier-held details are never changed silently.** The existing state rules refuse every
  change once a courier is booked or assigned, the parcel has left, or the order has been
  delivered.

## D39 — Partner onboarding v2: pay first, then KYC, details and business; every account reviewed (2026-11-25) — **supersedes D27; amends D9 and D22**

**Instructed by the Project Owner on 2026-11-25**, with the specification _Banij — Registration &
onboarding_ (product & engineering specification, two pages), and these answers:

- **Every new account is reviewed by a person.** After the partner submits their application it
  waits in Pending Verification until an agent approves it, asks for a correction or suspends it.
  D27's automatic activation no longer activates anyone.
- **No live domain availability check.** The partner gives a preferred name and picks one of the
  extensions the admin has enabled; staff check availability during review and ask for another name
  when it is taken. Nothing is ever bought automatically (D9 stands: provisioning stays manual).
- **Mobile numbers from any country.** A country-code picker; numbers are kept in E.164 and
  verified by SMS through the existing provider. Whether a foreign SMS arrives depends on that
  provider.

### The order

1. **Register** — legal full name as shown on the ID, country of residence, mobile with country
   code, email, password, terms and privacy accepted. Email and mobile verified through the
   existing authentication (mobile per `account.mobile_verification_required`).
2. **Package** — the active packages, with price, included services and terms.
3. **Payment** — the selected package, discount, total and methods; confirmed server-side; invoice
   issued; retried without a duplicate purchase (the existing idempotent checkout).
4. **KYC** — issuing country and document type, uploaded through the existing KYC batches (D30).
   Selfie only when the admin enables it, globally or for the one partner.
5. **Personal details** — name, mobile, email and country filled in from registration; mobile
   changeable with re-verification; nationality, date of birth and residential address (the
   existing structured BD location data, which is JSON, not CSV).
6. **Business setup** — business or shop name (required), preferred domain (required: a name and an
   admin-enabled extension), business mobile and email (optional, defaulting to the personal ones),
   business address (optional, structured).
7. **Submit application** — a review of everything above; the account is then **Pending
   Verification** (the `ApprovalPending` status, relabelled), and the partner sees their status and
   invoice while they wait, with a 24–48 hour estimate.
8. **Verification** — an agent reviews payment, KYC, personal and business details and the domain,
   contacts the partner, and approves, requests a correction (per section, with a reason the
   partner sees) or suspends. Approval opens the dashboard; website setup stays separate.

### How the existing machinery carries it

- **Statuses stay the 22 of §5.3.** The transition map gains the new order — verification →
  package selection, payment verified → KYC, KYC approved → approval — and keeps the old one, so an
  account already part-way through on the old order finishes where it is rather than being
  stranded.
- **The KYC review is unchanged.** KYC is still approved, rejected or returned by the KYC
  reviewers. The partner may fill in personal details and business setup, and submit, while their
  KYC is being reviewed.
- **Submitting is a recorded fact** (`business_accounts.application_submitted_at`), not a status:
  the account reaches `ApprovalPending` only once KYC is approved, payment settled, the owner
  verified, personal details and business setup complete **and** the application submitted.
  Accounts already at `ApprovalPending` under the old order are treated as submitted.
- **Activation is only ever manual.** `ActivateAccount` is unchanged; nothing calls it without an
  approver. A correction request clears `application_submitted_at`, says what needs fixing and
  notifies the partner; they resubmit.
- **The dashboard stays closed until approval** (`business.activated`, `mobile.activated`).

### Not changed

D22's three reviewer outcomes, the activation requirements re-checked under a row lock, the
idempotent checkout, the KYC batch templates, D9's manual domain provisioning, and the 22 statuses.

## D40 — Partner Storefront profit: both account types, FIFO cost, credited 24 hours after delivery (2026-11-25) 🔒 — **amends D34 and D36's settlement timing**

**Approved by the owner on 2026-11-25**, after a report showing Storefront profit was not reaching
Partners' wallets: website orders never recorded the placing account's type (so every one read as
Conditional and the COD-collection control was hidden), no COD collection fact could be recorded
for them, and Conditional/Partner-stock lines had no settlement at all.

### The rule

- **Both kinds of Partner earn Storefront profit.**
    - **Non-Conditional, Banij central stock:** net selling amount − the platform/suggested price
      frozen on the line at placement (`platform_retained_amount`, D34).
    - **Partner-owned stock (Conditional, or a Non-Conditional Partner's own units):** net selling
      amount − the exact acquisition cost of the units sold, **first in, first out**.
- **Net** means after the line's discount (an order discount is already shared across lines,
  exactly, when the order is priced) and **excluding tax**; delivery, delivery tax, gateway and
  courier charges are never part of it. A purchase discount reduces acquisition cost the same way.
- **Credited as WITHDRAWABLE exactly 24 hours after the authoritative Delivered time**
  (`order_delivery_status_history.changed_at`), and only once the money is collected: COD
  confirmed by staff (for the whole order, once), or Banij's gateway settled for the order total.
  A delivered COD order stays "awaiting collection" until that fact exists.
- **One credit per order**, `SalesCredit` under the key `partner-storefront-profit:{order}`,
  posted by a minute sweep. The earlier per-line settlement still records each line's facts but
  never credits a Storefront line.
- **Partner-owned gateway (D36):** the margin is shown for reporting and never credited; Banij's
  receivable is collected under D36.
- **Blocked** while a return, damage case or refund is open or the order is cancelled; a partial
  return recalculates before release. **After release**, what the returned units earned is taken
  back by a compensating debit from withdrawable money; what the wallet cannot cover is recorded
  as owed and taken when it can — never a negative balance.
- **Below zero, or a cost that cannot be proven** (sold before cost lots existed and bought at
  more than one price) → staff review, no debit. **Exactly zero** → no ledger entry.
- **Historical orders:** a read-only audit (`storefront-profit:audit`) classifies them;
  `--apply` records the classification but credits nothing — due profits are credited by the
  sweep, ambiguous ones never automatically. Finance resolves an unproven cost by choosing the
  purchase lots and quantities, with a reason, a reference, a confirmed password and two-factor;
  the decision is append-only and the credit follows the normal hold and key.

### The account type

`PlaceWebsiteOrder` freezes the placing account's type on the order. Existing website orders are
corrected only from the frozen `account_type_at_placement` on their platform receivable — never
from the account's type today.

### FIFO cost lots

Every paid wholesale purchase line is an immutable cost lot (net cost excluding tax, purchased
quantity, remaining quantity, purchase time). Holds take the oldest lots first and record each lot
and quantity; releases and returns go back to the same lots; every change is an append-only,
uniquely keyed movement, so nothing is taken or restored twice. The lots always hold exactly the
Partner's `available` units.

### Amendment, 2026-11-26 — formula stated in full, release time, legacy reconciliation

**Requested by the owner on 2026-11-26.**

- **The formula.** "Product Base Price" is the per-unit amount frozen at placement: the platform
  price for Banij central stock (`platform_retained_amount`), the FIFO acquisition cost for
  Partner stock.
    - Banij receivable = Σ delivered units' Product Base Price + the order's frozen delivery charge.
    - Partner profit = net product selling (after discount, excluding tax) − Σ Product Base Price.
    - Delivery belongs to Banij and is never subtracted from the Partner a second time.
    - Example: ৳1,500 selling, ৳1,000 base, ৳100 delivery → Banij ৳1,100, Partner ৳500. With free
      delivery, Partner ৳500. Two units with ৳100 delivery → Banij ৳2,100, Partner ৳1,000.
- **Release** is 24 hours after the **later** of the Delivered time and the collection time.
  Collection confirmed after delivery restarts the 24 hours from the confirmation.
- **The full breakdown is stored** with each profit (customer total, discount, product tax,
  delivery charge, delivery tax, net product selling, Product Base Price total, Banij receivable,
  Partner profit, and each line), so an amount can always be explained.
- **Review holds.** A profit can be held for `possible_duplicate` (an earlier SalesCredit may
  already represent it) or `delivered_time_unproven` (the Delivered row was created by
  reconciliation, so its time is the sync time, not the delivery). Held means review, never
  credit. Only staff with `wallet.adjust_wallet` clear a hold, with a confirmed password and a
  reason, and that is audited.
- **Legacy collection.** A COD collection already recorded on every line of the earlier per-line
  settlement is proof of collection, at the latest of those times. Delivered alone never is.
- **`php artisan storefront-profit:reconcile`** (also `storefront:reconcile-history`) replaces the
  audit-only path for historical orders:
    - Dry run by default. `--apply`, `--order`, `--partner`/`--account`, `--website`, `--from`,
      `--to`, `--provider=steadfast`, `--resume`, `--details`, `--no-courier-api`, `--limit`.
    - Per order, in order: account type, courier, delivery, collection, cost, settlement, release
      when due, label, classification.
    - One locked transaction per order. A failure is recorded and the run continues. Runs keep a
      checkpoint. Every effect is keyed, so a second `--apply` changes nothing.
    - It never books a courier. It reads a parcel's state only through the read-only invoice and
      status lookups, and moves it only through the legal transitions.
    - Labels are issued only from complete data and marked as reconstructed.
    - Each run writes a JSON/CSV report with no customer data.
    - Exits non-zero only on a technical failure.
- **Account-type repair.** The `orders.account_type` lock admits one change: Conditional →
  Non-Conditional on a website order, only inside the reconciliation's transaction
  (`feriwala.account_type_reconciliation`). It is proven from the receivable's frozen
  `account_type_at_placement`, or the placement lines' platform price, never from the account
  today, and it is audited.
- **Admin → Storefront profits** shows pending, due, released, reversed, blocked and unresolved
  counts, and filters the review queue by reason.
- Legacy rows without an authoritative Product Base Price go to the review report. They do not
  block the live implementation.

### Amendment, 2026-11-28 — the Partner keeps the delivery charge; base cost is the wholesale price

**Decided by the owner on 2026-11-28.** Supersedes the formula in the 2026-11-26 amendment.

- **Partner profit = net goods selling − Partner base cost + delivery charge.** The delivery
  charge is added when the order has one and at least one unit was kept. With no delivery charge,
  it is net goods selling − Partner base cost. Example: ৳1,000 goods, ৳80 delivery, ৳700 base →
  Partner ৳380; Banij keeps the ৳700.
- **Partner base cost is the product's wholesale price**, meaning what a business account pays per
  unit. It is never Banij's base cost and never the suggested selling price.
    - Banij central stock: the wholesale price frozen on the line at placement (`product_cost`).
    - The Partner's own stock: what they paid for those units at wholesale, from the FIFO cost lots,
      or the one purchase price before the sale.
    - Nothing frozen (older orders): the product's wholesale price for that quantity as the
      catalogue holds it now.
    - So the base cost is always known, and `cost_unproven` no longer sends a profit to review.
- **Already-credited orders** are worked out again by `storefront:reconcile-history --apply`.
  When a profit is now worth more, the difference is credited as withdrawable `SalesCredit`
  under `partner-storefront-profit-top-up:{order}:{n}` and recorded append-only in
  `partner_storefront_profit_top_ups`. When it is worth less, the existing compensating debit
  applies. A profit with an open return, damage, refund or review hold is not topped up until that
  clears. A second run pays nothing.
- Review still applies to a profit below zero, a collection that differs from the order total, a
  possible duplicate credit, and an unproven Delivered time.

### Amendment, 2026-11-29 — selling price is the final total; the delivery charge is Banij's

**Decided by the owner on 2026-11-29.** Supersedes the first bullet of the 2026-11-28 amendment
above. The wholesale base cost and the top-up mechanism from that amendment stand.

- In Banij, **selling price** means the **final customer selling total**, and it already includes
  the delivery charge.
- **Partner profit = final selling price − delivery charge − Partner base cost − tax.** The tax is
  every tax not owned by the Partner: product tax, added or inside the price, and tax added on top
  of the delivery charge.
- **Banij receivable = Partner base cost + delivery charge** (+ any Banij-owned fee).
- **Invariant:** final selling price = Partner profit + Banij receivable + separately owned tax and
  fees. The delivery charge is in the final selling price exactly once and is deducted from the
  Partner exactly once. It is deducted only when the order has one and at least one unit was kept.
- Example: ৳10 final selling price with ৳1 delivery inside it and ৳5 base → Partner ৳4, Banij
  ৳6. Free delivery: ৳10 final selling price, ৳5 base → Partner ৳5, Banij ৳5.
- The profit row's `selling_amount` and the breakdown's `final_selling_price` hold the final
  selling price. `net_product_selling` keeps the goods-only figure.
- A profit that comes out below zero goes to review, as before. Nothing is debited on a guess.
- **Already-credited orders.** These include any order topped up under the 2026-11-28 formula,
  which paid the delivery charge to the Partner on top. They are corrected only by the dedicated
  command `storefront-profit:repair-distributions`, which is a dry run unless `--apply` is given.
  Neither the general reconciliation nor any live order event moves formula money. Those flows
  still take back units that came back and cancelled orders, as before.
    - The command works from each order's frozen figures and the profit's settlement record, never
      from today's catalogue, delivery rates or Store settings:
      correction = correct lifetime profit − net profit already distributed.
    - **Over-credited:** one compensating Withdrawable debit, as much as the Wallet can carry without
      going below zero. The rest is recorded owed, with cause `formula_restatement`, and the existing
      owed-reversal sweep recovers it.
    - **Under-credited:** one Withdrawable credit, at once, with no new 24-hour hold. It is given
      only for a released profit whose delivery and collection are proven.
    - **Unprovable:** reported `unresolved`, with the missing fact. Examples: a base cost that only
      today's catalogue could give, figures that do not add up to the frozen customer total, or an
      excess sitting in an older per-line settlement.
    - **Waits:** an order with an open return, damage or refund is skipped until that closes.
    - **Once only:** money moves under `storefront-profit-formula-restatement:{order}:2026-11-29`,
      once per order per formula version. Each run is recorded in `storefront_profit_repair_runs`
      and in append-only `storefront_profit_repair_items`, and an interrupted run resumes with
      `--resume`.
- A fee the customer pays Banij on top, the cash-on-delivery fee, is Banij-owned. It is in the
  final selling price, is deducted from the Partner and is part of Banij receivable.

### Amendment, 2026-11-29 (wholesale-price-v1) — the cost is the frozen calculated wholesale price

**Decided by the owner on 2026-11-29.**

- **Partner profit = frozen final selling price − frozen calculated wholesale price − frozen
  delivery charge** (− tax and Banij fees). **Banij receives = calculated wholesale price +
  delivery charge.** Example: ৳10 selling, ৳6 calculated wholesale, ৳1 delivery → Partner ৳3,
  Banij ৳7.
- **The calculated wholesale price** is the Product's or the Variant's own wholesale price after
  its method is applied. For a fixed method it is the saved price. For a percentage method it is
  the base cost plus the markup, which is resolved when the price is saved. A quantity tier is
  then applied.
- **Superseded the same day (wholesale-snapshot-v2).** ORD-261125-74K2ZD4X showed that
  `product_cost` can hold a stored figure that was never the calculated price: it held ৳350, the
  base cost, against a calculated ৳480. That made Partner ৳300 where it should be ৳170.
    - The price is now worked out from the pricing method at placement and frozen per unit in the
      dedicated column `order_items.calculated_wholesale_unit_price`.
    - The wholesale total for settlement is that unit price × the delivered and kept quantity.
- **Older lines** without that column are settled only on a reviewed backfill. That is one
  append-only `order_item_wholesale_backfills` row per line, recorded with
  `storefront-profit:repair-distributions --backfill-wholesale=REF:UNIT --reason --reference`.
    - Otherwise the line is unproven (`missing_wholesale_snapshot`) and goes to review. It is never
      priced from `product_cost`, the base cost, or today's catalogue.
    - A Partner's own stock still uses its FIFO purchase lots.
- **Every pending profit is worked out again before release.** The repair command rebuilds
  pending profits with no Wallet movement. It debits a released excess once, under
  `storefront-profit-formula-restatement:{order}:wholesale-snapshot-v2`.

### Amendment, 2026-11-28 — a delivered cash-on-delivery order is paid

**Decided by the owner on 2026-11-28.**

- **Delivery is the collection.** The courier hands the parcel over only against the cash, so a
  delivered COD order is collected in full (the order total) at its Delivered time. The profit then
  holds for 24 hours from delivery and is credited without staff confirming the cash.
- **The Partner is told at delivery** that the order was delivered and what profit is under review
  and will be added to the wallet after 24 hours (`orders.storefront_profit_pending`, with the
  amount).
- **Payment reads "Paid"** on every Partner screen once a COD order is delivered, although no
  gateway payment ever settles. `OrderPaymentState::forOrder()` holds the rule.
- **Staff can still record a short collection.** Until the profit is credited, staff may record that
  the courier collected a different amount. That sends the profit to review as
  `collection_mismatch`. Once the profit is credited, the collection cannot be changed.
- Older delivered COD orders that were waiting on staff confirmation are credited by
  `storefront:reconcile-history --apply`.

### Amendment, 2026-12-03 — the 1% cash-on-delivery charge (formula 2)

- **The rule.** On a cash-on-delivery order the Partner bears a COD charge of 1% of the
  customer collection: the product selling price plus the delivery charge. Never on an order
  paid online (or on the Partner's own gateway). The delivery charge the customer pays still
  covers delivery: it is taken out of the final selling price once, as before.

    ```
    ৳1,000 selling + ৳80 delivery = ৳1,080 paid by the customer
    − ৳600 product cost − ৳80 delivery − ৳10.80 COD charge (1% of ৳1,080) = ৳389.20 profit
    prepaid: ৳1,080 − ৳600 − ৳80 = ৳400.00 profit, no COD charge
    ```

- **Banij's side.** Banij's receivable gains the COD charge: cost + delivery + Banij fees + COD
  charge. Final selling price = Partner profit + Banij receivable + tax, always.
- **Formula version.** `partner_storefront_profits.formula_version`: 1 for every profit worked out
  before this rule, 2 from now. A profit not yet credited is worked out again under the current
  formula before it releases; a profit already credited keeps the version it was credited under,
  so a later recalculation (a return, say) never takes back a charge it was not credited under.
  `StorefrontProfitCalculator::CURRENT_FORMULA`, `COD_CHARGE_PERCENT`.
- **Timing unchanged.** Still credited exactly 24 hours after the later of the authoritative
  Delivered time and the collection time (cash on delivery: collected at delivery unless staff
  record otherwise), once, under the order's own idempotency key.
- **Partner dashboard.** A profit in its 24-hour hold reads **Awaiting Payment** ("Your profit has
  been calculated and will be credited 24 hours after successful delivery."); a credited one reads
  **Paid** ("Your profit has been successfully credited to your Banij account."). The wallet page
  lists every settlement with the order, delivery time, payment method, selling price, product
  cost, delivery charge, COD charge, profit, due time and paid time.

### Amendment, 2026-12-27 — a cancellation taken back

**Asked for by the owner on 2026-12-27.** "Undo cancellation" gave a website order its step and its
stock back, but its profit stayed cancelled for good: the order was delivered and its Partner was
never paid. And one still waiting for its customer could not go on: the payment link stayed closed,
and once the first time had run out the order was cancelled again within a minute.

- **The profit is open again with the order**, in the same step, and follows it as any other does:
  credited 24 hours after delivery, on the price and the charges of that day. A loss is owed as D86
  says.
- **The customer gets a new time.** To confirm: as long as a new order (24 hours). To pay: one hour,
  or the online time in Settings when that is longer. Never less than they had. Its stock is held as
  long. "Pay now" in the shop works again, a new payment link can be sent, and so can a new code
  while the order has had fewer than five.
- **Only undoing the cancellation opens a cancelled payment again** (`Payment::reopen()`). No callback
  and no sweep can: money that arrives for one still waits for staff.
- **What an order holds is the stock set aside for it now**, not the hold that ended with the
  cancellation: for what the Partner's own units cost them, for Banij's share of an order paid on the
  Partner's own gateway (D36), and wherever the stock or the parcel is shown.
- **Its products and prices can be changed as on any other order** (found 2026-12-28), by staff and by its
  Partner. Until then every such order was refused as one paid on the Partner's own gateway. One that is
  stays refused (D36).
- **The orders missed before this** are listed by `storefront-profit:taken-back` and settled by
  `--apply`, run on the live server through the `storefront-profit-taken-back` workflows. Like any
  profit not paid yet, each is on the wholesale price and the COD fee of the day it is paid; the list
  shows what it came to when it was cancelled too. Where staff have given its Partner money by hand
  since the order was placed (or, for a loss, taken money or added a due), it is not settled: it
  waits for them, whatever they wrote and however much it was.

## D41 — Centralized payment hub for partner storefronts (2026-12-02) — **extends D12, keeps D36 and D40**

- **What.** Every partner storefront's online payment is taken by Banij (merchant of record, D12)
  through one **default gateway** (EPS or SSLCOMMERZ). The customer chooses _Online payment_, never
  a provider. The storefront sends them to Banij's `/pay/{token}`, which redirects straight to the
  gateway's hosted checkout — no Banij page in between — and the gateway returns them through
  Banij's existing return routes to the shop they came from.
- **Off by default.** Two switches: `PAYMENT_HUB_AVAILABLE` (deployment, false until the gateway
  merchant approves centralized collection for several partner websites) and the administrators'
  switch (needs a default that can take payments). While off, storefront online payment is exactly
  as before. Turning it off never stops verification, callbacks or refunds of existing payments.
- **Default gateway.** One setting, written under a lock and audited. Resolved on the payment's
  first attempt and persisted on it before any provider call; a payment already handed to a gateway
  keeps it. No failover: a default that cannot take payments means storefronts do not offer online
  payment. The default cannot be switched off while the hub runs on it. A Partner's own gateway
  (D36) is never replaced. Each website can switch online payment off (`payment_config.online`).
- **Links.** 32 random bytes; only the SHA-256 is stored (`payment_link_tokens`), bound to payment,
  order and website, 15 minutes by default and never past the payment's window. Re-opening within
  10 minutes reuses the hosted checkout it opened; after that, a new session for the same payment
  (same merchant reference), never a second payment. Redirects only to the gateway's own checkout
  hosts (`payment.gateways.*.checkout_hosts`). `no-store`, `no-referrer`, rate limited.
- **Proof of payment** is unchanged: only the provider's verification settles a payment; a browser
  return proves nothing. The payment state machine (no regression from Paid; late successes to
  `ReconciliationRequired`) is unchanged. _(Since D146 a late success for an order, a change to one
  or a top-up goes on from there by itself.)_
- **Storefront contract, additive.** `payment.*` webhooks (`pending`, `confirmed`, `failed`,
  `cancelled`, `expired`, `refunded`, `partially_refunded`) through the existing signed outbox;
  `GET /payments/{payment}`; `payment.id` / `payment.status` in the order payload; payment-session
  answers `payment_url`, `payment_id`, `payment_status`, `expires_in` beside `redirect_url`.
- **Money unchanged (D40).** Payment confirmation credits no partner profit; delivery + 24 hours
  does, once. The 1% COD charge is never applied to an online order. Gateway fees are recorded on
  the payment and not deducted from partners (Banij absorbs them — _pending business approval_).
- **Open.** Merchant approval for multi-website collection (not covered by either provider's public
  documentation); EPS sandbox confirmation and its IPN; refund-after-payout adjustment policy.
  Details: `docs/api/payment-hub.md`.

## D42 — Website customer notifications: email and SMS (2026-12-03) — **narrows §30.1**

- **What.** A partner's website tells its customers about their order (confirmed, payment received,
  dispatched, delivered, cancelled) by email (SMTP, set in the admin panel) and SMS (GenNet). The
  partner switches each channel, and each moment, on or off per website. Email starts on, SMS off.
- **Price.** Banij sets one price per SMS part (160 characters in English, 70 in Bangla). Email is
  free. The partner sees the price where SMS is switched on.
- **Charged after sending.** An SMS is never held back for money: it goes out with an empty wallet.
  Once it is sent its charge is recorded; codes, password resets and other platform SMS are not
  charged (a website customer's codes and password resets are, since D53). Owed charges are taken together, oldest first, from the next money that reaches the
  wallet (top-up, profit, sale), and an hourly sweep catches anything missed. The debit is
  `sms_charge_debit` in the ledger.
- **No limit.** There is no cap on what a partner may owe (decided by the owner).
- **Providers.** §30.1 also named BulkSMSBD, Nova SMS, SSLCommerz SMS and Twilio. They are removed:
  GenNet is the provider, `log` is for development.

## D43 — Only SSLCommerz and EPS (2026-12-03) — **narrows §26, amends D4 and D7**

- shurjoPay, aamarPay, bKash, Nagad, Stripe and PayPal are removed as payment gateways: config,
  drivers, credentials, labels and logos. None had ever been credentialled on the owner's screens.
- **bKash and Nagad stay as payout methods** (how partners and suppliers are paid). Only the
  gateways are removed.
- A past payment naming a removed gateway is never an error: notifications answer 404, it is left out
  of reconciliation, a refund is refused with a plain reason, and a Partner's own configuration of one
  stops being allowed.
- The exchange-rate code (D4 amendment) stays, but its link shows only when a gateway needs a rate.
- Adding a gateway again is one class and one config entry.

## D44 — Partners make coupons for their own website; Banij's own coupons end (2026-12-03) — **amends §9, §14, P1-46, P4-6**

- **Banij's own coupons are no longer offered.** The admin screen, its routes and the boxes to type a
  code (package checkout, wholesale checkout) are removed, and every code is refused
  (`payment.platform_coupons`, off). The records stay for the payments that used one.
- **A partner makes coupons for each of their websites** (Website → Coupons), in the style of DF
  Commerce: percentage or fixed amount, minimum order, maximum discount, entire cart / categories (with
  or without subcategories) / products / brands, how many pieces, dates,
  total uses, uses per customer (by mobile number), on or off. A code is unique per website, whatever
  its letters.
- **The discount comes out of the partner's profit**, through the discount the order already had: it is
  shared across the lines the coupon covers, and tax and profit follow.
- **A coupon is refused, never made smaller, when it would make the sale lose money** (goods after
  discount and included tax, less the calculated wholesale price, less the 1% COD charge) **or sell a
  Non-Conditional shop's product under its minimum price.** Otherwise Banij would carry the loss; and a
  trimmed discount would reveal the wholesale price.
- A use belongs to its order: a cancelled order gives it back. The limits are checked again, under a
  lock on the coupon, when the order is placed.
- Banij checks and prices the coupon; a storefront only sends the code. A seller's own discount and a
  coupon are never used together.

## D45 — Banij manages categories, domains and hosting; About is rich text; settings open on Edit (2026-12-03) — **amends §16.3, P5-12, P5-13**

- **Categories are Banij's.** A shop shows the Banij categories that hold a product it has on sale. A
  partner (or staff for them) has nothing to create or arrange. Shop-made categories stay as records;
  links to them still find their products.
- **A partner does not renew a domain or hosting in Banij.** They see the days left and "Contact Banij to
  renew your domain and hosting before they expire." Staff enter the new date, which also reopens a shop
  closed only because that term ran out.
- **The About text is written in the same editor as the policies.** It is cleaned and kept as HTML.
  Storefronts and apps from before get the words alone; `branding.about_html` is added for new ones.
- **Settings show what is saved.** A form opens on _Edit_ and closes when it is saved.
- **The home slider has one picture a slide, 1280 × 400**; the storefront fits it to a phone.

## D46 — Addresses are District → Area; three delivery zones; weight charge (2026-12-03) — **amends D37**

**Instructed by the Project Owner on 2026-12-03.**

- **One address format everywhere.** An address is a District and an Area from the owner's list
  (`database/data/address-areas`): storefront checkout and saved addresses, orders a partner enters,
  the address book, onboarding, the apps. The divisions, upazilas and unions stay for what was saved
  with them; their ids are still accepted.
- **Three zones**: Inside Dhaka, Sub-Dhaka, Outside Dhaka. A district has a zone; an area may have its
  own, which wins. Both are kept in the database and changed by staff, one at a time or many at once.
  The code holds no list of places and no price.
- **One charge per order**, by zone, as in D37. The Sub-Dhaka charge starts at the Inside Dhaka one if
  that was set when the update was installed. A zone with no charge refuses orders, as before.
- **Weight charge.** Beyond a weight the charge covers, each started kilogram of the whole order adds the
  zone's per-kg amount. A product with no weight counts as the default weight. Off until set.
- **One page**: Delivery settings holds charges, areas, districts and shipment settings. Delivery Charges
  leaves the Orders menu. Prices need the billing permission; zones and areas need the delivery one.
- **Banij decides.** The storefront sends an area id and shows what Banij answers. Storefronts are told
  (`website.updated`) when a charge, zone or area changes.
- **An order keeps what it was placed with**: its charge, zone, weight working and address. A later
  change never touches it.
- **Old and new work together.** A storefront from before this keeps its three selects and
  `GET /delivery/areas`; the old Savar, Dhamrai and Keraniganj are Sub-Dhaka there too. A new storefront on an
  older Banij falls back to the older selects.
- **The audit changes nothing by itself.** It marks areas for staff (`NOTICE.md`).

## D47 — Fraud protection and customer history (2026-12-03)

**Instructed by the Project Owner on 2026-12-03.**

- **One system for every shop.** Protection runs where an order reaches Banij, so every storefront, old or
  new, is covered by the same rules. Staff set them on one page: Orders → Fraud protection.
- **One switch, off until staff turn it on.** While off, orders are taken exactly as before and nothing
  about a visitor is kept. Every rule has its own switch and figures.
- **OTP is reused, not rebuilt.** Each website keeps its own switch; the fraud page lists them all. The
  rules for every website (always, never) still win.
- **Refusing.** The same order again within minutes, and too many orders from one number, device or IP.
  The answer never tells about an order the number already has. A shop's own retry is never refused, and
  nor is an order a partner enters by hand.
- **Score and hold.** Each order gets 0 to 100 from the signs found. A high-risk order is held: its stock
  stays set aside, and it goes on or is cancelled when somebody decides. Orders already paid are held only
  if staff choose so.
- **Blacklist and whitelist.** Staff list a number, IP or device for every shop. A partner lists numbers for
  their own shops only. A trusted customer is never refused or held.
- **Courier records** come only from services the courier or provider offers, with Banij's own
  account: Steadfast and Pathao directly; RedX and Carrybee through BD Courier, because neither publishes
  a customer check. No courier panel is read by a robot. What a courier did not say is shown as unknown.
- **Privacy.** Numbers, IPs and devices are kept as keyed hashes, a masked IP and a browser name; IP and
  device are forgotten after the days staff set. Courier answers are kept 30 days. Every check and decision
  is in the activity log, without the number.
- **Partner isolation.** A partner sees only their own orders with a customer. Signs from other shops are
  one plain sentence with no number, shop or order. Fraud permissions are never given to a business.
- **Old and new work together.** A storefront from before this sends no visitor details and shows its
  general message when an order is refused. A new storefront on an older Banij sends details that are ignored.

## D48 — One step list for every order (2026-12-03)

**Instructed by the Project Owner on 2026-12-03.**

- Wholesale and every other order that is not a storefront order is moved the way a storefront order
  is (D34): Pending → Confirmed → Processing → Packing → Packed → Dispatched → Out for delivery →
  Delivered, one named button for the next step.
- Each step walks the order's fulfilment or delivery track through the same moves staff made before,
  one by one, in one transaction, so every rule and consequence stays (dispatch waits for packed goods;
  Delivered settles supplier payables, the delivery success fee and the reseller's delivered half).
- A hold, a cancellation, a failed delivery or a return is not a step. Those stay under "Hold, cancel or
  report a problem", which opens the former track form.

## D49 — Stores update themselves from Banij (2026-12-03) — **extends D32**

**Instructed by the Project Owner on 2026-12-03.** D32 stays: every Owner's storefront is its own
installation, with its own hosting, domain and credentials.

- **One page**: Admin → Websites → Store updates. A Super Admin, with a fresh two-step code, updates a test
  store, then all stores: 10, then 100, then the rest. It stops by itself when stores have trouble.
- **Signed versions.** A version is made from GitHub, signed with a key kept outside Banij and every store.
  Banij cannot make one; a store takes none without the signature.
- **Banij says when, never what.** It asks a store, signed with that store's own token, to look. The store
  asks over its own connection which version is meant for it.
- **A store is never left broken.** It checks itself, copies its data, swaps whole folders, and goes back by
  itself if its pages fail or the new version does not start. It never retries by itself.
- **Nothing of the shop's is touched**: `.env`, data, uploads, logs. A store whose files were changed is left alone.
- **Database changes only add.** Going back puts the files back, not the tables.
- **Old and new together.** A store from before this needs one update by hand; the API additions are optional.

## D50 — One stage per order, blended over the existing tracks (2026-12-04) — **amends D34 and D48**

**Instructed by the Project Owner on 2026-12-04** ("standardize the order workflow … blend it, preserve
existing functionality"). The recommendation was approved the same day.

- **One stage everybody sees**: Pending → Confirmed → Processing → Packed → Shipped → Out for delivery →
  Delivered, with the exceptions On hold, Cancelled, Delivery failed, Partially delivered, Returned,
  Exchange requested, Exchanged. Staff, Partners and the customer's tracking page all read it.
- **Worked out, never set.** `orders.stage` is written from the order's own status, its fulfilment,
  delivery and courier tracks and its return or exchange case, in the same write as any of them moves.
  Those tracks stay the engine (ledger, payments, refunds, supplier payables, profit), with every value
  they had. Nothing is renamed or removed.
- **Additive everywhere.** Courier: `out_for_delivery`, `partially_delivered`. Delivery:
  `partially_delivered`. The storefront API (v1) gains `stage` and `stage_label`; `status` is unchanged.
- **Exchanged only when complete**: an exchange case still open is Exchange requested; Exchanged needs the
  case Completed. A return asked for leaves the order Delivered until the goods are back.
- **Labels are actions, not stages.** Clarified by the Project Owner on 2026-12-04: the courier is booked,
  and the label issued with the booking, once the order is **Confirmed** — "Move to Processing" books it.
  Processing, Packed and dispatch are each refused until the parcel is booked and labelled. Handover
  (picked up, shipped) still waits for packed goods. One list of steps for every order: Confirm, Move to
  Processing, Mark packed, Ship, Out for delivery, Mark delivered ("Start packing" is folded into
  Processing; an older client's `start_packing` is still accepted).
- **Partial delivery** is recorded on the courier and delivery tracks and shown as the stage, and the
  parcel is flagged for a person, who opens the return for what came back. Settling the delivered share
  automatically is not designed yet.
- **A hold always has a way back** (2026-12-16): an order held at Pending review, before anybody worked on
  it, could not be released. And a paid purchase from before the store-or-deliver choice, whose units are
  the Partner's own stock already, can be ended by staff on its page with **Keep as Warehoused**, which was
  a server command only. It is offered while nothing of it has left; cancelling it stays refused while its
  units are held or sold, and now says how many, and in which orders.

### Amendment, 2026-12-27 — the customer's time stands still on hold

**Asked for by the owner on 2026-12-27.** An order still waiting for its customer had their time run on
while staff had it on hold: once that was over, a website order was cancelled within a minute of being let
go on, and a wholesale one while still on hold.

- **Running out of time never ends it while it is on hold**, however long that takes. What it set aside stays
  set aside, and so does what staff picked for it from a warehouse.
- **The customer gets a new time when it goes on**, website and wholesale alike, the same as when a
  cancellation is taken back (D40). To confirm: as long as a new order (24 hours). To pay: one hour, or the
  online time in Settings when that is longer. Never less than was left to them when it was held.
- **Money that arrives while it is on hold pays for it**, also after the first time ran out. On a website, an
  attempt that fails then leaves it open to pay again. A wholesale payment that fails ends the order, on hold
  or not, as before.
- **Changing its products while it is on hold leaves it waiting for its customer.** Before, its stock was taken
  as if they had confirmed or paid, and then they could not.
- **A changed product is kept for as long as the customer has to pay or confirm** (found 2026-12-28), whoever
  gave them that time: a hold let go on, a cancellation taken back or the Partner. Before, it was kept as at a
  new checkout: 15 minutes, and then it could be sold to somebody else while they were still paying.
- **Its pages say so.** A wholesale order whose first time ran out says it is on hold and that new time to pay
  comes. A cash-on-delivery order nobody confirmed no longer reads "Confirmed by the customer".

## D51 — Store updates by release and on request (2026-12-05) — **amends D49**

**Instructed by the Project Owner on 2026-12-05** ("our partners can also update … bulk update … release
the update … make the auto update properly working"). The recommended options were chosen the same day.

- **Push, then release.** A Super Admin pushes a version to the stores they pick (one, a selection, or
  every store that is behind), then **releases** it. A version can only be released after it has worked
  at a store. Pushing and releasing need a fresh two-step code. Groups of 10/100/rest are gone.
- **Auto-update per website, on by default.** Once a version is released, every store with auto-update on
  that is behind gets it, including stores that connect later. A store that already tried this version is
  never put in again automatically, whatever the result.
- **Partners update their own store.** The website page shows the version the store runs, the newest
  released version and its notes, an "Update now" button, the auto-update switch and the last result.
  Partners are only offered released versions. They need no two-step code. "Update now" is rate-limited.
- **One store at a time** across staff pushes and release batches (`STORE_UPDATE_AT_ONCE`, default 1).
  A partner's own update and a store going back never wait in that queue.
- **Automatic stop.** A batch stops after 3 troubled installs in a row (`STORE_UPDATE_STOP_IN_A_ROW`).
  Carrying on needs the code, and the count starts again from there. A partner's own update never stops
  anything else.
- **Ending or taking back a release batch un-releases the version.** Stores that already updated keep it.
- **Unreachable stores do not hold up the queue.** A store that turns Banij away (or cannot be reached) 3
  times is marked Unreachable, so the next store begins. A store already on the version is closed as Updated.
- **The page says when the scheduler or the `webhooks` worker is not running**, since stores are not
  asked without them.

## D52 — The home page as the partner arranges it, and product labels (2026-12-05)

**Instructed by the Project Owner on 2026-12-05** (homepage product sections, section management under My
Website, product labels, featured categories, "configuration per partner website … through the existing
API").

- **Six sections**: Featured categories, New arrivals, Trending, Best sellers, On sale, Featured products.
  Per website, each can be switched off, given its own title, set to show 1–12 items (two rows of six on a
  computer), and moved. Saved whole, in the order given. Staff can do the same on a partner's behalf.
- **What a product section shows**, without repeats and up to its limit: the products the partner picked,
  in their order; then products with the section's label (New arrivals ← New Arrival, Trending ← Trending
  or Hot Deal, Best sellers ← Best Seller, On sale ← Sale, Featured ← Featured), newest first; then an
  automatic choice: newest, best selling, best selling, promotion in force, marked featured. Best selling
  only counts products that have sold. Products filled in automatically are not repeated from an earlier
  section. Only products on sale on the website are ever shown, so a picked product that stops being on
  sale drops out.
- **Featured categories**: the picked ones in their order, only categories the shop sells in; with none
  picked, the shop's top categories in the catalogue's order.
- **Labels**: every website starts with ten built-in labels (New Arrival, Trending, Best Seller, Sale,
  Authentic Product, Featured, Hot Deal, Limited Stock, Premium, Exclusive). Built-in labels can be renamed
  and recoloured but never deleted, because sections find their products by them. Partners add their own,
  with a name and a background and text colour (`#rrggbb`). At most 40 labels a website and 5 a product.
  Labels are assigned from the Products page.
- **Storefront API, additive**: `GET /home` returns the enabled, non-empty sections in order, with the
  same product and category objects as `/products` and `/categories`. Every product object gains `labels`.
  A storefront that gets `404` from an older Banij keeps its old home page. Changes announce
  `website.updated`; a product's labels changing also makes it new to `updated_since`.

## D53 — Customer accounts on each partner website, never merged across websites (2026-12-06)

**Instructed by the Project Owner on 2026-12-06** (unified customer account and order history; accounts
independent and specific to each partner website). Decided with them: mobile proven by an SMS code, email by
an emailed code; the SMS charged to the partner like the website's other SMS (D42); existing accounts keep
working and are asked once to verify their mobile; the partner's Customers page lists registered customers
by default, guests on a filter.

- **One account per website.** A customer is still the website's record for a mobile number (contract §6.2).
  The same number or email on two partners' websites is two customers and two accounts — own sign-in,
  profile, addresses and orders — never merged. Mobile and email are unique per website, not across Banij:
  a proven email belongs to one account per website (partial unique index).
- **Registered and verified** are recorded on the record: `registered_at` (the storefront sent
  `is_guest:false`), `mobile_verified_at`, `email_verified_at`. Emails are matched trimmed and lowercased
  (`email_normalized`); numbers in E.164 as before.
- **Ownership before history.** An account always holds the orders placed while signed in to it. Once the
  mobile is proven, every order on that website placed with the number joins it; once the email is proven,
  every order on that website placed with the email, under any number. Nothing is moved — orders stay on the
  record they were placed under (`website_customer_id` stays locked) and the account reads across them.
- **Codes**: six digits, five minutes, five tries, one a minute, bound to the website, channel and value
  (`VerificationCodes`). SMS event `storefront_customer_verification`, charged to the partner; only Banij's
  own SMS switch (the platform's, not the partner's) can stop it.
  A code from one website proves nothing on another.
- **Storefront API, additive**: `POST /customers/verification-codes`,
  `POST /customers/verification-codes/check`, `verification` on `POST`/`PATCH /customers` (whose
  answers add `registered_at`, `mobile_verified`, `email_verified`), and `GET /customers/{id}/orders`
  (numbered pages). A proven number may set its record's name, email and account reference; without a
  code a known number still grants nothing. Changing the number or email without a code un-proves it.
- **Partner panel**: Customers lists registered customers (guests and everyone on a filter) with
  registration date, orders and total spent (cancelled and returned left out); a customer's page shows
  verification and every order in their account. Only the partner's own websites, as before.
- **No Banij-wide customer list.** Customers are managed only in each partner's panel (Customers, behind
  `order:view`: the owner and managers; plain staff do not see it). Customers never visit Banij: they
  sign up, sign in and see their orders on the partner's own website, and every message they get is in the
  shop's name: emails to them use `mail.storefront` (the shop's name in the header, footer and title, no
  Banij), as do the order updates and reset links that already went out. (An Admin list across websites was built and dropped the same day, on the owner's word.)
- **Mandatory codes (owner, 2026-12-06).** On the storefront the mobile number is the first field and
  sign-up cannot finish without the SMS code; the email comes after it and is optional. A forgotten
  password is reset only with a code: by SMS to the account's number, or — when the account has an email,
  given at sign-up or added later — by email (`POST /customers/verification-codes/check`); reset links
  are retired from 1.4.7. A partner cannot switch these
  SMS off (they are not among the shop's notification moments).
- **Mandatory SMS are always sent and charged to the partner (amends D42).** Customer codes and storefront
  password-reset SMS go out whatever the wallet holds, and are charged like the shop's other SMS: taken at
  once when the wallet covers it, otherwise owed, all owed charges taken together (oldest first) from the
  next money in and by the hourly sweep, each SMS charged once. The shop's notification settings list
  the latest charged SMS, paid or waiting for balance.
- **Existing data**: emails normalised; customers already holding a storefront account (`is_guest` false)
  count as registered from when they were first recorded; nobody is verified by the migration. Storefronts
  (1.4.7) register their existing accounts in Banij (`storefront:sync-customers`) and repair their own order
  contacts.

## D54 — Payment gateway fee on storefront online orders and Banij Hub top-ups (2026-12-09) — **amends D41**

Approved by the owner on 2026-12-09. Banij's payment gateway costs money; from now on that cost is
charged as a **payment gateway fee**, a percentage of what is paid through Banij's gateway, instead of
Banij silently absorbing it (D41's "gateway fees are recorded, not deducted").

- **Rate**: one percentage, default **3%**, set by the administrator in Admin → Settings → Payments
  (`payment.gateway_fee_percent`, 0–20%, exact to the paisa through bcmath, D26).
- **Storefront orders paid online** carry the gateway fee **instead of** the 1% cash-on-delivery charge
  (D40, amended 2026-12-03). The COD charge stays on cash-on-delivery orders only. An online order never
  shows or carries a COD charge.
- **Who pays, per storefront** (`websites.payment_config.gateway_fee.customer_pays`), chosen by the
  partner, **default OFF**:
    - **OFF — partner pays.** The customer pays the order total; the fee (rate × the kept goods +
      delivery + tax) is taken from the partner's settlement and added to Banij's receivable, exactly as
      the COD charge is on a COD order.
    - **ON — customer pays.** The fee (rate × the order total) is added to what the customer pays. It is
      part of the total the storefront shows and is **never shown as a separate line** at checkout; on the
      payment it is a `GatewayCharge` allocation, on the order `orders.payment_fee`, and it is Banij's, not
      the partner's profit.
- **Frozen per order**: the rate and who pays are written on the order when it is placed
  (`payment_fee_percent`, `payment_fee_payer`), so a later change of rate or switch never rewrites an order
  already placed. Orders placed before this decision carry neither and settle exactly as before. Profit
  formula version **3**.
- **A partner's own gateway (D36)**: the gateway is the partner's, so Banij takes no fee from the
  partner; a fee the customer paid stays with the partner.
- **Amendments**: products and prices cannot be amended on an order whose customer paid the fee (it would
  leave the fee out of step with the total); customer and address edits still work.
- **Banij Hub balance top-ups** (`payment.topup_gateway_fee_partner_pays`), chosen by the administrator
  only, **default ON**:
    - **ON — partner pays.** The fee is added on top of the requested amount; the partner pays both; the
      **requested amount** is credited (`WalletDeposit` + `GatewayCharge` allocations).
    - **OFF — Banij pays.** The partner pays and is credited the requested amount; Banij absorbs the fee as
      a benefit.
- The storefront setting and the top-up setting are independent.

## D55 — Delivery outcomes: adjusted COD, delivery-charge-only, failed delivery, charge responsibility (2026-12-10) 🔒 — **amends D35 and D40**

**Instructed by the Project Owner on 2026-12-10** ("Advanced Order Delivery, Return & Settlement
Management"). The four open questions were answered the same day, each with the recommended option.

### What staff record

After an order is shipped, staff with order-edit rights can record its **delivery outcome**. This
covers the case where the courier's own update is missing or wrong. Every record is an append-only
revision in `order_delivery_outcomes`. A correction is a new revision: it reverses the charges of the
revision it replaces and posts its own. Historical rows are never edited. Each revision stores:

- the outcome and the delivery status it moved the order to;
- the original COD amount, the COD actually collected, the adjustment and its reason;
- the original delivery charge and the delivery charge collected from the customer;
- product acceptance and return progress;
- the return-charge percentage and amount;
- who bears each charge;
- the courier reference, remarks and any evidence file;
- the staff member who recorded it.

**The statuses shown.** The modal offers Shipped, In Transit, Delivered, Partially Delivered,
Delivery Charge Collected, Return in Progress, Returned, Cancelled and Failed Delivery. Two of these
map onto existing states, so the state machine, the order stage (D50) and the storefront API are
unchanged:

- **Return in Progress** is the existing `return_requested`.
- **Delivery Charge Collected** is a failed delivery, or a partial delivery with nothing accepted,
  that records the delivery charge collected.

### The money rules

- **Reduced COD on a delivered order.**
    - The original total is kept as history. The amount collected, the adjustment and its reason are
      recorded.
    - The 1% COD charge is worked out on what was actually collected.
    - Banij's product cost, delivery charge and fees are **not** reduced. The Partner absorbs the
      adjustment in their profit.
    - If the profit comes out below zero, the Partner owes the shortfall. It is recorded as a
      `cod_shortfall` charge. It follows the same 24-hour process as a profit and is never forced
      below a zero balance.
    - The 24-hour hold still counts from delivery.
    - This replaces the `collection_mismatch` review whenever staff record the adjustment with a
      reason. A short collection recorded without a reason still goes to review, as before.
- **Delivery charge only (the customer refused the goods but paid the courier).**
    - No sales revenue and no profit.
    - The delivery charge collected covers the delivery cost. If the whole charge was collected, the
      original delivery charge is not charged to anyone again.
    - Any shortfall is a charge on whoever staff say bears it.
    - The return charge is payable only once the return is confirmed. Until then the return is
      pending.
- **Failed delivery with nothing paid.** The outstanding cost is the original delivery charge plus,
  once the return is confirmed, the return charge. Example: ৳120 + ৳60 = ৳180.
- **Its payment reads "No payment due"** (Project Owner, 2026-12-28: "use the same label for full
  returns and failed deliveries"), the words D74 gives an order the customer kept nothing of. A cash
  on delivery order reads it when its delivery failed, when its parcel came back whole, and while it
  is coming back without having reached the customer. Its invoice asks for nothing. Sent again (D56),
  it awaits its payment as before. One the customer received and only asked to send back was paid for
  at the door, so its words do not change until it is back. No money moves.
- **Who bears a charge.** Staff choose one of Partner, Banij, Customer, Courier or Shared. **There is
  no default**: a charge is never assigned by accident.
    - **Partner:** debited from the wallet. If the wallet cannot cover it, the charge is outstanding
      (owed).
    - **Banij:** recorded in Banij's accounting only.
    - **Customer or Courier:** recorded as recoverable from that party, and never taken from the
      Partner.
    - **Shared:** staff split the amount between parties. The split must add up exactly.
- **Return charge rate.** A percentage of the original delivery charge, **default 50%**. Set in
  Admin → Settings (`delivery.return_charge_percent`, 0–100). The rate is frozen on each charge. D35
  return cases opened from then on use the same setting.
- **Owed charges are recovered automatically.**
    - This covers D35 outstanding return charges and every outstanding delivery charge.
    - Recovery runs on every wallet credit (top-ups and settlements) and on a minute sweep, oldest
      charge first.
    - Each charge is collected once, under its own key, and only when the wallet can cover the whole
      amount.
- **Orders paid online.**
    - The COD amount is always zero and no COD charge applies.
    - The payment gateway fee follows D54.
    - On a partial delivery or a return, the customer is refunded the goods they did not keep. The
      delivery charge they paid covers delivery. The return charge goes to whoever bears it. Nothing
      already paid is collected again.

### Courier updates and staff confirmations

A courier update never overwrites a delivery outcome confirmed by staff. A later courier status that
disagrees is stored, and the shipment is flagged for review. A repeated courier status changes
nothing, as before (`ApplySteadfastStatus`).

### Delivery

Built in phases:

1. The money rules and the recording action.
2. The admin modal with its settlement preview.
3. Courier conflict protection.
4. The Partner's read-only breakdown.

## D56 — Undelivered orders: send again first, refund only on the customer's request (2026-12-11) 🔒 — **amends D55**

**Approved by the user:** an undelivered order is not refunded automatically. Staff try to deliver it
again; if the customer wants their money back instead, staff open the refund by hand.

**Sending again.** Only an order whose delivery failed, and that was never delivered, can be sent
again. It goes back to "Courier assigned" (and the courier track from "Failed delivery" to
"Assigned"). Each resend is an append-only row in `order_redeliveries` with its attempt number (2,
3, …), the extra trip's cost, who bears it and a reason.

- **Who pays the extra trip:** the admin picks each time — Partner, Banij, customer, courier or
  shared. There is no default. It is charged as a `redelivery` delivery charge (D55): a Partner's
  from the wallet or outstanding, Banij's recorded, a customer's or courier's recoverable. A free
  resend charges nothing.
- **Suggested cost:** the original delivery charge for an online-paid order (the customer paid for
  the first trip only); zero for COD (the failed attempt's own charges cover the first trip, and the
  customer pays delivery when the new attempt succeeds).
- **Attempt limit:** 3 by default, set under Settings → Payments (1–10). After the last attempt the
  order can only be refunded or cancelled.
- **Attempts are separate:** delivery outcomes record their attempt. Correcting a later attempt's
  outcome never reverses an earlier attempt's charges.
- The order stage no longer shows "Returned" or "Delivery failed" from the courier's earlier answer
  once the order is on the road again.

**Refund on the customer's request.** For an online-paid order (Banij's gateway, settled) that was
never delivered, staff record what the customer said and a refund request opens for **everything the
customer paid for the order: goods and delivery**, never more than is still refundable. It then goes
through the existing refund process (D17): an administrator decides it, the gateway sends it, and
only the gateway's confirmation completes it.

- Completed: the order moves to Refunded, and the Partner's storefront profit is cancelled
  (`refunded_undelivered`). Charges from the failed attempt stand.
- Rejected: the order stays undelivered and can be sent again or refunded later.
- While a refund is open the order cannot be sent again, and only one refund can be live per order.
- Not here: cash on delivery (nothing was collected), Partner-gateway payments (D36: the Partner
  refunds), and delivered goods (those are returns, D35).

**Known gap:** stock from a parcel that came back undelivered and was then refunded is not yet put
back on the shelf; returned stock is restored only through D35 return cases. A return-to-origin
restock step follows.

## D57 — Supplier KYC sections, the default Supplier batch, one-click Supplier activation, staff-set passwords (2026-12-11) — **amends D30**

**Each document in a KYC batch is Required, Optional or Off.** In the batch builder every document
(requirement) has one status. Off keeps the document and its slots configured but leaves it out of
every published version, so it can be switched back on without rebuilding it. In an "all" section
only required documents are owed; a section with none required is optional, and marking one
document required makes the section required again. A section whose every document is off is left
out. Outside "all" sections a document is simply On or Off.

**The default Supplier KYC batch** (`supplier_kyc`) is built on every installation by
`SupplierKycBatchSeeder`, which runs with `SafeSeeder` on each deploy:

- Identity Verification (required, any one): National ID, Passport, Driving Licence.
- Business Verification: Trade Licence, TIN, BIN, each optional by default (number plus a copy).

It is created once and never touched again, so staff changes survive later deploys. It becomes the
Supplier default only when no batch already serves Suppliers by default. Without a Super Admin it
waits for the next run, and never fails a deploy.

**Adding a Supplier pins its KYC round at once** to the batch that applies: one aimed at its business
type or country, otherwise the Supplier default. Add Supplier shows that batch's sections and
documents live as the business type and country change.

**Complete & activate, for Suppliers** (mirrors the Partner action). One reason, then:

1. Email and mobile are confirmed as staff verification (mobile only while required).
2. KYC is approved.
3. The Supplier becomes Approved.

Documents the Supplier already gave must be verified first. A Supplier who gave none is approved on
staff's decision, recorded as such. It needs the permission to decide Suppliers and to verify each
contact it confirms.

**Staff-set passwords use one Password Generator**: Generate or Regenerate, Copy, Show or Hide, and
automatic confirmation of a generated password. It is used on Add Supplier, Add Partner, Supplier
reset and Partner reset. Add Partner may now set the first password instead of emailing a setup
link; then no link is sent. Passwords are made in the browser from its secure random source,
checked by the server against the same rules as a typed one, and stored only as a hash. They never
appear in an audit entry, a log or a message.

## D58 — Stuck-order alerts (2026-12-11)

An order that stands too long in one stage is flagged as stuck. Each order records when its stage
last changed (`orders.stage_changed_at`), written in the same save that moves the stage. Existing
orders took the latest moment any of their tracks or their return case moved.

Each stage an order is meant to move on from has its own limit in days: Pending 2, Confirmed 2,
Processing 3, Packed 2, Shipped 7, Out for delivery 2, On hold 5, Delivery failed 3, Partially
delivered 5, Exchange requested 7. 0 turns a stage's alert off. Delivered, Exchanged, Returned and
Cancelled are where an order ends, so it is never stuck there. The limits are set in Admin →
Settings → Payments, behind the same permission as the delivery attempt limit, and every change is
audited.

A stuck order shows how long it has stood in its stage on the order list. "Stuck only" narrows the
list, and the stage tabs count under it. The admin dashboard has a card that counts stuck orders
and opens the filtered list. Nothing is sent and nothing moves on its own: the alert only points
staff at the order.

## D59 — Customer contact log on an order (2026-12-11)

Staff record each call or message with an order's customer on the order itself. An entry records
how they were in touch (call, SMS, WhatsApp, email, other), who reached out, and the outcome
(reached, no answer, busy, phone off, wrong number, left a message). It also holds what was said,
the next step, and an optional follow-up time in the future. What was said is required when the
customer was reached.

The log shows newest first on the order page and in the order list's drawer. It is for staff only,
like staff notes. Logging needs the same permission as acting on the order. Entries are append-only:
the database refuses an update or a delete, and a wrong entry is answered by another. Each entry is
also written to the audit log.

## D60 — Bulk delivery updates (2026-12-11)

Staff can select many orders on the order list and record the same delivery outcome for all of
them, for example a courier's daily delivered list. Each order is recorded on its own through the
same action as the order's own delivery modal, under its own lock and with every figure worked out
again. An order the outcome does not fit is refused with its reason, and the rest go through. An
order already in that delivery status is left as it is. Each bulk update is audited.

Only outcomes that need no per-order figures are offered: In transit, Delivered, Failed delivery,
Return in progress and Returned. A delivered COD order is recorded as collected in full, and a
failed one as nothing collected from the customer. When the parcel did not stay with the customer,
one party bears the charges for every selected order: Partner, Banij, customer or courier. A shared
split, a reduced COD, a partial delivery or a delivery charge the customer paid is still recorded
on the order itself.

**Amended 2026-12-16: the result is one notification** (Project Owner: "its not looking good when we are changing bulk product order status show this as a notification"). A bulk change to orders, products or vendor payables, and the decisions on a vendor's listing batch, end with one pop-up that says only what happened, such as "11 orders moved to Packed"; a count of nothing is left out. What was refused is listed under it, one line for each reason with the first few orders named. Nothing about it stays on the page.

## D61 — Admin sidebar organisation (2026-12-11)

The admin sidebar is grouped by who the work is for:

- **Partner Management**: Partners, Activation approvals, KYC review. "Accounts" is now called
  Partners. Add Partner is a button at the top right of the Partners page, not a sidebar line.
- **Supplier Management**: Suppliers, Products & Offers, Allocations. Add Supplier stays a button
  on the Suppliers page.
- **Finance**: one section, split into Partner Finance (Payments, Wallets, Withdrawals) and
  Supplier Finance (Payables, Wallets, Withdrawals). Each money page appears in the sidebar once.
- **Settings**: KYC batches, then the Settings hub with every other configuration screen. The KYC
  batch pages' breadcrumbs start from Settings.

Deletion requests have no sidebar line. Their pages, routes and permissions are unchanged and stay
reachable by their links. Every sidebar line keeps the permission it had before. Only where it
sits has changed.

The All suppliers / Drafts tabs on the Suppliers page are shown only while at least one draft
exists.

## D62 — Parcels coming back from the courier (return to origin) (2026-12-11) — **closes the D56 gap**

**Instructed by the Project Owner:** an order that fails delivery, comes back or is cancelled at
the courier waits in Returns for its parcel. When the parcel arrives, staff put each item back in
stock or mark it damaged.

**When it opens.** It opens on any delivery move to failed delivery, return in progress,
returned, cancelled, partially delivered, or refunded after a failed attempt. A courier update, a
delivery outcome (D55) or a bulk update (D60) all count. Two conditions apply:

- The order must have a shipment, and lines whose stock was committed to it.
- The order must never have been delivered. Goods coming back after delivery are a customer's
  return, which is a D35 case.

Each order waits for at most one parcel at a time. Its reference is `RTO-<order reference>`, then
`-2`, `-3` for later attempts. Orders that were already undelivered when this shipped were opened
as waiting.

**When it closes.** If the order is sent again (D56), or delivered after all, the waiting parcel
is cancelled and nothing is received. A later failure opens a new one.

**Receiving.** Staff with `return.receive` count each line:

- Units back in stock return to where the order took them from: the Partner's own stock, the
  Vendor offer's stock, or the warehouse.
- Damaged units are put in the damaged bucket and are never sold.
- Units come back out of processing, or out of sold where a delivery was later corrected.
- A line can never take in more units than went out.
- If some units did not come back, a note is required.
- Receiving is done once, and every movement has its own idempotency key.

**No money.** Delivery and return charges stay with the delivery outcome (D55). Refunds stay with
the undelivered refund (D56).

**Where it shows.** These parcels appear in the Returns queue as "Back from courier", visible to
whoever may see returns, with their own receive page.

## D63 — Suppliers are called Vendors (2026-12-11)

Everywhere a person reads it, a Supplier is now a **Vendor** (Bangla: ভেন্ডর). This covers:

- every English and Bangla line;
- page titles, menus and breadcrumbs;
- emails, notifications and error messages;
- reference and permission labels;
- the default KYC batch ("Vendor KYC");
- web addresses: `/vendor/…` for the portal, `/admin/vendors…` and `/admin/vendor-…` for staff.

Old `/supplier…` and `/admin/supplier…` addresses redirect permanently to the new ones, with the query string kept.

Wording that was stored as data (KYC batch, group and requirement texts, a fulfilment status label) was renamed by a migration. Each active KYC batch that changed was published again as a new version. Earlier versions are immutable and keep their wording.

Unchanged, because they are not read by people and renaming them would put data or contracts at risk:

- code names, database tables and columns;
- permission keys, route names, enum values and audit action names;
- the mobile API (`/api/mobile/v1/supplier/…`) and the frozen storefront contract.

Content that staff wrote themselves, such as a storefront privacy policy, is theirs to edit.

Sidebar (with D61): every line at every depth has an icon. While the rail is collapsed to icons, a section opens its pages beside the rail. On a phone, choosing a page closes the menu.

## D64 — One "Waiting to receive" for everything coming back (2026-12-11)

**Instructed by the Project Owner:** it does not matter whether the customer received the product.
Whatever is coming back to Banij waits in Returns until staff confirm they have it.

Three things come back, and all of them already had a receive step:

- a customer return or exchange, after the customer had the goods (D35);
- a damaged item sent back for inspection (D35);
- an undelivered parcel brought back by the courier (D62).

They now use the same words. "**Waiting to receive**" means on its way back and not yet confirmed. "**Received**" means a member of staff has received it. This applies on every screen and in both languages.

The Returns workspace has one **Waiting to receive** button. It shows how many items, of every kind the viewer may see, are on their way back, and lists them together with their kind beside each. The status filter offers "Waiting to receive" and "Received" once each, covering every kind.

Nothing about receiving changes. Each kind keeps its own receive step and what follows it: inspection, then refund or exchange for a customer return, and back to stock or damaged for a courier parcel. A delivered order can only come back through a customer return. That is why the courier return opens only for an order that was never delivered.

## D65 — Partial delivery with what was kept, and damaged returns (2026-12-11) — **amends D55 and D62**

**Instructed by the Project Owner**, and confirmed against a worked example.

**Partial delivery (cash on delivery).** In the delivery outcome, staff enter how many of each
item the customer kept, and the COD actually collected. Leaving the amount empty means the kept
items' full price plus delivery.

- Banij takes the kept units' wholesale cost, the delivery charge and its usual fees (the 1% COD
  charge on what was collected).
- What is left is the Partner's profit, after the usual 24 hours. If nothing is left, nothing is
  paid. If the amount is short, the shortfall is the Partner's to pay (`cod_shortfall`).
- A reduced amount needs a reason, as for a delivered order.
- The units not kept carry the return charge (50% of delivery by default), on whoever staff say
  is responsible. They wait in Returns as "Back from courier" with only the returned quantities.
  The kept units are marked sold.
- Worked example: 2 × ৳1,300 + ৳120 delivery, wholesale ৳750. The customer keeps 1.
    - Collected ৳1,420: Banij ৳750 + ৳120 + ৳14.20, Partner ৳535.80.
    - Collected ৳800: the Partner owes ৳78.
    - The return charge is ৳60.
- Orders paid online are not recorded this way. Record them as delivered and open a return.
- A partial delivery recorded without kept quantities (a bulk update, a courier status) keeps its
  D55 meaning: nothing kept, delivery charge only.

**Damaged returns.** When a parcel coming back from the courier is received and an item is
damaged, staff say who is responsible: Partner or Banij. The charge is the item's wholesale cost,
as a `return_damage` delivery charge:

- **Partner:** taken from the Partner's wallet, or owed if the wallet cannot cover it.
- **Banij:** recorded as Banij's loss.
- **The Partner's own stock, Partner responsible:** no charge. The damaged unit is already their
  loss.

## D66 — Photos under 2 MB, everything on R2, and adding a product in one go (2026-12-12)

**Instructed by the Project Owner:** make adding products easier; compress every uploaded image to under 2 MB; keep every uploaded file (tickets, products, profile photos, logos, everything) on Cloudflare R2.

**Compression.** Every JPEG, PNG or WebP over 2 MB is made smaller twice over:

- in the browser before it is sent, which is quicker on mobile data and means a large photo is never refused for its size;
- on the server, for whatever still arrives larger (the mobile apps, an old page).

The server step is global middleware that runs before validation, so each screen's own type and size rules judge the compressed file.

How a photo is compressed:

- It keeps its format: a PNG keeps its transparency.
- It is turned upright from the camera's orientation note.
- It is held to 2560 pixels on its longest side, at the best quality that fits.
- A photo already under 2 MB, a PDF and a video are left byte for byte.
- A live KYC selfie (`captured_live`) is never touched, because it is evidence and its recorded camera size describes those pixels.
- Other KYC photos are compressed like everything else.

**R2.** Every upload writes through the managed storage (`StoreManagedFile` / `ManagedStorage`), which uses R2 whenever R2 is switched on. Delivery evidence, the one upload that wrote straight to the server's own disk, now goes through it as a private file.

Each deploy moves files saved before R2 was switched on, with `storage:migrate-to-r2 --mode=migrate`. Files already on R2 are skipped. The deploy also reports whether the server can compress photos (PHP GD with WebP).

A storefront logo or banner, and the platform's own branding, saved before the managed storage existed have no recorded size to verify a copy against. They are not moved; uploading them again puts them on R2.

**Adding a product.**

- The new-product screen takes the product's photos (several at once, dragged or picked, the first as the main photo) and the attribute values to build its variations from. All of it is saved in the same step.
- A pick that would build more than the variation limit refuses the whole save.
- A photo that fails after the product is saved is named in the message and does not undo the product.
- The new-product screen also takes the whole product's quantity pricing, saved through the same action and checks as its own screen. A band dearer than the one before it refuses the whole save. Tiers for single variations are set once the product is saved.
- "Save and add another" opens a fresh form with the same category. Nothing typed or picked for the last product carries over.
- A saved product's photo upload takes several files at once.
- **Duplicate** makes a draft copy through the same create, variation, quantity pricing and photo actions: details, pricing, quantity pricing (the product's and each variation's), selling guidance, logistics, SEO, variations with their own SKUs, and photos written as files of its own. A tier table its own screen would refuse today is left out. It does not copy the lifecycle, Vendors, stock, eligibility, featuring or related products, which are decided per product.

**Quantity pricing, one table everywhere** (amended 2026-12-12, Project Owner: "make the product tier adding more smooth and more accurate… always maintain a consistent UI"). The new-product screen and a saved product show the same editable table. Each row says which order sizes it covers, worked out from the starting quantities alone, and a band below 2 units or a starting quantity used twice is flagged as it is typed. Prices are sent exactly as typed and checked only by the server. A saved product's table saves only when something changed.

## D67 — Partial delivery on orders paid online, and the wallet check when an order changes (2026-12-11) — **amends D65 and the Conditional account rule**

**Partial delivery, paid online.** Staff enter the kept quantities as for cash on delivery (D65).
Nothing is collected at the door, as D55 already says:

- The customer is refunded what they paid for the goods they did not keep. A refund request opens
  through the refund process (D17): an administrator decides it and the gateway sends it.
- The delivery charge they paid covers delivery. The return charge goes to whoever is responsible.
- The Partner's profit on the kept goods waits while the refund is open.
- Only Banij's own gateway payments are refunded here. A Partner-gateway payment is the Partner's
  to refund (D36).
- While a refund on the payment is open, a corrected outcome opens no second one.
- Example: 2 × ৳1,300 + ৳120 paid online, 1 kept. The customer is refunded ৳1,300.

**The wallet check when an order changes.** A Conditional account's wallet must cover the wholesale
price of the centrally stocked items plus delivery, on a cash-on-delivery order.

- An edit that raises that amount beyond the wallet is refused. The refusal says how much is needed
  and how much is available, and nothing is changed.
- An edit that lowers it is never refused, even when the wallet has since run down.
- Non-Conditional accounts and orders paid online through Banij are not checked.

## D68 — Partner orders: a full order page, online payment with a time limit, and separate storefront and wholesale lists (2026-12-12) — **amends D29**

**The New order page.** A Partner takes an order for a customer on a full page (`/store-orders/create`), not a popup. The page has four steps and a summary that stays in view:

1. **Storefront and customer.** Only storefronts the person may run are offered. An earlier customer of that storefront can be found by name or mobile number, which fills their details and the address of their latest order.
2. **Address.**
3. **Products.** The product search shows each product's photo and the Partner's stock. Each line has a quantity stepper.
4. **Payment.** Cash on delivery or online, whichever the storefront's checkout offers (D54).

The server prices every change (D54 fee included); the page shows its figures and computes none. **Repeat order** on an order's page opens the form filled from that order. Only the account's own website orders on storefronts the person may run can be repeated.

**Cash on delivery** behaves exactly as before: the same intake, confirmation and fraud checks.

**Online payment.**

- The order goes through the storefront intake as an online order. It waits as Payment pending with its stock held.
- The Partner picks how long the customer has to pay: 30 minutes, 1, 3, 6 or 12 hours, or a day. This stays inside the online reservation bounds. The stock hold is extended to cover it.
- When the time runs out unpaid, the existing expiry job cancels the order and releases the stock.
- A payment link (`/pay/{token}`) is sent to the customer by SMS, by email or both, as the Partner chooses. The link expires with the payment.
- The SMS is a customer order update, billed to the Partner's wallet like the others. It can be switched off with its own SMS event, "Payment links for partner orders".
- Placing the order never fails because a message could not be sent.

**The order's page.** An online order shows its payment: status, amount, when it must be paid by, and time left. While it waits, the Partner can copy a fresh link or send it again.

- Copying a link sends nothing.
- Sending again is limited: once a minute, and six times per order.
- Each link sent is audited.

**Storefront and wholesale orders are separate lists.** This amends D29's single list. The Partner's Orders page always shows one kind, never both mixed:

- **Storefront orders:** websites and connected stores. Has the New order button.
- **Wholesale orders:** the business's own purchases from Banij. Has a Buy wholesale button when the package allows it, and no store or customer columns.

The sidebar has one line for each list. "All orders" is gone. Without a section, the list opens on the kind the requested source belongs to, otherwise on storefront orders, unless the business has only wholesale orders. The export follows the list on screen. The admin panel's order review is unchanged.

**Amended 2026-12-12** (Project Owner: "Bring back the all … when we are adding order, in wholesale and storefront, those will be just different").

- **All orders is back** as the Partner's first Orders line, with the All / Storefront / Wholesale tabs and their counts. Storefront orders and Wholesale orders keep their own lines.
- Each list keeps its own way of adding an order. Storefront orders has **New order**. Wholesale orders has **Buy wholesale**, when the package allows it. All orders offers both.
- The payment-link email and SMS are **queued after the order commits**. Placing an order, or sending the link again, never waits on the mail server or the SMS provider.
- If the connection drops while placing, the page says the order may already be placed. Pressing Place again is safe, because the page's token places the order once.
- **Wholesale checkout** shows each line's photo. The delivery address is either a saved address or a new one added from checkout with the address book's own form; the new address is saved to Addresses and chosen.
- **Wholesale order page** shows the same step-by-step progress as a storefront order. The Partner may correct its addresses and note until processing (the same revision rule as D38; never items or money).
- **Settlement statement.** Every delivered storefront order has a statement in the invoice layout, on screen, as a PDF and to print. It lists what the customer paid, what Banij kept (product cost at wholesale price, delivery charge, COD charge or gateway fee) and the Partner's profit, with when it is paid to the wallet. The figures are the ones frozen on the order's profit record.
- **Invoices and receipts** are under Finance (`/invoices`, `/receipts`); the old Settings addresses redirect.
- **Courier success rate** shows for wholesale orders too, from the number on the order.
- **Storefront emails** are a compact card in the shop's own colour and logo, with the order number and each product's photo.
- **A manual cash-on-delivery order's payment** reads "Payment pending (cash on delivery)" to the Partner, as it does to staff, never the payment record's "draft".
- **A storefront coupon** can be used on the Partner's New order page. It prices exactly as at the shop's checkout and replaces the Partner's hand discount; the two are never combined.
- **Changing products before processing.** On a cash-on-delivery storefront order, the Partner may add, remove or change quantities until the order reaches processing. The order editor's own pricing and stock rules apply (D38, D40, D67). Lines are priced at the storefront's prices, with a reason, as one revision. Prices, the discount and the delivery charge stay staff's. Orders paid online are not changed here.
- **Manage website holds the website's settings only.** Website products, Coupons and Customer messages open from the main menu, with a website switcher. A website's orders open on the main Orders page, and links to an order go to the Orders page's own order view. The website's old order pages stay reachable only by their address.
- **Order addresses.** Each list has its own address: `/orders/storefront` and `/orders/wholesale` (all orders stay at `/orders`). An order opens beneath its list, at `/orders/storefront/{order}` or `/orders/wholesale/{order}`. The older `?section=`, `/store-orders/{order}` and `/wholesale/orders/{order}` addresses redirect.
- **Switching websites in Manage website.** Manage website in the main menu opens the website last worked on (else the account's first). The website's name at the top of its pages is the switch: each website shows with its favicon, the chosen one opens on the same page, and **Add website** appears when the package has room for another. Nothing leads to the list of websites once the account has one: the menu, the switcher and every website page's breadcrumb open Manage website. The list stays for an account still getting its first, and for its package records.
- **Website page addresses.** Each part has its own: `/websites/{website}/domain-and-hosting`, `/websites/{website}/storefront-update` (the former "Open or close shop", named for what it does), and `/websites/{website}/settings/{part}`. Admin settings follow the same shape. The older `?section=` addresses redirect.
- **Admin order lists** have their own addresses as the Partner's do: `/admin/orders/storefront` and `/admin/orders/wholesale`. The older `?section=` redirects.
- **Lists keep their filters.** Coupons and Customer messages use the shared list, with search and filters always on screen; an empty or unmatched list says so inside it.
- **Invoices and receipts are one page**, a tab each at its own address (`/invoices`, `/receipts`), with search, a paid / refunded filter and a date range. Finance shows one entry for both.

**Amended 2026-12-13** (Project Owner: "change product and the price customization, it will be like … the admin panel"; and, on the cut-off, "until confirmed", for the pilot programme). This also amends D34's cancellation rule.

- **A Partner may edit and cancel their storefront order until it is confirmed**: while it is pending or confirmed. Once it moves into processing, editing and cancelling need Banij staff. The same stock and money rules apply to cancelling: stock is released once, and a paid order goes to Refund pending. Cancel order is on the order's page and in the order list's quick view, and asks for a reason. The mobile app follows the same rule. Where Edit order is closed, the page says why.
- **One Edit order for staff and Partner.** The Partner's Edit order is Banij staff's editor, holding only what the Partner may change. The separate "Change products" button is gone. On a cash-on-delivery storefront order before processing, the Partner changes the customer, the address, the products and quantities, each product's price and the order discount, saved as one revision with a reason. Other orders keep the customer and address only.
- **A Partner's price stays inside Banij's limits.** Each price the Partner sets must be within the product's lowest and highest selling price (the price rule, else the product's own bounds), as at placement. A discount may not take a line under its lowest price. A price or discount that would make the order lose money (Storefront profit below zero) is refused, even where no lowest price is set. The delivery charge follows Banij's delivery rates and stays staff's.
- **The editor shows photos and searches.** Each product line shows its photo, a quantity stepper, its price and remove. Products are added by searching the storefront by name or SKU, with photo, price and stock; the results show inside the dialog, never cut off by its edge. The summary shows what saving will do as the server works it out, and which parts were changed. Staff keep their password for a money change, the internal note, and the Payment and Fulfilment tabs.
- **Product photos on order pages.** The Partner's and staff's order pages show each product's photo (the variation's when it has one). The Partner's order page also shows the price per item and the order's totals.

**Amended 2026-12-14: a paid wholesale order cancelled by the business** (Project Owner: "if the product is paid and the product is cancelled, the amount will be added to the wallet again, and in the statement it will show … paid in the online payment method … credited to the Banij wallet, and that money can be withdrawn"; decided: refunded straight away, until confirmed, back as it was paid, edit details only). This amends D34 for wholesale orders, and D17's rule that refunds wait for staff.

- **Until Banij starts processing it.** The business may cancel its own paid wholesale order while it is paid and not yet processing. After that, cancelling needs Banij support. A reason is required.
- **Refunded at once, to the wallet.** The money goes back without staff review, recorded as a refund request decided and processed on the spot, so the payment reads Refunded and cannot be refunded twice. Each credit is a new ledger entry the statement shows ("Order refund").
    - Paid from the wallet: it returns as it was spent. Platform credit comes back as platform credit, withdrawable money as withdrawable.
    - Paid online: the whole amount is credited as withdrawable money, which can be withdrawn like any other.
- **Stock goes back to sale once.** A reservation still held is released; units the paid order moved into processing return to available through the stock ledger. An order whose stock comes from a Vendor offer, an allocation or anywhere but Banij's own stock is cancelled by Banij support.
- **The Partner's own stock gives the units back** (fixed 2026-12-14; Project Owner approved the My Products plan, step 0). A paid purchase credits the Partner's own stock, so cancelling it takes exactly those units back, from that purchase's own cost lot. If some of them are already held, on their way, sold or back from a customer, the cancel is refused with the reason, and nothing changes. Before this fix a cancelled purchase left its units sellable on the Partner's storefront while the same units went back on sale centrally. `php artisan partner-stock:cancelled-purchases` (Actions → partner-stock-cancelled-purchases) lists the purchases this left behind, reading only; what to do with them is the owner's decision.
- **Edit order** on a wholesale order is the shared dialog with the customer, address and note only; products and prices stay Banij's. The mobile app's wholesale cancellation still covers unpaid orders only.

**Amended 2026-12-14: updating a shipped order's delivery** (Project Owner: "this delivery status update … only be available when product is shipped. And the status will be updated is delivered, out for delivery or failed delivery … also partially delivered"). This amends D55's list of outcomes staff choose from.

- **Only once it is shipped.** Update delivery opens on an order the courier has taken: not before, and not while the parcel is only booked. Bulk Update delivery appears only when the selection holds shipped orders. The server refuses an order that has not shipped.
- **Four outcomes.** Staff choose Out for delivery, Delivered, Partially delivered or Failed delivery (bulk: all but Partially delivered, which asks per line what the customer kept). A delivery charge the customer paid is entered on a failed delivery. The older outcomes stay only for what was recorded before.
- **A failed delivery waits for its return.** It is always recorded as waiting for the parcel; there is no "already returned" choice.
- **Receiving the parcel confirms the return.** In Returns, Exchanges & Damages → Back from courier, staff count each item back into stock or as damaged (D65: damage charged to the Partner's wallet, owed when it cannot cover, or Banij's loss). Receiving it also confirms the return on the order's delivery outcome, which is when the courier's return charge is billed: to whoever was chosen when the delivery failed, else to the one chosen on receipt. A shared split stays for staff on the order.
- **Partner or Banij bears a charge.** The delivery shortfall and the return charge are borne by the Partner (from its wallet, owed when it cannot cover) or by Banij (its own cost). Customer, Courier and a shared split are no longer offered; they stay only for what was recorded before.
- **Partially delivered asks what happened**, and each answer is recorded as the outcome it is:
    - _The customer kept nothing_ and paid the courier the delivery charge, or a smaller amount staff enter: a failed delivery waiting for its parcel; the unpaid part is the shortfall.
    - _The customer kept everything but paid less_: delivered, with the amount collected and the reason; the difference is borne as chosen.
    - _The customer kept some items_: as before (D65), on the order's own page, item by item; the kept items are sold and the rest is expected back.
    - In bulk, the first two take an amount for each selected order (or each order's own delivery charge). The third needs per-item quantities, so it is done on each order's page.
- **No separate Book courier.** Every step from Processing on books the default courier first when the order is not booked yet — on the order page and in bulk — so an order that got past Processing unbooked is booked on its next step rather than by hand. The Book courier buttons are gone.

**Amended 2026-12-14: My Products is the Partner's own stock at Banij Warehouse** (Project Owner: "Partners should be able to purchase products in wholesale quantities and store them at Banij's warehouse … When fulfilling orders from that partner's owned inventory, Banij charges only the applicable service charges, never the product purchase cost again"; "if they store in the Banij's house, then it will be in the my product. If they just take the delivery into their address … it will just be a casual product buying in wholesale"). Approved as a plan in four releases. This amends D34 (one wholesale checkout), D40 and D65 (the cost of the Partner's own stock).

- **Two choices at the wholesale checkout**, and only two: _Store at Banij Warehouse_ and _Deliver to My Address_. No warehouse is named, located or chosen; Banij places the units internally. _Deliver_ is preselected, as every purchase was delivered before; the mobile app gets _Deliver_ until it sends the choice.
    - _Store_: no delivery charge and no shipping address (a billing address is still kept, for the invoice and the payment). Once paid, the units are the Partner's own stock, in My Products, held for them alone and no longer for sale to anyone else. Banij's own count records them as sold to the Partner; the Partner's cost lots say which warehouse holds them. The order ends **Stored at Banij Warehouse** instead of being shipped.
    - _Deliver_: an ordinary purchase through the regular wholesale fulfilment. Nothing goes into My Products or the Partner's stock.
    - The choice is stamped on the order and cannot be changed afterwards.
- **A stored purchase may be cancelled while none of its units are used** (none held for an order, on their way, sold or sent to the Partner): the whole amount goes back to the wallet as for any paid wholesale cancellation, and the units go back on sale. Once any unit is used it cannot be cancelled.
- **The Partner's own stock is never charged its cost again** (Storefront profit formula 4). A storefront line filled from the Partner's own units has its purchase cost reported, for profit and loss, and never taken from the sale; only the service charges that apply come off (delivery, the COD fee, the payment gateway fee, the return charge and the like). A line filled from Banij's own stock is charged as before. A profit already credited keeps the formula it was credited under; earlier own-stock sales are put right only after the owner approves a report of them.
- **Own stock first.** A storefront line takes the Partner's own units when they cover the whole line; otherwise the whole line comes from Banij's own stock at Banij's normal price, for every account type (as the code already did, and as approved). Each order line records which it used.
- **Send my stock to me** (Project Owner: "if the partner wants to receive that product into his address, he can just pay the delivery charge along with any kind of charges applicable"; approved 2026-12-14 as decision 7 of the plan). From My Products the Partner picks any number of their available units and one of their saved addresses. It becomes a wholesale order marked as shipping their own stock:
    - The units are held from their own stock at once, so no storefront can sell them meanwhile. The lines cost nothing; the order is paid for the normal delivery charge for that address's area and the parcel's weight, with its tax, online or from the wallet. No packaging or fulfilment charge for now. The server works out the charge; the browser never sends it.
    - It goes through the regular wholesale fulfilment and courier steps. At handover the units are on their way; once delivered they leave the Partner's stock, shown in My Products as _Sent to you_, not as sold. A parcel the courier brings back puts them back in the Partner's stock.
    - It may be cancelled until it is packed: the units go back to the Partner's available stock, the delivery charge goes back to the wallet, and the warehouse stops work on it. Once packed it cannot be cancelled.
    - A line holding the Partner's own units cannot have a second source allocated to it.
- **Partner stock for staff** (step 6 of the plan, approved 2026-12-14). Under Inventory, staff with `inventory.view` see every Partner's stored units by Banij warehouse: free units, units held for orders, and units in no known warehouse. A Partner never reaches this screen, and nothing on it reaches the Partner.
    - **Moving units between warehouses** needs `inventory.edit` and a reason. Only free units move, oldest first. A switched-off warehouse can send units but not receive them. The move never changes the Partner's figures or their My Products history, and never changes what their stock cost: each moved batch keeps its cost and purchase date, and a stored purchase whose units were moved can still be cancelled while none of them are used. Its units then go back on sale in the warehouse that has them, not the one they were bought from (2026-12-17); units set aside for the business stay set aside for it there. Every move is kept for good with who made it and why.
    - **The stock check** compares, for each Partner product, the Partner's available units with what the warehouse batches hold, and the Partner's held units with the active holds, and flags units in no known warehouse. It only reports; nothing is corrected automatically.

**Amended 2026-12-16: a wholesale parcel is booked like a storefront one, and a held order may be cancelled** (Project Owner's list of 2026-12-16, tasks 1 and 9). This amends D50 and D68.

- **Booking a wholesale order.** A paid wholesale order delivered to the business is booked with the default courier on its way to Processing, exactly as a storefront order is, from its page and in bulk. Until now every courier refused it, so it could not move on from Confirmed.
    - The parcel goes to the contact named on the delivery address; the person who placed the order stands in where it names nobody. The courier collects nothing: the order is paid.
    - It is declared at its real weight, from each product's own.
    - An order nobody has paid for is never booked, even when staff moved it to Confirmed. Nor is a purchase kept at Banij Warehouse.
    - Until a courier is booked, staff may still record a parcel sent another way. The business sees the courier and tracking number on its order.
- **Cancelling an order on hold.** Staff end any hold by letting the order go on or by cancelling it, until it leaves the warehouse. Cancel used to show and always refuse.
    - A paid wholesale order is refunded to the business's wallet at once, as when the business cancels it. Where part of it was refunded before, the rest goes back. It is refused while a refund on it waits for a decision.
    - A paid storefront order goes to Refund pending, for staff to decide, as any cancelled one does.
    - It is refused while a courier holds the parcel: cancel the parcel first.
    - One exception stays: an order held because its customer paid the Partner's own gateway (D36) waits for the Partner's refund.
- **Stock goes back once.** What an order still holds is released, and Banij's own units a confirmed order had moved into processing return to sale. A storefront order cancelled after it was confirmed used to leave those units in processing for good. Taking a cancellation back sets them aside again.
- **Picking the warehouse a line comes from moves its stock there** (2026-12-17). Staff may pick another Banij warehouse for a whole wholesale line until it is picked or packed. Its units used to stay set aside where checkout found them, with a second hold beside them in any warehouse, and payment sold the first. Now the line keeps one hold: the first goes back, and the units are set aside, or worked on, in the warehouse picked. Payment, cancelling, a parcel that comes back and the Partner's own stock all count there. It is refused where that warehouse has too few. A pick for part of a line, or a Vendor, leaves the line's own hold as it is. A line placed with nothing set aside, and held only because a warehouse was picked, gives those units back once Vendors have the whole line, at once or a part each. A part picked from a warehouse for a line nothing else holds is committed when the order is paid (on a cash-on-delivery storefront order, when the customer confirms it, and at once once confirmed; picked before payment or confirmation, it is held while the customer may pay or confirm, and if the order is held and then let go on with the whole line set aside again, the part is let go), so its units are counted out; its parcel coming back counts them into that warehouse, and once it has, no part of the line is picked again. Once a courier is booked or it is packed, only the override moves it, or gives those units back. A paid or waiting order whose stock nothing holds any more is held by the pick, for as long as it needs it. A purchase already kept at Banij Warehouse is moved from Partner stock instead.
- **`php artisan orders:held`** lists every order stuck on hold and what cancelling it would do, reading only (Actions → orders-held). `--apply` cancels only the orders named, each in its own transaction (Actions → orders-held-apply).

**Amended 2026-12-30: a business that only buys at wholesale sees only its wholesale orders** (Project Owner). Without Partner Selling in its package and without an open website (the dashboard's rule, D136), the business has no All orders and no Storefront orders in its menu, no list tabs, no New order and no Repeat order. Both of those addresses open Wholesale orders, and the phone's Orders tab does too. This holds even when it has customer orders from before: they stay on record and open at their own address, but are listed again only when its package sells again. `SellsToCustomers` is the one answer the menu and the pages use.

## D69 — Every panel signs in on its own page, and the pages look the same (2026-12-15) — **amends D23 and D25**

**Instructed by the Project Owner:** "Separate every on login page for security. And make the everyone login screen UI same to same. Just difference is admin, partner and vendor."; and "partner login will be normal /login".

| Page            | Who signs in there             |
| --------------- | ------------------------------ |
| `/login`        | Partners and their own staff   |
| `/admin/login`  | Banij's staff                  |
| `/vendor/login` | Vendors, on their own accounts |

- **Each page admits only its own accounts**, by password and by passkey alike. Partners and Banij's staff are still one kind of identity in one table (D23); what separates them is the page. Anybody who holds a platform role or permission is staff here, even one who also has a business, because their session could open the admin panel. Somebody given their first staff role is signed out everywhere, so their first session as staff is made on the staff page.
- **The wrong page gives nothing away.** It answers as it answers an unknown address: the same words, the same limit on tries (one count per address for all three pages and the app) and the same wait. Every refused sign-in takes the same time (`auth.timebox_duration`, half a second), in the mobile app too, because a password check that is skipped would otherwise tell which addresses have an account there. Asking for a password reset, or using a reset link that does not work, says the same thing for every address.
- **One screen.** Sign-in, forgot password, reset password and confirm password are one screen each for all three panels. Only the name at the top of the sign-in page differs ("Partner login", "Admin login", "Vendor login"), and the last line: a Partner may open an account alone; staff and Vendors are told who opens theirs. A Vendor may still type their mobile number in the email box. The logo leads to the same panel's sign-in page (from the reset screen Partners and staff share, to the bare address).
- **Vendors have passkeys**, so the passkey button works on their page as well. They are kept in a table of their own (`supplier_passkeys`), and neither kind is known on the other's page. A Vendor adds and removes them on their Security page, which now asks for the Vendor's own password first, as a Partner's does; having just signed in counts, and a changed password ends it. When staff set a Vendor's password, the Vendor's passkeys are removed with the other ways in.
- **Staff looking at somebody's panel** have given no password of theirs, so their own does not count there: they cannot add a passkey, change the second factor, or move the owner's email address. Staff change a Partner's email in the admin panel, with a reason.
- **Coming back to the right page.** A guest is asked to sign in on the page of the panel they opened: an admin address asks on the admin page, a Partner's on `/login`. The bare address is always the Partner's `/login`, whoever signed in on that browser before (owner, 2026-12-31). For the few pages both use (profile, security and the like), the browser remembers which page its last person signed in on (`sign_in_portal`). It only chooses the page that is shown. Signing out, a new password, a second-factor step left too long, and messages about somebody's sign-in all lead to their own page. After a correct sign-in people land in their own panel, whichever address they tried first.
- **Admin pages with no permission of their own** (the dashboard and the Settings index) are refused to a Partner. They were empty for one before; now they are closed.
- The mobile app still has one sign-in for Partners and staff: it opens no admin function.

## D70 — Warehoused and All Orders, a wholesale order's own place, and the Send to me window (2026-12-16) — **amends D68**

**"Stored" reads "Warehoused"** (Project Owner: "all over the banij website rename Stored as Warehoused"). One word for the status on every list, tab, badge and order page, to the Partner and to staff. Only the word changed: the status keeps its code (`stored`), and the checkout still offers _Store at Banij Warehouse_. The full list of orders is called **All Orders** in the admin panel's menu, as in the Partner's.

**Edit order opens on a wholesale order's own place** (Project Owner: "in the wholesale order the customer name is not adding … the shipping and billing address … are not filling district and area"). A wholesale order names its district and area in words, so the editor looks them up in the address list by those names, or by a place's other names, and never by a near match. A district's own name beside an area that is not listed is no answer, and a place found by name is only shown: a new order, which is priced from its area, still has its area picked. Opening it changes nothing: the order keeps its words until somebody picks an area, and then lets go of the old ones, so its label never reads two places. The person's name is the field the order already keeps it in.

**The "Send to me" window** (Project Owner: "Make it Banij consistent UI and make this show wallet balance and show the payment gateway logo and proper info"). It is built from the wholesale checkout's own parts: each product with its photo and what is available, the saved addresses as cards, each way to pay with its logo, the wallet with its balance, and a summary with the delivery charge, the total and what the wallet would have left. A wallet that cannot cover the charge is shown greyed out with a way to top it up, and an address without an area says so and cannot be chosen.

## D71 — A paid wholesale order can be changed, and the difference is settled at once (2026-12-16) — **amends D34 and D68**

**Project Owner's list of 2026-12-16, tasks 2 to 6 and 10 to 12.** The four money rules below were proposed to the Project Owner with the plan; they take effect with the release the Project Owner approves.

- **What may change.** Products (added, removed, more or fewer), and the recipient and address, by staff and by the business. Prices, the order discount, the delivery charge and an additional charge with a name are staff's alone: a business never sets its own price.
- **Until when.** The business, until Banij starts on the order. Staff, until a courier is booked, and while the order is on hold. Nobody, once it has ended. Whether the order is delivered or kept at Banij Warehouse still cannot change (D68): cancel it and order again. Nor can an order be brought to nothing: that is cancelling it.
- **One save is one revision and one entry.** However many things changed, the wallet is charged or refunded the net difference once, under a key. The same cost makes no entry. The order, its stock, the money and the history are saved together or not at all.
- **The price of each unit.** Units kept stay at the price paid. Extra units cost today's price, on a line of their own when it differs. A business cannot keep a bulk price on fewer units than that price needs, across all the lines of that product. Where a Vendor supplies a line, or staff chose where it comes from, only its quantity changes: a new price or discount would undo the rate agreed for it, and is refused.
- **Costs more.** It is taken from the wallet, for staff's changes too, and refused with what is available, what is due and what is missing when the wallet cannot cover it. Nobody can pass this check. The business may instead keep the change and top up, pay the difference online, or use the wallet for part of it. Until the money is in, the order is as it was; a change left unpaid lapses, a declined card lets it go and frees the wallet's part at once, and money that arrives for a change which can no longer be made goes to the wallet (since D146 also when its payment had already closed). A change paid in two parts is recorded, taxed and invoiced once between them.
- **Costs less.** Exactly what was paid for the units is returned, with their share of any discount, whatever the product costs today, and never more than the order still holds. Money from the wallet returns as the kind it was; money paid online becomes withdrawable.
- **Every payment is kept.** The order's own and one for each change that added to it. Cancelling the order returns all of them, newest first; an order that could not be delivered opens a refund request for each.
- **History.** Every change is kept for good with who made it, what changed, the money and its references. The database refuses to edit or delete it.

## D72 — A sale below the wholesale price is owed by the Partner (2026-12-16) — **amends D40**

**Project Owner's list of 2026-12-16, tasks 7 and 8:** the wholesale price rises after a Partner has sold a product, and the sale no longer covers it. Until now such a loss waited for staff and nothing was charged. Takes effect with the release the Project Owner approves.

- **When.** Only where a product from Banij's own stock sold for less than its wholesale price, and the whole order came to a loss. A loss with another cause still waits for staff, and so does one worked out on a price, discount or cost that staff typed in by hand, and a parcel the courier says was partly kept while nobody has recorded how many units were. The Partner's own stock was paid for when it was bought and never causes one (D40, formula 4).
- **How much.** What the order is short by: the difference on those products, with the cash on delivery or payment gateway charge the Partner carries on that order, less what the order's other products earned. Example: wholesale ৳550, sold at ৳500 online with a 3% gateway charge: ৳50 + ৳15 = ৳65.
- **Charged when a profit would have been paid**, 24 hours after delivery. Until then it follows the wholesale price, as a profit does. It is judged on the price those 24 hours ended on: a price raised later never makes a sale a loss, nor a loss larger, even where a return or a refund kept it waiting. Once charged it never changes with a price again.
- **A payable is a record of its own** (`PBL-…`), one per order: what was owed and why, how much was recovered, and what was let go. The wallet is charged at once for what it can carry. The rest waits, and is taken in part as money arrives (top-ups, profits, refunds), oldest first with the other charges owed (D55). Money reserved, held or kept as a deposit is never touched, and no balance goes below zero.
- **Settling it.** The Partner may pay from the wallet, or online: the online payment is a top-up, and what is owed is taken from it as it arrives.
- **Undone with the sale.** When the order is cancelled, or products come back, the part no longer owed is let go first, and what was taken for it returns to the wallet as the kind of money it was. Nothing moves while a return, damage or refund is still open.
- **Nothing old is charged.** The rule covers sales delivered after its release (`orders.wholesale_shortfall_from`). Earlier ones stay with staff.
- **Who sees it.** Staff with `wallet.view` see every Partner's under Partner Finance → Payables. A Partner sees their own under Wallet, with the total, the reason and every recovery. The Partner is told when one is raised, partly recovered, settled or reversed.

## D73 — Files go from the browser straight to Cloudflare R2, and are kept nowhere else (2026-12-16) — **amends D66**

**Instructed by the Project Owner:** "never upload anything, image, videos or anything, to the server; everything will be directly uploaded to the Cloudflare R2 … hard fix it."

Files were kept on R2 already (D66), but each one travelled through the server to get there.

**Sending a file.**

- The browser asks Banij for an address, and Banij signs one in the bucket for each file. The browser sends the file there, with the form's progress bar as before, and the form carries a sealed receipt in the file's place.
- Banij then reads the file back from R2 and judges it by its own bytes: its type, its size and every rule of the form, exactly as for a posted file. A photo over 2 MB is still made smaller (D66). Only then is the very version that was judged given a place of its own, inside R2.
- A file the form would refuse (too large, one too many, a kind it does not take) is not sent anywhere. The form carries the reason in its place and says it on the field.
- A receipt works for the sign-in it was given to, for six hours and five tries. A form that is refused and corrected does not send its files again. A file no form ever names is deleted after seven hours.
- It is one hook for every form, and one mark on each route that takes files. `direct-uploads:25,5,attachments` means at most 25 MB in one file, at most five files, in the field `attachments`. Support tickets, case and delivery evidence, product, brand, category and website pictures, branding, profile photos, business logos, the content library, learning thumbnails and vendors' listings all carry it.

**The bucket has a public address**, which serves any file whose name is known. So:

- only the kinds of file the forms take may wait there (`config/uploads.php`), never a page or a script; an address takes one file of the type and length it was signed for; and a waiting file is only ever served as a download;
- **a private file is still opened through Banij**, which checks the person may see it. A link straight to R2 would show the file's name, and with it the file could be opened by anybody, for good. A ticket's attachment, case evidence and a vendor's pictures are therefore read through Banij, and never kept there. So is a private learning video, a few megabytes at a time (2026-12-16). It was played from a signed R2 link, which shows its name. Staff name those files themselves, so saving one also moves it to a name nobody can know, and the file under the old name is removed.
- a file that waits is read back as it is kept, never unpacked, and never past the length it was sent with; a Cloudflare rule that blocks `/incoming/*` on the bucket's public domain would close that folder to the public altogether.

**What still comes to Banij first:** identity documents (KYC) and the proof of a contact, because Banij encrypts them itself before they are kept on R2; and whatever the mobile app sends. None of it is kept on the server.

**No new upload is kept on the server.** On the live site a file is kept on R2 or not at all (`uploads.r2_only`). While R2 is switched off an upload is refused before anything is saved, with the reason, instead of being left on the server's disk unseen. Files from before R2 was connected were copied there and their originals left where they were; contact proofs, old logos and branding of that time were not copied. Deleting what is left is a step of its own.

**A file is held to Banij's own limits only**, not to PHP's: those are for files that come through the server. A file in the content library may be up to 1 GB.

**The bucket has to allow it.** R2 takes a file from a web page only when the bucket's CORS policy names that site. `storage:direct-uploads` finds out by sending a small picture of its own the whole way, and by trying what R2 must refuse (another type, another length, a file changed after it was read). It judges the bucket's answer as a browser does. It runs after every deploy, whenever Storage settings are saved, every hour until it succeeds and daily after that. It adds the rule before the rules the bucket has, where Banij's R2 key may. Where it may not, **Settings → Storage** shows the rule to paste into Cloudflare. Until the bucket allows it, or when a network blocks it, files reach R2 through the server as before, and are not kept there.

**Also put right:** staff reviewing a vendor's batch now see its pictures. They were given an address only the vendor could open.

## D74 — A partial delivery earns nothing until what was kept is recorded (2026-12-16) — **amends D50, D65 and D67**

**Project Owner:** "check the partial delivery profit issue and fix it". A courier can report that part of a parcel was kept, but never how much. Such an order was then treated as delivered in full, and its Partner was paid the profit on every item 24 hours later. Staff could not put it right: a delivery is updated only while it is shipped, and the courier's word had already ended that.

- **No count, no profit.** While nobody has recorded how many units the customer kept, the profit waits for staff and no figure is shown to the Partner as earned. So does the Partner's share of an exchange whose replacement was partly kept (D35). This holds whoever said it was partly delivered: a courier, or staff who moved the status by hand.
- **Staff record it afterwards.** The order page asks for it in a notice, with one button. It is the only thing that may be recorded on such an order, and only once. The customer may have kept:
    - **some items:** as D65 and D67 say;
    - **nothing:** no sale and no profit. On cash on delivery staff enter what was paid for the delivery, and whoever they choose bears the rest (D55). Paid online, the goods are refunded and the delivery charge stays paid;
    - **everything**, in full or for less money with a reason: nothing comes back, so there is no return charge.
- **Kept nothing reads "Delivery failed"** (Project Owner, 2026-12-28: "only delivery charge is paid … it will show the delivery failed because customer only paid the delivery charge"). Staff, the Partner and the customer's tracking page all read it, with its tab and filter, and a customer's delivery record counts it as not taken. The return charge is on whoever staff chose, as before. Orders counted before this were worked out again when it went live.
- **Kept everything reads "Delivered"**, also when less was paid for it (Project Owner, 2026-12-28: "if any product is like delivered but paid less, then it will go to the delivery"). So only an order the customer kept some items of reads "Partially delivered". What was not paid is settled as before: a profit is credited, and a loss is taken from the wallet or owed until it can be. A replacement kept whole completes its exchange.
- **Underneath, the order stays partly delivered**, whatever the count: that status decides what may be done next, so it is not sent again (D56). The 24 hours still run from the delivery, so a profit recorded later than that is paid at once, and a wholesale price raised after them never makes the Partner owe (D72).
- **The parcel may come back first.** Units already received back cannot be counted as kept, and the return charge is then due at once.
- **Paid before anybody counted.** Nothing is taken back by itself. When staff record what was kept, what the Partner was paid beyond it, a profit or an exchange share, is taken back as for a return: from the wallet, or owed until it can be. If less was paid than the kept items cost, that is owed too, as it would have been in time (D65); if what was kept earned more than the whole order did, the rest is paid. The notice says first what was paid. `orders:partial-deliveries` lists these orders and what was paid on them, and writes nothing.
- **One refund for one count.** Receiving the parcel confirms the same count again and no longer asks for a second refund (D67).
- **In bulk** such an order is refused, with the reason: what was kept is counted item by item.
- D65's "recorded without kept quantities" keeps its meaning for the delivery and return charges only. The order page no longer saves a partial delivery without them.
- **Its payment reads as any delivered order's** (found by the Project Owner, 2026-12-28): the order stays partly delivered for good, and so its cash on delivery read "Awaiting payment" for ever. Once staff recorded that the customer kept something, it is paid: on the customer's invoice and store page at once, on Banij's own screens and lists when the Partner's profit on it is settled. The invoice lists the whole order, so it says how much was paid. While nobody has counted, it is not "Paid". When staff recorded that the customer kept nothing, it reads **"No payment due"** (`nothing_to_pay`) on every screen, list, filter and invoice, and the invoice asks for nothing: the parcel came back whole, so nothing is left to pay (Project Owner, 2026-12-28). A corrected count changes the words with it. No money moves. `orders:payment` says, for the orders named, what their payment reads as and what holds the Partner's profit; it writes nothing.

## D75 — Refunds have a screen: decided, then given back (2026-12-16) — **amends D17, D56 and D67**

**Project Owner:** "yes build the refund approval screen next". A refund opened by a partial delivery, a failed delivery or a change to a paid order could be approved nowhere. The customer was not refunded, and the Partner's profit on what was kept waited for ever. A return's refund could be approved on its case, but then sent from nowhere.

- **Partner Finance → Refunds** lists every refund asked for, with what it is for, the order, the payment and the customer. Staff with `payment.view` read it. Those who may are told when a new one waits, and the order and its return case lead to it.
- **Two steps.** Approving (`payment.approve`) or rejecting with a reason (`payment.reject`) moves no money. An approval can be taken back until the money is sent, or after the gateway turned it down. Giving it back needs `payment.reverse_transaction`, a fresh password and two-factor, as before.
- **What a customer paid for an order is not judged by the rule on fees (D17).** That rule says by default that nothing may be refunded, so it refused every one of these. Such a refund is owed because of what happened to the order. Approving checks that the money arrived at Banij and that this much of it is left. Fees and top-ups follow D17 as before.
- **Sent by whoever took the money**, where they take refund instructions: today SSLCommerz, and the wallet for what was paid from it.
- **By hand where they do not** (EPS today), or where the gateway turned it down: staff give the money back themselves, then record how, with the transaction number if there is one. One transaction number belongs to one refund. From then on it counts exactly as one the gateway confirmed.
- **Never twice.** While a gateway has a refund, it can be neither sent again nor recorded by hand. One it turned down and then took is followed up like any other. An answer that refuses the request outright counts as turned down, so it can be given back another way; no answer at all does not. A wallet is credited once for one refund, whatever stopped half way.
- **A cancelled paid order opens its refund** (since D146, one whose money arrived after it was cancelled does too). Until now a storefront customer was told their payment would be refunded and nothing was opened. The order is Refunded once all of it is back. `refunds:missing` lists the orders cancelled before this; it opens a request only for those named, and moves no money. One refused by mistake can be asked for again from its own page.
- **An undelivered order paid in several payments** (D71) follows all its refunds, and ends only with the last. While one the gateway turned down can still be paid, the order can be neither sent again nor refunded again. Its parcel can still be received after the refund.
- **A paid order made smaller** (D38): once the difference is given back or refused, the Partner's profit on the rest is paid. If part of the order comes back while nobody has decided that difference, the two are asked for as one.
- Who sent or recorded it is kept on the refund, beside who approved it.
- **A paid wholesale order with nothing left to give back** can be cancelled by staff too (2026-12-16): one whose payment came to nothing, as before D34, ends Cancelled; one whose money has all gone back ends Refunded. Its stock goes back on sale and no money moves. While a refund of it is not finished it is refused, as before.
- **A purchase from before the Partner's stock kept lots** (before 2026-11-25) can be cancelled while its units are provably unused (found 2026-12-17). Nothing recorded which sales took its units, so it always counted as used, even with all of them on the shelf. Now it counts the units from that time that are still on the shelf, less those every other purchase of that time gave: what is left is certainly its own. They are taken back from that old stock only, never from a later purchase. Where that cannot be shown it is still refused, and staff are told so instead of being told that customers have them.

## D76 — Nobody is moved to a dashboard without a word, and no page is just ignored (2026-12-17) — **amends D23**

Reported as "sometimes a page is ignored and I land on the dashboard". It was four faults.

- **Settings → Appearance opens for everybody**, like Profile and Security. It was not among the pages that open without a trading business, so it sent all of Banij's staff to the admin dashboard, and a Partner still signing up back to their steps.
- **Staff who open a Partner's page are told so and stay where they are** (the "Wrong account" pop-up), instead of being moved to the admin dashboard. It happens when the same browser signed in as somebody else in another tab. Only the dashboard's own address still means "home". Signing in never ends on such a page either.
- **A link works again as soon as the connection does.** A page is fetched as soon as the pointer is over its link. When that failed, the link stayed dead until a refresh, under an endless skeleton. A link only passed over now says nothing; one that was pressed says "No connection".
- **"Try again" opens the page that was asked for**, not the one still showing. A page whose scripts did not arrive, until now a white screen, is asked for once more by itself, and then says so with a button.

`NobodyIsMovedWithoutAWordTest` opens every page as every kind of person and fails when one of them is moved without being told why. A new page is in it by itself. `page-loads.test.ts` covers the connection.

## D77 — First the parcel, then the order (2026-12-17) — **amends D34, D36 and D56**

An order whose parcel is booked with a courier could not be cancelled by staff, even after the courier had cancelled the parcel: the booking was written down when it was made and never ended. Every order in Processing is booked, so no wholesale order could be cancelled from there. The other way round, a storefront order could be cancelled while the courier still had its parcel, which could then be delivered and its cash collected.

- **Nothing is cancelled while a courier has the parcel.** Wholesale or storefront, paid online, from the wallet or cash on delivery, in Confirmed, Processing, Packed or On hold.
- **Staff cancel it, the parcel first.** No courier Banij books with takes a cancellation through its API, so staff cancel the parcel in the courier's own panel. When they cancel the order, Banij asks the courier (Steadfast can be asked); otherwise they tick that they cancelled it there, and the parcel keeps who said so. Both end together or neither does.
- **A parcel the courier has collected or delivered is never undone by anybody's word.** It goes through returns.
- **The business, the Partner and the customer cannot cancel once the parcel is booked**, also while the order is still Confirmed. They are sent to support.
- **Units go back once.** The courier's cancellation opens a return in Returns. Cancelling the order closes it and puts the units back on sale, unless staff say the courier still has the goods: then they go back when the parcel is received. A parcel already received puts nothing back again. For an order cancelled before this, whose units went back while its parcel stayed waiting in Returns, receiving that parcel adds nothing: it is closed, and staff are told to correct the count if a unit is damaged or missing. No return is opened for units a cancellation already put back. A failed delivery goes out again only by being sent again (D56), never by moving its delivery status by hand, straight or by way of On hold, which skipped the attempt, its charge and its stock; Send again works from On hold too (2026-12-18). Once its parcel was counted back in, nothing else puts it on the road, "delivered after all" included. An order sent again after its parcel was counted back in takes the whole parcel out of stock again (Banij's or a Vendor's), and is refused when the stock no longer has it; a parcel of the Partner's own units is not sent again, the Partner orders them again.
- **"Undo cancellation" is not offered for such an order**: no other parcel can be booked for it.
- When the courier cancels a parcel, the order's page says that the order itself is not cancelled yet.

**Files (amends D73).** Uploads stay on Cloudflare R2 and nowhere else. The originals of files moved there used to stay on the server. Every hour, and at each deploy, Banij now moves what is still on the server and removes a copy once R2 is proved to hold the same bytes. Settings → Storage counts where every kind of file is.

**Menus (amends D76).** A menu that is the same on the next page (Settings, a website's own menu, Invoices and Receipts, the vendor tabs) is never covered while it loads, and the entry that was pressed lights at once. Mark a new one `data-stays="…"` (`lib/skeleton/what-stays.ts`).

## D78 — A verification nobody has begun follows the batch as it is set now (2026-12-17) — **amends D30**

The Project Owner found the verification page did not follow the KYC batches as they had set them: a Partner's form kept the batch version it was first opened with, so a change published afterwards, or another batch made the default, never reached anyone who had only looked at the form.

- **A round nobody has begun** (no file, no typed value, no choice) follows the batch each time it is opened: the default batch that applies to the Partner or Vendor now, else the batch it has, at its newest published version. It applies to the first pass only; a re-verification keeps the batch staff chose for it. A round that has begun, or been sent, keeps its version as before (D30).
- **Unpublished edits reach nobody.** Staff publish a batch for a change to be seen.
- **Optional options are named.** In a group where every option is asked for, an option marked optional says so, and the group asks for the required ones only.
- **Deleting a batch.** A batch nothing was ever built on, published or asked with is deleted for good. Any other is archived: it leaves the list and is given to no one again, and the rounds asked with it keep it in their history. The default batch is not deleted; another is made the default first.
- **Width.** The verification form sits in a centred column (at most 64rem) with its progress panel beside it, for Partners, Vendors, staff filling it in for someone, and the preview.

## D79 — A Partner's sales are what their customers bought (2026-12-18)

The Project Owner asked for the dashboards' period selection to be redone. On the way it was found that a Partner's "Sales" counted the stock the Partner bought from Banij: on one account ৳346,810 was shown where its customers had bought ৳61,880, the other ৳284,930 being six wholesale purchases. The Project Owner confirmed they are not sales.

- **A Partner's sales, orders, sales trend, stages and best sellers leave out their own wholesale purchases**, on the web dashboard and in the mobile app alike. Every other placed order counts: from their websites and connected stores, entered by hand or by staff, or sent through the API (an exchange's replacement never counted). The latest orders list still shows a purchase, as the order it is.
- **The dashboards keep their design** (the Project Owner: "the rest of it was good"). A full redesign of the three dashboards was merged as #164 and taken back before it was deployed. Only the period selection changed: it is part of the page instead of a box of its own, with the periods in the soft strip the orders lists use, the partner and website pickers beside them, and one quiet line saying what the figures cover.
- **A menu and its first page never share a name.** Partner: Products → Browse Products (named All Products until D80), as Orders → All Orders. Staff: Support Tickets → All Tickets.
- **The balance is shown when asked.** Partner and Vendor headers carry a "Check balance" pill. Pressed, it fetches the usable balance (never cached) and shows it for 8 seconds, with a Details link to the wallet. Its steps are unhurried: the skeleton shows at least 0.6 s (no longer, since D143), the pill opens in 0.45 s, the amount fades in over 0.4 s, and it fades out in 0.35 s. The Partner dashboard shows no wallet balance of its own. It shows only where the header has room for its words (1280 px and wider): not on phones or tablets (owner: on a small device "no need"). A press anywhere else closes it.
- **One period picker** on all three dashboards (the owner's reference): a button saying the period opens the quick periods (Today, Yesterday, Last 7, 30, 90 and 365 days, This month, Last month, This year, All time) beside a two-month calendar for any range up to today, with Cancel and Apply; Refresh beside it. A chosen partner or website is cleared by its own ×; there is no Reset beside them (owner: "cross is enough"). What a period is compared with shows when the button is pointed at. The server works out each quick period's days; the browser only draws them.
- **Each figure once.** No separate row of today's figures beside the period's: today is "Today" in the period picker (owner: "one data showing multiple times").
- **The Partner overview** has four cards: sales, orders, profit awaiting payment (the 24-hour hold, D40) and, last, profit credited; under them four more in the same cards (delivered sales, average order, average profit per order: profit credited in the period over the orders it was credited for; and withdrawals paid in the period). A figure with nothing behind it reads ৳0.00, never "Not available". Live websites are not shown. Sections are a title with their controls beside it, with no line of small print under them (2026-12-18: "so many mini texts").
- **A Vendor's sales** (below the snapshot): sales, orders, delivered and earnings after COD fees, from their claims, cancelled ones left out, over the period they choose.
- **Every dashboard opens with the Admin's greeting card**: "Good morning / afternoon / evening" and the first name (a Vendor's contact person), one line under it, and on a Partner's the standing beside it.

## D80 — Approving, rejecting and sending back never wait on typing (2026-12-18) — **amends D30 and D39**

The Project Owner asked that, as elsewhere on the site, staff approving, rejecting or sending something back are not stopped for want of a written reason or message: a default is filled in.

- **Reasons.** On a KYC decision (Partner or Vendor), an activation sent back for corrections and an application sent back for correction, a reason left empty is recorded as "No reason given.", as on every other non-security action. An application sent back for correction no longer demands one (it did under D39). Suspending, and the other security actions in `config/reasons.php`, still demand a reason.
- **What the applicant reads.** Left empty, the message is a default, in the reviewer's language: a KYC item sent back, a KYC round sent back or rejected, an application sent back, and a Vendor listing sent back each have their own. On a batch round sent back, the items rejected and their notes stay the message (D30). The box shows the default as grey text, so staff see what will be sent.
- **A KYC item sent back** offers ready-made instructions (blurred photo, document cut off, wrong document, expired, details not matching) or "Other" to write one; nothing chosen sends the default.
- **Refunds and stock-hold overrides** keep their written reason: they move money or stock by hand.
- **The verification form is plainer.** A document choice shows its name only; the line counting what was provided under a choice, the "choose one" instruction and the line under the issuing country are gone. The step's own status says where it stands.
- **Partner menu.** Products → Browse Products, beside My Products and My Damages; the page carries the same name.

## D81 — The verification history says what was verified; a file needs no paragraph (2026-12-18) — **amends D30**

The Project Owner asked that the verification history show which verification was done, and that the long instructions under each upload on the KYC form go.

- **History, one entry per verification.** A round shows a card for each verification it holds, never one card called "Verification": **Identity Verification** and, for each other group, its own name (e.g. **Business Verification**). Each card names the document given ("National ID", "Trade Licence · TIN"), the dates, and where it stands: Verified once the round is approved, Accepted or Sent back after review, Under review while with the team, Still needed when not given. An older round without groups is one Identity Verification naming the documents it holds; one approved with nothing on file says "Verified by our team." The requirement set's own name is still never shown to an applicant.
- **The identity step is always "Identity Verification" to the applicant.** The group a document is chosen in (the first "any one" group) is called that on the form, in the review screens and in the history, whatever the builder named it ("Personal Information Verification" on live). The builder still shows the name typed there.
- **No instructions under a file.** A file's label and its upload box say what it is, so the instructions written for a file are not shown on the form, for every requirement set and for rounds already begun. A typed answer keeps its hint, which says what to type, and an option keeps its own line. The builder offers instruction boxes for typed answers only; what was written for files stays stored, unshown.

## D82 — The selfie is part of identity verification; the camera and the gallery as two buttons (2026-12-18)

The Project Owner asked that the live selfie sit in the middle of its step on a computer, that the camera and the upload be two buttons, and that the verification pages match the rest of Banij.

- **Selfie.** The camera, its frame and its buttons are centred, on a computer as on a phone. Before the camera opens, the step shows one box, as a document's upload box looks, with **Open camera** and, where the batch allows a photo instead, **Upload from gallery** side by side. The line "If your camera is not available, you may upload a photo instead" is gone. When the camera is refused, **Try the camera again** stands beside **Upload from gallery** (where allowed). Whether a photo may replace the camera is still the batch's setting.
- **One look.** The tick boxes on the form (a declaration, the confirmation before submitting) are Banij's own tick box; the history's cards have the surface, padding and heading of every other card; the privacy line keeps its lock with its words on a phone.
- **The selfie is part of identity verification, not a step of its own** (Project Owner). On the form it is the last part of the Identity Verification step, under the document; that step reads Complete only once a required selfie is in too, and is sent back when the selfie is. Staff review it inside Identity Verification, and its lines read "Identity Verification — Live selfie". The history's Identity Verification names it ("Passport · Live selfie") and counts it. A batch with no "any one" group keeps the selfie as a step apart.
- **No extra lines in an "every option" step.** The instruction, the progress bar and the "0 of 1 provided" counts are gone; the step's pill says how far it is and each option says Complete when done. An "at least N" step keeps its instruction, which is what says how many to choose.
- **A saved document on a phone.** Its name sits beside its mark and Preview, Replace and Remove take a row of their own, the full width; a saved selfie is laid out the same way. On a phone the selfie's two buttons are full width and equal.- **The privacy line is a slim notice.** At the foot of the verification form, the privacy sentence is one thin line in Banij's colour — the compact notice, a shield on its tile, no title — rather than grey text with a green lock (Project Owner: "thin and on one line, Banij colour").

## D83 — A partner website stays connected, and puts itself right (2026-12-18) — **amends §16.4, §41 and P5-28**

The Project Owner found partner websites' connections failing over time and staying failed. Six causes: health was judged from webhooks alone, so one slow answer read as degraded and a quiet store as failing for good; a delivery whose queued job was lost waited forever, and every later change to the same product was merged into it; a worker killed mid-delivery held its lock for good; a delivery given up on waited for a person; nothing ever sent a store everything again; and the daily pass took a website offline when the domain or hosting date on record ran out (12 months from connecting unless staff changed it), whether or not the shop was really unreachable.

- **An ended domain or hosting date never takes a website offline.** It stays connected and serving, is flagged as waiting on its renewal until staff enter the new date, and staff who look after websites are told on its last day and once when it ends (the partner is still reminded at 30, 14, 7 and 1 days). The partner is told as before. A website already taken offline this way is switched back on through `websites:connections --apply`, after its dry run is read and approved; its products, prices and settings are not touched.
- **A website held back because its account could not trade comes back at once** (within five minutes) when it can trade again. The 7-day grace and the switch-off after it are unchanged.
- **Health is judged from both directions.** A store that calls the API is connected. Degraded only while something sent since the last update that landed has not landed for half an hour; failing only when, in addition, nothing has been heard from the store for six hours. Staff are told only of a major problem (Project Owner, 2026-12-18, after the first live day): a website that has received nothing and been silent for a whole day after every repair; a store that runs but is slow to take updates is shown on the Websites page and never sent. The same website and reason at most once a week, recorded in the database so a deploy (which clears the cache) never sends it again.
- **What did not arrive is put right without a person.** Every five minutes: a lost first delivery is queued again; a store missing catalogue updates is sent one refresh (it re-reads its catalogue, stock and site), at most hourly, and that refresh resolves those failures when it lands; a given-up order, payment or delivery update is sent again once the store is heard from, at most three times; a delivery waiting hours for its next attempt is tried at once when the store calls. Every day every store is sent a refresh, so nothing a lost delivery left behind lasts more than a day.
- `websites:connections` (workflow `websites-connections`) reads how every website's connection stands and changes nothing.

## D84 — A partner's products outlive the website they were on (2026-12-18) — **amends §8.1**

A partner closed a website and opened another. The new one started empty, and the 195 products still published on the closed one went on counting towards the publishing limit, so nothing could be published on the new one either.

- **A closed website's products no longer count towards the publishing limit.** The screens, the mobile app and the publish step count the same way. The closed website's rows are kept as they were, for their orders and history.
- **A website that takes a closed one's place gets what the closed one had on sale**, through the same steps a partner takes, at the partner's own price, published where it may be. A website takes the place of the account's last one to close before it was opened that ever had something on sale, when no other was opened in between; the package slot it sits in says nothing about it.
- **Nothing goes on sale at a price the partner never set.** Where the partner sets prices, a product goes on sale at their own; one whose price Banij no longer allows, or that may not be published now (no stock left, the limit reached), is left chosen but not on sale, for the partner to finish. Where Banij sets the price, it sells at Banij's. One Banij no longer offers, or the account may no longer sell, is not added. What came across and what did not, with the reason, is in the activity log.
- **A product any shop since has had is left alone**, one the partner deleted there included: they have decided about it since. Nothing is changed or removed on either website.
- For partners this already happened to, `websites:stranded-products` (workflow `websites-stranded-products`) lists each closed website with products left on sale, the website the partner runs in its place now, and how many of them it has never had. It changes nothing. `--apply --closed=…` (workflow `websites-stranded-products-apply`) puts back those of the closed websites named, after the list is read and approved; where time cannot tell which website is in its place, staff name it with `--to`.

## D85 — A store keeps receiving updates, whatever changes around it (2026-12-18) — **amends D83, contract §7**

The owner's websites worked at first, then after one or two weeks their webhooks started failing. An investigation of Banij and of the storefront (version 1.4.8) found why. A store holds its webhook secret only as a value pasted into its settings, and a website receives no updates until it goes live, while one API call already showed it healthy: a missing or wrong secret stayed hidden for the first week or two, then every update was refused. Changing the secret broke a working store at once, because Banij never signed with the previous one. And since 1.3.1 a store reads an order back from Banij inside the order's update, within Banij's ten seconds; when that read is slow or refused the update is answered "try again" until it is given up.

Owner decisions (2026-12-18): a store fetches its webhook secret from Banij over its own signed connection; Banij moves a store's webhook address by itself, only to an address of that same website and only after a signed test there is acknowledged; a new storefront version is released to one store first, then to all; and this ships together with everything on main.

- **Secrets.** A store fetches the secret with its full credential (`orders:read`; contract §7.2a). Banij sends an update the store refuses for its signature again at once signed with the previous secret, while that one still works (its grace, or for as long as the store takes only it), and keeps using the one the store takes until it takes the current one. Rotating starts over; staff can retire the previous secret at once when it leaked.
- **Order updates never wait on Banij** (storefront 1.5.0): the store applies them from what the update says and reads the order later.
- **Addresses.** Where a store answers that it moved, or is gone and the website's own address changed, the webhook follows (as above), off the scheduler. A working webhook is never moved. Where the store moved is kept.
- **An address typed by hand** (2026-12-18, after the first live check: 22 stores had been sent their updates at the shop's home page since they opened). A domain given on its own is completed with `/webhooks/banij-api`. A store that answers "not here" at a bare domain, its home page or a misspelt path is tried at `/webhooks/banij-api` on its own address, and moved there only once a signed test is acknowledged.
- **"Action required" clears by itself** (Project Owner, 2026-12-18). A store flagged as needing a person is sent a signed test by the recovery pass once an hour, and at once when it reports a new storefront version; when it takes it, the flag clears and the updates that waited go out. A failed test shows the store's own reason (storefront 1.5.0: `signature_mismatch`, `no_secret`, `stale_timestamp`).
- **What is wrong is named at once.** A secret that does not match, a store that moved or is gone, hosting that blocks Banij, an address that is not public, a failing certificate, or a store that cannot read its orders: shown as Action required with what the store answered, not after a day of retries. A host's own limits and a moment's outage are not. News about orders and about the catalogue are judged apart. Switching a webhook off, setting its address, rotating or a passed test clears what was named.
- **Durability.** Delivery locks have a new name, so those left without an expiry before are never consulted; a last attempt cut short is made again; a change merged into a waiting update sends it again; a name lookup that fails for a moment uses the last answer of the last ten minutes, A and AAAA apart; switching a webhook off closes what was waiting; store webhooks have workers of their own (four by default).
- **Staff** can send a signed test from a website's Connection page, and `websites:connections --why` (workflow `websites-connections`) prints, website by website, what its store answered and what its own calls were refused for, changing nothing.

## D86 — Every storefront loss is owed by the Partner, without a person (2026-12-18) — **amends D72**

**Instructed by the Project Owner** on order ORD-261213-HYX8GQ3D, sold at ৳990 against a ৳1,100 wholesale price and left at "Needs review" with nothing staff could do: "The logic is simple. If customer sells their product on a loss, if Banij owe any money, then it will be in pending. When customer have a balance in their wallet, that will be deducted." There is no approver.

- **Every loss is owed**, charged as D72 charges one: 24 hours after delivery, from the wallet as far as it carries, the rest owed and taken as money arrives. That now includes a loss from the fees alone, a loss worked out on a price, discount or cost staff typed in, and a sale delivered before D72 was released (`orders.wholesale_shortfall_from` is kept as a record and limits nothing).
- **Judged when its 24 hours ended**, as before. A sale whose price at that moment was never kept (delivered before D72) is judged on the wholesale price its profit was last worked out on, else the one frozen on its line when it was placed. The report run shows every amount before anything is charged.
- **Still with a person**, because they are not a sale at a loss: a loss only a wholesale price raised after the 24 hours made, a parcel partly kept while nobody has recorded how many units were (D74), and an order an earlier per-line settlement already credited.
- **The ones already waiting** are charged by `storefront-profit:charge-losses --apply` (a dry-run report without `--apply`), run on the live server through the `storefront-profit-charge-losses` workflows.

## D87 — Notifications for partners and for vendors, written, scheduled and archived (2026-12-18)

The Project Owner asked that Admin → Partner updates become **Notifications**, with **Partner Notifications** and **Vendor Notifications** under it, where admins create, edit, publish and manage announcements, important notices and general notifications for each side on its own.

- **Two lists, one design.** Each side has its own list (ten a page, drafts and scheduled ones first, search by subject or SMS text, filter by status and kind), its own form and its own details page. A notification belongs to the side it was written for: it is never shown, changed or sent through the other side's pages. The old Partner updates address leads to Partner Notifications.
- **Kind is a label only** (Project Owner: "same delivery, just a label"). An announcement, an important notice and a general notification all go by the channels chosen — email, SMS (verified Bangladeshi mobiles only) and the notification bell. The kind names the bell's line ("Important notice from Banij") and heads the email.
- **Who it goes to.** Partners: all, activated, still signing up, or picked by hand. Vendors: all active-or-applying, active (approved), still applying, or picked by hand. Rejected, suspended and closed vendors are never in "all".
- **Draft, schedule, publish** (Project Owner: "also allow scheduling"). A draft may be unfinished and changed at will. A scheduled one goes out by itself at its time, checked every minute; until then it can still be changed, moved back to a draft or published at once. Publishing needs the wording for every channel chosen, and asks first. Once it has gone out it cannot be changed.
- **Archive.** A sent notification can be archived: it leaves every bell it reached. Emails and SMS already sent stay sent. Only a draft or a scheduled one can be deleted.
- **What it reports.** The details page shows each channel's sent, skipped and failed counts, and lists who was not reached and why, ten a page.
- Partner updates sent before this keep their history as partner announcements. Reading needs `notification.view`; writing, publishing and archiving need `notification.create`.

## D88 — A website is its Banij Link and its status; domain and hosting are the partner's own (2026-12-19) — **amends §16.4 and §41**

**Decided by the Project Owner on 2026-12-19:** "we are not related to the domain hosting thing", "only the store keys, connections and website status", "blend everything into one", with these choices: staff move a website to Active, Inactive, Suspended or Maintenance only; Banij stops moving websites because of domain or hosting dates; the menu is two parts on both sides, named for the link to the Banij hub.

- **Two parts, both sides.** _Banij Link_: how the storefront is linked to the Banij hub. For staff this is one page with the connection's health, setting the store up, its keys and webhook, the store's address and domain verification, and what was sent. For a partner it is the link and the storefront version. _Store status_: the status, its history and (staff) deleting. The overview, _Website plan_ (domain, hosting, days left, charges) and the separate store-keys page are gone; their old addresses lead to the Banij Link (or, for those who may not manage it, the status).
- **Staff choose from four statuses:** Active, Inactive (the former _Temporarily disabled_), Suspended and Maintenance, as far as the status map allows from where the website stands. The server refuses any other move. Setup steps still happen by themselves (charges settled → In development); deleting keeps its own card. _Amended by the Project Owner on 2026-12-21_ ("when we set up a new website, there is no option for move to live"): staff may also take a website still in _Setup pending_ or _Deposit pending_ straight to Active. The move passes through _In development_ in its history, so the status map itself is unchanged and a partner's own maintenance switch still cannot do it; the partner is told once, that it is live; charges still due stay due, exactly as they were.
- **The partner sees the store, not the wiring** (_Project Owner, 2026-12-21_: "the technical thing, everything, API, synchronization A to Z, everything will be on our [admin] panel. In the partner panel, which they need is minimal"). The partner's website menu has _Store status_ only: whether the store is live, whether it is linked to Banij in one word (_Connected_, _Being set up_, _Banij is checking_), its storefront version (with the update when there is one), maintenance on or off, and the history. Keys, the webhook, syncing, failed and sent updates and the store's calls are on the staff Banij Link alone; the partner's old Banij Link address leads to Store status. Staff change a status from tiles, each asking for the reason in a small window, and delete from a button that does the same.
- **No domain or hosting clock.** The daily sweep no longer looks at domain or hosting dates, sends no renewal reminders and never moves a website to _Domain renewal pending_ or _Hosting renewal pending_; a website still in either is let go live again on its next sweep. Package expiry and the wallet balance keep working as before. The records themselves are kept.
- **No banner** (owner, 2026-12-19): the slider replaces it; the storefront API sends `branding.banner_url` and `banner_link_url` as `null` (keys kept in v1).

## D89 — A warehouse's code can be edited (2026-12-21) — **amends P3-22**

**Decided by the Project Owner on 2026-12-21:** "Let me Edit the existing Warehouse Code".

- **Editable in the warehouse's Edit window**, by whoever may edit warehouses (`inventory.edit`). The same rules as a new code apply: upper-case letters, digits and dashes, at most 20 characters, unique among warehouses. A blank or taken code is refused; left out of a request, the code keeps its value.
- **Audited.** The change is recorded in `inventory.warehouse_updated` with the code before and after.
- **What already printed keeps the old code.** A shipment label holds the code it printed in its own column, and audit records keep theirs. Every screen that shows a warehouse reads its current code; nothing looks a warehouse up by its code.
- **The database lets the code change.** Its locked-columns trigger now guards only `public_id`.

## D90 — Partners have a Content Library of their own (2026-12-21)

**Decided by the Project Owner on 2026-12-21:** "Content library is a separate sidebar option", where a partner sees the product contents, searches by product name or BPC, sees the latest releases, and opens a product to see its recent releases.

- **Its own sidebar item**, for an account whose package lets it use products. The list has one card per product with content, the most recently released first; a product opens on everything released for it, newest first.
- **Both kinds of content are one list:** Content Library items released to the product and updates published on the product itself. Both still show on the product's own page.
- **Only products the account may use**, by the same rule as Browse Products; any other product is a 404. Partners read only; staff write content in the admin panel.
- **The mobile app has it too** (owner, 2026-12-21: "add the content library to the mobile app too"): `GET /api/mobile/v1/content-library` and `/content-library/{product}`, from the same query as the web.

## D91 — Confirming who you are never loses what you were doing (2026-12-21) — **amends D49 and D51**

**Instructed by the Project Owner on 2026-12-21:** after a successful password or passkey check, resume and complete the requested action "instead of redirecting to the default page or resetting the current state"; and for software updates, "remove the additional authentication code requirement".

- **On the confirmation page people know, in all three panels** (owner, the same day: not a pop-up, "like a page where we can put the password or passkey"). It is drawn over the page they were on, which is kept underneath. Once confirmed, the very same request is sent again and finishes; nothing typed, chosen or scrolled to is lost. _Go back_, or the browser's Back, sends nothing and returns to the page as it was. The first try never reaches the action, so nothing happens twice.
- **One place.** Every route that asks for a password does it this way without saying so, and so will a new one. The screens that used to hide a button behind "Confirm your password" (refunds, payments, referral commissions, storefront profits, vendor payables, both kinds of withdrawal, staff, the order editor) show the button itself.
- **What is protected has not changed.** The same actions ask, for as long as before: a confirmation counts for three hours, five minutes for approving a change to a Super Admin, and a Vendor's is their own.
- **A page opened directly in the browser** still gets the confirmation page, and then that page.
- **Store updates need no two-step code.** Pushing, releasing, carrying on, going back and trying again need a Super Admin whose password or passkey is confirmed; holding back and ending still need neither. Each says what will happen first.
- **Signed out meanwhile:** signing in again returns to the page the person was on, not to the dashboard. The action itself is not repeated for them, since somebody else may be the one signing in.

## D92 — The Content Library is organised by product, and names its content itself (2026-12-21) — **amends D66 and D90**

**Instructed by the Project Owner on 2026-12-21**, and settled the same day after seeing two versions: "the title will be the product title … why I need to upload the title?", everything as in their document, and "the text, image, video or link … in the previous UI, just it, nothing more."

- **One row for each product.** Content is put out in releases, and every release of a product adds to the same row. Products are chosen in the side panel staff know ("Product selection make like previous UI"), one or several: each gets a release and numbers of its own, of the same files.
- **It is released, not uploaded** (owner, 2026-12-21): the button is "Release content" everywhere and what is out is "Published" and what was taken back is "Unpublished". Only what is not published can be deleted: staff unpublish it first, and the server refuses otherwise. From the top of the library it is for any products; from a product it is for that one, which cannot be removed there. A block with something in it is asked about before it goes.
- **Most videos are links** (owner, 2026-12-21), so few are kept in R2: a video block starts on the link, a file is one press away. A link to a video is a Product Video or a Promotional Video with a number, in Videos, not an External Link.
- **A title and a description may be given** to a photo, a video or a link, by one button, "Add title and description"; neither is ever asked for. They are for posting on social media. The description has the product description's editor (headings, lists, tables, alignment) and is cleaned the same way; Partners see it laid out in the preview and copy it, plain for a social network and laid out for a document.
- **Whatever a camera or a phone makes is taken**, up to 5 GB a file (R2 copies no larger in one go): JPG, PNG, WebP, GIF, AVIF, HEIC, BMP, TIFF; MP4, MOV, M4V, WebM, MKV, AVI, WMV, 3GP, MPEG, OGV. One a browser cannot show is still downloaded as it was sent. SVG stays out: it can carry script.
- **A product opens on a page of its own** ("not in a drop down menu … like in the releases"), for staff and partners alike: Release 01, 02, 03, counted for the product, the newest first, each with its items in the order of their numbers. Staff publish, take down and delete a release there; a partner can save one release as a ZIP. The catalogue's product page has nothing of the library on it, and the library has no way to the catalogue's product page (owner, 2026-12-21).
- **After a release** staff are on the product's page at once, the new release lit for a moment; no page in between (owner, 2026-12-22). Several products lead to the list.
- **Numbers count what is there** (owner, 2026-12-22; before, a number was never given again): the first is 01, then 02, 03, for releases and for each type of content. When something is deleted those after it move up, and the next one goes on from the last. What is only unpublished keeps its place.
- **No content title.** The product's own is used, as it is today, everywhere and in every download.
- **Content is added in the blocks staff know:** Text, Image, Video and Link, with Write and Preview. Several pictures or videos chosen in one block become a block each, all of the type that block was given. A bulk upload list was tried and not wanted.
- **Names and numbers are Banij's own:** the type and a serial, counted for each product and type ("Product Video 05"). A number is given when the item is published.
- **Published now, later, or saved as a draft.** Drafts and scheduled releases are never shown to a partner. Partners allowed to use the product get one bell notification for what was published together, however many products it was for, never an email, and staff can leave it out.
- **Originals are kept as sent.** Pictures here are no longer made smaller (D66 still holds everywhere else), because partners print and post them. Files go straight to R2 (D73), large ones in parts.
- **Partners** see small pictures in lists and an original only when they open or save it. Everything, one type or a selection comes as a ZIP, prepared in the background and kept for a day.
- **Earlier content** was copied with its titles, dates and order; the earlier tables are kept as they were. Nobody was notified of it and none of it counts as new.

## D93 — A store whose hosting Banij cannot connect to is named, with a message for its host (2026-12-21) — **amends D85**

**Approved by the Project Owner on 2026-12-21**, after four shops shown as timing out turned out to be running, on hosting that Banij and the shop could not reach each other through.

- **On the staff Banij Link only.** A notice says that no connection to the store's hosting opens, since when, and whether the store still calls Banij. A partner's Store status is unchanged (D88), and nobody is sent anything.
- **Only on evidence.** Every attempt at the present webhook address since the last one that got further failed to connect, over at least an hour, and another store has taken an update since, so it is not Banij's own network. A store that answered with an error, or slowly, was reached and is not named here.
- **A message to copy**, in the staff member's language, for the partner to send to their host: what Banij sees and what to check, both ways when the store is silent too. It offers the address of Banij's server on request and never states it.
- **Withdrawn by the Project Owner on 2026-12-22:** "remove that notification ... we do not need this, it's like a hassle for us". Banij Link no longer names the hosting or offers a message for the host; it gives the connection's own one-line reason, as it did before.

## D94 — Maintenance is Banij's to switch, never the partner's (2026-12-21) — **amends §16.4, P5-15 and D88**

**Instructed by the Project Owner on 2026-12-21:** "make the maintenance on of option remove from the partner side it will be totally managed by the admin".

- **No switch on the partner's side.** The Maintenance mode card is gone from the status page and its web address no longer exists. The mobile app's request is refused with a message until the app drops its own switch.
- **Staff switch it** where they change the website's status, and write there what customers read while the shop is closed. That message is cleared when the shop leaves maintenance.
- **The partner is still told where the store stands:** its status card says _Maintenance_, and a notice shows what customers see.
- **The four status cards are the slim ones** staff see on _Banij Link_. The "Update available" line is left out: the update card below them says it.
- **The page is called _Website status_** (owner, the same day; it was _Store status_), on both sides.
- **No history on the partner's page** (owner, the same day: "remove the history"). Every move is still recorded, and staff read it with its reasons.
- **Updates stay in the partner's panel** (owner, the same day). The update card is always there for a linked store: _Update now_ when a version is waiting, and the switch for automatic updates.

## D95 — For staff, a website's status is on its Banij Link (2026-12-21) — **amends D88**

**Instructed by the Project Owner on 2026-12-21:** "make the website status into the Banij link", the status change "more smaller, just an option in the Banij link", "and maintain the consistency ui".

- **One page.** The staff menu has _Banij Link_ only; the old status address leads there. A button in its header names the status and opens the moves allowed from it — Make active (or Go live), Make inactive, Maintenance, Suspend — and Delete. Each still asks for a reason first. The rules for who may move what have not changed.
- **The history is a tab** of the Activity card, with who moved it and why.
- **Staff who may only look** cannot open the Banij Link, so they keep a page with the status and its history, with nothing to change.
- **The four cards look exactly like the partner's** (owner, the same day): the same thin card, with labels short enough for one line. Always four in one line on a computer ("there will be 4 in one line"): they tighten as the room shrinks, and only a phone has them two by two.
- **No Orders button on the Banij Link** (owner, the same day). The order list keeps its website filter.
- **Staff add products from a panel** (owner, the same day: "make it Banij consistent UI for add product from admin panel"). _Add a product_ on a website's Products page opens the same right-hand panel used elsewhere in Banij. It lists products straight away, those not on the website yet first, and stays open after each one is added. What may be added has not changed.
- **The coupon form is redesigned** (owner, the same day), for partners and staff. It is laid out as New order and checkout are: the fields in two cards, _Discount_ and _Limits_, and a summary beside them with the on/off switch and the button. _Applies to_ is one list to pick from; products, categories and brands are then chosen in the right-hand panel and shown in rows. An empty limit says _No limit_ in its box, in place of the help lines. The rules are unchanged.

## D96 — One date and time box, everywhere (2026-12-21)

**Instructed by the Project Owner on 2026-12-21:** "make the date selection, date and time selection, make it consistent Banij UI for our entire Banij software".

- **Every date, and date and time, is picked in Banij's own calendar**: the one the dashboards' period picker already had. No screen uses the browser's box, which each browser draws its own way.
- **It opens under its box**, and at the bottom of the screen on a phone. A date closes it; with a time it stays open until _Done_.
- **Everything in it is Banij's** (owner, 2026-12-22): the month, the year, the hour and the minute are picked in the panel itself, never from the browser's or the phone's own list, and the panel keeps one size.
- **_Set to now_ is on the left, away from _Done_**, and is not offered where something ends: it would replace the chosen date and end it at once.
- **What is saved has not changed.** It sends the same values, and the same dates are allowed.
- **An end starts at 11:59 PM** when its day is picked before a time (a coupon, a promotion, a domain, a hosting plan); a coupon's or promotion's start at 12:00 AM.

## D97 — The database is copied every night to a bucket of its own (2026-12-22) — **amends the weekly backup of §35**

**Instructed by the Project Owner on 2026-12-22:** back up the database daily to R2, in "a different bucket for the backup", deleted from it "automatically after certain time". Uploaded files are left out: they are in R2 already.

- **Every night at 03:00**, and again each hour until 06:00 if it fails. The site stays up. "Back up now" on the page does the same within a minute.
- **A different bucket, enforced.** The bucket the uploaded files are in is refused. What is entered is tried first, by putting a file there and deleting it again.
- **Locked with a password the owner chooses**, with everyday tools, so a copy opens without Banij. The database is never on disk unlocked. The password is stored encrypted, because the nightly copy needs it, and never shown.
- **A copy counts only once it was read back in full** and is known to have arrived whole.
- **Deleted after 30 days**, or whatever from 7 to 365 is set on the page. The newest three always stay, so backups that stop working do not end with an empty bucket. Nothing in the bucket that is not one of these copies is ever deleted.
- **Told only when it matters:** one email and bell a day when the last day has no good copy, to the Super Admin and Backup Managers.
- **Restoring** is by hand, into an empty database, with `scripts/restore-database-backup.sh` ([operations guide](../docs/guide/operations.html)). There is no restore button.

## D98 — One product search that forgives how a word is written (2026-12-22) — **amends D31**

**Asked for by the Project Owner on 2026-12-22**, who chose a built-in list of words that staff can add to.

- **One search everywhere:** every shop, Browse Products, My Products, the mobile app, the order pickers, a website's products, the Content Library and staff's product list. A shop needs no update.
- **It finds a product by** its name, BPC, variations, brand, category and keywords, with the words in any order, in Bangla, in English or in Bangla typed in English letters. A misspelt word is matched by its sound and by a letter or two, only when nothing is written that way. The best matches come first unless another order is chosen.
- **It never shows more than the list it is in.** What a shop or partner may see is decided first; the search only narrows it.
- ~~**Search words**~~ — removed by D104 (2026-12-22): there is no list of words that mean the same.
- **Always in step.** A product changed by any screen, import or bulk edit is made again before the next search, and all of them each night. It runs on Banij's own database: no other service, and no search leaves Banij.

## D99 — Orders shoppers leave unfinished are kept for the shop to win back (2026-12-22)

**Asked for by the Project Owner on 2026-12-22**, who chose the SMS button with an optional automatic SMS, on for every shop, and 30 days.

- **What is kept.** Once a shopper types a mobile number at a shop's checkout, the storefront (1.6.0 and later) passes on what they typed: number, name, email, address and basket. The checkout says so in a line under the phone box. The value shown is Banij's own price for the goods.
- **Who sees it.** The partner, and those of their staff who may run that shop, under Orders → Unfinished orders, once the shopper has been gone for 30 minutes. They can call, open WhatsApp with the words ready, send an SMS, or open the order form filled in.
- **SMS** is charged to the shop's owner like its other SMS (D42), with a link that opens the basket again and shows no personal details. By the button: at most three for one shopper, ten minutes apart. By itself: off until the shop switches it on, once, about 30 minutes after the shopper left, between 9 am and 9 pm Bangladesh time, once a week for a number and at most 100 a day for a shop, because anybody can type any number.
- **When they order after all**, the one the shop followed up shows as ordered with its order. One who never left is deleted at once.
- **Kept for 30 days** after the shopper was last there, then deleted, whatever came of it. Who they are is not written in the API request log.
- **A partner can switch it off for a shop.** Nothing more is kept then, and the line under the phone box goes.

## D100 — The full-window error page: the error's number, large (2026-12-22)

**Instructed by the Project Owner on 2026-12-22:** the full-screen errors such as "You don't have access" get a new design that matches Banij. Of the drafts: a box "I don't like", then "no animation ... compact", then "no need to add logo, make the UI a different UI". Chosen from three designs: _Big number_.

- **The error's number, large but calm, in Banij's colour** (red for a fault on Banij's side; owner, the same day: "the 403 ... looks very big, make it a consistent smooth UI"), the same for every kind of error, each with its own number, title, words and buttons, then the title, what happened and what to do in one short paragraph, and the buttons: _Go to Dashboard_ and _Go back_; _Contact Support_ as a link.
- **Nothing else:** no logo, box, icon or animation, no "What you can do" heading, no "Error code" line, no © line. A reference is shown only for a fault on Banij's side, ready to copy.
- **The error pop-up stays as it was** ("our previous pop-up was good").
- **The maintenance page is drawn the same way** (owner, the same day: "make our maintenance page like this ... a good and understandable animation that is updating"): no logo or box, two gears turning as the only animation (no progress bar: owner, the same day), the message in the chosen language. Still for those who ask for less motion; it still loads nothing and refreshes itself every minute. At its foot, the sign-in pages' own two controls (owner, the same day: "like our login screen"): the language button and the appearance button, each opening its small menu, English or বাংলা and light, dark or system, with no separator lines (owner, the same day), and with the hover, focus, press and menus of Banij's own buttons and header controls, in light and dark,, which change the page itself and stay through its own refresh; it starts in the appearance chosen in Banij and the language the browser asks for.

## D101 — In Bangla, Banij is বণিজ (2026-12-22)

**Instructed by the Project Owner on 2026-12-22:** "বণিজ use this for bangla".

- **Every Bangla line names Banij বণিজ**, with Bangla endings: বণিজের, বণিজে, বণিজকে. Before, 169 lines wrote it in English letters beside 71 that already used বণিজ.
- **Left in English letters:** the company's legal trading name as typed in Settings (in a Bangla email it is বণিজ too, D157), "Powered by Banij" on printed courier labels, and Banij-Webhooks, the name a store's host sees in its logs.

## D102 — One business ID for every partner and vendor (2026-12-22) — **replaces the BJ and BJV numbers**

**Instructed by the Project Owner on 2026-12-22:** replace the existing Partner and Vendor IDs with one standardised business ID across the whole of Banij.

- **The ID.** A partner's is `BNJ-P-MMYY-000001`, a vendor's `BNJ-V-MMYY-000001`: MMYY is the month and year the account registered (Bangladesh time), then a serial for partners and one for vendors. The serial never starts again, not with a new month nor a new year, and none is given twice: closed accounts keep theirs, and one whose account was never saved is not handed out again.
- **Existing accounts** are numbered by their original registration date, oldest first, each kind from 000001. Only the ID changes: no account is recreated, no key, link, balance, order, login, connection, token or permission changes. It runs in one transaction while nobody can register, and is kept only if every check passes; it is dry-run first, after a backup, and run again it changes nothing already done.
- **One ID on screen.** The new ID is the only one shown: in the panels, profiles, lists, searches and the vendor app. The IDs used before are kept in a private list, never shown, and a staff search by one still finds its account. Records written before the change, such as audit entries and past reports, keep what they said.
- **New accounts** get the next serial in the month they register. The old numbering stays only until the existing accounts' IDs are replaced, so the two never run side by side.
- **Not random any more.** A serial shows how many partners or vendors have joined; the Project Owner chose that over the random numbers (`BJ` plus eleven digits, `BJV` plus eight) it replaces.

## D103 — Back to admin from a partner visit, and errors the browser does not keep (2026-12-22)

**Reported by the Project Owner on 2026-12-22:** after opening a partner's dashboard from Admin, the admin tab says "you don't have access", and _Go to Dashboard_ or _Go back_ "doesn't redirect to any page", sometimes showing the maintenance page.

- **Why.** The partner's dashboard opens in a new tab, but a browser has one sign-in, so every tab is the partner until the visit ends. Admin pages refused them as they would any partner; _Go to Dashboard_ led to the partner's dashboard, and _Go back_ used the browser's history, which stepped back into the same refusal or into a copy of the maintenance page it had kept from a deploy.
- **An admin page reached during a visit says so:** "You're viewing a partner's dashboard", naming the partner, with _Return to Admin_, which ends the visit and opens the page that was asked for, and _Partner's Dashboard_ beside it. In the pop-up and on the full page alike. It goes back only to an admin page on Banij; any other address ends the visit on the partner's account screen, as before.
- **_Go back_ on the error page** goes to the page it was opened from, when the browser says so and it is on Banij; opened directly, the page shows only its other button.
- **Error pages and the maintenance page are never kept by the browser**, so _Back_ or a reopened tab shows the page as it is now, not the maintenance page after the deploy.

## D104 — No Search Words list (2026-12-22) — **amends D98**

**Instructed by the Project Owner on 2026-12-22:** "Remove this completely from the Banij software, from the core. We don't need this."

- **Gone:** Admin → Catalogue → Search words, its menu item, its starting list of about 140 lines, and the table that kept them.
- **What the search still does (D98):** it finds a product by its name, BPC, variations, brand, category and keywords, with the words in any order, Bangla in English letters (`juta` for জুতা), different spellings of one sound, a letter or two wrong, and words joined or split (`powerbank`, `t shirt`, `750 ml`).
- **What it no longer does:** link different words for the same thing. `ghori` finds a watch only when the product's name or keywords say so.

## D105 — A role's page shows its permissions as text, changed in a panel (2026-12-22)

**Instructed by the Project Owner on 2026-12-22:** "redesign this with Banij consistent UI and more convenient to use" (Access → Roles → a role).

- **Four figures at the top:** the permissions it allows out of all of them, the areas it can use, the people with the role, and whether it needs two-factor sign-in.
- **What it may do is text, not boxes to tick:** each area is a card with its count and a tick against each permission. "Allowed" shows only what it has; "All" shows the rest with a dash. A search finds a permission or an area.
- **Changed in a panel:** "Edit permissions" opens it from the right, with the same search, "Select all", "Clear all", one tick for a whole area, and a reason; nothing changes until Save. A custom role's name and description have their own small window. Who may change what is as before: a custom role by those who manage roles, a fixed role only by a Super Admin, who may still reset it to the default.

## D106 — Identity documents ask for their number and dates; Submit always shown (2026-12-23)

**Asked for by the Project Owner on 2026-12-23**, with a picture of the verification page: "for National ID ... front part, back part, ... ID number and their date of birth; for passport ... passport ID, date of birth, and their passport issue and expiry date; also for the driving license", "the identity verification for partner and for vendor will be same", the submit button shown from the start and pressable once everything is provided, and the page in Banij's own look ("current one I don't like").

- **What each identity document asks**, for Partners and Vendors alike: National ID: front, back, NID number, date of birth. Passport: bio page, passport number, date of birth, issue date, expiry date. Driving Licence: front, back, licence number, date of birth, issue date, expiry date. Numbers are masked on screen; dates are not.
- **A typed answer can be a date.** Staff choose _Date_ as its kind in Verification requirements; the applicant picks it from Banij's own calendar (D96) and it is kept as a date. Something that is not a real date is refused. Whether a document has expired is for staff to judge during review (owner's choice): no date is refused for being in the past or the future.
- **Sets already in use** get the missing numbers and dates added by `kyc:identity-documents` (report first, then `--apply`, which publishes each set's next version). Nothing staff made is renamed or removed, and a set with other unpublished changes is left for staff. Applicants part-way through keep the version they started; the next round uses the new one.
- **Submit is always shown**, under the last section. It can be pressed once everything required is in; until then one line says which sections are still to finish.
- **Only what is required decides approval.** An optional item, an optional selfie included, never holds approval up.
- **The page:** the history is a button beside the title; numbers and dates sit side by side; a typed answer is kept when the box is left, with a tick, and no Save button.
- **Still to come, approved the same day:** when an optional document later becomes required, accounts already approved are asked for it and verified again. Sections sent and reviewed on their own: D110.

## D107 — A Super Admin manages the staff below them: details, password, delete (2026-12-22) — **amends the account lifecycle rule of 2026-12-06 for staff**

**Instructed by the Project Owner on 2026-12-22:** "let the superadmin delete the lower staffs, also change their password, change their account name, change their email, change their mobile number. So super admin can manage them easily, also delete them. Do that with Banij consistency."

- **Who:** only a Super Admin, and only for staff below them (Admins included). Never another Super Admin, whose login details are their own, and never themselves. Each change asks for the Super Admin's password on the full page first (D91), needs a reason, and is audited.
- **Name, email and mobile:** shown as text in a Login details card; Edit details opens a window with Save and Cancel. The email and mobile must not belong to another login. The person signs in with the new email at once and is told by email what changed, at their old address too.
- **Password:** Change password sets a new one; they are signed out everywhere and told by email that it changed (never what it is).
- **Delete:** the person can never sign in again; they lose every role, their password, passkeys, two-factor and sessions; their email and mobile are freed for someone else; they leave the staff list. Their row is not removed, because orders, approvals and the audit trail point at it and Banij keeps those whole (2026-12-06): only their name stays, on what they did. This cannot be undone.

## D108 — It is called Partner Selling everywhere (2026-12-22)

**Instructed by the Project Owner on 2026-12-22:** "make sure everything internal, external, or anything that calls dropshipping will be replaced with partner selling."

- **Inside Banij:** code, the database's columns and the values kept in them, permission names, the package facility, the product status history, the specification, the guides and every comment. The earlier migrations say it too, so a new database never has the old name; a migration renames it where it was made before.
- **The activity log keeps the words of its time.** It is never changed (D33).
- **The mobile app's two old catalogue addresses** still answer, beside the new `/catalog/partner-selling`, until the app asks the new ones; then they go. The app's own code and words are its developer's to change ([guide](../MOBILE_PARTNER_WEBSITES.md)).
- **The web's old `/catalog/dropshipping` addresses are gone.** Partners reach the page from the menu.

## D109 — Onboarding read from what happened, whichever panel did it (2026-12-22) — **amends D39; closes the Learning Center before activation**

**Instructed by the Project Owner on 2026-12-22** (_Partner Registration, Onboarding & Account Activation Workflow Fix_): keep the nine steps, and let a step Banij completes in the Admin Panel count in the Partner Panel too.

- **One answer to "where is this partner".** Each step is read from its records: the owner's verified email and mobile, a package awaiting payment or assigned by Banij, a settled payment or Banij's waiver, identity documents sent or approved, the personal details, business setup and submission. The stepper, the web pages, the mobile app and the admin account page all read the same facts (`OnboardingState`). The first step not done is the current one; a step done ahead of the partner shows done, and a correction reopens only the part sent back.
- **Submitted is not approved.** Identity documents that are in complete the Identity step. Only an approved round lets the account be approved, as before.
- **The status follows the records.** When Banij acts, and whenever the partner opens their status page, the account's status is brought up to its records with recorded moves only, forward, never activating anybody (`AdvanceOnboarding`). One new move: an account at identity verification that has not paid (the order before D39) goes back to its package.
- **Banij assigns a package to a partner being set up** from the account page, answering one question, **Paid** or **Not paid** (owner, 2026-12-23). Not paid: the package is skipped, the payment stays. Paid: the payment is skipped too, recorded with who and when, as when an account is completed by hand, and no payment is invented; it needs the activation authority. Nothing is chosen in advance, and no reason is needed (D80). Assigning again replaces the earlier payment decision. **Banij can remove the package** of a partner being set up, with a reason, so another can be assigned; the partner goes back to choosing one, and the payment decision goes with it (owner, 2026-12-23). The term starts on approval. A package paid for through Banij is neither swapped nor removed. None of this touches an activated partner. **A package Banij gave for nothing** (manual or promotional, the way before this) counts as both the package and the payment done, so the partner is asked for neither (owner, 2026-12-23).
- **Shut by address and API, not only hidden.** Identity verification opens only after payment or a waiver. Choosing a package closes once it is paid for or Banij assigned it, so a paid choice can no longer be replaced by an unpaid one; the checkout closes once nothing is left to pay. A browser is sent to the next step; the app gets `403` with `code` `onboarding_step_locked`.
- **Before activation** only setting up, the package and invoices, support and the person's own profile, security and appearance are open. The Learning Center, opened to accounts being set up on 2026-12-14, now opens on activation like the rest of the panel. An activated partner opening the status page goes to the Dashboard.
- **Existing partners.** `php artisan onboarding:reconcile` reports, and with `--apply` lines up, every partner being set up. It deletes nothing: no package, payment, identity document or completed step. Run again it changes nothing.

### Not changed

The nine steps and their order, the 22 statuses, activation only by a person (D39), the idempotent checkout, the KYC review, and the identity documents and details Banij enters on a partner's behalf.

## D110 — Identity and Business verification are each sent and reviewed on their own (2026-12-23)

**Asked for by the Project Owner on 2026-12-23:** "Identity verification and business verification will have a different submit button", reviewed separately (chosen over sending them one after the other), the account moving on once both are approved; "if any kind of thing is optional, that is not necessary for approve the account. Only required will be depending on the approving or not."

- **Each section has its own Submit**, at its foot, for Partners and Vendors alike, on the web and in the app. It is there from the start and can be pressed once that section holds everything it asks for. A sent section is locked to the applicant and says it is with Banij's team; the other stays open.
- **Staff review a section as soon as it is sent**, item by item as before, then _Approve section_ (once everything it owes is in and accepted; optional items never hold it up) or _Send back section_ (once something in it is rejected: only that section opens again, with the reviewer's notes, and the applicant is told).
- **The verification as a whole** stays being filled in until every required section has been sent; then it goes for review exactly as before, so onboarding and the account's status read it as they always did. Approving the last required section approves a Partner's verification, which moves on to activation as before; a Vendor is still approved by the Approve decision. Sending a section back once everything has been sent sends the verification back as before, and in the round that follows a section already approved stays approved.
- **The review list and the dashboard count** include a verification with one section waiting, named by the section ("Identity Verification sent") and counted from when it was sent.
- **An app from before sections**, sending everything with one Submit, still works: every ready section is sent with it.
- **Why something was sent back is said inside the verification it is about** (Project Owner, 2026-12-28), for Partners and Vendors: at the top of its section on the form, which opens by itself, and on its own card in Verification history; never above or below them. It stays while the account is still being verified. On the form it goes once the section is sent again; everywhere it goes once the verification is approved.

## D111 — Expired documents are asked for again; business documents give their details (2026-12-23)

**Asked for by the Project Owner on 2026-12-23**, while testing D106 and D110: "if passport or driving license is provided, if they are expired ... our system will automatically ask for again identity verification for them"; "in the KYC in the settings ... if the document is expired, we will ask for new document ... or not, and for which ... we can select that and turn off that"; "if uploading business license, we need to give the business license and the business license expiry date; if uploading TIN and BIN, we have to provide the numbers"; "it will never show NID, it will show national ID".

- **An expired document is asked for again.** Every morning Banij looks at each partner's approved verification. A passport, driving licence or trade licence whose expiry date (as the partner gave it) has passed since it was approved asks the partner to verify that section again, Identity or Business: the same request staff send by hand, sent by Banij itself, with the usual time to answer, and the partner is told. One staff approved knowing it had already expired is not asked for again. Vendors: since D114.
- **Settings → KYC settings** switches this on or off (on by default) and chooses the documents it covers (all three by default).
- **Business documents give their details:** a trade licence its number and its expiry date (a date from Banij's calendar), the TIN and the BIN their numbers ("TIN number", "BIN number"). `kyc:identity-documents` adds them to sets in use, as it does the identity details.
- **"National ID", never "NID"**, in every label Banij writes; an item still called "NID number" is renamed.
- **The page:** "Draft" is not shown while a verification is being filled in; a section folds only once it is sent, not when it is merely complete; a verification nobody has sent yet moves onto the newest form when that only adds to it, keeping what was given.
- **Fields everywhere** show focus as a Banij-colour border with a soft light halo, not the thick half-strength ring.

## D112 — A learning video is for partners, vendors or both (2026-12-23) — **amends the Learning Center of 2026-12-14**

**Instructed by the Project Owner on 2026-12-23:** "if we upload a video, we can select that this video for whom, for which section … only that eligible ones will be able to see those."

- **Who it is for:** staff choose _Partners_, _Vendors_ or _Partners and vendors_ on the video's form. Every video made before this is for partners, as it was. The video list shows it and filters by it.
- **Each sees only theirs.** Partners see videos for partners and for both, in their Learning Center and on their dashboard. Vendors have a Learning Center of their own in the vendor panel, once approved, with videos for vendors and for both. A video meant for the other side is not found at its address, and its progress cannot be recorded, by link or by API.
- **Progress is kept per login:** a partner's under the person, a vendor's under the vendor. The analytics count both as viewers; Partner learning activity still lists businesses only.
- **"Notify them"** tells, once, the owners of activated partner businesses, approved vendors, or both, by who the video is for. A vendor's bell opens the video in the vendor panel.
- **Categories are shared.** A category that is off hides its videos from everyone.

## D113 — Onboarding asks less, checks the domain for real, and proves every contact (2026-12-23) — **amends D39**

**Instructed by the Project Owner on 2026-12-23:** a verified mobile shows as verified and is changed with a code; date of birth and residential address are not asked in personal details because KYC asks them; "make the domain search real, it checks available or not"; a business mobile or email "must be verified with a code or a link"; and every page from registration to setup the same width, in Banij's look.

- **Personal details** asks the legal name, country of residence and nationality. The email and mobile are shown with whether each is verified. The mobile is changed in a dialog: a code goes to the new number, and the account takes it, verified, only when the code comes back. Until then the old number stays.
- **Date of birth and residential address** are no longer asked there. KYC asks for them. An application that already has them keeps them, and the review screens show them only where given. The mobile app may still send them, and they are saved.
- **The preferred domain is checked with its registry** (RDAP, from IANA's list), replacing D39's "no live check". The answer is **Available**, **Taken** (registered by someone, or asked for or held on Banij) or **Could not be confirmed** (the registry did not answer, or the ending has no RDAP service, such as `.bd`; then staff check during review, as before). When a name is taken, free names are offered (withdrawn by D119: no names are suggested). Nothing is reserved or bought until the application is approved (D9).
- **A business mobile or email of its own is proved first:** the mobile by a code, the email by a link that works for an hour without signing in. Business setup does not save, or count as done, with one that is not proved. The owner's own mobile and email need nothing more.
- **One width for every setup page** (Banij's form width), and the registration card matches it.
- **Every pop-up behaves the same** (owner, the same day: "make sure all the Banij pop-up UI is same"): a long button label wraps inside its button, the buttons share the row as in every "Are you sure?", and the title never runs under the close cross. Set once for every dialog, after the KYC "Change your choice?" dialog pushed its text and buttons past its edge.
- **The district and area pickers** carry the same arrow as every other dropdown.

## D114 — Verified accounts are asked again for what became required; Vendors are asked again exactly as Partners are (2026-12-23) — **extends D111**

**Asked for by the Project Owner on 2026-12-23:** "if a document is currently not optional, but in future we mark that as a required ... the account will be ... in a state of verification. So after verification, that the account will be activated"; Vendors asked again when a document expires; "for vendor and for the partner, the verification system will work like same. There will be no different"; and, on asking again, "identity verification ... counted as a single verification ... business verification also count as a single verification ... the address verification ... make it convenient". Chosen by the owner the same day: **the account keeps trading** while it answers (over limiting it, or taking it back to verification); and for Vendors all four of: staff ask by hand, the same deadline and rules, the last section approving, and rejecting allowed.

- **A document made required is asked for.** When a verification set is published with a section, or a document in a section, required that the version before did not require (or the selfie made required), every account verified on that set without it is asked for that section again: the request staff send by hand, sent by Banij itself, Partners and Vendors alike. An account that already gave it (even when it was optional) is not asked; nor is one with a verification already open. A number or date added inside a document is asked for when that document is next sent, and never sends every verified account back. **Settings → KYC** has a switch for it, on by default.
- **A section is one verification.** Asking again, by staff or by Banij, is by section: Identity (National ID, Passport or Driving Licence, with the selfie when the set asks for one) is one, Business (trade licence, TIN, BIN) is one, Address is one, and so on for every section of the set. The request dialog lists the sections first, none ticked, and writes the message to the account from what is ticked until staff type their own. A request naming one document (the way before) is still understood.
- **Vendors are asked again exactly as Partners are.** Staff ask from the Vendor's Manage KYC page (what to ask for, the message, the reason, the deadline, and what it costs meanwhile: no new product listings, no new withdrawals, suspended after the deadline). Banij asks when a passport, driving licence or trade licence expires (D111) or a document becomes required. The Vendor stays active and sees the request and its date above their form; the same reminder before the deadline and the same rule after it apply (what staff chose; with nothing chosen and Settings restricting active accounts, the Vendor is suspended until the verification is approved, then made active again). Staff approve section by section, the last one approving it; or send it back; or reject it, after which the Vendor is given the same request again with what was accepted kept. The Vendor is told at each step.
- **Each section is watched from the round that last verified it.** An account that sent Identity again is still asked once the trade licence it joined with expires.
- **The review page** shows where the review stands in Banij's figure cards (to review, accepted, sent back, sections approved), with "Accept all" on the first, instead of a list of small grey lines; the hint under each section and the "Not chosen" line are gone, Partner and Vendor alike.

## D115 — A published learning video is unpublished before it is deleted (2026-12-23)

**Instructed by the Project Owner on 2026-12-23:** "when video is published can't be deleted; unpublish then delete, or draft or scheduled then can be deleted, and fix the alignment."

- **Delete** is offered, and allowed, only for a draft, scheduled, unpublished or archived video. A published one is refused, by the page and the server: "A published video cannot be deleted. Unpublish it first."
- **The video list's rows keep one line:** Edit is a button; Publish or Unpublish, Archive and Delete are in the row's menu beside it. A long title wraps inside its column instead of pushing the others off the screen.

## D116 — Wholesale minimum order rules, set in Admin → Settings (2026-12-23)

**Instructed by the Project Owner on 2026-12-23** (_Wholesale Minimum Order System_).

- **The rules.** Every product (each variation on its own) at least its minimum pieces, **and** the order at least the minimum amount **or** the minimum pieces (or **and**, as the admin chooses). Out of the box: 3 pieces per product, and ৳500 or 6 pieces. A product's own minimum still applies where it is higher.
- **Admin → Settings → Wholesale order settings.** One switch for all the rules, a switch and a value for each, and the OR/AND choice. Values read as text until Edit; Save changes (no reset button, owner 2026-12-23). Seen with `wholesale.view`, changed with `wholesale.edit`. Quantities are whole pieces of at least one; the amount is above zero.
- **What counts.** The products' subtotal after any product price; never delivery, payment or COD fees, tax or another charge. Pieces are all products together. The same product or variation on two lines counts as one. With the rules off, a product is ordered at its own minimum (at least one).
- **Where it holds.** One checker (`WholesaleOrderRequirements`) for the cart, checkout, placing an order, changing one (partner and staff) and the app's cart. The server always works it out again; the browser only shows it. The cart shows each rule met or not, with what is missing, and opens checkout only when all are met. A product with fewer in stock than its minimum cannot be ordered, and says so.
- **Orders keep their rules.** An order keeps the rules it was placed under (`orders.wholesale_minimums`), and changing it later is held to those, never to today's settings. An order placed before this has none and keeps only each product's own minimum. Settings apply at once to every cart and new order.
- **Not built:** Banij has no admin screen that creates a wholesale order, so there is none to hold to these rules; staff changing an order are.

## D117 — Sending an application back names exactly what to fix; Banij can correct it and approve (2026-12-23) — **amends D39 step 8 and D109**

**Instructed by the Project Owner on 2026-12-23:** "if there is some misinformation, we can edit the information and approve that. Also we can send it back to the partner for correction the information for a single specific information … from the partner panel, make it 100% easy … from the account overview we can see all the information about their account … never make duplicate the data."

- **One "Send back for correction"** on the Activation review, in a panel on the right. Staff tick exactly what is wrong: legal name, nationality, country of residence, business name, business mobile, business email, business address, preferred domain; and, when the identity documents were approved by parts, the Identity or Business part of the verification. Each has an optional note. There is one message to the partner (a default one if left empty) and an internal reason.
- **The old "Send back for corrections" decision is gone.** It only moved the account's status and reopened nothing, so the partner saw nothing to fix and was stuck, while the account came back into the queue and approving it failed. An account left in that state is kept out of the queue and cannot be approved until its documents are answered.
- **What the partner sees:** the status page, the details and business forms and the review list each field with Banij's note, and "Banij asked you to fix this" sits under the field itself. Saving a page answers what was asked of it; submitting again clears the request. A part of the verification sent back reopens just that part, with the note beside the document; the other part stays approved (as D110). The app gets the same list.
- **Banij can correct it and approve.** Personal details, business name and address, and the preferred domain have an Edit on the Activation review and on the account page. The change goes through the partner's own save to the same records, never a copy. It needs a reason, is recorded as the staff member's, and leaves the application submitted. A field Banij fixes is taken off the partner's list. A business mobile or email is proved by its holder (D113), so a wrong one is sent back, not edited.
- **The page:** the four conditions as figures (email and mobile, identity documents, activation payment, application), the application in cards with each field's state, the domain's manual check, the account history, and the decision on the right: approve, send back, hold, suspend.
- **The account page** shows the whole application, where setting up stands with anything sent back, and how the activation payment was settled.
- **"Activation payment verified"** reads the same rule as approval: a settled payment, a payment Banij recorded as paid outside the platform or waived, or a package given for nothing (D109). It says which.

## D118 — Coupons for the package payment, issued by Banij (2026-12-23) — **amends D44 for package fees only**

**Asked for by the Project Owner on 2026-12-23:** "make a coupon option for in the package selection payment. We can issue coupons for that from the admin panel, and partner can apply the coupon code on their after selecting the package, and they can do their payment. Okay, make sure the UI is perfect."

- **Staff issue package coupons** under **Settings → Package coupons**, laid out as a website's coupons are: figure cards (active, times used, discount given, ended or off), the list with a switch for each, and one form with _Discount_ and _Limits_ beside a summary. A coupon has a code, an optional name, a percentage or a fixed amount, what it comes off (package fee, registration fee, or both), every package or one, start and end, total uses, uses per partner, a minimum payment, and a largest discount for a percentage. It is changed or switched off, never deleted: a payment that used one names it. Whoever may see packages sees the list; whoever may make packages issues coupons. Every change is audited.
- **A partner types the code on the checkout**, in its own row of _Your order_ just above the total. The order is worked out again with the discount on its own line; an accepted code shows as a ticket with what it saves and _Remove_; a refused one says why beside the box. Nothing is spent until they pay, as before (§9).
- **Wholesale orders still take no Banij coupon** (D44). A partner's coupons for their own website are unchanged.
- **A fixed coupon is flat Taka.** The one amount D24 had left in poisha gets its own Taka column; existing fixed coupons were carried over once in the migration, and nothing divides by 100 any more.

## D119 — No domain names are suggested; a taken name says how to change it (2026-12-23) — **amends D113**

**Instructed by the Project Owner on 2026-12-23:** "remove all automatically generated domain name suggestions and alternative domain recommendations", and encourage the partner to add a prefix or suffix or choose another extension.

- **The domain check answers for the name asked about only.** No other names or extensions are looked up or offered. The answer keeps its `suggestions` field, always empty, so older mobile app versions keep working.
- **A taken name** (registered by someone, or asked for or held on Banij) shows **Domain unavailable** on one thin line: "Try a prefix, a suffix or another extension." (shortened by the Project Owner on 2026-12-24, from "Your preferred domain is already taken. Try adding a prefix or suffix to your domain name, or choose a different domain extension."). The partner edits the name or extension and checks again.
- **A free name has a Select button** (Project Owner, 2026-12-24); pressed, it reads **Selected**. Changing the name or extension, or checking again, lets it go. Selecting changes nothing that is saved, and saving does not require it.

## D120 — Banij can edit every detail of an application and send back any single thing, each with a ready-made reason (2026-12-24) — **amends D117 and D113**

**Instructed by the Project Owner on 2026-12-24:** "admin can edit mobile and email too"; "admin can change the mobile number and email they can verify … without any OTP, like we do"; "make the cards thin like … when we view a partner account … let us edit and customize everything. A to Z everything"; "make that we can send any specific thing for correction … and we can add a default like selected reason and note for that"; "when we add any extra field or extra anything we can send that back for correction as the same logic"; "we don't need the nationality, need the country of resident and document issue … use the spaces."

- **Every detail is editable** on the Activation review and the account page, one Edit per card, two fields to a row. Personal details: legal name, country of residence, the country that issued the identity document, and the sign-in mobile and email, through the account page's own staff edit, unique against everybody else as before. Nationality is not needed by Banij: it is no longer shown, edited or sent back on the staff side, and is kept as the partner gave it. Business: name, business mobile and email, and an optional address.
- **A sign-in mobile or email Banij changes counts as verified, with no code,** recorded exactly as verifying one by hand already is (who, why, the history entry, the partner told), for staff allowed to verify contacts. One still unverified can be verified the same way from the edit ("Verified by Banij, no code needed").
- **A business mobile or email Banij enters needs no code** (amends D113). Banij vouches for it: it counts as proved, and the audit records who changed which field and why, never the number or address. Choosing "same as the sign-in mobile/email" goes back to the owner's own.
- **The document's issuing country** is corrected on the latest verification round even once it is approved. It only describes the document, so no status moves and no new review is asked for (agreed with the KYC owner). It needs a reason and is audited as sensitive with what it was.
- **Banij's edit takes off the partner's list only what it changed.** Editing the business name no longer clears a domain or email the partner was asked to fix; saving a value unchanged leaves the request in place. The partner saving a page still answers everything asked on it.
- **Any single thing can be sent back:** any field, or any single document of the approved verification instead of a whole part. Only the document goes back: every other document, in its part too, comes forward approved and is not asked for again. Only documents a part requires are offered: an optional one, or an identity document the partner did not choose, would leave its part complete, so nothing would ask for it again; it is refused if posted.
- **A field or document added later is sent back the same way.** A field is named once, with its part of the application, its label and its ready-made reasons (the general list when none fits better); from that alone it is offered in the send-back, listed to the partner and in the mobile app, and taken off when fixed. A document added to the verification requirements is offered from the verification's own definition, with nothing else to change.
- **Each ticked item comes with a ready-made reason already chosen** (lists for names, countries, business name, mobile, email, address, domain, and the KYC document reasons), which can be changed or replaced by "Only my note", plus an optional note. The partner reads both beside the field or document.
- **The condition cards are the account page's thin cards**, each saying its answer: Verified, Approved, Sent back, Paid, Paid outside, Waived, Free package, Submitted, or what is missing. The longer evidence (payment reference, who recorded it) stays on the account page.

## D121 — No personal details step: nothing is asked twice (2026-12-24) — **amends D39, D113 and D120**

**Instructed by the Project Owner on 2026-12-24:** "remove nationality from partner form too also the Name and the Residence part is done on the KYC upload section its double"; "make sure do not ask anything double again if its provided ones then no need"; "Never … show a information which is provided … twice. A single time done … just let it go. Let's move to the next one."

- **Onboarding has eight steps:** register, verify, package, payment, identity, business, submit, verification by Banij. The personal details step is gone. The name and country given at registration stand, the identity step asks which country issued the document, and nationality is not asked at all.
- **Nothing asked again:** the review before submitting shows the name, email, mobile and country as given, with no Edit and no nationality. Submitting no longer waits on personal details.
- **An old link, a bookmark or an account that stopped at personal details** goes straight on to its next step: the package or payment if those are still owed, otherwise the business.
- **Corrections:** the partner can no longer be asked to fix their name or country, since there is no form to fix them in. Banij corrects them with the staff Edit (D120), or sends the identity document back. Requests of that kind still open are cleared once, on deploy; anything else asked of the partner stays. A staff edit of the business leaves that step open while something on it is still asked of the partner, so they are taken to the business page, not straight to submit.
- **Mobile app:** the steps list no longer has `personal_details`, and the app never needs to open that screen. Its personal details endpoints still accept an older app's call and ask nothing new.
- **The rule from here on:** a fact the person already gave anywhere in the flow is never asked again; if it must be shown, it is shown, not asked.

## D122 — Banij can add a due for any partner, taken from the wallet as money arrives (2026-12-24) — **extends D72 and D86**

**Instructed by the Project Owner on 2026-12-24:** a manual partner due with automatic partial deduction: the admin picks any partner and assigns an outstanding due with an amount, a reason and an optional reference; whenever money is credited to the wallet the due is deducted, in part when the balance is short, the rest carried forward until it is cleared, never making the wallet negative, and no more once it is cleared. Asked which way to build it, the owner chose: inside the existing Amount due, staff may only lower or cancel, wallet adjusters only, and from any spendable money.

- **One more kind of Amount due:** a manual due is a partner payable of its own kind (`manual_due`) beside a sale below its wholesale price (D72). The partner sees it in Wallet → Amount due with the others, it counts in the same totals and the admin "Owed by partners" figure, and Pay now pays it like the rest.
- **Taken like the others (D86):** at once as far as the wallet can spend, then from every later credit (top-ups, earnings, refunds) and the minute sweep, oldest due first, in part when there is not enough. Reserved, held and deposit money is never touched, so no wallet goes below zero. Once it is paid nothing more is taken. Each deduction is a wallet transaction of its own ledger type, **Due added by Banij** (`manual_due_debit`), and carries a key made of the due and the entry's number, so a credit and the sweep meeting take it once.
- **Adding it:** Admin → Partner payables → **Add due**: the partner (by name or Partner ID), the amount, a reason (the partner reads it) and an optional reference of Banij's own. Each opening of the form has its own key, so pressing Add twice adds one due.
- **Changing it:** only **Lower amount** (to less than is still owed) and **Cancel due** (the rest, after "Are you sure?"), each with a reason. Only what was never taken is let go; what was taken stays taken. To charge more, add another due. A sale's payable still cannot be changed by hand.
- **Who:** staff with `wallet.adjust_wallet`, after confirming their password over the page (D91), with a reason that is required. Adding, lowering and cancelling each go to the audit log with the person and the reason; the reason, reference and amount of a due cannot be edited afterwards (the database refuses it).
- **What the partner sees:** the due's reason and reference, "Added by Banij" (not the staff member's name), what was taken and what is left, and a notice when it is added, partly paid, paid or lowered, in words of its own (not "this sale"). Admin totals and the partner's are Total due, Recovered, Remaining due, and Cancelled or reversed.
- **Statuses:** pending, partly paid and paid as before; a due cancelled before anything was taken reads **Cancelled**, and one paid in part with the rest cancelled reads **Closed**.

## D123 — A picture can be released by its link, as a video can (2026-12-24) — **extends D92**

**Asked for by the Project Owner on 2026-12-24:** "Link video add a image link add option like video for content library for externals", then in full: an Image Link option beside the video link, images added by external URL without uploading them to Banij storage, proper previews and thumbnails, partners view and download them with the existing download option, JPG, JPEG, PNG and WebP, links checked and broken links handled, following the video link workflow, and nothing about videos changed.

- **The picture block offers Image file or Link to an image**, the file first: most pictures are files, as most videos are links. A link block is still a picture: Product Image or Product Poster, numbered and counted with the pictures. The picture shows in the block as soon as its address is typed, and says so at once if it does not open.
- **Banij keeps the address, never the picture.** When staff save, Banij opens the link once and takes it only if its first bytes are a JPG, PNG or WebP picture of 30 MB or less; otherwise nothing is saved and the message names the link and why. A draft saved again with the same address is not looked at again. Changing a published picture's address is checked the same way, with Edit link in the item's menu; there is no file to replace.
- **A small picture is kept for the lists**, made once from the picture as for an upload, so a list never loads another website's picture. Opened, the picture is shown from where it is, telling that website nothing of Banij.
- **A Partner downloads it as an upload is downloaded,** under the Product's name with its own ending (`Cotton-Pants-Product-Image-01.jpg`), and it goes into a ZIP with the other pictures. Banij fetches it just then. A link that no longer opens says "This picture's link does not open right now" on the page they are on, is not counted, and is left out of a ZIP and named, as a missing file is.
- **Banij's own network is never called.** Every address, and every redirect (at most three), must point at a public address checked just before the call, as for partner websites (D29). Only http and https are taken.
- **Videos and other links are unchanged.** A link to a video is never fetched and is still a link; other links are still only opened. The mobile app is given a picture's link as an image block, and its rows say `by_link`.

## D124 — Coupon Management: package and wholesale coupons in one place (2026-12-24) — **extends D118; amends D44 when wholesale coupons are switched on**

**Asked for by the Project Owner on 2026-12-24:** a complete, central Coupon Management System with two independent modules, Package Coupons and Wholesale Coupons, sharing one engine for budgets, uses, history, security and reports, each with its own rules: package price protection, wholesale profit protection, budgets, coupons given to partners, automatic coupons, snapshots and reports. Asked to choose, the owner decided: a package with no minimum selling price takes no coupon until staff set one; a product's cost counts when it is above ৳0; what Banij does not have yet (package installments and dues, partner groups, sales executives, a migration flow, wholesale returns) is left out; and it is released in four steps, each its own PR.

**Release 1 — the shared engine and the admin section:**

- **Coupons have their own place:** Partner finance → **Coupons** in the sidebar (and Settings → Coupons). The old Package coupons address opens it. Each module is its own tab; the wholesale tab appears once Banij offers wholesale coupons (release 3). A package coupon never comes off a wholesale order and a wholesale coupon never off a package: each checkout reads only its own module's codes, and a coupon's module never changes.
- **The list** keeps the figure cards and the switch for each coupon, now with pages, sorting, and filters by status (archived included), package, partner and dates. Each row's menu opens the coupon, copies it (a new coupon with its terms and an empty code) or archives it. **Archiving** puts a coupon away switched off; nobody new can use it, a checkout already holding it keeps its hold, and it can be restored. Nothing is deleted.
- **The form** keeps D118's layout and adds a description, **Who can use it** (any partner, first purchase only, or partners who bought before, in that module; only these partners; never these partners; only the partners it is given to) and **Budget** (total, daily and per partner, in Taka; when one runs short, lower the discount or refuse the code; and whether a full refund gives the use back). An empty limit or budget is no limit; ৳0 is refused as a mistake.
- **Each coupon has a page:** times used, discount given, discount held by unpaid checkouts, budget left; its terms with their version; the partners it was given to; every use with its payment, how it was applied and its status; and its history.
- **Staff can give a coupon to chosen partners,** each with an end and a number of uses of their own when set. Taking it back keeps the record.
- **Versions and snapshots:** every change to a coupon's terms is a new version, kept whole. A purchase holds the version it was made under and a snapshot of the terms and the sum, so changing a coupon later changes nothing already bought.
- **Budgets are counted from the uses themselves** and checked again under the coupon's lock when a checkout commits to pay, so two checkouts cannot both spend the last of a budget or the last use. A held use ends with its payment (failed, expired, cancelled) as before; an hourly sweep gives back any hold whose payment already ended without money. A payment refunded in full gives its use and budget back unless the coupon says otherwise; a partial refund does not.
- **Who may:** new `coupon.*` permissions (view, create, edit, archive, assign), held by Admin and Package Manager; platform staff only. Every change is audited and written into the coupon's history.
- **Typing codes is limited** to 10 a minute per person at every checkout, web and app, so codes cannot be guessed.

**Release 2 — the package side:**

- **Every package gets a minimum selling price** on its form. No coupon takes the package's own fee (the package fee, an upgrade's fee or the renewal fee) below it. Banij keeps no fulfilment cost for a package, so the minimum price is the whole floor; a cost is never taken as zero. Until staff set it, no coupon works on that package, and the Coupons screen lists the packages without one, and any whose fee is already below it. The registration fee is a fee of its own and is not held to the package's minimum.
- **The most a coupon may take off** is what the minimum leaves: off the package fee, the fee less the minimum; off both fees, as much as keeps the package fee's share of the discount above the minimum (the discount is shared in proportion to the fees); off the registration fee, all of it. A discount over that is lowered to it, or the code refused, as the coupon says (the same choice as for budgets). The partner is told only "That code cannot be used on this package", never the minimum.
- **A package coupon names the payments it works on:** a new package, an upgrade, a renewal, a renewal after the term ran out (the partner coming back). Every coupon that existed works on a new package only, as before. **It can be kept to chosen packages, or off some.** The single package a coupon named becomes its one chosen package.
- **Upgrades:** the coupon comes off what is still owed after the credit for unused time, never the credit, and never more than is owed; the extra deposit is never discounted. A move down takes no coupon. **Renewals:** off the renewal fee. Both have a coupon box on their page, on the website and in the app, held at payment as at onboarding.
- **Coupons that apply themselves:** a coupon can be set to apply without a code. With no code typed, a checkout shows the one that takes most off, or the higher priority when two give the same, with "applied for you" and Remove. Remove means no coupon until one is typed. The coupons staff gave a partner are listed under the box, to use with a tap.
- **One coupon a payment.** Coupons are not combined.
- **The purchase keeps how its discount was worked out** (the payment, the package's price, its minimum and the most off) with its snapshot, for staff only.

**Release 3 — the wholesale side (amends D44):**

- **Banij's coupons are back on wholesale orders,** with a coupon box on the checkout (website and app) and the Wholesale coupons tab under Coupons. A wholesale coupon comes off the **products** or off **delivery**, never both, and never off a package; a package coupon never comes off a wholesale order.
- **A wholesale coupon can be kept to chosen products and categories, or off some** (a category covers the categories under it), for **partners on chosen packages**, and ask for a **least number of pieces**. Its least spend is read on the products it is for, before any discount; delivery and other charges never count. Applying a coupon never makes an order fail the wholesale minimums it met before (D116).
- **Profit protection, per line:** what a unit may lose to a coupon is its wholesale price less its purchase cost, its running cost and its least profit. The purchase cost is the product's (or its variation's) base cost; ৳0 is "not entered", and such a product takes no coupon discount (Project Owner, 2026-12-24). The running cost per piece and the least profit (a Taka amount per piece, a share of the unit's wholesale price, or both, the larger then counting) are set for all products, and changed for a category or a product: the product's own first, then its category's, the category above, all products. A rule can keep coupons off a product or a category. **Until the rule for all products is set, no wholesale coupon works;** the Wholesale tab says so.
- **The discount is shared across the lines it comes off** in proportion to their totals, each line within its own room; what a line cannot take goes to the lines that still have room, and never from one line's room to another. The shares add up exactly to the discount and are kept on each order line, as before. A discount over what the lines can carry is lowered to it, or the code refused, as the coupon says.
- **Delivery coupons** take an amount or a share off delivery (100% is free delivery), never more than the delivery charge, and only as far as the order's products can still pay for it out of their room. The order keeps what was taken off delivery apart from its product discount; its delivery is what the partner pays.
- **Coupons that apply themselves** and coupons given to a partner work at wholesale checkout as for packages. Remove means no coupon until one is typed.
- **A changed order** (D71) has its coupon worked out again on its new lines, under the coupon's terms as saved when it was placed, at today's costs: added units can take a share, removed ones give theirs back, and if the order no longer meets the coupon's least spend or pieces, the discount goes. The order keeps its one use of the coupon; only a larger discount than it had is checked against the budgets, and then only the extra. A discount staff set by hand is staff's, as before. A delivery discount stays as it was: delivery on a changed order is staff's to set. The money difference is charged or refunded exactly as any change.
- **Cancellations and refunds** use what was paid and what each line's share was, as before; a full refund gives the coupon's use back (release 1).

**Release 4 — reports:**

- **Coupons → Reports**, one module at a time, for a period chosen by its first and last day (when a use's money arrived; a use given back after a refund counts when it was given back). Four figure cards (times used, discount given, and before coupons and after every discount), the rest in one panel, then by coupon, by package or product, by kind of payment or category, and by partner.
- **Money is kept apart so nothing counts twice:** before coupons (the fees, or the goods); the discount (and, for wholesale, the delivery discount apart from the product discount); after every discount (for packages this also takes off an upgrade's credit); what the payments collected, tax and deposits included; what was refunded on them; and the uses and discount given back. Package payments are paid in full, so nothing is outstanding. Campaign budgets: set, used, held by unpaid checkouts, left.
- **Wholesale profit before and after the discount** is worked out from each line's cost: the supplier's rate on the line, or the product's base cost today, since a central-stock line does not keep the cost it was sold at. Lines without a cost are left out of it, and the panel says how many had one. Profit is shown only to staff who may see sensitive figures (`report.view_sensitive_data`), and never exported.
- **Export CSV** of each coupon's performance for the period, for staff who may export reports (`report.export`). Whoever may see coupons may see the report.
- **Not reported:** package profitability (Banij keeps no package cost), sales executives (Banij has none), and installments and dues (not built).

**Coupon forms in one side panel (Project Owner, 2026-12-25):** "Update the entire coupon creation system across Banij to use a consistent sidebar drawer UI instead of navigating to a separate page", then "Remove the Coupons from the Finance in the sidebar … update the admin coupon page with banij consistence UI". Design approved from screenshots the same day.

- **Every coupon form opens in the same panel from the right**, over the page it was opened from: package and wholesale coupons (new, edit, copy, and edit on a coupon's own page) and a website's coupons, on the partner's side and the staff side. The title and the cross stay at the top, the form scrolls on its own, and Cancel and **Create coupon** (or **Save changes**) stay at the bottom. The whole width of a phone.
- **The fields are grouped** as Details, Discount, Where it works, Who can use it, Budget, Dates and limits; a field shows only where it applies. The summary that sat beside the full-page form is gone.
- **Closing with changes not saved asks first; while it saves it cannot be closed or sent twice.** Marked fields are announced at the top and the first is brought into view; a pop-up rises above the panel's footer, never over it.
- **Saved, the panel closes over the list as it was left** (search, filters, page), its rows fresh. A new coupon no longer opens its own page.
- **Coupons are no longer under Finance in the sidebar**; they are a card in Settings.
- **Coupon reports choose their period with the dashboards' period button**, beside Export CSV; the list's From and To sit side by side with its other filters.

## D125 — Banij sets up every partner website; a partner never asks for one (2026-12-24) — **amends §16.2 (P5-8) and D88**

**Instructed by the Project Owner on 2026-12-24,** on the partner's "Request a website" page with its `your-shop.feriwala.shop` hint: "remove that and website will be setup from our admin why its showing from the partner panel", then "remove those from the core not just screen … when a website is not setup it will show the mywebsite page but show setup pending with banij consistent UI".

- **Only Banij staff create a website,** from Admin → Websites → Create (`admin.websites.store`, ability `provision`). The package's website limit, its slot and the setup, domain and hosting charges are unchanged: the same action runs, and the partner still pays the charges from their wallet.
- **Gone from the core, not only the screen:** the partner page, its `websites.create` and `websites.store` routes, the controller methods, the policy's `create` ability, the switcher's "Add website", the package card's "Set up website" and the request classes. Nothing anywhere shows the `feriwala.shop` address hint.
- **Mobile app:** `can.create` is always `false`. The old `GET /websites/create` and `POST /websites` always answer `403` with the code `website_set_up_by_banij` and a message to show; the app should drop its "Request a website" screen.
- **Manage website is always in the partner menu** (Project Owner, same day). With no website in the package it carries a lock and opens "Website access locked" ("Your current package does not include a website."). With one Banij has not set up yet, the menu shows nothing extra, and the page says only "Website setup pending" ("Our team is setting up your website. You will be able to manage your website once the setup is complete.") with a **Contact** button that opens a new support ticket. No domain or hosting dates, no cards, nothing that sets anything up ("why there is domain hosting expiring date is showing, and why in the sidebar setup is pending"). Website products, coupons and messages join it once a website exists.
- **No `feriwala.shop` anywhere** ("remove that feriwala.app from the core"): Banij provides no fallback address. A website's address is its own domain, set up by Banij; until then it has none and screens say "Not set up yet". The `storefront_domain` setting is gone, and `name.feriwala.shop` is no longer recognised for certificates, return links, webhooks or tracking. The store site API keeps `hosts.subdomain`, always `null`. The `subdomain` column stays as each website's unique internal label. Before release, a read-only count on live of open websites with no domain, shown to the owner.

## D126 — Staff can adjust or cancel any payable, paid or not (2026-12-25) — **amends D122 and D86**

**Instructed by the Project Owner on 2026-12-25:** "Allow authorized admins to increase, decrease, or cancel any payable, whether unpaid, partially paid, or fully paid": an increase is collected automatically from the wallet; a decrease below what was paid refunds the excess to the wallet; setting it to zero refunds everything paid and clears the rest; cancelling does the same and marks it Cancelled; a reason and a confirmation with the full breakdown come first; "Adjust Amount" replaces "Lower Due". Asked, the owner chose: **every payable**, including those a sale raised (D72), and **zero stays open** while Cancel is final.

- **Adjust amount** (Admin → Partner payables → a payable) sets any payable to a new amount. **Raising** adds the difference to what is owed, and the existing automatic recovery (D86) takes it from the wallet now as far as it can spend, then from every later credit. **Lowering** lets go of what was never paid first; only what was paid above the new amount goes back to the wallet, through the same give back an undone sale uses, as the kinds of money it was taken as (withdrawable first, up to what was taken as withdrawable). No second money path.
- **Zero** gives back everything paid and clears the rest. It reads "Adjusted to zero" and can still be raised later. **Cancel payable** does the same, reads **Cancelled**, and is final: never adjusted again, nothing more taken.
- **Before anything happens** the dialog shows the server's breakdown: amount before and after, added to collect, no longer owed, back to the wallet, outstanding after, and the status after. Then "Are you sure?" names what goes back. A reason is required (ready-made reasons for adjusting and cancelling), and the partner reads it.
- **Safety:** `wallet.adjust_wallet` and a password confirmed over the page (D91). Each adjustment locks the payable, then the wallet. It is written once as a `partner_payable_adjustment` with every figure it moved and the key of its form, so the same click twice adjusts once and gives back once. Adjustments, entries and the first amount cannot be changed or removed (database triggers), and the audit log has every figure.
- **A sale's payable after an adjustment:** if the sale changes later (products back, order cancelled), the payable goes down only by what the sale itself lost, never below nothing. One staff set to zero or cancelled still counts as charged, so the storefront profit does not go back to review.
- **What D122 said that no longer holds:** "Lower amount" and the old "Cancel due" are gone. Money already taken is now given back when the amount goes below it, and a sale's payable can be adjusted by hand. Adding a due by hand stays as D122 says.
- **Partner side:** the payable shows its amount now, what Banij raised and what was lowered, refunded or cancelled, with each step in its history ("Raised by Banij", "Lowered by Banij", "Refunded to the wallet by Banij") and no staff name. They are notified when a payable is adjusted or cancelled.

## D127 — The wholesale cart's Subtotal matches the minimum order amount (2026-12-24) — **amends §14's cart subtotal; extends D116**

**Asked for by the Project Owner on 2026-12-24:** "make subtotal match the minimum order amount". A cart whose products were all below the per-product minimum showed Subtotal ৳0.00 beside Minimum order amount ৳1,380.00 / ৳500.00.

- **The cart's Subtotal counts every line Banij can still price**, problem or not: the same lines, at the same prices, that the minimum order amount counts. The two figures always agree, on the web and in the app.
- **A line with no price still counts nowhere.** A product withdrawn from the account has no price, as before.
- **A problem still closes checkout** until it is fixed or the product is removed. A line below its minimum, over its maximum, short of stock, or on a switched-off variation shows its line total and counts in the Subtotal, but the cart cannot go on. Checkout, coupons and placing the order accept only a ready cart, which has no problem lines, so what anyone pays is unchanged.
- **Wording:** the "Some products need attention" notice no longer says such a product is left out of the subtotal; it asks to change the quantity or remove the product to go on to checkout.

## D128 — One "Edit details" pop-up for partners and vendors; vendor addresses in the Banij format (2026-12-25) — **extends D117 and D120; amends D57's free-text vendor addresses**

**Asked for by the Project Owner on 2026-12-25**, after trying a step-by-step sidebar and turning it down: "our old pop-up update system was good. Just blend everything, optimize that". The owner also asked that the green tick in mobile number fields be removed, and that "address format will be banij address format for all".

- **One Edit details pop-up on each account page**, opened from the page header. It replaces the old header pop-up and the Edit buttons on the Personal details, Business and Preferred domain cards. Every field opens on what is stored now, in sections: personal, contact, business, and the preferred domain while the account is being set up. One reason is required. Save sends only the parts that changed, in one go, and the page refreshes in place. Closing with unsaved changes asks first.
- **Nothing new happens to the records.** A partner's parts go through the actions that already own them (UpdatePartnerDetailsByStaff; SavePersonalDetails and SaveBusinessSetup while being set up; VerifyContactManually; CorrectKycIssuingCountry), in one transaction, each with its own audit entry. A vendor's go through the vendor profile edit as before.
- **Facts the partner was never asked** (date of birth, gender) appear in the pop-up only once they are on record. The issuing country appears only after documents were sent.
- **Account type and package keep their own buttons and dialogs**, as before. KYC keeps its own tab and page.
- **No repeated facts:** the "Identity and contact" card is gone. It repeated the owner's name, email, mobile and country. The sign-in status moved into Personal details, and the account type has its own small card.
- **Vendor admin actions are pop-ups:** suspend, reactivate and deactivate are header buttons, and setting a password or requiring a new one opens from the Access tab. None of them is a form left open on the page.
- **Vendor business and warehouse addresses use the Banij format** (district, area, detailed address; the postcode comes with the area) on the admin edit pop-up, the Add vendor page and the vendor's own Profile page. They are kept in the vendor's address book as its registered and pickup addresses. The profile's text columns are written from them, so the mobile app, documents and older screens keep reading the text. An older free-text address stays shown until a Banij address replaces it. The mobile app API stays text until its developer updates it.
- **No tick in the phone field:** a valid mobile number no longer shows a green tick anywhere. A wrong number still says so.

## D129 — A lesson page: the video, its notes, and every other lesson beside it (2026-12-25) — **amends the Learning Center of 2026-12-14 and D112's video page**

**Asked for by the Project Owner on 2026-12-25**, with a reference picture: a large video with the lesson's notes under it and the other lessons on the right. The owner approved the design from screenshots before it was built out.

- **The lesson page** shows the video large (16:9) with Lesson notes under it, and More lessons on the right. On a phone the order is video, notes, lessons. The title, category and how far the person is ("40% watched", Completed) stay in the page header.
- **More lessons** lists every lesson the viewer's side may watch (D112), category by category in the order staff set, then as the Learning Center orders them: each with its picture, real length, category and title. The lesson playing is shaded and marked Playing; a finished one has a tick and a started one a progress line. "All lessons" goes back to the Learning Center. On a computer the list keeps in view, scrolls on its own and is brought to the lesson playing without moving the page.
- **Going to another lesson is not a reload.** The next lesson is fetched while the pointer rests on it. The list is the same for everyone on a side, so it is sent once and kept by the browser; it is sent again only after a lesson or category changes (the Learning Center's cache version is in its name). The person's own progress comes with every lesson.
- **Lesson notes are written by staff** in the video form's rich text editor (headings, bold, lists, quotes, links), in the field that was the description, so no column was added and search still finds their words. They are cleaned on the server before they are kept (`LessonNotes`, through SafeHtml) and again when shown. Notes from before stay plain paragraphs until saved again. A lesson with no notes shows no notes section.
- **Removed from the page:** the Your progress, Details and Previous/Next cards and the Related videos grid, which the list and the header now cover.

## D130 — Personal and Business details, each with its own Edit; everything sent for KYC on the account page (2026-12-25; its font change is reversed by D132) — **amends D128's single pop-up; extends D106**

**Asked for by the Project Owner on 2026-12-25**, after reviewing D128 live: a separate Personal Details and Business Details section on both the partner and the vendor page, each with its own Edit, every piece of registration and KYC information shown, "Not provided" where something is missing, and the English font set to the system font.

- **Two cards, two Edits.** Personal details and Business details each have their own Edit button, which opens D128's pop-up with only that card's fields. The header's "Edit details" button is gone. Account type and Package keep their own buttons.
- **Every field is always shown**, empty ones as "Not provided", so a record fills in by itself as people register and send KYC:
    - Partner Personal details: legal name, date of birth, country, address, ID number, the country that issued the document, sign-in mobile and email, sign-in status.
    - Partner Business details: business name, mobile, email, address, website, trade licence number, TIN number, BIN number.
    - Vendor Personal details: full name, date of birth, country, address, ID number, email, mobile, alternative mobile.
    - Vendor Business details: name, type, contact number, email, website, registration number, business and warehouse addresses, trade licence number, TIN, BIN, when the account was opened, description.
- **From KYC:** the date of birth and the identity document's number come from the identity document sent (National ID, Passport or Driving Licence, D106), and the trade licence, TIN and BIN numbers from the business documents. A number is shown masked; "Show full value" reveals it through the existing recorded route, to those allowed to read sensitive values. A vendor's own trade licence and TIN on the profile show first.
- **Website, not domain.** The website and the domain are one address. Business details shows the websites Banij has set up, by their domain; clicking one opens its page in the admin panel. More than one shows the first and "+N more". Before a website is set up, nothing is shown. The preferred domain is no longer edited from the account page (the activation review keeps its own edit). A vendor's own website opens in a new tab.
- **Addresses read on one line**, their parts joined by commas, on both pages and the activation review.
- **A partner's business address is edited in the Banij format right under the business name**, with no tick box, whatever the account's status; before, only a partner being set up could change it. Left empty or unchanged, it stays as it is. An active account's change is kept in the same address book entry and recorded with the reason (`account.business_address_updated_by_staff`).
- **A vendor card saves only its own fields:** whatever the pop-up leaves out keeps its value on record. The vendor's country is edited with the personal details.
- **The KYC tab shows everything sent**, under the KYC card: the latest round that holds anything, group by group as on the review page, read-only. Each file has View and Download, through the routes that authorise and record every access; a vendor's file can now be downloaded too (`supplier_kyc.document_downloaded`). Deciding stays on the review page.
- **The system font for English** across the web: San Francisco on Apple, Segoe UI on Windows, Roboto on Android, in the app, the error pages, the "page did not load" box and the print controls. Bangla and the Taka sign keep Li Ador Noirrit. Printed invoices, labels and the bill PDF keep Poppins, embedded, because a printed or PDF document cannot rely on the reader's own font.
- **Still open:** whether home addresses become editable in the Banij format (a vendor would need a new address type).

## D131 — Vendors supply Banij: their own prices and stock, accepted orders, paid on Banij's approval (2026-12-26) — **amends D25 🔔 (architecture-locked: financial ledger, payment direction, wallet settlement — approved by the Project Owner); amends the settlement and return rules recorded with D25**

**Asked for by the Project Owner on 2026-12-26** ("Update and Finalize the Existing Banij Vendor System", 19 points). A vendor is an independent supplier: it sells to Banij at its own supply price, and Banij alone deals with customers, partners, selling prices, the warehouse and delivery. Four read-only audits came first; the owner then chose, for each open question, the recommended option.

**Owner decisions**

- **Pay rule (locked areas, approved):** a vendor earns when Banij approves the goods it received: agreed rate × approved quantity, settled into the vendor wallet automatically. Customer delivery and customer payment no longer decide it. Customer returns never reverse a vendor payable; only an approved supplier return, a verified defect, an incorrect supply or a staff adjustment does, with any shortfall recovered from later earnings.
- **Delivery Success Fee:** no longer charged to vendors on new orders. Fees already charged stay.
- **Payables already open** when the money release ships finish under the old rule (delivery and payment, settled by staff). Everything allocated after it uses the new flow. Nothing is settled without its proof.
- **A vendor price above Banij's selling price** is allowed. Staff see "Below cost" when choosing a vendor, and checkout never picks such an offer by itself.
- **Push notifications:** Banij has no push service; the app keeps reading its notifications, which now carry a link. Push is separate work with the app developer.

**Releases**, each tested on the owner's local site and approved before it goes live: 1 prices, stock and fixes; 2 order flow (accept or reject every allocation, Allocated through Handed Over, Banij's collection and verification with full, partial or rejected receipt, approved quantity into the warehouse, restock requests); 3 money (the pay rule above, supplier payable adjust and cancel, wallet totals, dashboard); 4 purchase invoices.

**Release 1 (this decision's first part)**

- **The vendor sets its own supply price** on My Products, in force at once, per offer (so per variant). Each change is a new price version with the vendor named (`changed_by_supplier_id`) and an audit entry; history stays append-only. Banij's platform rate, and its wholesale, partner and retail prices, are not touched. An order line keeps the price version it was allocated at.
- **The vendor gives its own stock count**, in force at once: what it physically holds. Units held for Banij's orders (reserved and committed) stay held; available = count − held; a count below the held units is refused. It is a `supplier_update` movement. A request of the old kind still pending is closed as `superseded`, so a later staff approval can never overwrite it. The page shows In stock, Held for orders and Available, and asks in a pop-up.
- **Available or unavailable for supply:** the vendor's own switch (`is_available`), separate from staff suspension. An unavailable offer takes no new allocation (checkout and staff allocation both refuse it); staff see "Unavailable" wherever vendor products are listed.
- **A declined order is given back whole:** when the vendor declines, or staff cancel or fail a commitment, the commitment ends, held stock goes back, the pending payable is cancelled, the allocation is released and the line returns to staff for another source. Before, a decline left the allocation and its payable live. The expiry sweep uses the same step.
- **New-order alerts:** a vendor is told when it is given an order line, in the panel, by email, and by SMS while the new "New order for a vendor" text is switched on. Every vendor notification now opens the page it is about (bell, email button, and a `link` field for the app).
- **The mobile app** gains `offers/{offer}/rate`, `availability` and `stock`, and the fields `is_available`, `reserved_quantity` and `by_vendor`. The older `stock-updates` request still works until the app moves over.

**Release 3 (money, first part)**

- **Paid on Banij's approval.** Every payable made from now on is on the `goods_approval` earning rule (`supplier_payables.earning_rule`, locked once written). When Banij approves the collected goods, the vendor earns the agreed rate × the approved units, and the money goes into its wallet as withdrawable money in the same transaction as the check (`PaySupplierForApprovedGoods`), named by the check (`supplier_goods_receipt_id`). Units Banij did not approve are taken off as a `not_approved` reversal; the payable's figures are never edited. Once paid, the vendor order is Completed. A payable on hold is not paid until a person releases it.
- **A payable on hold goes on with its order (found 2026-12-28).** A purchase whose payment arrives after its stock was let go is put on hold, and what Banij owes its vendors with it. When staff let the order go on, those payables come off hold in the same transaction (`ReleaseSupplierPayableHold`): the customer's payment, and a delivery, are noted on them, and goods Banij approved meanwhile are paid for at once. Until then nothing ever took one off hold, so its vendor was never paid.
    - **A line checkout gave a vendor stays the vendor's.** It is set aside at the vendor again, under the agreed rate, unless its goods are with Banij already; it was taken from Banij's own stock, or refused where Banij has none. With too few left at the vendor the order goes on only with sources staff picked for the whole line, and otherwise stays on hold. One the vendor turned down is Banij's to fill, as before. A line staff gave to vendors, or to vendors and warehouses together, goes on with those too.
    - **Those left behind:** `php artisan vendor-payables:on-hold` lists every vendor payment on hold and only reads; with `--apply` those whose order went on are released as above. One whose order is still on hold waits with it, and one whose order was cancelled, returned or not delivered is left to staff.
- **When the order does not go ahead (found 2026-12-28; fix approved by the Project Owner, 2026-12-29).** Its order cancelled, never paid or not delivered, a change that replaced the line, or staff giving the line to another source: where the goods are decides what becomes of the vendor order (`WithdrawSupplierCommitment`). Until then goods Banij approved were never paid for once their order was cancelled, and a vendor could go on preparing goods nobody would pay for.
    - **Still with the vendor:** withdrawn. The vendor order and its payable are cancelled, what the vendor had set aside is its own again, and the vendor is told in the panel and by email. It reads that Banij no longer needs the goods, never who ended the order or why. A vendor is also told when staff cancel its order.
    - **With Banij, or on their way there:** the vendor order stands. Banij's check decides, and pays for the units it approves at once, on a held order too. What Banij approved is its own and goes into its stock by itself (`KeepApprovedGoods`): a stock order's warehouse, else the default one. Staff do not count it in by hand.
    - **A payable on the older rule** is earned by delivery alone, so it ends with its line, as before.
    - **A line whose goods a vendor has** goes to another source only once staff cancelled that vendor's order, and not at all while Banij checks the goods; the line of an ended order goes to nobody. A change cannot touch a line whose goods are being checked.
    - **A vendor's ready stock is kept until the handover** when staff give it a line; it was kept for 15 minutes, as a cart is, and could be sold twice.
    - **Two things at once** are settled in one order: vendor orders, order, payables, vendor wallet, business wallet, each locked and read again. An Accept that arrives after the cancellation is refused in plain words, in the panel and in the app.
    - **Left behind before the fix:** an hourly sweep (`WithdrawLeftOverCommitments`) withdraws vendor orders nobody needs. `php artisan vendor-orders:left-over` lists them and those a person has to look at, such as a payment cancelled although Banij has the goods; it only reads. No money is paid for these by itself.
- **Payables made before this release** keep `delivery_and_payment`: delivered and paid for, then settled by staff, as before. A customer return still reverses only these.
- **Customer returns never touch a goods-approval payable.** Goods Banij bought from a vendor come back into Banij's warehouse (the returned, damaged or quarantine bucket), not the vendor's stock, and the vendor keeps its pay.
- **So do parcels the courier brings back (found 2026-12-29).** Goods Banij approved and a courier could not deliver went into the vendor's stock although Banij had paid for them, or were counted nowhere where staff had chosen the vendor. Counted in, they now arrive in Banij's default warehouse, available or damaged, up to the units approved (`BoughtVendorGoods`); the vendor's stock and pay stay as they are.
    - **Part vendor, part warehouse:** the warehouse's units are counted first, then the vendor's.
    - **Banij's own units set aside for the same line** never left the shelf, so they go back on sale: when the parcel leaves (next point), else with the parcel. All of those the vendor's replaced, also where the customer kept some of the vendor's.
    - **Sent again,** the goods leave Banij's warehouse, and come back to it if that fails too.
    - **Counted in once:** an order that ends after its parcel came back does not add them a second time (`KeepApprovedGoods`).
    - A payable on the older rule is as before: the units go back to the vendor.
    - **Received before the fix:** `php artisan courier-returns:bought-goods` lists what is still in a vendor's stock, was counted nowhere, or was never expected back. It only reads; staff count the shelf and correct the figures.
- **Banij's own units go back on sale when a vendor's leave in their place (found 2026-12-29).** A paid line keeps Banij's own stock set aside while a vendor staff chose supplies it. Once the order was delivered those units stayed in processing for good, though they never left the shelf. They now go back the first time the parcel is recorded as having left, as many as Banij approved of the vendor's (`ReleaseUnitsVendorReplaced`): on sale, or to what was set aside for the business if they came from there.
    - **Not when Banij approves the goods:** until the parcel leaves, staff may give the line to another source, and it falls back on Banij's own units. **Not on delivery:** that may be days later, or never.
    - **Once for each hold, and for good.** A failed delivery, sending the order again, a cancellation, a partial delivery and a return leave them alone; from then on only the vendor's goods come back or go out again, and what is left of the hold.
    - **A parcel already out** is settled at its next delivery step. An order delivered before this is not.
    - **Delivered before the fix:** `php artisan vendor-orders:stuck-stock` lists the units still set aside, by order and by product, with what staff added by hand since. It only reads. Units `courier-returns:bought-goods` lists are left out, so no unit is in both lists.
- **No Delivery Success Fee** on a goods-approval payable.
- **Claim back:** staff with `supplier_payable.approve` (and their password) take units back off a paid payable, with a reason, e.g. goods found faulty. A `vendor_claim` reversal, the units × the agreed rate, taken out of the vendor's withdrawable money; what the wallet does not hold is recorded as recovery and taken from the vendor's next earnings. The vendor is told.
- **Wallet totals:** the vendor's wallet, dashboard and app show payable figures net of what was not approved or claimed back, plus Total earned and Total withdrawn (`SupplierEarnings`).
- **Stock orders:** staff with `supplier_stock.edit` order units from a vendor for a Banij warehouse, from the vendor's product page under Offers (Order stock). It is a vendor order with no order line (`warehouse_id`, `requested_by`), and its payable names it (`supplier_fulfilment_commitment_id`, raised as `stock_order`, always paid on approval). A ready-stock offer's units are held at once (`stock_order_held`), leave the vendor at the handover and come back if the order is rejected or cancelled (`stock_order_released`). The vendor accepts, prepares and hands it over as any vendor order; staff collect and check it from Products & Offers → Stock orders; the approved units arrive in the warehouse's available stock (the check records the movement) and the vendor is paid for them at once.
- **Cancel a payable from its page:** staff with `supplier_payable.approve` (and their password) cancel a payable not yet earned, with a reason; the vendor order behind it is released with it (held stock back to the vendor, an order line back to staff for another source). Once the goods are with Banij, the check settles it instead; a paid payable is corrected by Claim back.
- **Dashboard earnings:** a payable on the new rule counts on the day Banij approved the goods, net of the units not approved; an older one on its delivery day, as before.
- **The staff vendor-order panel** reads one shared shape (`StaffCommitmentSummary`) on the order page and on a stock order's page.

**Release 4 (purchase invoices)**

- **A purchase invoice for every vendor payment:** written in the same transaction as the wallet credit, whatever rule the payable is on (`supplier_purchase_invoices`, `IssueSupplierPurchaseInvoice`). It names Banij as the company that wrote it and the vendor as the party that supplied the goods; it lists the product, the units still standing on the payable, the agreed rate and the total, which is exactly what the wallet entry credited, and it names that wallet entry, the order or stock order, the payable and the day Banij approved the goods. It says it was written by Banij on the vendor's behalf.
- **Numbered** `PINV-<year>-<six digits>` from its own sequence (`supplier_purchase_invoice_numbers`). **Final** in the database: never updated, never deleted. A later Claim back is a reversal on the payable and does not rewrite the invoice.
- **Where it shows:** the vendor's Finance → Purchase invoices (list, the document, Print, Download PDF) and a View invoice button on a paid payable. Staff see every vendor's under Finance (needs `supplier_payable.view`). The app gets `purchase-invoices`, one invoice, and its `pdf`. The PDF is always in English, like Banij's other documents; the screen follows the reader's language.
- **Payables paid before this release** get their invoice when the migration runs, oldest first, for the amount their wallet entry credited.

**Vendor panel, as the owner approved it (2026-12-26)**

- **Switching a product back on is Banij's call.** The vendor switches a product off at once; switching it back on is a request (`supplier_offers.availability_requested_at`, `_note`). Staff see "Asks to be available again" on the vendor product page and Make available, or Keep unavailable with a reason (`DecideOfferAvailabilityRequest`); the vendor is told either way. The list says Unavailable, or Waiting for Banij once asked. The app's `availability` endpoint behaves the same.
- **An unavailable product takes no new stock**, and staff cannot approve a new batch onto it.
- **Stock and price are changed only on a product's own page**; the Stock & availability page is an overview that opens each product. No bulk select or bulk upload (owner's choice).
- **Notifications** are behind the bell in the top bar only, no longer in the sidebar.
- **Withdrawals hold the payout methods** on a tab, with Withdrawable, In progress and Paid out figures, as the Partner panel does; Payout methods leaves the sidebar.
- **Addresses** are the Partner panel's list: search, a type filter, and Edit, Make default and Archive on each row.
- **The dashboard** follows the Partner dashboard: the period's figures, an Orders and earnings chart and a breakdown of the vendor's orders, best-selling products and recent orders, then orders, products and finance (with Total earned and Total withdrawn) and the latest wallet transactions.

## D132 — English is always Poppins and Bangla is always Li Ador Noirrit, everywhere; no page is ever left white (2026-12-26) — **reverses D130's system font; extends D6**

**Asked for by the Project Owner on 2026-12-26**: "English Font: Poppins. Bangla Font: Li Ador Noirrit. These fonts must be mandatory across the entire software." D130 had read "Use English Font system Font" as the device's own font; the owner meant Banij's English font across the system.

- **Poppins for every English word, Li Ador Noirrit for every Bangla one:** the app (`--font-sans`, `--font-bangla`), the error pages, the "page did not load" box, the print controls, and every email. A Bangla page or email names Poppins right after Li Ador Noirrit, so its English words and digits are Poppins too. Printed documents and the bill PDF already embed Poppins.
- **One list, never the language:** every page uses the same list (`--font-sans`, which `--font-bangla` and `--font-mono` now point at); each character takes the first face that has it, so the browser's, the device's and the page's language never change the face. The `:lang(bn)` switch is gone. Form controls, codes and references take the page's face (codes with figures of one width). Li Ador Noirrit is declared for the Bengali block only, covers every weight (100 to 900, so no browser fakes a medium or a bold), and its regular face is preloaded with the page.
- **Emails load Poppins** from `/email-fonts/poppins/{style}` (regular, semibold, bold), sent as a font any mail app may load, like Li Ador Noirrit's (D6). A client that drops web fonts falls back to the system faces as before.
- **Enforced:** `tests/Feature/Ui/BanijFontsTest.php` fails the build if any other face is put first.
- **No page is ever left white.** On 2026-12-26 a broken admin skeleton file (from D130's re-trace) made every admin page opened from the menu go white until reloaded; #292 restored the file. Since then:
    - a skeleton that names an element it does not have draws nothing instead of throwing, and every shipped skeleton file is checked by `resources/js/lib/skeleton/shipped-files.test.ts`;
    - a page that fails while it is drawn shows a Reload screen in place of a white one, and the next page opened starts afresh;
    - a page whose code is from a build replaced by a deploy is loaded again by itself, once, never twice in a row.

## D133 — Anything missing on an account page can be filled in from its card's Edit; Account type and Package drawn as the details cards (2026-12-26) — **extends D130**

**Asked for by the Project Owner on 2026-12-26**: "If there is not any provided information for the partner account, when we click the account, we can provide those information. Same goes for the vendor."

- **Every field on Personal details and Business details can be filled in from that card's Edit.** Partner personal: date of birth (always offered now), National ID number, and the owner's home address in the Banij format (kept in the account's address book as its residential address, `account.home_address_updated_by_staff`). Partner business: trade licence, TIN and BIN numbers, beside the business address. Vendor personal: date of birth and National ID number; vendor business: BIN, beside the registration numbers already on the profile.
- **KYC numbers go into their KYC** (owner's choice): typed here, each is recorded as their KYC answer through the same on-behalf path as Manage KYC (`kyc.value_recorded_on_behalf`, the value never in the log), into the document they chose or the National ID. Only while the round is open (draft or sent back); once it is sent for review or approved, the field is locked and says so in the box, and a verification update is the way to change it. A field the KYC does not ask for says that instead. What the round holds shows masked in the box; left empty, it stays.
- **Account type and Package are drawn as the cards above them:** labelled fields (Package, Status, Amount paid, How it was given, Ends on) and the same outlined buttons with an icon (Change, Assign a package, Remove package).
- **A vendor's home address in the Banij format (2026-12-27, owner: "yes do the vendor home address in Banij format").** The vendor's Personal card Edit has the same Banij address fields as a partner's, kept in the vendor's address book as its residential address (`supplier_addresses` type `residential`, allowed by migration `2027_03_23_100000`), with the profile's text column written from it. An older typed home address is shown until a Banij one replaces it; left empty, it stays.

## D134 — Staff may type in identity and business numbers their KYC never asked for, or after activation (2026-12-26) — **extends D133**

**Asked for by the Project Owner on 2026-12-26**: "even if not asked after activation we can manually enter those infos", about the ID document, National ID number, trade licence, TIN and BIN fields that D133 locked with "Not asked in their KYC".

- **Typed in where the KYC cannot take it:** when their KYC never asked for a number, or its round is closed (sent for review, approved, after activation), the number staff type into a card's Edit is kept as typed in by staff (`staff_entered_details`: one value per field, for a partner or a vendor, encrypted at rest). Typed again, it replaces the one kept. Each change is recorded with the reason (`account.details_entered_by_staff`, `supplier.details_entered_by_staff`), the value only ever masked in the record.
- **The KYC still comes first:** while the round that asks for it is open, the number goes into their KYC as in D133. A number their KYC already holds is never overwritten from here: its box shows the masked value and stays locked ("Already given in their KYC"); a verification update is the way to change it. _(Since D164 a partner's trade licence number may be corrected.)_
- **Every identity document is offered:** National ID, Passport and Driving Licence, whether or not their KYC asks for it; the number is kept under the document chosen and shown under its name ("Passport number").
- **Shown on the cards** where the KYC holds nothing: masked, revealed only to staff who may see sensitive KYC values, every reveal recorded (`account.entered_detail_viewed`, `supplier.entered_detail_viewed`).
- A vendor's date of birth typed here must be a past date.
- Erasing an account or a vendor (§5.3) deletes what staff typed in for it, as it deletes their KYC values.
- The "Leave blank for a term that does not expire." line under Assign a package → Ends is removed (owner, 2026-12-26).

## D136 — Three lifetime packages, built and changed in the package editor; current customers moved to the new Pro on purpose (2026-12-26) — **extends §8.1, §8.3; amends the package editor and D29/D30's package settings on cards**

**Asked for by the Project Owner on 2026-12-26**: three packages, Banij Wholesale (basic), Banij Pro (best value) and Banij Enterprise (highest), all lifetime, "within what Banij has to offer", with no feature that does not work; "make the whole package customizable"; and every current customer, all on Pro, moved to the new Pro automatically with nothing else about them changed. Prices: Wholesale ৳990, Pro ৳49,500, Enterprise ৳99,500.

- **The packages.** Wholesale: wholesale buying, premium support, training videos, the owner's login only. Pro: everything in Wholesale, plus a website set up by Banij, domain and hosting free for 12 months, unlimited products (Banij packs and delivers), product photos and videos, 2 staff logins (besides the owner's own), one-to-one support. Enterprise: everything in Pro, plus a dedicated manager, a $200 ad budget, 2 websites, domain and hosting free for 24 months, unlimited staff logins. Outside stores are not offered: D30 closed connecting them. The services Banij gives by hand (free product content: promotional photos and videos, premium support, one-to-one support, a dedicated business consultant (never "account manager"), an ad budget in whole US dollars "to promote your business") are settings of their own under "What Banij does for them", so each account on a package carries what it is owed; the ad budget is always a figure, never Unlimited. The training videos are every partner's, whatever their package.
- **What a card says** is set in the editor: a badge such as "Best value" (English and Bangla), the package it builds on ("Everything in Banij Pro, plus:"), its own lines in order in English and Bangla, and the short line in Bangla. With no lines written, the card shows lines worked out from the package's settings. A lifetime package's card says "One-time payment · yours for life". Words only: what a package grants is still its settings.
- **The editor** is the coupon forms' side panel with the card beside it as partners see it. It offers only the settings Banij checks (wholesale buying, Partner Selling, websites, free domain and hosting and for how long, products, logins); SMS, courier, fulfilment, report access, orders per month, API access, support level and outside stores are no longer offered or shown to partners. A limit is a number, 0 for none, or Unlimited said with its own switch: a blank box had read as unlimited and saved as none. Staff logins are counted without the owner, as the package keeps them. A package can be copied, off sale and not listed until looked over.
- **Fixed with it:** taking a package off sale no longer empties its settings and charges; a package with no grace days saves 0, not nothing.
- **Moving up from a lifetime package costs the difference** between the two packages (the price of the one held comes off, never more than the new one costs). A lifetime package bought from a term that ends never ends.
- **Partners choose** from one card per package, the badged one outlined, and a table under the cards comparing every package in detail, what each has and has not, with each column headed by the package's name, price and length and ending in its Choose button, in groups: buying, selling (Partner Selling, Banij packs and delivers, products, own selling price, cash on delivery and online payment, taking orders themselves, fake order protection, profit to the wallet), website (set up by Banij, how many, free domain, free hosting, discount coupons, Google/Facebook/TikTok ad tracking, order updates to customers by SMS and email), content and training, team and support (logins, premium and one-to-one support, dedicated business consultant), growth (ad budget). Every row is read from the package's settings; the rows that come with Partner Selling or a website are what Banij already does for everyone who has it. Logins are said as "staff logins" and count staff only, the owner's own login not counted (owner, 2026-12-26): Wholesale none, Pro 2, Enterprise unlimited. Change your package shows the same cards.
- **Old packages are removed** (owner, 2026-12-26): `lineup` retires every package other than the three with the editor's Archive (gone from every list for good; the records that name it still read). One that a customer is still on, or that a KYC rule names, is taken off sale and off the list instead, and the run says why.
- **Current customers are moved on purpose, never by editing the package** (§8.3 still holds): `packages:apply-terms` gives a package's current customers its terms as they are now, in place (their websites hang on the subscription), never lowering a limit or taking a facility away, ending nothing on a lifetime package (renewal due and grace return to active; unpaid renewals for it are cancelled), charging nothing and sending nothing. The old copy and dates are kept in the audit log under one batch, which undoes it. Terms that ended or were cancelled, ones not paid for, and accounts part way through a change are skipped and listed.
- **On the live site** through two workflows, after a deploy: `packages` (dry run, counts only; the full list stays on the server) and `packages-apply` (a database backup first): `lineup` turns the package current customers are on into Banij Pro in place and makes Wholesale and Enterprise; then `terms` moves the customers. Charges and the lowest coupon price stay for the owner to set.
- **A paid package only moves up** (owner, 2026-12-26): a term for a package with a price above nothing, however it was got (bought, assigned, paid outside), is never cancelled by the partner and never moved down, on the web or in the app; the change screen offers only bigger packages, and "Change package" is "Upgrade package", shown only while a bigger one is on sale. Cancelling and moving down stay for a free package. Banij staff removing a package (D135) is not this.
- **Your package** shows the partner's package as its card: name, status and badge, when it started, Lifetime, what was paid and how it was got, then every line of its card and of the packages it builds on, under "What you get". The open list of every setting (outside stores, SMS, API access and the rest) is gone. When the term holds something other than the package says today (§8.3), the lines are worked out from the term instead.
- **The core services are named on the cards** (owner, 2026-12-26): Banij Wholesale opens with "Wholesale Buying: buy from Banij at wholesale prices"; Banij Pro reads "Everything in Banij Wholesale, plus:" and opens with "Partner Selling: Banij packs and delivers every order"; Banij Enterprise reads "Everything in Banij Pro, plus:" and only what it adds. Partner Selling is never Banij Wholesale's. The comparison's groups are Wholesale Buying, Partner Selling & Fulfillment, Website & Marketing, Content & Learning, Team & Support and Business Growth, each core service with a row of its own. In Bangla, Wholesale Buying is পাইকারি কেনাকাটা (the menu's পাইকারি, not হোলসেল) and Partner Selling পার্টনার সেলিং.
- **Choosing:** once a package is chosen, only it is outlined, filled and tinted in the table; the badge stays on the "Best value" card.
- **Still open (later releases):** Content Library only for Pro and Enterprise; a manager chosen per Enterprise partner and shown to them; recording the ad budget given and spent; one-to-one tickets first in the queue; one partner's own extra limits.

## D137 — Staff may restrict single features of a partner or vendor without suspending it (2026-12-26) — **extends §5.3 and D114; suspension unchanged**

**Asked for by the Project Owner on 2026-12-26**, in a brief for a feature-level restriction system. Owner choices the same day: customers are restricted by staff, Banij-wide by mobile number from an order's customer panel (a later release; D53 stands, no customer list); there is no "Credit Product" feature, so none is offered; Storefront Access stops new orders only; vendors get support tickets (a later release); and the support system is never called "Banij Care", only support tickets.

- **What can be restricted.** A partner: Wholesale Ordering, Partner Selling, Website Management, Storefront Access, Product Publishing, Product Management, Manual Order Creation, Order Modification, My Products, Wallet Withdrawal, Content Library, Coupon Management, Team Management. A vendor: Product Submission, Product Modification, Price Modification, Stock Management, Product Supply, Withdrawal Requests. Staff are offered only what the account can use, by its package and what it has (no website, no Storefront Access; no staff allowance, no Team Management). One already restricted is always shown, so it can be changed or removed.
- **Only new activity stops.** Existing orders, fulfilment, couriers, deliveries, returns, refunds, settlements, money coming in, balances, packages, products and records go on as before. Partner Selling stops new Partner Selling products being added to a website; Storefront Access keeps the website open to browse and refuses new orders, as a paused shop does; Order Modification stops the partner changing or cancelling an order (confirming and returns go on); Product Supply keeps the vendor out of new sourcing, while orders already assigned carry on.
- **Enforced on the server, from one place** (`FeatureRestrictions`), on the route (`restricted:{feature}`, web and mobile) and inside the Actions reachable from more than one place (withdrawals, wholesale placement, publishing, adding a product to a website, orders by hand, the storefront checkout, vendor sourcing). It only adds a refusal on top of package, status and role, so lifting one never grants more. A restricted page is drawn with its own heading and menu holding only the locked state; none of its data is sent. Whether one is in force is read from the clock every time: it ends on time whether or not the minute sweep, which records the end and tells the account, has run.
- **Suspension comes first.** A suspended account stays as suspension has it; a restriction never replaces the status, and the "Restricted · N" pill sits beside it.
- **Managing them** (staff with the new `account.restrict` or `supplier.restrict`, never on their own account): the Restrictions panel on the partner's or vendor's page; several at once, each for 24 hours, 3, 7, 15 or 30 days, a custom date and time, or until removed; a reason required every time, staff-only; a new end for one (extended or changed, counted from now); remove one or several. Wallet Withdrawal, Storefront Access and a vendor's withdrawals ask for the password first (D91). At most one open restriction per account and feature; applying twice changes nothing.
- **History and audit.** Rows are closed, never deleted (`feature_restrictions`); every change, with who, when, before and after and the reason, is in the audit log (`restriction.applied`, `.extended`, `.changed`, `.removed`, `.expired`). The panel shows what is in force and the history; the partner and vendor lists show the count.
- **What the account sees.** A lock beside each restricted menu entry; the locked state or a notice on the page ("Access Restricted", one line, when it ends, Contact Support, which opens a new support ticket); a summary on the dashboard; one notice per change, by bell and email, in their language, never with the reason. The mobile app gets the list in `GET /auth/me` and `403 feature_restricted`.
- Erasing an account or vendor (§5.3) deletes its restrictions with the reasons staff gave.
- **Release 2, vendor support tickets (2026-12-27).** Vendors open and follow support tickets from their own panel (Support in the vendor menu), the same tickets, queue, conversation, rating, email and SMS partners have; open to any vendor that can sign in, approved or not. A ticket is a partner's or a vendor's, never both (`support_tickets.supplier_id` beside `business_account_id`); a vendor is one login, so its messages, rating and reads are the vendor's own and name no user. A vendor's ticket may point at a catalogue product only, never a partner's records. Staff see them in the one queue marked Vendor, with the vendor's card beside the conversation, and answer to the vendor. Contact Support on a vendor's locked page opens a new vendor ticket. The vendor app has the same endpoints as the partner app's (`/api/mobile/v1/supplier/support/tickets`).
- **Release 3, customer restrictions (2026-12-27).** Staff restrict a customer Banij-wide by mobile number from the customer history panel of one of their website orders: Order Placement, Cash on Delivery and Coupon Usage, each for its own length, under a reason, with the same panel, history and sweep partners and vendors have. A customer has no account, so the number is what a restriction belongs to (`restricted_customers`, kept by the block list's keyed hash with the number encrypted beside it; a `feature_restrictions` row now belongs to exactly one of a partner, a vendor or a customer). Every Banij website's checkout refuses only that, in codes storefronts already handle, so no storefront release is needed: a new order is `order_not_accepted` (the blocked-number words), cash on delivery is `payment_method_unavailable` and the quote's `cod.eligible` is false for that number, a coupon is `coupon_not_applicable` with reason `customer_restricted`. A partner taking an order by hand is told in plain words. Orders already placed carry on, and orders from a partner's connected store are not refused (they were taken elsewhere). Who may: the new `fraud_protection.restrict` permission (Admin and Order Manager, the people who keep the block list). Nobody is notified; the partner's Customer page and the panel show what is in force and until when, never why.

## D138 — A wholesale order can be paid part from the wallet and the rest online (2026-12-26) — **amends D34 🔒 (architecture-locked: wallet settlement — approved by the Project Owner); uses D71's way of setting money aside**

**Asked for by the Project Owner on 2026-12-26:** "If a partner has an insufficient wallet balance, allow them to select Wallet Payment, automatically apply their available wallet balance, and pay the remaining amount through the existing online payment gateway." Raised before it was built, because D34 said a new order is paid in full through a gateway or from the wallet for the whole total. The owner chose, for each question, the recommended option.

- **When.** The wallet cannot cover the order but has something to spend. Then the checkout offers it as a box to tick beside the gateways ("Use ৳6,000 from your wallet and pay the rest online"). A wallet that covers the order is chosen as before; a wallet with nothing to spend is greyed out as before. Not ticked, the whole order is paid online as before.
- **How much.** All the wallet can spend now (platform credit first, then withdrawable money, as any spend), and a gateway the rest. The page shows Order total, Wallet balance, Paid from wallet and Pay online, every figure worked out on the server. The page sends back the wallet's part it showed; a different figure is refused ("Your wallet balance changed…") and nothing is placed.
- **No new fee.** Banij charges no gateway fee at wholesale checkout; the part paid online shows only a foreign gateway's conversion note, as any online payment does (owner, 2026-12-26).
- **Two payments, one order.** The order's payment is the online part. The wallet's part is a payment of its own (`payments.wallet_part_of_payment_id`), for the same order. Every line of the order, the discount and the tax per rate are shared between the two in proportion to what each pays, so each payment and its invoice add up on their own and together carry the order once, to the paisa (`SplitPaymentQuote`). The order has an invoice for each.
- **Set aside, then spent.** When the order is placed the wallet's part is reserved in the wallet, so it cannot be spent twice while the person is at the gateway. It is spent only when the gateway confirms the online part, in the same transaction that marks that payment paid, or neither is paid (`SettleWalletPart`). A repeated confirmation spends nothing again.
- **Declined, cancelled or out of time.** The same as a payment paid wholly online (owner, 2026-12-26): declined or cancelled at the gateway, the wallet's part goes back at once and the order is cancelled; a person who never comes back gets it back when the payment window closes. Money the gateway confirms after that is held for staff, as any late payment is (§26.4). _(Since D146 it goes to the business's wallet by itself.)_
- **Paying the rest from the wallet.** An order still waiting may switch its online part to the wallet when the wallet can now cover it; what was set aside is spent with it.
- **By hand.** Staff cannot mark the wallet's part paid on its own, nor an online payment whose wallet part was already given back: they refund the online money instead. _(Since D146: once the order is cancelled, marking the online payment as paid gives its money back.)_
- **Refunds.** Cancelling a paid order, an undelivered or partly delivered order and a change that costs less return money out of every payment the order has, newest first (D71): the wallet's part goes back as the kind of money it was spent from, and the online part as withdrawable money (D34). A return's refund comes out of whichever of the two can carry it.
- **Order changes (D71)** work from everything the order holds, both parts included.
- **Shown.** The partner's order page shows "Set aside from wallet" and "Pay online" until it is paid, then "Paid from wallet" and "Paid online", and the wallet part's own invoice. Staff see the wallet part's amount, status and reference on the order.
- **Mobile app.** The checkout carries `wallet_part`; confirming takes `pay_part_from_wallet` and `wallet_part`, placing takes `wallet_part` (MOBILE_PAYMENTS.md).
- **Built so other purchases can use it.** The wallet part is not tied to orders; package payments may use it later under a decision of their own.

## D139 — A move up to a bigger package can be paid from the wallet, or part from it and the rest online (2026-12-26) — **extends D136; uses D138's way of setting money aside (architecture-locked: wallet settlement — asked for by the Project Owner)**

**Asked for by the Project Owner on 2026-12-26:** "when upgrading … do the payment from online or from wallet; if want to adjust balance from the wallet and remaining for online".

- **The upgrade checkout** offers, beside the gateways: **Wallet** for the whole price when its spendable balance covers it (chosen first then), greyed out with "Not enough in your wallet for all of it" when it does not; and, for a short wallet, **"Use ৳… from my wallet"**, the rest paid online, with the wallet balance, the part paid from the wallet and the part paid online shown before paying. The button says what is paid: "Pay ৳… from wallet", or the online part.
- **Wallet only:** the payment is recorded, the wallet debited once (ledger type PackageFeeDebit, keyed `order-wallet-payment:<payment>` so a refund finds it) and the payment marked paid under the same per-payment lock a gateway confirmation takes; the move up applies at once. No billing address is asked for.
- **Part wallet, part online:** D138's split. The wallet part is a payment of its own, its money reserved while the payer is at the gateway, spent only when the online part is confirmed, given back when it fails, is cancelled or runs out. A part-wallet payment always has a deadline (the configured one, else a day), so money is never set aside without an end. The sweep that closes overdue payments closes a wallet part only with its online payment and gives its money back; starting another move, or paying again, first gives back what an earlier unpaid attempt set aside. The part shown is checked again against what the wallet can spend when paying.
- **Who:** the wallet is spent by the account owner only (the permission to change the account), never by a staff member, whole or in part.
- **Never** for a wallet deposit line (money going into the wallet), and never for a payment of nothing.
- **Not yet:** the first package bought at sign-up, renewals (lifetime packages have none) and the mobile app's upgrade, which keep paying online.

## D140 — One Platform fee, in four separate rates, replaces the COD fee (2026-12-27) — **amends D40, D54, D55, D131 and D138 (architecture-locked: wallet settlement and payment direction — approved by the Project Owner); D36's receivable gains a line**

**Asked for by the Project Owner on 2026-12-27** ("Implement a complete, centralized Platform Fee Management System across Banij by replacing the existing COD Fee system…", then "Extend the centralized Platform Fee Management System to include vendors"). The plan below, with its three rules for the cases the request left open, was sent before anything was built and approved the same day. When the first release's screens were approved the owner added the rule for unpaid orders and put vendors next: "approved, build the vendor fee next and when order is not paid until its awaiting for payment new Platform fee will charge". The vendor screens were approved the same day, with "approved, build the wholesale fee next", and the wholesale screens with "approved, build the reports next".

**The four rates.** Each is switched on or off and set on its own, from 0% to 20%, in Admin → Settings → Payments.

| Rate                              | Who pays                        | Worked out on                                   | Taken when                               | Starts at          |
| --------------------------------- | ------------------------------- | ----------------------------------------------- | ---------------------------------------- | ------------------ |
| Partner Selling, cash on delivery | The partner, from their profit  | The products the customer kept, after discounts | The profit is paid                       | The COD fee's rate |
| Partner Selling, paid online      | The partner, from their profit  | The same                                        | The same                                 | 0%, off            |
| Wholesale buying                  | The partner, in the order total | The products, after discounts and coupons       | The order is paid                        | 0%, off            |
| Vendor                            | The vendor, from their payment  | Approved units × the agreed rate                | Banij approves the goods and pays (D131) | 0%, off            |

- **Worked out on products only.** Never on delivery, tax, the payment gateway fee, another fee or itself. The COD fee was taken on the delivery charge as well: at 1%, ৳1,000 of products and ৳100 of delivery now come to ৳10, not ৳11.
- **The payment gateway fee (D54) is another fee.** An order paid online may carry both, each on its own line. Neither replaces the other.
- **A partner website's customer sees nothing new and pays nothing more.**
- **Until it is paid, an order or payable is charged the rate in force. Once it is paid, its rate never changes** (the owner's rule above). Paid is what its own pages call paid: cash on delivery, when the partner's profit is paid, 24 hours after delivery; online, when the customer's payment is confirmed; a wholesale order, when its payment is; a vendor's payable, when Banij pays it. The rate it was paid under is then kept with it, the other payment method's rate included, in a record that is never changed (`platform_fees`). Every change of a rate is a new row with who and when (`platform_fee_rates`).
- **What is shown follows at once.** When a rate changes, the profits still awaiting payment are worked out again: the newest fifty with the save, any others within the minute. The payout works each one out again itself, so none is ever paid at an old rate.
- **It follows the products.** Products added or removed, a quantity, a price or a discount changed, a partial delivery, a return: the fee is worked out again on what is left, at the order's own rate. A changed delivery charge alone does not move it. Cancelled or fully returned, all of it goes back; partly returned, its share. What goes back is always at the rate the order was paid under.
- **Every fee taken or given back is a permanent row** (`platform_fee_entries`) that names what it came from: the wallet entry, the payable, the exchange. What was taken so far is compared with what the sale now comes to and only the difference is written, so nothing is taken or given back twice. The whole fee counts as taken when the sale is settled, even where the partner still owes part of the loss it left (D72).

**The three open cases, as approved.**

1. **The customer pays less at the door (D55).** The whole reduction comes off the products: ৳1,000 of products and ৳100 of delivery, ৳900 collected, is a fee on ৳800.
2. **A partner's own payment gateway (D36).** Banij never holds that money, so the fee is one more line of what the partner owes Banij for the order. That is fixed when the order is placed (D36), and its rate with it. No screen can turn this on today; it applies if one ever does.
3. **Exchanges (D35).** The partner pays what they would have paid had the customer bought the new product first: the fee moves with the price difference, up or down, at the original order's rate. ৳1,000 swapped for ৳1,300 adds ৳3; for ৳700 it gives back ৳3. While the original is unpaid that is the rate in force, and whichever of the two is settled first fixes it for both.

**What was there before.** A storefront order already paid when this goes live, or whose loss was already charged, has no fee record: it stays under the COD fee, still called that, and its pages, statements and reports read as they did. A cash on delivery order still awaiting payment on that day pays the Platform fee instead, never both. In the same way no wholesale order or vendor payable already paid before its release ever gets a Platform fee, and one still unpaid does. A vendor payable already charged the COD fee keeps that one and gets no other. The COD fee has no setting any more: such an order, and any exchange of it, keeps the rate it was paid under, which is kept with its profit.

**Vendors.** The goods are paid into the vendor's wallet in full, and the fee is taken out of that same money at once, as an entry of its own: 4 units at ৳1,000 and 1.5% are ৳4,000 in and ৳60 out. Adding a product, sending stock, accepting an order or withdrawing is never charged. When Banij claims units back, the fee on them is given back first, so a vendor who has already withdrawn the money owes what they were paid for those units and no more. The purchase invoice shows the fee as it was when Banij paid.

**Wholesale.** The fee is a line of the order, the last before its total: 10 at ৳500, ৳100 of delivery and 3% are ৳5,000 + ৳100 + ৳150 = ৳5,250. It is the same from the wallet, online or part of each, and each payment carries its own share of it (D138). The cart shows it under the subtotal with a "Total so far", because delivery, tax and a coupon are only known at checkout. When a paid order is changed (D71) it is worked out again at the order's own rate, inside the one amount the change asks for or gives back. When an order is cancelled, not delivered, partly delivered or returned, its share goes back inside the same refund, which says how much of it is the fee. So do the wallet entries. An order that only sends a partner their own stock has no fee.

**A wholesale order waiting for payment when the rate changes** is neither paid at the old rate nor changed under the buyer's eyes. Going to pay it closes it like any other nobody paid: nothing is charged, its stock and coupon are given back, its products stay in the cart, and the buyer comes to the checkout with the reason and the new total, to order again. A payment page opened before the change is honoured at the total it shows, because a gateway's amount cannot be changed once it is open. So when a page was opened, the gateway is asked first: paid there, the order is paid; when the gateway cannot say, the order is left as it is and the buyer is asked to try again in a moment. It is rare: such an order waits about fifteen minutes, or an hour once a hold on it is let go (D50). While staff have it on hold and its time to pay is over, nothing closes it: its buyer is told it is on hold, and the rate is looked at when it goes on.

**The report.** Finance → Platform fees shows what was collected, what was refunded, the two together (net) and what is still to come, for each category and record by record: over any days, and for one partner or vendor, category, payment method or order status. It is for whoever may see the dashboard's revenue (`report.view`). Collected and refunded are the fee's own permanent rows, each beside the payment, wallet entry or refund it moved with, so the report and the wallets agree. Pending is an estimate: what the fee would come to if every open order and payable were paid now, at the rate each would be paid under, on the day it was placed. A parcel that came back has none. An order paid under the COD fee is not in it.

**Banij's revenue** on the staff dashboard counts the Platform fees taken, less those given back, on the day each was. The COD fees of older orders are a line of their own, the partners' and the vendors' together. The partners' were never counted before, so earlier periods now read a little higher than they did.

**In four releases.** Settings and Partner Selling; vendors; wholesale; reports (a Platform fees page, Platform fees in revenue, the old COD fee setting removed). Each is shown to the owner before it is tested in full, and goes live only on their word.

## D141 — A New order opens in a popup over the page it was asked for on (2026-12-28) — **amends D68's "a full page, not a popup"**

**Asked for by the Project Owner on 2026-12-28:** "Update the Partner Panel's Add New Order functionality to open in a responsive popup instead of a separate page … Preserve all existing fields, features, validations, calculations, APIs, and business logic."

- **Every way in opens the popup:** New order on the orders lists, Repeat order on an order's page, and Create order on Unfinished orders.
- **It is the same form.** One component is drawn in the popup and on the page; the steps, prices, checks and what is sent are D68's, unchanged. Placing the order opens the order's own page, as before.
- **One screen** (owner, 2026-12-28: "Banij consistent UI and fit in one screen"). On a computer the customer and address, the products with the payment, and the summary stand side by side, 30%, 45% and 25% of the width (owner, 2026-12-28); a long order's products scroll inside their own card. The total and a full-width Place order end the summary. On a phone it is Banij's usual sheet from the bottom, one column, with the total and Place order in a bar that stays in view. The step numbers and help lines are gone, and the summary no longer lists the products a second time.
- **The mobile number** is Banij's shared phone field: the Bangladesh flag and +880, fixed, then the number. Only a Bangladeshi mobile is valid for an order a Partner places; the server refuses any other (owner, 2026-12-28).
- **Closing** asks first when something was entered, a click beside it does not close it, and it does not close while the order is being placed.
- **The address stays** (`/store-orders/create`): a bookmark, a refresh or "open in a new tab" finds the same form as a page.
- **Restricted (D137)**, the popup shows the locked state and the server refuses its data.

## D142 — A device's first page shows before its fonts, which come a moment later (2026-12-28) — **amends D132's "its regular face is preloaded with the page"**

**Asked for by the Project Owner on 2026-12-28:** "make the fonts load after the page shows next". Shown to them in pictures the same day, that first moment beside the final page, and approved.

- **The fonts stay D132's,** Poppins and Li Ador Noirrit, on every page and in both languages. Only the moment they load has changed.
- **On a first visit the page does not wait for them.** They were asked for with the page and shared a slow phone's connection with what draws it. Now the page shows first, in a font the device already has, made the same size as ours so the page keeps its shape; ours take over as they arrive. In that moment letters look a little different, and on some pages a line breaks in another place.
- **From then on a page starts in them.** Once a browser holds them it says so with a cookie (`banij_fonts`, a week, renewed by every page opened), and pages ask for them in their head again: they come from the browser itself. After a week away it is a first visit again.
- **Less is sent:** Li Ador Noirrit goes out packed, at half its size. Noto Sans Bengali, which only filled in until it came, and a second copy of Poppins are gone. Making a release no longer fetches fonts from another company.
- **The error pages and the maintenance page** take both from plain files, which the web server sends even when the app cannot.
- **Measured** on the live sign-in page, a first visit on a slow phone: in English it shows after 6.0 seconds instead of 8.4 and can be used after 14.9 instead of 18.3; in Bangla after 6.0 instead of 8.6, and 21.0 instead of 24.3.

## D146 — Money that arrives too late goes back by itself (2026-12-29) — **amends D41, D71, D75 and D138, and the storefront contract's late payment (§6.1.2); uses D34's and D75's way of giving money back**

**Approved by the Project Owner on 2026-12-29** ("continue solve and merge and deploy all"), in answer to a list of five open problems. This was the fourth: a payment the gateway confirmed after its order had closed stayed at "Needs reconciliation", for staff to sort out by hand. Looking closer, they could not: "Mark as paid" left the money with a cancelled order, and no screen gives that money back.

- **What is late is decided as before (§26.4).** A payment that failed, was cancelled or ran out of time never pays for anything afterwards. The order is not brought back: its stock is on sale again.
- **A wholesale order's money** goes to the business's wallet at once, as withdrawable money, as when a paid order is cancelled (D34). The order goes from Cancelled to Refunded, its page says that the payment came after the order was cancelled and the money is in the wallet, and the business is told by notification and email. Of an order paid in two parts (D138) that is what was paid online: the wallet's own part went back when the order was cancelled.
- **A shop order's money** opens a refund request for its customer (D75), which staff approve and send like any other. The order waits at Refund pending until they have.
- **A change to a wholesale order** (D71) that was let go: its late money goes to the wallet. **A late top-up or deposit** is added to the wallet it was for.
- **Nothing else follows.** No invoice, no Platform fee, no profit, no use of a coupon, and no message that a payment went through.
- **Never by itself:** a payment for an activation, a package or an exchange, as somebody decides whether that goes ahead; one on a Partner's own gateway, as Banij does not hold the money (D36); and one whose order is on hold, as what staff decide about the hold decides this too.
- **If it cannot be done at that moment**, the payment stays at "Needs reconciliation" and a check every five minutes finishes it. Whatever is repeated (a second notice from the gateway, a sweep, staff at the same time), the money goes back once.
- **"Mark as paid"** on a cancelled order's payment gives the money back the same way, and says where it went. It is not offered for a payment on a Partner's own gateway. The payment's page says who has to do what while money waits, and where it went afterwards.
- **"Undo cancellation"** waits while the order's payment is being confirmed. The order is either taken back and paid, or its money goes back; never both.
- **Payments from before this** are left as they are, as staff may have dealt with one some other way. `php artisan payments:late` lists them and changes nothing; one is put where it belongs only when it is named, with the owner's word.

## D147 — A suspended account sees that it is suspended, on every page (2026-12-29) — **amends §5.4 for a suspended account**

**Asked for by the Project Owner on 2026-12-29:** when an account is suspended the sidebar goes, the screen says "your account has been suspended", and Contact Support is offered; the same for Vendors.

- **Inside Banij, with the sidebar of setting up.** Amended the same day by the Project Owner: "not a page like that … there will be a sidebar, but it will be like about the onboarding page … the account status in the top", and then "the sidebar options will show all the options when onboarding, like the support ticket, the learning center, the profile and settings and everything. Just in the screen show your account is closed, your account is suspended". A suspended Partner, their team, and a suspended Vendor keep the panel's own frame and the menu of an account still being set up, with **Account status** where Account setup was, and the Learning Center.
- **Only support opens.** Every other entry, and every other address, leads to Account status, which says that the account is suspended and whose it is, and offers Contact Support. The bell and the wallet are left out of the top bar. The reason staff gave is never shown.
- **Support tickets stay open,** as that is the way back. A team member who may not open tickets is told to ask the owner.
- **A verification Banij is waiting for can still be sent.** A missed deadline suspends an account by itself (§7.4), so the screen offers it while it is owed. A Vendor suspended this way was refused when they sent it; now it is taken, and they stay suspended until it is approved.
- **Staff who also own a suspended business** keep the admin panel, with only its own menu.
- **The mobile app is as it was** for a suspended account.

## D148 — An account can be closed and reopened by staff (2026-12-29) — **amends D18 and the "Deactivate" of a Vendor**

**Asked for by the Project Owner on 2026-12-29:** "Add an Account Closed option to the admin panel for both Partner and Vendor accounts", with the same window as a restricted account, everything blocked, all records kept, and "only authorized administrators to reopen".

- **Close account and Reopen account** are the last card of the access tab on a Partner's and a Vendor's page in the admin panel, never a button at the top of it (Project Owner, 2026-12-29: "do not just give it a direct button"). It is an ordinary Banij card: one sentence, one button, and the usual pop-up asking for a reason, which stays internal, and an optional note, which is sent with the notice (Project Owner, 2026-12-29: "simple and convenient"). A Vendor's "Deactivate", which could not be undone, is this now.
- **Only once everything is settled** (Project Owner, 2026-12-29: "after all the settlement is done, then only the account can be closed"). Until then the card lists what is open, each line leading to the page it is settled on, and the button waits. The server refuses it as well, whoever asks.
    - _A Partner:_ orders not finished; returns, exchanges and damages not decided; refunds not finished; payments waiting for a decision; profit, reseller earnings and referral rewards not paid yet; what they owe Banij; withdrawals in progress; and money in the wallet that is on hold or can be withdrawn.
    - _A Vendor:_ purchase requests not finished; goods Banij has not paid for; what they owe Banij; withdrawals in progress; and money in the wallet that can be withdrawn.
    - _Not counted:_ platform credit, the deposit and the minimum balance, which cannot be withdrawn and stay in the wallet; a website fee nobody paid; and units a Partner keeps at Banij Warehouse, which stay theirs.
    - An account that has to stop before it is settled is suspended (D149).
- **What they see** is D147's sidebar and page, saying "Account Closed". Nothing else opens but support tickets; no verification is asked for.
- **What stops:** every page of the panel, the mobile app (its sign-ins end and new ones are refused), and, for a Partner, their websites: the storefront API answers `website_unavailable`, updates to the store stop, and so do reminders to shoppers and orders from a connected store.
- **Nothing is deleted or changed but the status.** Orders, payments, wallet, documents and history stay, and staff see them as before.
- **Reopening puts the account back where it was:** active, still being set up, or suspended. Its websites come back with it.
- **Only a person reopens one.** A late payment, a top-up or a check that runs by itself cannot.
- **Permissions:** `account.deactivate` and `account.reopen` for Partners, `supplier.deactivate` and `supplier.reopen` for Vendors. Admin and Super Admin hold them. Nobody closes or reopens their own business.

## D149 — A suspension may last for a period and end by itself (2026-12-29) — **extends §5.3 and D147**

**Asked for by the Project Owner on 2026-12-29:** "we can temporarily suspend the customer account. We can select the time and everything, like for what period we want to suspend the account, or we can suspend the account, until we remove that."

- **How long is chosen when suspending** a Partner or a Vendor: 24 hours, 3, 7, 15 or 30 days, a custom date and time, or until removed, the same lengths a restriction has (D137). Until removed is what is chosen first, as every suspension was before.
- **It ends by itself.** A check every minute lifts a suspension whose time is over, exactly as staff would: the same history, audit entry and notice, recorded as done by the system. Nothing in the account has changed meanwhile.
- **Change period** gives a suspension in force another end, counted from now: later, sooner, or none. It needs a reason, is in the audit log (`account.suspension_changed`, `supplier.suspension_changed`), and the account holder is told. Reactivate lifts one at once, as before. Whoever may suspend may change the period.
- **Shown.** Staff see until when beside the status. The suspended Partner or Vendor sees "It opens again by itself on …" on Account status and in the email, never the reason.
- **A missed verification outlasts it.** When a deadline passes that suspends the account (§7.4) while it is suspended for a period, the suspension no longer ends by itself.
- **Closing keeps it.** An account closed while suspended for a period is reopened as suspended until the same time (D148), and opens by itself if that has passed.
- **Kept** in `suspended_until` on `business_accounts` and `suppliers`, cleared whenever the account leaves Suspended.

## D150 — Business setup asks for no domain, and nothing on it is ticked (2026-12-30) — **amends D39 and D113**

**Asked for by the Project Owner on 2026-12-30:** no domain and no domain check in onboarding; the business address open and optional, with no tick and no Clear button; the mobile and email side by side with no tick, verified only when they are changed, in a popup; all of it in one card, the name first, then the mobile and email, the address last, and no "Verified" label under the mobile or email.

- **No domain is asked for.** The application is complete, and can be submitted, without one. A domain given before stays on the application and is still shown where it was given; nothing after approval depended on it.
- **Staff do not ask for one either.** It is no longer among the fields that can be sent back, since the partner has nowhere to fix it. A domain sent back before today comes off the list when the partner saves the page.
- **One card holds it all**: the name, then the mobile and email, and the address last.
- **The mobile and email** are filled in from registration, side by side, and need nothing more while they stay as they are. Another one is proved first, as before: a code for the mobile, a link for the email (D113). Once a new one is typed in full, a strip opens under the field, joined to it ("This is a new number · Verify", picked by the owner from three designs): it sends the code or link and opens one of Banij's standard popups, with Cancel and Verify at its foot: the code is typed there, or it waits for the link to be opened. Closing the popup loses nothing; Verify opens it again. Once proved, the button goes away; nothing says "Verified". Waiting for the link to be opened does not use up the codes or links that can be asked for in a minute, and a request that is refused says so in a notification.
- **The mobile given at registration is verified on the Verify step itself, with no popup** (owner, 2026-12-30). The page is laid out as the Business step: Send code is the button at the bottom; once a code is out, the boxes for it and Send again, with the seconds left to wait, are in the card, the same as in the popup for a new mobile, and the same button verifies it. The last digit verifies it by itself.
- **The business address** stands open, marked Optional. With no area and no road there is none, and one that was saved is taken out. Once either is given the rest is needed.
- **The mobile app** may leave the domain out. An older app that still sends one has it checked and saved as before.

## D152 — An account is made once the email is verified, and email and mobile are verified on one screen (2026-12-31) — **amends D69 and D150**

**Asked for by the Project Owner on 2026-12-31:** the registration email carries a link and a code, either verifies the address, the account is made only then, the mobile follows on the same screen, and Business setup opens after that at the package step.

- **The form makes no account.** It is checked as before and kept for 7 days in `pending_registrations`, with the password already hashed. Nothing else in Banij knows of it: no user, no Partner ID, no referral. What is left unfinished is deleted by itself.
- **One email, a link and a code.** The screen leads with the link, as it always did; "Enter verification code" opens the boxes for the code instead (owner, the same day). Both work for 60 minutes and until one of them is used; then both stop, and so does every other registration waiting on that address. Five wrong codes end the code, not the link. Another email can be asked for after 60 seconds, 8 an hour for one address. A link sent earlier still works while its 60 minutes last.
- **The link verifies at once, on any device,** and goes on to the mobile there, with no screen in between (owner, the same day). In a browser that did not fill in the form it is the page that verifies, by itself, because mail programs open the links in an email to check them. The first browser moves on by itself within a few seconds.
- **One screen, `/verify`.** Email, then mobile, with no page in between. It always shows the first step not done. The mobile's code goes out as the step opens, and a wrong number can be changed there.
- **An email or a text that cannot go out** is said on the screen, and another can be asked for at once. Its code is taken back, so nobody waits for one that is not coming.
- **Coming back.** The same browser opens the step that was left. From another one, the email and password typed at registration, or the link, lead there. Registering again with the same address replaces what was waiting; it never makes a second account.
- **No way past it.** Until both are verified every page of the Partner panel leads to `/verify`, and after that the steps of Business setup in their order, as before. Staff's switch for the mobile (Admin → Account verification) still decides whether it is asked for. Someone invited into a business that is already running verifies the email only.
- **The mobile app is as it was:** it makes the account at once and asks for both before anything else. Its contract is published, so changing it needs a new version.
- **The sign-in and registration pages** of all three panels have one look, picked by the owner from three designs. Registration has no field for a partner code (a referral link still counts), and registering is agreeing to the Terms and the Privacy Policy, with no box to tick. Everywhere in Banij an account is "registered", never "created" or "opened" (owner, the same day).

## D153 — Only the mobile and email a partner signs in with are verified (2026-12-31) — **amends D113, D120 and D150**

**Asked for by the Project Owner on 2026-12-31:** "when partner entering business details they don't need to verify their email and mobile number", and "only the sign-in email and mobile need verification".

- **Business setup takes a business mobile and email as they are typed.** There is no Verify strip, no popup, no code or link, and no line about it. They must still be a real number and a real address.
- **Nothing says "Not verified" beside them** on the staff's review and account pages. The sign-in mobile and email still say whether they are verified.
- **What the partner signs in with is never changed by it.** The business mobile and email are for the business's papers and for reaching it. No code, password link or sign-in uses them.
- **The mobile app** may save them without proof too. Its ways of proving them stay in the published contract and still work, but nothing needs them.
- **Every code is typed in the same boxes:** six small ones joined into one field in the middle, as high as any other field, as the login code always had them (the owner's pick, the same day), on registration, signing in with a second step, and setting that up.

## D158 — A failed delivery whose parcel is back is "Returned" (2027-01-01) — **amends D50, D56, D58, D62 and D74**

**Approved by the Project Owner on 2027-01-01**, over orders still flagged as stuck in "Delivery failed" weeks later: receiving a failed parcel never changed what its order read as, so a cash on delivery order, which has no refund to end it, stayed flagged for good.

- **Once the parcel of a failed delivery is received, the order reads "Returned"** everywhere the stage is shown, and is no longer stuck. A partly delivered order of which the customer kept nothing (D74) does the same.
- **Not while Banij holds the customer's money.** An order paid through Banij's own gateway or from the wallet stays "Delivery failed", and flagged, until staff send it again or give the money back (D56). The finished refund makes it "Returned", as before.
- **Its steps stop at Shipped,** for staff, the Partner and the customer: it never reached them. No return or exchange can be opened on it.
- **Only the stage changes.** The order's own delivery status stays "Failed delivery", so it can still be sent again, and no charge, stock or refund moves. Sent again, it goes on from there, and another failure waits for its own parcel.
- **Orders whose parcel was received before this** are put right once, by a migration.

## D143 — Every screen loads in its own outline, and what is on the screen stays while it is brought up to date (2026-12-28) — **keeps "no skeleton is drawn by hand"**

**Asked for by the Project Owner on 2026-12-28:** a complete audit of the skeletons in the Admin, Partner and Vendor panels, "fix every inconsistent, inaccurate, slow, or missing loading state", never with a delay added for show.

- **Each screen has its own outline.** The parts of a website (Logo and Colours, Social Media, Checkout and the rest) shared one outline, so most opened in the shape of another; now each has its own. So has each tab of a page. Pages that had none have one: coupons, payables, wallet top-ups, returns and damages being reported, KYC of an account or a Vendor, and Vendor support.
- **A searched or filtered list never becomes the outline of the full one,** and an outline a browser remembers is dropped as soon as the page has a new design.
- **An outline comes after 0.1 seconds** of waiting instead of 0.15, and beside a menu that stays, after 0.2 instead of 0.4. A page that is quicker than that opens with no outline at all. It never waits for the browser's own storage, which on a slow device could take longer than the page and left it with no outline.
- **From outline to page without a flash.** The page is there whole and its outline dissolves off it in 0.16 seconds. Before, the page came up from faint after the outline had gone.
- **Figures stay while they are brought up to date.** A dashboard asked for another period, or refreshed, keeps its figures, a shade lighter, until the new ones come. They are never shown to another person or on another page.
- **The New order window, download statistics and the two searches in a New order** wait in their own outlines. The searches no longer say "nothing found" before they have looked.
- **The menu answers the press.** The entry pressed in the main menu, or in a phone's bottom bar, lights at once, as it already did in Settings and in a website's own menu.
- **A page's code is asked for together with its data,** not after it: a page opened for the first time comes one trip to the server sooner.
- **A support conversation** opens in an outline at its newest message, where the page opens too.
- **"Check balance" shows the amount the moment it is answered.** Its skeleton was held for at least 0.6 seconds (D79); the Project Owner had that taken out on 2026-12-28. How the pill opens and fades stays.
- **Less motion, or a phone saving power,** gets the same outlines with no movement.

## D144 — A manual order needs no storefront, sells from the whole catalogue, and is never discounted past the Partner's profit (2026-12-29) — **amends D44's and D68's checks on a discount**

**Asked for by the Project Owner on 2026-12-29:** discounts only within the Partner's profit, manual orders with or without a storefront, and every eligible product on them whatever a storefront publishes.

- **A discount comes out of the Partner's profit and stops there.** With the discount taken off, each product still sells for at least its wholesale price, and the order still leaves no loss after the Platform fee and any payment gateway fee the Partner covers. One rule for a discount typed on a manual order, a coupon at any checkout, and an edit of the order. Banij's minimum selling prices hold as before.
- **The most that can be given is told to the Partner,** on the discount field, as soon as they type more. A shopper is only told that the coupon cannot be used, never what the goods cost (D12).
- **Editing is no way around it.** Taking products off an order leaves the same discount on fewer goods, so the rule is asked again on every change a Partner makes. Banij staff are not held to it.
- **A promotional price** on a storefront cannot be set under the wholesale price, the dearest variation's where there are several.
- **Goods Banij supplies are never sold under the wholesale price on a manual order,** discount or not. Units the Partner already bought stay theirs to price when no discount is given; a discount on them is held to today's wholesale price.
- **Without a live storefront the order is the business's own,** under its registered name. The New order form shows the name where the storefront would be. It needs Partner Selling in the package and the role that runs the business, as a storefront does.
- **The business's own channel is not a website.** An order, its customer and its payment each belong to a store, so the database keeps one record per business for this (`websites.is_manual_channel`). It has no address, products or charges, and is left out of every website list, count, limit and update.
- **Manual orders and storefronts are apart.** A manual order may hold any product the Partner is eligible to sell, also when it is edited or exchanged. Placing one never selects or publishes a product and never counts toward the product limit. A storefront still sells only what it publishes, and so does an order its own customer placed.
- **Its price:** the storefront's own where it publishes the product, otherwise Banij's suggested price (or the minimum), never under the wholesale price. The Partner can change it with Edit order on cash on delivery, as before.
- **Nothing else changes:** packages, stock, delivery charges, wallet cover, payment and settlement are as they were.

## D145 — A coupon is only shown as applied once it has been accepted, and nobody pays more than the total they were shown (2026-12-29)

**Asked for by the Project Owner on 2026-12-29:** a coupon that is not valid must never look applied or be taken, anywhere in Banij, and must say "Please enter a valid coupon." They also asked for District and Area to be easier to choose in a New order.

- **A New order asks before it says "applied".** It used to mark any code as applied as soon as it was typed. A refused code now stays in its box with the reason beside it, and the total does not change. With no product chosen there is nothing to check it against, so it asks for the products first.
- **One wording for a code that does not exist or is switched off:** "Please enter a valid coupon." A code that has ended, is used up or needs a larger order keeps its own reason.
- **The wholesale checkout says why.** It refused a bad code but showed nothing.
- **A package coupon that ends before Pay is pressed stops the payment.** Activation, renewal and upgrade say that the total has changed and take no payment until the new total has been seen. Before, the full price was charged without a word. The mobile app does not send the total it showed, so it does not have this check yet.
- **Choosing a District opens its Areas.** The list lies over the window instead of being cut off by it, and opens upwards where there is no room below. This is the shared search list, so every form that uses it gets the same.

## D151 — A screen says what it needs in a few words (2026-12-30)

**Asked for by the Project Owner on 2026-12-30:** a complete audit of the Admin, Partner and Vendor panels: "remove unnecessary helper texts", keep labels "short, clear, and meaningful", move what is needed once into a tooltip, and keep cards, text and boxes aligned. "Do not change any existing functionality."

- **Text that only repeats its title is gone:** subtitles, "Optional.", what a button plainly does, and card titles that repeat the page's.
- **A rule somebody needs once is behind an info mark** beside the title or label. It opens on hover, from the keyboard and on a tap, and screen readers hear it without opening it.
- **What stays on the screen:** warnings, errors, costs, what cannot be undone, why something is refused, and what happens next.
- **Side by side means level.** Choices share one height with their labels level, and a field's line of help is under its box, so boxes in a row start at the same height.
- **"Email a setup link" and "Set a password now"** are the two choices wherever staff open a login: for a Partner, a Vendor or staff.
- **Nothing else changes:** no rule, permission, validation or amount.

## D160 — Wholesale delivery is charged by zone and weight, like a customer order (2027-01-01) — **amends D37 and D46**

**Asked for by the Project Owner on 2027-01-01:** "use the same zone and weight rates for wholesale".

- **One set of rates** _(since 2027-01-02 wholesale can have its own, D166)_. A wholesale purchase that is delivered pays the charge of its delivery address's zone (Inside Dhaka, Sub-Dhaka or Outside Dhaka) and the same extra per kilogram, on the weight of the whole order. There is no wholesale rate to set any more, for everybody or for one package. The old rules stay on record, read by nothing.
- **Never free by accident.** While the zone has no charge, or the address is in no area Banij knows, the checkout says why and cannot be confirmed or paid. A zone set to ৳0 is free delivery.
- **The address says its area.** A saved address brings the area it was made with. One kept from before is found by the names of its area and district.
- **Stored at Banij Warehouse** is still free: nothing is delivered.
- **The order keeps what it was charged by:** the zone, the district, the rate and the weight, as a customer order does. Orders already placed keep their charge.
- **As before:** a delivery coupon comes off this charge, its tax follows the same tax rules (`wholesale_delivery`), and there is no Platform fee on it. Changing an order afterwards did not price its delivery again; since D161 it does.
- **In the mobile app** the checkout gains `delivery_priced`, `delivery_area`, `delivery_free`, `delivery_weight` and `delivery_problem`; nothing is removed.

## D161 — A changed order's delivery is worked out again (2027-01-01) — **amends D37, D38, D46, D68, D71 and D160**

**Asked for by the Project Owner on 2027-01-01:** "recalculate delivery when the quantity or address changes". It holds for wholesale orders and for the orders a Partner's customers place, changed by staff or by the business.

- **In the same zone, only the weight counts again,** at the rates the order was placed at. A rate raised since is not charged to an order already placed.
- **In another zone, the order pays that zone's charge today,** for its weight, as a new order would. While the zone has no charge, or Banij does not know the area, the change is refused and says why.
- **The window shows the charge before and after** with the new total, and nothing is saved until the person presses Save. A change that would move a business's money is never saved without the total it was shown.
- **Wholesale:** the difference is taken from or returned to the business's wallet at once, with the rest of the change (D71), and a short wallet has the same other ways to pay. An order not paid yet takes an address only where its charge stays the same.
- **A customer's order, cash on delivery:** the amount to collect follows.
- **A customer's order, paid online:** when delivery costs less, a refund request is opened for staff (D38). When it costs more, the charge stays as it was and the address is still changed: a customer who has paid is not asked again.
- **What stays as it is:** a charge staff typed by hand, until they type another; an order that was never charged by zone; an order paid through the Partner's own gateway (D36), or whose customer paid a fee on its total (D54). A delivery coupon keeps taking off the same amount.
- **Typing a delivery charge is still staff's alone,** with its permission, a confirmed password and two-factor. A charge that only follows the quantity or the address needs none of them.
- **Where no new total is shown, no charge is changed:** correcting an address on staff's order page is refused when delivery would cost something else, and sends them to Edit order.
- **The record:** the change keeps how the new charge was reached. What the order was placed with is never rewritten.

## D166 — Wholesale can have delivery charges of its own (2027-01-02) — **amends D160 and D161**

**Asked for by the Project Owner on 2027-01-02:** "we can change the delivery charges for only wholesale where?", then "yes, build separate wholesale delivery charges".

- **Beside the normal ones,** under Admin → Delivery settings → Charges: a wholesale charge for each zone, the weight it covers, and its price per extra kilogram in each zone.
- **An empty box is the normal figure.** Each one stands alone, so wholesale can have its own charge in one zone only, and until staff fill one in nothing changes. ৳0 is free delivery, or no extra per kilogram.
- **Only what a business buys at wholesale checkout,** on the web and in the app, and the same order when its address moves to another zone (D161). Customer orders, exchanges, damaged goods sent back and "Send my stock to me" keep the normal charges.
- **Switching a zone's charge off** switches off wholesale's own with it: nobody can order there.
- **Zones, areas and product weights are shared.** So is the weight of a product with none recorded.
- **As before:** orders already placed keep their charge, every change is a new dated rule and is audited, and a storefront is never told wholesale's figures.

## D154 — Tabs are a line under the open one (2026-12-31)

**Chosen by the Project Owner on 2026-12-31** from five designs shown on the orders list: "make it line 1 for all the banij software where is this UI".

- **Every row of tabs, in all three panels, is plain words on a thin line,** with a thicker orange line under the open one. It takes the place of the grey bar with a white pill of 2026-12-29.
- **On a list the tabs lie along the top edge of its card,** each with its count; the open one's count is on pale orange. The status boxes under them stay as they were.
- **On a phone the tabs share the width of the card,** and a longer row still scrolls sideways.
- **They all move alike** ("animation and smoothness consistent", Project Owner, 2026-12-31): the pressed tab lights at once, the orange line slides to it, and what is under it rises softly, in the 0.24 seconds every page takes. On the orders list and the other lists the row of tabs stands still while the list under it changes. Nothing moves for somebody who asked their device for less motion.
- **Support tickets keep their design:** "Reply to partner" and "Internal note" stay a grey switch, as the Project Owner asked the same day.
- **Nothing else changes:** the same tabs, in the same order, opening the same things.

## D155 — Filters stand beside a full-size search, or all below it (2026-12-31)

**Asked for by the Project Owner on 2026-12-31**, over the Partners list, whose filters took a second line with space left beside the search: "fix these in the all banij software". On a first version that made the search smaller: "do not make the search bar small", "if there is no proper space for everything fitting then no need to put in the top".

- **On every list, in all three panels, the search keeps its full size** (320 pixels from a tablet up).
- **When all the filters fit beside it, there is one line.** When they do not, all of them stand together on the next line; never some up and some down. Export, Columns and the other buttons at the end stay on the first line.
- **This takes in the lists that always kept one line** by making the search smaller: orders, support tickets, returns, vendors, invoices and receipts.
- **More filters opens on a full line of its own,** and the filters above it stay where they are.
- **A phone is as it was:** the filters are behind the Filter button.

## D156 — A package can be sold at an offer price, for a time or until it is ended (2026-12-31)

**Asked for by the Project Owner on 2026-12-31:** "a complete Offer Price & Discount Management feature" on packages, starting at once or on a date, running until ended or for a limited time, and the same price "across the entire Banij ecosystem".

- **A package keeps its regular price, and may have an offer price beside it.** The offer must be above ৳0, below the regular price, and not below the package's minimum selling price (D124).
- **It is set under Coupons, on the tab Package discounts, and nowhere else** (Project Owner, 2026-12-31: "make the discount section for selected package in the coupons, I think it's more convenient"). Staff choose one package or several and save once; if it does not fit one of them, none is changed and the message names it. The package's own form has no say in it: it only refuses a new price the running discount does not fit. Setting one takes the permission to edit packages, because it changes what they sell for.
- **Staff set what comes off, as a percentage or an amount** (Project Owner, 2026-12-31: "a % discount or a amount discount"), the same two kinds a coupon has. Only what comes off is stored, so the offer price follows a later change of the regular price.
- **New registrations and upgrades each have a figure of their own** (Project Owner, 2026-12-31: "when we are issuing discount on upgrade we can select how much discount they will get there"). Either can be switched off. Every place that asks for a price says which purchase it is, so one is never shown to, or charged for, the other.
- **While it is typed, the form shows what partners would pay:** a new partner, and one moving up from each smaller package on sale. The figures come from the same price and the same upgrade planner that charge them.
- **One way to do each thing** (Project Owner, 2026-12-31: "if we can do it that function in one, then we do not need extra"). A discount is ended with its switch in the list; switching one on again opens the form, because it needs dates.
- **An offer and a coupon are different things and both stay.** An offer lowers the package's own price for everybody and is shown on its card; a coupon is a code, or is given to chosen Partners, with limits on its use, and comes off at the checkout.
- **One place works the price out:** `PackagePrice`. Choosing a package while joining, upgrading, the checkout, the payment and the mobile app all ask it. The public website shows no package prices, so it has nothing to ask. The browser and the app are only shown the answer.
- **The clock decides, not a job.** Whether an offer is Scheduled, Active, Expired or Disabled is worked out from its dates each time the price is asked for, in Banij's timezone. An offer therefore starts and stops at its minute even if the scheduler is down. The job that runs every minute only writes the start and the end into the audit log.
- **The discount is a whole percent, rounded down,** so a badge never promises more than is taken off. Under 1% there is no badge. A percentage typed by staff is taken off rounded up to the last paisa, so "33% off" is never shown as 32%.
- **On a Partner's card the last day stands beside the discount, as a date with no time** (Project Owner, 2026-12-31): "50% OFF · Ends 9 Jan 2027". An offer ending at midnight shows the day before. Staff see the time as well.
- **What is charged is the price at the moment of paying.** A package chosen during an offer and paid for after it costs the regular price, and the Partner is told that the total has changed before anything is taken (D145). The mobile app may now send the total it showed (`shown_total`) and gets the same protection.
- **An unpaid attempt at another price is closed** when Pay is pressed again, and its coupon and wallet part are given back. If the gateway is still confirming the earlier attempt, Banij says so and starts no second payment. A gateway page already open stays good at the price it was opened with.
- **What was sold does not change.** Payments, invoices, receipts and a Partner's own terms keep the price they were made with, and the invoice line names the regular price and the discount.
- **Moving up is never free** (Project Owner, 2026-12-31: "even if we lower the price of the bigger package, when upgrading they will not get 0, they have to pay the amount"). On an upgrade every discount comes off **what is left to pay after the credit** for the current package, never off the whole new package: from ৳49,500 to ৳99,500 with 60% off is ৳20,000, 60% off the ৳50,000 between them. An offer or a coupon as big as what is left, or bigger, is not used at all.
- **An upgrade's payment and invoice list each step on its own line:** the new package at its regular price, the credit, the offer, the coupon.
- **Upgrade or downgrade** goes by the regular prices, so an offer never turns one into the other. Credit for the current package is what was paid for it.
- **Renewals keep their own price.** An offer is for buying a package or moving up to it.
- **Coupons still work on an offer,** down to the minimum selling price. The coupon report counts only what the coupon took off: an offer and the credit are taken off before its "Before coupons" figure.
- **A copied package starts without the offer, and archiving a package ends it.**
- **Two people editing at once:** a form opened before somebody else changed the offer is refused, so an ended offer is not switched on again by accident.

## D157 — Agents edit their own support messages, a notification has a language, and emails have two fonts (2026-12-31) — **amends D132**

**Asked for by the Project Owner on 2026-12-31:** "our support agent can edit their chat"; "if we select Bangla, we can send our Bangla message and everything will be in Bangla"; and for every email, customers' included: "if it's in Bangla, force it to be our Li Ador Noirrit font, if it's English force it to be the Poppins font".

- **A support agent changes the words of a message they sent,** a reply or an internal note, for as long as they may answer on the ticket. Only their own: not a colleague's, a Partner's or a Vendor's, and a supervisor is no exception. Files, order and who may see it do not change.
- **An edited message says "Edited"** to staff, the Partner and the Vendor, on the web and in the app (`edited_at`). What it said before is in the audit log (`support.message_edited`).
- **Nobody is notified again,** and an email or SMS already sent keeps the old words. A reply that resolved the ticket is also its resolution, so that is corrected with it.
- **A notification to Partners or Vendors is written in English or Bangla,** chosen on its form. The label, greeting, sign-off and footer of the email, the SMS and the bell's title are in that language, whatever language the reader uses Banij in. The message itself is sent as typed, never translated.
- **Every email Banij sends loads both fonts and names nothing else first,** a shop's emails to its customers included, and a rule with `!important` keeps every element in them. It goes by the character: a Bangla product name in an English email is Li Ador Noirrit, an English word in a Bangla one is Poppins. The one-time code of a shop's email, until now in a typewriter face, follows.
- **In a Bangla email Banij signs itself বণিজ,** in the sign-off and the footer, support ticket emails and SMS included ("in Bangla it's বণিজ", 2026-12-31). **Amends D101**, which left the trading name as typed. A company name other than Banij stays as typed in Company details; so do the logo, which is a picture, and the sender's name set with the mail server.
- **What an email cannot force:** Gmail and Outlook load no font from an email, so there the reader's device shows its own. An SMS has no font at all.

## D159 — A wholesale order not delivered, or only in part, is refunded into the wallet (2027-01-01) — **amends D56, D67 and D75; carries out what D138 says (architecture-locked: payment direction and wallet settlement — approved by the Project Owner)**

**Approved by the Project Owner on 2027-01-01:** "change undelivered wholesale refunds so the online money goes to the business's wallet as withdrawable, after staff approve it", then "make partly delivered wholesale refunds go to the wallet too". D138 already said so of both. The code sent what was paid online back through the gateway instead, or left staff to pay it by hand where the gateway takes no refund instructions (EPS).

- **Where it goes.** Into the business's Banij wallet: what it paid online as **withdrawable** money, what it paid from the wallet as the kind it was. The same as when a paid order is cancelled (D34).
- **How much is as before.** Never delivered: everything paid, delivery and Platform fee included. Partly delivered: the price of what was not kept, with its share of the Platform fee; the delivery charge stays paid.
- **When.** Only once staff approve it under Refunds and send it, as before. Approving still moves no money. Sent, it is in the wallet at once.
- **Never by hand, nor through a gateway,** so it is never paid twice.
- **Only wholesale.** A shop order's customer has no wallet: their money goes back as before (D75).
- **A refund asked for before this** goes back the way it was opened. That of an order never delivered, rejected and asked for again, goes to the wallet.
- **Not changed:** goods returned after a wholesale order was delivered are still refunded the way they were paid.

## D162 — A phone's menu rises from the foot of the screen (2027-01-01)

**Asked for by the Project Owner on 2027-01-01:** "update the mobile menu a app like menu"; picked as design 3 of four, without the account's name ("no need for this thing on the menu").

- **More in the bottom bar opens a sheet from the bottom,** as a phone's own apps do, in the admin, Partner and vendor panels alike. Before, the computer's sidebar slid in from the side.
- **The pages are in lists,** the Learning Center and Settings apart. A section opens in place and shuts the one before it. The menu opens at the section you are in.
- **It looks like the sidebar** (the same day: "make the submenu design more refined", "banij consistent UI"): the same words and icons, a section's pages hanging from it by curved lines, and the solid block on the page you are on.
- **It closes** on a page chosen, a pull down, its handle, or a tap on the page above it.
- **Language and appearance stay at its foot.** The logo and the account's name are not in it.
- **What the bottom bar has is not in the menu** ("do not include that in to the menu", the same day). The section behind Orders, Products, Partners (admin) or Finance (vendor) is left out whole. Its other pages are tabs at the head of each of its pages, on a phone only. **In Orders,** the Partner's and the admin's, the lists have their own All, Storefront and Wholesale tabs ("its already have double"), so at the head of the page they are one tab, Orders, beside the section's other pages ("put those on the top like the partners"): Orders, Undelivered, Returns & Exchanges for an admin; Orders, Returns & Exchanges, Unfinished Orders for a Partner. A Partner's Wallet is one page, so Withdrawals and Invoices stay in the menu under Finance.
- **The exceptions in an order list** are behind an arrow in the middle, with no word, box or colour around it ("just put it in the middle, a drop down icon", 2027-01-02).
- **On a phone the search and the Filter button are on one line, on every list** ("make the search and filter in one line", 2027-01-02). This changes D155, which left them on two. Browse Products, the Learning Center and the Activity log, which have a search of their own, have the same button.
- **The admin's products on a phone are the Partner's product cards** ("make it like the partner panel", 2027-01-02): two to a row with no frame around them, the labels on the photo, the price and stock under a line, and View product across the foot. Trash is an icon beside New product.
- **Undelivered has filters** ("there is no filter for the undelivered order", 2027-01-02): partner, store, and how it is paid. The numbers on its tiles follow them.
- **Not changed:** the bottom bar, the icons, and the menu at the side of a tablet.

## D163 — A sign-in email or mobile Banij changes is verified again (2027-01-01) — **amends D120 and D128**

**Asked for by the Project Owner on 2027-01-01:** "when admin changing the signin email and mobile for partner it need to be verified, for email verification they will receive a link for verification, also as the admin can manually verify those", then "also it applicable to vendor" and "admin can change those".

- **A changed one is not verified,** and says so beside it on the partner's or Vendor's page, whether the account is being set up or active. Until now it counted as verified while being set up (D120), and kept the old one's verification after that. Only the one that changed has to be verified; the same address or number written differently is not a change.
- **The email** gets a verification link at once, at the new address. A partner's message also holds a code, as at registration (D152). The link opens for the account's holder alone: it asks them to sign in first if they have not.
- **The mobile** is verified with a code on the verification screen. Nothing is texted when Banij saves, since a code lasts five minutes.
- **They are held until it is done.** A partner is led to the verification screen and a Vendor to theirs, active or not. Support, security and notifications stay open. A mobile does not hold anybody while Admin → Account verification does not ask for one, and a contact that was never verified, but not changed by Banij, holds nobody who was not held before.
- **Banij can verify it by hand,** under People & access on a partner's page and under Access on a Vendor's, where every contact is verified by hand, with the same permission and record as before. The address and number are shown there. Not in the edit itself: the "Verified by Banij, no code needed" tick it had is gone (Project Owner, the same day: "it will be verified by us on the people and access, not in the spot").
- **A Vendor's sign-in email can now be changed,** which the database used to refuse. It asks for the right to manage the Vendor's sign-in, as setting their password does, because whoever holds the address can set a new password. A Vendor still cannot change it themselves.
- **The Admin role can edit Vendors** (Project Owner, 2027-01-01: "admin can edit vendors too"): their details, their sign-in and password, and verifying their email and mobile, as it already could for partners. Adding, approving, restricting and suspending a Vendor stay with the Vendor Manager.
- **Not changed:** the business mobile and email (D153), and what the mobile apps open.

## D164 — Staff may correct a partner's trade licence number; the activation review shows what was given in KYC (2027-01-02) — **amends D134; extends D130 and D150**

**Asked for by the Project Owner on 2027-01-01 and 2027-01-02:** "the information provided when the KYC is not showing here", then "Let us edit the trade license number".

- **The trade licence number can be changed after KYC,** from Edit business details on the partner's page and Edit business on the activation review. The box shows the masked number on record; typing replaces it, left empty it stays.
- **Their KYC keeps what they gave.** The correction is kept beside it, encrypted, and the cards show it, masked, with its recorded reveal. Who changed it, when and why is in the audit log (`account.details_entered_by_staff`). While the KYC is open the number goes into the KYC itself, as before (D133).
- **A later KYC wins.** When the partner gives a different number in a new KYC, that one is shown, not the old correction.
- **Only the trade licence number.** The identity number, date of birth, TIN and BIN their KYC holds stay locked, as D134 says. A vendor's trade licence number is part of its profile and could already be changed.
- **The activation review shows the KYC facts** the partner's page already showed: date of birth, identity number, trade licence, TIN and BIN. Both pages also show the home address given in KYC, typed or as a document.
- **Business mobile and email are two boxes filled with the sign-in ones,** in place of the "Same as the sign-in…" ticks. Left the same or emptied, the business keeps using the sign-in ones (D150).

## D165 — Partners and vendors keep their own contact details and addresses up to date (2027-01-02) — **amends D120, D130 and D153; extends D128 and D133**

**Asked for by the Project Owner on 2027-01-02:** "where is the business mobile … default it will be the sign-in one but we can edit", and the same "from the partner panel, also in the vendor panel": business address, personal information and whatever needs updating over time.

- **Staff can change an active partner's business mobile and email,** not only while the account is being set up. The boxes hold the sign-in ones until the business has its own; left the same or emptied, it keeps using those and follows them when they change. A vendor's business phone and email work the same way.
- **A partner** changes the business mobile, email and address from the Business account card on the profile page: whoever may change the business, the owner by default. The owner also keeps their home address with their own details.
- **A vendor** changes the contact person, another mobile and the home address on one card, and the business phone, email, website, description, business address and warehouse address on the other.
- **While a card is being edited, all of it stays on show** (owner, the same day): what cannot be changed is in the same boxes, greyed, and nothing changes place when Edit is pressed. Both panels use the same words, and every such card opens and closes at the one pace.
- **Nothing is verified** for these (D153), and no sign-in, code or password link uses them.
- **Not theirs to change:** the business name, the identity, trade licence, TIN and BIN numbers their KYC proved, and the mobile they sign in with. A partner could already change the sign-in email, which is then verified again; a vendor cannot. Staff change the rest.
- **While an account is being set up,** its application is still where these are changed.
- **Every change is in the audit log,** with what it was. One made by staff while they have the panel open is recorded as theirs.
