# FoodByK Cost and Performance Audit

**Audit date:** 25 November 2026 (Africa/Johannesburg)  
**Scope:** repository inspection, polling inventory, optimization plan, and transparent operating model. This is not a review of live provider dashboards or invoices. Costs that depend on current account usage are explicitly left as unknown inputs.

## 1. Executive summary

FoodByK is a static HTML/CSS/JavaScript storefront and staff/admin UI hosted separately from a plain PHP 8.1+ JSON API. The API uses PDO with MySQL/MariaDB, session authentication, role middleware, CSRF protection, and service/model layers. PayFast handles payment token setup, ITN-authoritative payment confirmation, and refund requests. Resend sends email, Twilio sends staff-only WhatsApp, and browser push is an optional alert path. Netlify and Railway are the deployment targets evident in configuration; live account usage and invoices are unavailable.

The polling changes remove the idle checkout cart interval, reduce customer tracking from 10-second two-endpoint cycles to an adaptive 30/60-second loop, stop fetching terminal order details while retaining a 60-second list check for new orders, scope operational order alerts to staff, and slow staff/support refresh to 60 seconds. All periodic loops pause while hidden where implemented, and refresh requests are serialized. Estimated steady-state calls per continuously open hour fall from 720 to about 120 for customer tracking (83.3%), 360 to 0 for checkout, 360 to 180 on the staff orders page (50%), and 120 to 60 for admin support (50%). These are estimates from source intervals, not production measurements.

The editable financial workbook models R250 AOV, 5% staff declines, 90% PayFast success among non-declined orders, 2% refunds among paid orders, 80/20 card/EFT mix, two staff WhatsApp recipients, and two staff operational messages per order per recipient. At the modeled Railway Pro floor and domain allocation, monthly operating costs before VAT, salaries, food/packaging, and other unverified expenses are about R2,987 at 300 orders, R8,238 at 900, R21,366 at 2,400, and R40,097 at 4,500. These include PayFast, WhatsApp, shared infrastructure, and a Resend Pro subscription at peak; database/storage and other placeholders are zero pending actual invoices. Source code implements no platform commission or fixed platform fee, so current modeled revenue is R0 and these costs represent operating losses until a revenue mechanism is implemented.

The conditional cheapest hosting case is approximately R97/month (Railway Hobby floor plus domain allocation) only if the Hobby allowance covers API and MySQL usage and storage/backup costs are zero. The recommended modeled production floor is about R362/month before variable messaging/payment fees and unknown database/storage charges, using Railway Pro. Actual account plans, usage, provider rate cards, staff roster, notifications per order, revenue policy, and payment mix must replace the editable assumptions before this becomes a budget forecast.

## 2. Current application architecture

| Area | Observed implementation | Evidence |
|---|---|---|
| Frontend | Static HTML/CSS/JS; customer assets under `frontend/public assets`; staff/admin scripts under `frontend/js`. Netlify config publishes the frontend root. | `netlify.toml`, `frontend/pages`, `frontend/admin`, `frontend/public assets/js` |
| API | Plain PHP, custom router/controllers/services/Active Record models; PHP 8.1+, Docker Apache image. | `backend/Dockerfile`, `backend/foodbyk/{core,controllers,services,models}` |
| Database | MySQL/MariaDB via PDO; InnoDB relational schema with FK/check constraints and indexes. | `backend/foodbyk/database/migration.sql`, `Database.php` |
| Auth/RBAC | PHP sessions, regenerated IDs, customer/staff/admin roles, auth/role/CSRF/customer policy middleware. | `AuthService.php`, `AuthMiddleware.php`, `RoleMiddleware.php`, `CsrfMiddleware.php`, `routes.php` |
| PayFast | Tokenization, charge using stored token, ITN verification, state transition/idempotence checks, refunds endpoint integration guarded in sandbox. | `PaymentService.php`, `PaymentController.php`, `payment_refunds.sql` |
| Notifications | Resend email and Twilio WhatsApp; Web Push for customer/staff. Current allowlist prevents admin WhatsApp and ordinary customer emails; customers receive email for paid and staff-declined events. | `NotificationService.php`, `EmailService.php`, `PushService.php` |
| Deployment | Railway Docker API and MySQL implied by config; Netlify static frontend. No live account state inspected. | `backend/railway.toml`, `backend/Dockerfile`, `netlify.toml` |
| Images | AWS SDK/S3-compatible configuration optional, with local uploads fallback. Provider and actual bill unconfirmed. | `ProductService.php`, `composer.json`, `config.php` |
| Geocoding | Nominatim/OpenStreetMap implementation is present for legacy address/delivery paths; current ordering is collection-only but stored delivery data/code remains. | `DeliveryService.php`, `AddressService.php` |
| FAQ assistant | FastAPI + Chroma + Groq remains in repository and customer navigation. New instructions explicitly exclude it from production and the cost model. Its deployment status is unknown; do not count it as a current bill without billing evidence. | `RagService/`, `RagAssistantService.php`, `assistant.js` |
| Scheduled/background work | No production worker or cron is proven for PHP. RAG docs mention an optional scheduled ingestion job, excluded here. | Railway docs/config, `RagService/README.md` |

