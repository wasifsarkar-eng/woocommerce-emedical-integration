# Architecture — WooCommerce eMedical Health Integration

Plugin slug: `woocommerce-emedical-integration` · Namespace: `WCEMed` ·
Prefix: `wc_emed_` · Text domain: `woocommerce-emedical-integration`

---

## 1. Component map

```
woocommerce-emedical-integration.php   Bootstrap: constants, autoloader, WC dependency
                                       guard, HPOS + Blocks feature declaration,
                                       activation/deactivation hooks.

includes/
  class-plugin.php          Container + wiring. Instantiates every service once and
                            registers hooks. The only place that knows about all
                            other classes.
  class-install.php         dbDelta schema (2 tables), schema versioning/migrations,
                            secure upload dir creation, intake page creation.
  class-logger.php          wc_get_logger() wrapper, source "wc-emedical".
  class-redactor.php        Recursive secret/PHI redaction. Everything logged or
                            stored as a "last API result" passes through it.
  class-settings.php        Typed accessor over the wc_emed_settings option
                            (autoload=no) + constant/filter overrides.
  class-api-client.php      The only class that performs HTTP. Auth headers, timeouts,
                            rate pacing, WP_Error normalisation, retryability
                            classification.
  class-patient.php         Stable PatientId minting/lookup (user meta, guest table,
                            order meta) with filters.
  class-product-mapping.php Per-product/variation eMedical config, variation override
                            resolution, eligibility test.
  class-payload-builder.php Order + intake + mapping -> MOCT or external payload.
                            Drops empty optionals. Never invents clinical values.
  class-validator.php       Pre-flight validation producing coded WP_Errors.
  class-order-service.php   THE submission service. Idempotency, locking, state
                            machine, retry scheduling, cancel, manual actions.
  class-lock.php            Atomic cross-process lock (options-table INSERT).
  class-scheduler.php       Action Scheduler registration + all callbacks.
  class-intake.php          Intake orchestration: tokens, access control, storage,
                            workflow A/B gating, shortcode + form handler.
                            store_intake() is the single write path every intake
                            source uses.
  class-intake-fields.php   Field registry + per-field enabled/required config.
  class-gravity-forms.php   OPTIONAL bridge. Renders a mapped Gravity Form in place
                            of the built-in one via wc_emed_intake_form_output,
                            maps the entry onto intake fields, moves GF uploads
                            into protected storage, suppresses GF notifications,
                            and registers its own settings section. Entirely inert
                            unless Gravity Forms is active and a form is selected.
  class-file-store.php      Protected upload dir, MIME/size validation, base64
                            encoding for transmission, retention deletion.
  class-webhook-signature.php  HMAC parse/verify (raw body, timestamp window).
  class-webhook-controller.php REST route, fast path, dedupe, enqueue.
  class-webhook-store.php   Custom table CRUD for event dedupe + retention cleanup.
  class-status-sync.php     Applies visit/script data to order meta, notes, emails
                            and (optional) WC status mapping. Monotonic guard.
  class-order-lookup.php    HPOS-safe order lookup by _emed_visit_id.
  class-emails.php          4 optional WC_Email subclasses + manager.
  class-privacy.php         GDPR exporter + eraser with retention guards.
  admin/
    class-admin.php         Assets, notices, AJAX router, capability gate.
    class-settings-page.php WooCommerce > Settings > eMedical (5 sections).
    class-product-data.php  Product data tab + variation fields.
    class-order-ui.php      Order metabox, actions, safe result viewer.
    class-bulk-actions.php  "Retry eMedical Sync" bulk action (queued, never inline).
```

Nothing in the plugin reads or writes the active theme, and no template in the
theme is required. Front-end output is one shortcode-rendered template that the
theme may optionally override via `templates/medical-intake.php`.

---

## 2. Data flow

### 2.1 Outbound (happy path)

```
Payment succeeds
  woocommerce_payment_complete            ─┐
  woocommerce_order_status_processing      ├─► Order_Service::maybe_enqueue( $order )
  woocommerce_order_status_completed       │      • is_paid()?
  woocommerce_order_status_on-hold (opt)  ─┘      • has eligible item?
                                                  • already has _emed_visit_id? -> stop
                                                  • intake complete? -> no: awaiting_intake
                                                  • wc_emed_should_submit_order filter
                                                  ▼
                                   as_schedule_single_action( wc_emed_submit_order )
                                                  ▼  (checkout has already returned)
                          Scheduler::submit_order() -> Order_Service::submit()
                                                  ▼
                     Lock::acquire( order )  ──fail──► reschedule +60s, exit
                                                  ▼
                     Validator::validate_order()  ──fail──► permanent? mark failed
                                                  ▼
                     Payload_Builder::build_moct_payload()
                                                  ▼
                     API_Client::create_visit()
                        ├ success        -> store VisitId, status "sent", note, email
                        ├ retryable      -> status "retrying", backoff reschedule
                        ├ permanent      -> status "failed", admin notice
                        └ ambiguous      -> status "needs_reconciliation", STOP
                                                  ▼
                     Lock::release()  (always, in finally)
```