### External service inventory

| Service | Current code use | Production classification | Cost treatment |
|---|---|---|---|
| PayFast | Payment setup/charge/ITN/refund | Required for checkout/payment | Fees shown separately from infrastructure |
| Resend | Transactional email | Required if configured for production | Estimate from actual event volume; free quota 3,000/month, 100/day |
| Twilio WhatsApp | Operational messages to active staff recipients | Required for current staff WhatsApp policy if enabled | Per-message Twilio + Meta category fee; recipients/actual templates unknown |
| Web Push/VAPID | Staff order alerts; customer status/support-reply alerts | Optional enhancement; code only works with keys/package/subscription | No provider fee identified; delivery browser-dependent |
| MySQL/MariaDB | Core persistence | Required | Railway/database invoice unknown |
| Railway | API/database deploy target | Required if this is the production host | Estimate only; resource metrics/invoice unavailable |
| Netlify | Static frontend deploy target | Required if this is current frontend host | Free plan may suffice; real account/credits unknown |
| S3-compatible object storage | Optional menu image uploads | Optional; local fallback exists | Provider/bucket usage unknown |
| Nominatim | Address geocoding in legacy delivery paths | Optional with collection-only ordering; may still be called by address APIs | No service charge included; policy/operational suitability needs confirmation |
| FastAPI/Chroma/Groq/RAG | FAQ assistant code remains | Explicitly excluded from final production model by this instruction | Excluded; not assumed active or billed |
| SMS | Stub only; `SmsNotifier` is a no-op | Excluded | R0 |
| Tavily | Only historical/optional RAG config/docs; no evidence it is called by final product | Excluded | R0 |
| Domain and SSL | `foodbyk.co.za` and API domain in code; DNS registrar account unknown | Domain required; TLS appears handled by host/CDN | Use R110/year .co.za renewal example; SSL R0 assumption if provider-managed |

## 3. Complete polling inventory

The detailed row-by-row inventory is in [FOODBYK_POLLING_INVENTORY.csv](FOODBYK_POLLING_INVENTORY.csv). One-shot debounce timers, transient UI notices, and user-triggered fetches are catalogued there as non-polling for comparison.

| File / feature | Endpoint and role | Frequency | Requests/hour while active | Main cost/work per call |
|---|---|---:|---:|---|
| `frontend/public assets/js/orders.js` customer tracker | `GET /orders?limit=1` and `GET /orders/{id}` while active | 30 sec for first 3 unchanged polls, then 60 sec; hidden tabs pause. A repeated terminal latest order uses list only every 60 sec. | About 120 long-run (two endpoints/minute); 30-min order lifecycle about 64 total including initial load | List path runs abandoned setup expiry scan, count and order query; detail loads order, items, payment, customer, address, promotion and history. Terminal list checks still perform list-side DB work. |
| `frontend/public assets/js/checkout.js` | `GET /cart` | No interval; page open/visibility return/user action | 0 periodic | Cart query only on an event; checkout preview and submit remain server-validated. |
| `frontend/js/admin-live.js` staff order alerts | `GET /staff/orders/unacknowledged`; on orders page also `GET /staff/orders?...` and `GET /staff/analytics` | 60 sec, visible staff tabs only | 60 on other staff pages; up to 180 total on orders page | Pending-order query; order page adds list/count and analytics. Staff-only; no admin polling of staff endpoint. |
| `frontend/js/admin-live.js` admin support tickets | `GET /admin/support/tickets?status=...` | 60 sec while visible | 60 | Status-filtered ticket/user query; periodic requests are serialized. |
| `frontend/public assets/js/orders.js` PayFast setup return | `GET /orders/{id}` | 2 sec, maximum 20 attempts, only after a pending setup return | Maximum 20 extra detail requests per return | Bounded payment-token setup check; not an unbounded background interval. |
| Checkout preview and menu search | `POST /checkout/preview`, product search | 350ms / 250ms debounce after input | User-driven, not polling | Recalculation/search requests are tied to user changes. |
| Customer support chooser | `GET /orders`, `GET /products`, `GET /orders/{id}` | Page open or user selection | User-driven, not polling | Customer-owned order and product reads; no timer. |

Recurring timers and repeated request mechanisms across the frontend were searched. Other `setTimeout()` calls are one-shot notice, redirect, debounce or bounded setup-retry behavior; they are not recurring background polling. The complete endpoint and query inventory is in [FOODBYK_POLLING_INVENTORY.csv](FOODBYK_POLLING_INVENTORY.csv). Before optimization, customer tracking used two requests every 10 seconds (720/hour), checkout cart used one every 10 seconds (360/hour), staff/admin alert checks ran every 30 seconds, and support tickets refreshed every 30 seconds. The payment setup return loop is bounded at 20 requests, not the 30 extra requests previously estimated.

## 4. Polling optimization findings and remaining work

The highest-impact safe changes were client-only and needed no schema/API change: remove the idle checkout cart timer; pause order tracking in hidden tabs; serialize customer requests; adapt customer intervals; stop repeated detail reads for terminal latest orders; make staff alert polling staff-only, visible-tab-only and one-minute; and make support ticket refresh visible-tab-only and one-minute. Staff alerts remain active on every staff page to avoid missing incoming orders; only the orders page reloads the full list and analytics. Push is an enhancement and is not the sole alert path.

The customer orders API returns the newest order for the customer, not a dedicated latest-active order. The client therefore continues a one-minute list-only check after a terminal order so an order submitted from another tab can still appear, but it does not reload that terminal order's detail. A true active-order endpoint could stop all terminal tracking work, but would require a new API contract, integration tests, query plan review, and possibly an index/migration. No database migration was applied.

Regression risks are delayed refresh while a tab is hidden (handled by immediate refresh on visibility), delayed change detection from the longer cadence, loss of instant cross-tab cart updates before focus/visibility (checkout refreshes on return and the backend validates at submit), provider/network failure, and staff alert delay of up to one minute. Browser push is not guaranteed. No REST route, payment verification, state transition, authorization, notification routing, or business rule was changed for polling.

## 5. Changes implemented

- `frontend/public assets/js/checkout.js`: removed the 10-second cart interval; initial load and visibility-return refresh remain, as do user-triggered previews and submit validation.
- `frontend/public assets/js/orders.js`: adaptive visible-tab polling (30 seconds for the first three unchanged polls, then 60 seconds), immediate visibility-return refresh, in-flight request guard, timer cleanup, and terminal-order detail suppression. A 60-second customer order-list check remains for new orders.
- `frontend/js/admin-live.js`: staff-only, one-minute visible-tab alert checks across staff pages; full order list/analytics refresh only on the staff orders page; one-minute visible-tab admin support refresh; request overlap guard and cleanup.
- `frontend/tests/ui/customer-pages.spec.js`: added a Playwright regression test proving an idle checkout does not repeatedly reload its cart.
- No API, database, payment, notification, authentication, or order-transition code was changed for this polling task; no migration was applied.


## 6. Before-and-after polling metrics

Assumptions: one continuously open page for 30 days (720 hours), one request set per page, customer adaptive loop is two endpoints until terminal, staff orders page has pending check plus list and analytics, and the admin support page has one ticket-list request per check. These are code-derived upper-bound session estimates; they are not observed production usage.