Every hook funnels through `maybe_enqueue()`; only `Order_Service::submit()`
ever calls the create endpoint. There is exactly one code path to eMed.

### 2.2 Inbound (webhook)

```
POST /wp-json/wc-emed/v1/webhook
  1. Webhook_Signature::verify( raw body, X-eMed-Signature, secret )   -> 401 on fail
  2. Envelope sanity: event_id + event_type present                    -> 400 on fail
  3. Webhook_Store::record()  (UNIQUE event_id)
       already present -> return 200 {"status":"duplicate"}            (no business logic)
  4. as_enqueue_async_action( wc_emed_process_webhook_event, [row id] )
  5. return 200 {"status":"queued"}                                    (< ~50 ms)

  ... later, in Action Scheduler ...
  Scheduler::process_webhook_event()
    -> Order_Lookup::by_visit_id()   (no match -> record "orphan", 200 already sent)
    -> Status_Sync::apply_event()    -> order meta, note, optional WC status, email
    -> Webhook_Store::mark_processed()
```

---

## 3. Security model

| Concern | Control |
| --- | --- |
| Credentials at rest | Single `wc_emed_settings` option, `autoload = no`. Secrets can instead come from `WC_EMED_API_PASSWORD` / `WC_EMED_WEBHOOK_SECRET` constants (wp-config.php), which take precedence and are never written to the DB. |
| Credentials in transit to the browser | Password/secret inputs render `value=""` with a "saved" indicator. Submitting an empty secret field keeps the stored value. No credential is ever localized into JS or printed in HTML. |
| Credentials in logs | `Redactor` strips `password`, `secret`, `authorization`, `customer`, `token`, and all base64/PHI keys before anything reaches `wc_get_logger()`, order notes, or the "last API result" viewer. |
| Webhook authenticity | HMAC-SHA256 over `t . "." . rawBody`, 300 s window, `hash_equals`. No processing before verification. |
| Webhook replay | `UNIQUE(event_id)` in `wc_emed_events`; duplicates short-circuit to 200. |
| Admin actions | `current_user_can( 'manage_woocommerce' )` + per-action nonces on every AJAX/POST handler. |
| Intake access | Order key match **and** `hash_equals` on a 64-char per-order token **and**, for orders owned by a user, `get_current_user_id()` must match. Guest orders additionally accept the token only. Tokens are single-order and regenerable. |
| PHI at rest | Medical fields live in order meta (HPOS-native, not public). Files live outside the Media Library in `uploads/wc-emed-secure/<random>/` with `.htaccess`, `web.config` and `index.php` guards, random 32-hex filenames, and no attachment post. |
| PHI in output | Never in order notes, never in WooCommerce emails, never in REST responses, never in the front-end DOM beyond the customer's own intake form. |
| Least privilege | Only `manage_woocommerce` sees the panel; only `manage_options` can change credentials. |

**Not a compliance claim.** The plugin reduces exposure; it does not make a site
HIPAA compliant. Hosting, encryption at rest, backups, access control, audit
logging and BAAs remain the site owner's responsibility. See README "Security
notes".

---

## 4. Idempotency model

Three independent guards, any one of which is sufficient:

1. **State guard** — `submit()` re-reads the order from the datastore (never a
   cached object) and aborts if `_emed_visit_id` is non-empty or
   `_emed_sync_status` is `sending`/`sent`/`cancelled`.
2. **Atomic lock** — `Lock::acquire()` performs a single
   `INSERT INTO wp_options (option_name, option_value, autoload)` for
   `wc_emed_lock_{order_id}`. `option_name` carries a UNIQUE index, so exactly
   one process can win regardless of race. Locks self-expire (default 300 s) so
   a fatal error cannot wedge an order forever. This is the *only* custom SQL in
   the plugin and it targets `wp_options`, never WooCommerce order tables.
3. **Scheduler guard** — before scheduling, `as_has_scheduled_action()` /
   `as_get_scheduled_actions()` is consulted for a pending
   `wc_emed_submit_order` with the same `order_id`, so double hook fire cannot
   queue twice.

**Ambiguity rule.** A timeout *after* the request was transmitted is not a
failure — the visit may exist. `cURL error 28` / `http_request_failed` after the
body was sent moves the order to `needs_reconciliation`, writes an admin note,
and **never** auto-retries the create. The admin reconciles manually (they can
look the visit up in the eMed portal and paste the VisitId via *Link existing
VisitId*, or explicitly force a resend).

---

## 5. Async processing & retries

Action Scheduler (bundled with WooCommerce) is the only queue. Group:
`wc-emed`.