| Page / role | Before | After | Reduction |
|---|---:|---:|---:|
| Customer order tracker, long-run | 720 requests/hour; 518,400 per 30 days | About 120/hour; about 86,400 per 30 days while tracking an active order | About 83.3% |
| Customer order lifecycle, 30 minutes | 360 polling requests (not including initial render) | About 62 polling requests plus 2 initial requests, about 64 total | About 82.2% |
| Terminal order tracking | Two endpoints per tick | One list-only check per minute; no repeated detail request; check remains to detect new latest order | About 91.7% fewer terminal detail requests; list query remains |
| Checkout cart | 360 requests/hour; 259,200 per 30 days | 0 periodic requests; event-triggered loads remain | 100% of periodic calls removed |
| Staff user, any page | 120 pending checks/hour, including admins incorrectly calling the staff endpoint | 60 checks/hour for staff only; admin staff-route calls removed | 50% fewer staff checks; all admin calls removed |
| Staff orders page total | Up to 360 requests/hour (pending + list + analytics) | Up to 180/hour | 50% |
| Admin support tickets | 120/hour; 86,400 per 30-day page | 60/hour; 43,200 per 30-day page | 50% while visible; hidden-tab calls removed |

Per 8-hour active day: staff pending checks fall from 960 to 480 per staff user; the staff orders page can add 960 calls/day after optimization (list + analytics), for up to 1,440/day total. Admin support falls from 960 to 480/day. Customer 30-minute per-order lifecycle drops from 360 to about 64 calls. Monthly totals depend on real active sessions, number of staff/admin users, page dwell time, hidden-tab share, order lifetimes and API errors; multiply the per-session values by measured sessions rather than total registered accounts.

Database-work reduction is directional: removing checkout eliminates 360 cart endpoint executions/hour per continuously open checkout page; the customer tracker reduces detail/list work after adaptive backoff and skips detail queries for terminal latest orders; staff list and analytics now run half as often on the orders page; support ticket list queries run half as often. A customer terminal list check still executes the existing expiry scan/count/list path. Poll reductions primarily improve DB/API headroom, response latency, network/battery use and scalability. They do not automatically reduce Railway charges; direct savings require lower measured resource or egress usage.

## 7. Monthly infrastructure cost model

Rates checked 25 November 2026; all currency conversions use XE USD/ZAR = 17.6286 at 07:04 UTC on 25 November 2026. FX fees and provider-specific VAT are not included in converted USD amounts.

| Cost | Published rate / model | ZAR conversion and confidence |
|---|---|---|
| Railway Hobby floor | US$5/month, includes US$5 usage; excess usage billed | R88.14 floor at stated FX; verified provider price, actual plan unknown |
| Railway Pro floor | US$20/month, includes US$20 usage | R352.57 floor; verified provider price, actual plan unknown |
| Railway resources | RAM US$10/GB-month; CPU US$20/vCPU-month; egress US$0.05/GB; volume US$0.15/GB-month | RAM R176.29/GB-month; CPU R352.57/vCPU-month; egress R0.88/GB; storage R2.64/GB-month. Actual PHP/MySQL resources/volumes and public DB egress unknown. |
| Netlify Free | 300 credits/month hard cap; production deploy 15 credits; bandwidth 20 credits/GB; requests 2 credits/10,000 | R0 up to limit. Credit cost can be estimated once bandwidth, deployment and served request metrics are known. |
| Netlify Personal | US$9/month, 1,000 credits (published) | R158.66/month if free credit cap is insufficient; actual account/legacy plan unknown. |
| Resend Free | 3,000 emails/month and 100/day | R0 within both caps. |
| Resend Pro | US$20/month for 50,000 emails, US$0.90/extra 1,000 | R352.57/month; upgrade required if verified policy event volume exceeds 3k/month or 100/day. |
| Twilio WhatsApp | US$0.005 per message, inbound or outbound | R0.088/message; plus Meta fee. |
| Meta South Africa utility template | US$0.0095/message from 1 Oct 2026; volume tiers possible | R0.1675/message at FX; estimate pending direct current rate-card/account confirmation. Assumed order notifications are utility templates, not marketing. |
| Combined base staff WhatsApp message | Twilio + Meta utility | About R0.2555 per delivered staff recipient message before taxes/FX spread. |
| Domain | Xneelo .co.za renewal R110/year | R9.17/month allocation; verified published registrar price, actual registrar/domain renewal unknown. |
| Database backups, database storage, logs, object storage | Account-specific | Unknown; no invoices, metrics, provider choice or storage size. |
| SSL | Host/CDN-managed TLS inferred | R0 model assumption; confirm certificate arrangement. |

### Event volume and notification rules

For the cost scenario, a deliberately explicit baseline is two WhatsApp operational messages per order per staff recipient (new order and one outcome), two staff recipients, so 4 delivered messages/order; actual code can notify on more events and staff count is unknown. At 300/900/2,400/4,500 monthly orders this is 1,200/3,600/9,600/18,000 messages and about R306.74/R920.21/R2,453.90/R4,601.06 at the combined illustrative R0.2556/message. Use the editable scenario assumptions; the `WhatsApp messages per order` cell is defined per recipient before multiplying by recipient count.

Production order-email policy: customer email only after verified successful PayFast payment and for a staff-declined order; no email for submission, acceptance, pending payment or payment failure. Admin email is limited to genuine support/security events. The editable order-email estimate is 5% declines + 95% x 90% verified payment successes = 0.905 emails/submitted order (about 272/815/2,172/4,073 at 300/900/2,400/4,500 orders), before support/security/admin mail. The first three volumes fit Resend Free's 3,000/month and 100/day limits under uniform distribution; peak exceeds both and models Pro at US$20 (R352.57) per month. A single day can exceed the daily cap sooner than the monthly average. Staff onboarding/account emails and admin security/support mail require an observed event count.

### Provider-level cost caveats

- Railway deployment configuration shows only the API Docker service; the app expects MySQL, but the Railway project service list is not available here. A separate database may be running and billed. Railway supports usage-based billing rather than a fixed compute SKU; a production 24/7 database+API may exceed the Hobby included R5 equivalent quickly depending on memory. Do not claim it fits the plan without service metrics.
- Netlify new credit-based plan is 300 credits free/month. Its docs price production deploys, bandwidth and requests. Example: 3 production deploys = 45 credits; 2 GB bandwidth = 40; 100,000 web requests = 20; total 105 credits. This excludes any other metered service. Old accounts may retain legacy pricing.
- Filesystem uploads on Railway are ephemeral unless volume-mounted; object storage should be confirmed for production image durability. `ProductService` supports S3-compatible config and local fallback.
- No email account usage, Twilio monthly invoice, Meta billing currency, phone-number charge, currency conversion spread, database backup tariff, or object storage invoice is visible.

## 8. Cost per order and cost by role

Using AOV R250, 90% of non-declined orders paid, 5% decline/refund share, 80% card / 20% Instant EFT, two staff recipients, two staff messages per order per recipient, and zero commission in current code:

| Component | Per completed paid order | Classification |
|---|---:|---|
| PayFast card fee | R10.00 ex VAT (3.2% × R250 + R2); R11.50 incl. 15% if tax is charged | Verified rate × model assumption |
| PayFast Instant EFT fee | R5.00 ex VAT (2% × R250, above R2 minimum); R5.75 incl. assumed VAT | Verified rate × model assumption |
| Blended payment fee | R9.00 ex VAT (80% × R10 + 20% × R5); R10.35 with assumed VAT | Calculated estimate; payment mix unknown |
| WhatsApp | R1.02/order (4 messages × R0.2555) | Modelling assumption; actual event fan-out unknown |
| Email | R0 at free tier under allowance; plan cost is shared/stepwise | Calculated from Resend allowance |
| Infrastructure | Shared fixed cost / completed paid order; current inputs unknown | Do not allocate arbitrarily by role |
| Current FoodByK revenue | R0 in observed implementation | Verified code search result |

Cost by role: customers create tracking and checkout API/DB activity, plus one paid confirmation email or a decline email; staff create live order-list/acknowledgement activity and incur staff-only WhatsApp message costs; admins create support/report/settings traffic and support/security email events. Railway/MySQL/Netlify/domain costs are shared platform costs, not role-specific costs. Polling CSV provides per-call endpoint activity; exact role attribution requires production traffic logs.

## 9. Startup costs