| Action | Trigger | Notes |
| --- | --- | --- |
| `wc_emed_submit_order` | paid + eligible + intake complete | single, args `{order_id, attempt}` |
| `wc_emed_refresh_status` | admin, reconciliation | single |
| `wc_emed_process_webhook_event` | REST endpoint | async single |
| `wc_emed_cancel_visit` | admin | single |
| `wc_emed_reconcile` | recurring, configurable (default off) | scans only *active* eMed orders stale beyond N hours, capped batch |
| `wc_emed_cleanup_events` | daily | deletes `wc_emed_events` rows older than retention |

Backoff (filterable via `wc_emed_retry_delays`): `60, 300, 900, 3600, 10800`
seconds. Max attempts filterable via `wc_emed_retry_count` (default 5).

**Never retried:** 401, 403, validation errors, `EMED_ALREADY_SUBMITTED`,
`EMED_MISSING_INTAKE` (that one waits for intake instead).
**Retried:** timeouts before transmission, connection errors, 429, 5xx, and any
error whose body carries `"retryable": true`.

Rate pacing: the client keeps a rolling 60-second request counter in a transient
and, at ≥55 requests, sleeps or defers rather than tripping the documented
60 req/min/IP limit.

---

## 6. WooCommerce compatibility

* **HPOS** — declared via
  `FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true )`.
  All order access uses `wc_get_order()`, `$order->get_meta()`,
  `update_meta_data()`, `save()`. Order lookup by VisitId uses
  `wc_get_orders( [ 'meta_query' => ... ] )` which the HPOS datastore translates
  natively — there is no `wp_postmeta` SQL anywhere.
* **Cart/Checkout Blocks** — declared compatible via
  `declare_compatibility( 'cart_checkout_blocks', __FILE__, true )`. The plugin
  adds **no** checkout fields, so it cannot break Blocks. Intake lives on its own
  page. Order creation is captured through `woocommerce_checkout_order_processed`
  **and** `woocommerce_store_api_checkout_order_processed` so Store API orders
  behave identically.
* **Order metabox** registers on both `shop_order` and
  `woocommerce_page_wc-orders` screens.
* **Manual/offline gateways** — because triggers include paid status
  transitions, an order marked Processing days later still submits.

---

## 7. Medical-data storage decisions

| Data | Where | Why |
| --- | --- | --- |
| DOB, sex, height, weight, allergies, conditions, medications, consent | Order meta `_emed_intake` (single serialized array) | HPOS-native, deleted by the eraser, never autoloaded, one key to purge |
| Questionnaire answers | Order meta `_emed_intake['questionnaire']` | Same |
| ID photo, full-body photo, attachments | `uploads/wc-emed-secure/<rand>/<32hex>.<ext>`; order meta stores only the relative path + original name + mime | Media Library entries are publicly enumerable and get URLs; these must not |
| Base64 payloads | Built in memory at submit time, never persisted | Minimises PHI at rest |
| Signed Rx PDFs | Not stored unless *Retain signed prescriptions* is on; then protected storage | Data minimisation |
| Webhook payloads | **Not** stored. Only `event_id, event_type, visit_id, order_id, received_at, processed_at, status, message` | Payloads contain PHI |
| Guest patient mapping | `wc_emed_patients` table: `email_hash` (SHA-256 of lowercased email + salt), `patient_id` | Stable PatientId across guest orders without storing the email |

Retention: intake files are deleted after successful transmission when *Delete
uploads after transmission* is on (default on). Intake meta is retained by
default because it is the audit record of what was sent; the eraser removes it
on request unless *Retention lock* is enabled.

---

## 8. State machine (`_emed_sync_status`)

```
(none) ──eligible+paid──► queued ──► sending ──► sent
   │                         │           │
   │                         │           ├──retryable──► retrying ──► sending
   │                         │           ├──permanent──► failed
   │                         │           └──ambiguous──► needs_reconciliation
   │                         │
   └──intake missing──► awaiting_intake ──intake completed──► queued

sent ──admin cancel ok──► cancelled
sent ──cancel refused by eMed──► sent (error recorded, no state change)
```

Timestamps recorded for every transition in `_emed_state_history` (capped to the
last 20 entries, no PHI).

---

## 9. Extensibility

Filters: `wc_emed_should_submit_order`, `wc_emed_patient_id`,
`wc_emed_order_reference`, `wc_emed_visit_type`, `wc_emed_drug_payload`,
`wc_emed_visit_payload`, `wc_emed_external_order_payload`,
`wc_emed_submission_trigger`, `wc_emed_retry_count`, `wc_emed_retry_delays`,
`wc_emed_status_mapping`, `wc_emed_intake_fields`, `wc_emed_api_base_url`,
`wc_emed_request_args`, `wc_emed_is_eligible_item`, `wc_emed_log_redact_keys`.

Actions: `wc_emed_before_submit`, `wc_emed_after_submit`,
`wc_emed_submission_failed`, `wc_emed_webhook_received`,
`wc_emed_status_updated`, `wc_emed_intake_completed`, `wc_emed_visit_cancelled`.