| Startup item | Minimum / required | Optional or unknown |
|---|---|---|
| Domain registration | R110 example first year for .co.za at Xneelo; current domain appears already configured, ownership/payment unverified. | Transfer or premium domain cost unknown. |
| Hosting | Railway paid plan floor currently R88.14 Hobby or R352.57 Pro per month; actual production suitability/bill must be confirmed. | Additional usage billed by CPU/RAM/storage/egress. |
| Static frontend | Netlify Free at R0 within 300 credits/month, if account qualifies. | Personal plan about R158.66/month when more credits are required. |
| Database | Required, amount unknown without plan/provider. | Backups/HA/monitoring may add fees. |
| Email setup | Resend account/domain authentication can be R0 on free plan. | Pro R352.57/month once free limits are exceeded; DNS work is operational time, not provider fee. |
| WhatsApp setup | Twilio/Meta account and approved WhatsApp sender/template onboarding; no fixed setup amount verified. | Per-message charge; number/account charges not established from source. |
| PayFast onboarding | No monthly/setup fee stated for Aggregation on current fees page; merchant verification required. | Transaction fees apply; no estimate beyond modeled fees. |
| Images/storage | Existing local fallback; production durability should be confirmed. | Object storage cost unknown until provider and volume are selected. |
| TLS/monitoring/testing | TLS likely host-managed. Existing CI contains PHP, MySQL API, UI and load-test jobs. | Paid monitoring/QA/provider test costs unknown. |

Minimum unavoidable cash requirement cannot be verified without current account states. A conditional minimum (if already registered domain, Netlify free, Resend free, no object-store charge, production Railway Hobby) is R88.14/month plus domain annual renewal allocation R9.17/month, WhatsApp/payments variable fees, and any database/usage overage. Recommended production budget should not be finalized until Railway Pro/account bill, MySQL backup/storage, Twilio/Meta recipient/event volume, and object storage are confirmed. No invented one-time fees are included.

## 10. Monthly, quarterly and yearly scenarios

The editable assumptions and scenario formulas are in [FOODBYK_FINANCIAL_MODEL.xlsx](FOODBYK_FINANCIAL_MODEL.xlsx); a CSV transport copy is also provided at [FOODBYK_FINANCIAL_MODEL.csv](FOODBYK_FINANCIAL_MODEL.csv). It records monthly scenario orders, average daily orders, expected completed paid orders, gross merchandise value, platform revenue, transaction fees, WhatsApp, Resend allowance and fixed shared expenses. Provider/account unknowns are editable inputs. Quarterly and annual views use 3 and 12 months only when monthly volumes stay constant; for growth, enter month-by-month volumes rather than multiplying a launch month.

Assumption-based monthly costs (ZAR, ex VAT, before salaries and unverified costs):

| Scenario | Orders/month | Average/day | Infrastructure/providers | PayFast fees | WhatsApp | Total operating cost | Actual-code revenue | Operating estimate |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Initial launch | 300 | 9.9 | R361.74 | R2,318.76 | R306.74 | R2,987.24 | R0 | -R2,987.24 |
| Steady operation | 900 | 29.6 | R361.74 | R6,956.28 | R920.21 | R8,238.23 | R0 | -R8,238.23 |
| Busy operation | 2,400 | 78.8 | R361.74 | R18,550.08 | R2,453.90 | R21,365.72 | R0 | -R21,365.72 |
| Peak operation | 4,500 | 147.8 | R714.31 (includes modeled Resend Pro) | R34,781.40 | R4,601.06 | R40,096.78 | R0 | -R40,096.78 |

Quarterly operating expenses under a constant-volume assumption are R8,961.71 / R24,714.69 / R64,097.16 / R120,290.33. Annual operating expenses under the same no-growth/no-price-change assumption are R35,846.84 / R98,858.78 / R256,388.64 / R481,161.30. Domain is allocated monthly (R9.17) and appears once as R110 annual renewal in the annual worksheet. Totals are an illustrative floor: storage, backups and other unknown inputs are currently zero; Railway Pro is a plan-floor assumption, and usage can raise it.

Current code has 0% platform commission and R0 fixed platform charge. Thus modeled platform revenue and operating profit under the actual implemented revenue mechanisms are R0 and negative by all positive costs. The user-provided 3%, 5%, 8% rates are scenarios only. At AOV R250, gross platform commission per paid order would be R7.50/R12.50/R20.00. In the sensitivity table, PayFast blended fee at this AOV is R9.00 ex VAT under the 80/20 mix; contribution after PayFast alone is -R1.50 / R3.50 / R11.00 per paid order, before WhatsApp, Resend and shared infrastructure.

Quarterly and yearly cash cost should be derived from actual monthly resource usage and growth. A linear usage model is a lower bound; Railway may cross included usage levels, Resend may cross quotas, and Netlify credit usage is stepwise. The workbook CSV keeps these variables separate rather than implying one fixed cost at every volume.

## 11. Revenue, profit, break-even and sensitivity

No platform commission, seller subscription, customer fee, or fixed transaction fee was found in source/schema/docs. Customers pay order totals through PayFast; this is GMV, not FoodByK revenue. Revenue mechanism requires business confirmation and implementation before a valid profit forecast is possible.

Formulae:

- GMV = completed paid orders × AOV.
- Platform revenue (scenario) = completed paid orders × (AOV × commission + fixed platform fee/order).
- PayFast card fees = card paid orders × (3.2% × payment amount + R2), ex VAT.
- Instant EFT fees = EFT paid orders × max(2% × amount, R2), ex VAT.
- Contribution = platform revenue − PayFast fees − order-variable WhatsApp/email cost.
- Operating profit estimate = contribution − shared monthly infrastructure − other included operating expenses.
- Break-even paid orders = ceiling(shared fixed costs / positive per-order contribution). If per-order contribution ≤ 0, no order volume breaks even under that pricing/payment mix.

At R250 AOV and the stated 80/20 payment mix, PayFast fees average R9.00 per successful charge before the modeled R0.04 expected refund processing fee. Including 5% declines, 90% payment success among the remaining submissions, 2% refunds, and R1.02 WhatsApp per submitted order, contribution per submitted order is negative at 3%, positive but modest at 5%, and stronger at 8%. Use the break-even worksheet for all AOV/commission combinations and its provider-tier assumptions. Before WhatsApp/refunds, per completed paid-order commission revenue versus PayFast is:

| Commission | Revenue/order | PayFast/order ex VAT | Contribution before other variable/fixed costs | Result |
|---:|---:|---:|---:|---|
| 3% | R7.50 | R9.00 | -R1.50 | No break-even volume at this AOV/mix |
| 5% | R12.50 | R9.00 | R3.50 | Positive before WhatsApp/shared costs |
| 8% | R20.00 | R9.00 | R11.00 | Positive before WhatsApp/shared costs |

At R150, modeled card R6.80 and EFT R3.00 give blended R6.04; commission income R4.50/R7.50/R12.00 gives per-order margin before WhatsApp of -R1.54/R1.46/R5.96. At R350, blended fee is R11.96; commission income R10.50/R17.50/R28.00 gives margin -R1.46/R5.54/R16.04. The CSV sensitivity formulas cover all three AOVs and commission percentages. Break-even with unknown fixed costs must be set from the actual invoices; the model exposes formula `fixed monthly costs / (commission revenue per paid order − blended PayFast − WhatsApp/email per paid order)`.

PayFast fees are shown separately from infrastructure. Public PayFast Aggregation prices checked 25 November 2026: cards 3.2% + R2; Instant EFT 2%, minimum R2; stated ex VAT. Other enabled methods have different tariffs. Payment mix and refund share are unknown. This excludes PayFast fees from the infrastructure total as requested.

## 12. Polling metrics by order volume

For an order page open for 30 minutes per submitted order, the pre-change customer tracker generated about 360 periodic HTTP calls (180 cycles x two endpoints). The adaptive implementation makes about 62 polling calls plus two initial calls, about 64 total, an estimated 82.2% reduction. If the customer keeps the page open after a terminal status, subsequent checks are one list request per minute and skip detail. New orders placed in another tab are detected by that list check. Apply these values to actual observed order-page sessions, not order volume alone; one order does not imply a customer left the tracking page open for exactly 30 minutes.

Monthly session estimates at 300/900/2,400/4,500 are approximately 19,200/57,600/153,600/288,000 requests if each order has one 30-minute tracking session after optimization, versus 108,000/324,000/864,000/1,620,000 before. This assumes one tracking session per order and includes initial calls; it excludes extra sessions and payment-return checks. Customer tracking request counts are derived estimates, not actual request logs.

For staff/admin users, use active page-hours: after optimization each staff user produces 60 pending checks per open hour, plus up to 120 additional order-list/analytics calls per hour on the orders page. Each admin support page produces 60 ticket-list calls per visible hour. Before, staff/admin pending checks were 120/hour and orders page added up to 240/hour; support was 120/hour. Multiply by measured active user-hours to estimate monthly traffic. DB statement counts per route vary by data and are not safely reducible to one fixed number from static inspection; no production query logs or EXPLAIN data were available.

## 13. Risks and uncertainties

1. Hosting providers and live plan usage are not accessible in this repository. Replace placeholders with invoices and service metrics.
2. User-specified order volume is not an observed forecast; completed paid share, refund rate, average order value and payment method mix need real data.
3. Twilio's platform fee is verified; Meta's updated October 2026 South Africa utility rate is based on published rate card summaries and should be verified inside Meta billing. Twilio says country and category affect per-template rates.
4. Staff WhatsApp recipients/message counts depend on active staff roster and configured events; current code may send several operational messages per lifecycle.
5. `NotificationService` still instantiates a no-op SMS notifier and exposes customer push status notifications. SMS is not sent; push is not email/WhatsApp and needs a product policy decision if “only” is intended to exclude push.
6. There is a policy/code inconsistency: the latest instructions say FAQ assistant is removed, but assistant UI, route, backend proxy, and FastAPI service are still present. They are excluded from production cost model as requested; disable/remove after confirming deployment and desired customer UI state.
7. Delivery/address code and schema still exist from the collection-only product work; they are not part of this polling optimization or cost model.
8. Customer order tracking selects latest order, not latest active order. The client therefore retains a low-rate list-only check after terminal status to notice a new order, while skipping repeated detail fetches. A dedicated active-order contract would be needed to remove that remaining list check safely.
9. No RAG, image storage, Twilio sender/Meta account, provider billing, Railway resource charts, Netlify usage, DNS registrar invoice, or PayFast payment-method mix is available here.
10. Costs/profit exclude salaries, food/packaging, merchant fulfillment, rent, VAT remittance, income tax, refunds beyond scenario assumption, chargebacks, FX spread, and other business costs. Profit outputs are operating estimates, not net profit.

## 14. Recommendations and next-stage plan

1. Confirm actual Railway project services/plan, CPU/RAM/volume/egress usage, DB backups and invoice. Confirm Netlify account plan and monthly credit chart.
2. Export a representative 30-day order/payment history, average amount, payment method mix, declined/refunded shares and active customer/staff roster to replace model assumptions.
3. Confirm the actual platform revenue policy (commission/fixed/customer/seller charge) and whether prices are before/after VAT.
4. Confirm staff WhatsApp message templates, recipients and event mapping, and inspect Meta/Twilio bills and configured message SIDs.
5. Confirm if assistant UI/service is truly disabled in production; remove or hide it only after ensuring staff/customer FAQ support replacement.
6. Stage 2 polling changes are implemented and passed JavaScript syntax and PHP model/security checks. The Playwright browser suite could not launch because Chromium was missing and the browser download failed certificate verification.
7. Build a customer active-order API contract and database query/index only after reviewing migration plan. User instructions require approval before production database migration; no migration has been applied.
8. Before rollout, run database/API integration checks against a local or staging MySQL instance and compare the modeled request counts with real staging logs. The browser suite requires the Playwright Chromium binary, which was unavailable initially and is being installed for a retry.

## 15. Current sources for provider prices

Prices were checked on 25 November 2026. These are linked provider pages; account-specific discounts, billing, VAT and FX can change the final amount.

- [Railway pricing and resource rates](https://docs.railway.com/pricing) and [plan details](https://docs.railway.com/pricing/plans).
- [Netlify pricing](https://www.netlify.com/pricing/) and [credit usage rates](https://docs.netlify.com/manage/accounts-and-billing/billing/billing-for-credit-based-plans/billing-faq-for-credit-based-plans/).
- [Resend pricing](https://resend.com/pricing).
- [Twilio WhatsApp pricing](https://www.twilio.com/en-us/whatsapp/pricing) (US$0.005 per message; Meta pass-through varies by category and destination).
- [PayFast fees](https://payfast.io/fees/) (current published Aggregation fees).
- [Xneelo .co.za domain pricing](https://xneelo.co.za/domains/) (R110/year listed).
- [XE USD/ZAR historical conversion](https://www.xe.com/en-gb/currencyconverter/convert/?Amount=1&From=USD&To=ZAR&r=15) (1 USD = 17.6286 ZAR, 25 November 2026 07:04 UTC).
- South Africa Meta utility fee modeled at US$0.0095 from the October 2026 rate card; see the [official Meta WhatsApp pricing/rate cards](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing/) and confirm the exact account currency/rate before relying on the estimate.

