# WooCommerce eMedical Health Integration

Sends eligible paid WooCommerce orders and medical intake data to the
[eMedical Health (eMed) public API](https://emedical.health/docs), stores the
returned `VisitId` on the order, and keeps consultation, prescription, pharmacy
and shipping information in sync through signed webhooks.

* **Slug:** `woocommerce-emedical-integration`
* **Namespace:** `WCEMed` · **Prefix:** `wc_emed_` · **Text domain:** `woocommerce-emedical-integration`
* **Requires:** WordPress 6.2+, WooCommerce 8.0+, PHP 7.4+
* **API research notes:** [`docs/emed-api-notes.md`](docs/emed-api-notes.md)
* **Architecture:** [`docs/architecture.md`](docs/architecture.md)

---

## Contents

1. [Requirements](#1-requirements)
2. [Installation](#2-installation)
3. [eMedical credential setup](#3-emedical-credential-setup)
4. [API connectivity test](#4-api-connectivity-test)
5. [Product mapping](#5-product-mapping)
6. [Medical intake setup](#6-medical-intake-setup)
7. [Medical intake workflow](#7-medical-intake-workflow)
8. [Webhook setup](#8-webhook-setup)
9. [Status mapping](#9-status-mapping)
10. [External Prescription mode](#10-external-prescription-mode)
11. [Order administration](#11-order-administration)
12. [Logs and troubleshooting](#12-logs-and-troubleshooting)
13. [Security notes](#13-security-notes)
14. [Data retention](#14-data-retention)
15. [Testing](#15-testing)
16. [Hooks reference](#16-hooks-reference)
17. [File and class map](#17-file-and-class-map)
18. [Known limitations](#18-known-limitations)
19. [Upgrading](#19-upgrading)

---

## 1. Requirements

| Component | Minimum | Notes |
| --- | --- | --- |
| WordPress | 6.2 | Multisite supported (per-site configuration) |
| WooCommerce | 8.0 | Provides Action Scheduler and the HPOS/Blocks feature APIs |
| PHP | 7.4 | Tested through PHP 8.4 |
| HTTPS | required for webhooks | eMedical only delivers to HTTPS endpoints |

**Verified running** against WordPress 7.1, WooCommerce 11.1.0 with **HPOS
enabled**, Gravity Forms 3.1.0.3 and PHP 8.4 — plugin active with no boot
errors, both tables created, protected upload directory guarded, REST webhook
route registered (POST), and `Order_Lookup::by_visit_id()` confirmed to return
the correct order under HPOS rather than merely the most recent one.

The plugin has no theme dependency. It does not require, and does not touch,
`functions.php`, Salient, Elementor or WPBakery.

## 2. Installation

1. **Plugins → Add New → Upload Plugin**.
2. Upload `woocommerce-emedical-integration.zip`, install, activate.
3. Activation creates two database tables, a protected upload directory, and a
   page named **Medical Information** holding the `[wc_emed_medical_intake]`
   shortcode.
4. Go to **WooCommerce → Settings → eMedical**.

Nothing is sent to eMedical until you tick **Enable integration** and supply
credentials.

## 3. eMedical credential setup

**WooCommerce → Settings → eMedical → Connection**

| Field | Value |
| --- | --- |
| API base URL | `https://emedical.health/api/public` (default) |
| API username | Issued by the eMed team |
| API password | Issued by the eMed team |
| Customer / clinic name | Your clinic name **in plain text** — the plugin Base64-encodes it into the required `Customer` header |
| Integration mode | *MOCT Consultation* (default) or *External Prescription* |
| Test mode | Sends `FirstName: "Test"`, which eMedical documents for non-production data |

Password and secret fields are write-only: the saved value is never rendered
back into the page. Leaving one blank keeps the stored value.

### Supplying secrets from `wp-config.php` (recommended for staging)

```php
define( 'WC_EMED_API_BASE_URL',   'https://staging.example/api/public' );
define( 'WC_EMED_API_USERNAME',   'clinic_api' );
define( 'WC_EMED_API_PASSWORD',   '...' );
define( 'WC_EMED_CLINIC_NAME',    'Test Clinic' );
define( 'WC_EMED_WEBHOOK_SECRET', 'whsec_...' );
```

A value supplied by a constant takes precedence, is never written to the
database, and its settings field is disabled with an explanatory note.

## 4. API connectivity test

Save your credentials, then press **Test eMedical Connection**. The button
issues a server-side `GET /api/public/ping`; no credential ever reaches the
browser. A success reports:

```
Connection successful.
Authenticated account: clinic_api
Clinic: Test Clinic
eMedical server time: 2026-09-04T12:00:00.000Z
```

Failures are shown as a sanitised message with an internal error code
(`EMED_AUTH_FAILED`, `EMED_FORBIDDEN`, `EMED_CONNECTION`, …). The API password
is never displayed.

## 5. Product mapping

Only products you configure are sent. Ordinary products are ignored entirely.

Edit a product → **Product data → eMedical**:

| Field | Sent as | Notes |
| --- | --- | --- |
| Enable eMedical integration | — | Off means this product is never sent |
| Visit type | `VisitType` | Free text agreed with your clinic, e.g. `Weightloss` |
| Drug name | `Drug[].Name` | **Required** when enabled |
| Strength | `Drug[].Strength` | |
| Quantity | `Drug[].Quantity` | The dispensed quantity for **one** purchase |
| Metric | `Drug[].Metric` | e.g. `mL` |
| Refills | `Drug[].Refills` | Whole number 0–99 |
| Drug notes | `Drug[].Notes` | |
| Prescription only | `PrescriptionOnly` | eMedical returns a signed Rx instead of dispensing |
| eMedical drug reference | — | Your own internal reference; not part of the documented request |

**Worked example**

```
WooCommerce product : Semaglutide Program
  Enable            : yes
  Visit type        : Weightloss
  Drug name         : Semaglutide
  Strength          : 2.5mg/mL
  Quantity          : 3
  Metric            : mL
  Refills           : 2
  Notes             : For weight loss management
```

### Variable products

Every field also appears on each variation. A blank variation field inherits the
parent; a filled one overrides it. **Enable** and **Prescription only** offer an
explicit *Inherit from parent* option.

### Rules the plugin enforces

* The **WooCommerce cart quantity is deliberately ignored.** Buying 7 of a
  product sends the configured `Quantity`, not `7`. Dispensed quantity is a
  clinical value and only an administrator sets it.
* Nothing is inferred from price or product title.
* An order containing several eligible treatments produces a multi-entry `Drug`
  array; non-eligible lines are omitted.
* An eligible item with no configured drug name blocks submission with
  `EMED_MISSING_DRUG_CONFIG` rather than sending something incomplete.

Override generated payloads with `wc_emed_drug_payload` / `wc_emed_visit_payload`.

## 6. Medical intake setup

**WooCommerce → Settings → eMedical → Medical intake**

Each field can be independently **enabled** and **required**:

| Field | eMedical field |
| --- | --- |
| Date of birth | `DateOfBirth` |
| Sex | `Sex` |
| Height / Weight | `Height` / `Weight` |
| Allergies | `Allergies` |
| Medical conditions | `MedicalConditions` |
| Current medications | `CurrentMedications` |
| Medication history consent | `DrugHistoryConsent` |
| Medical questionnaire | `Questionnaire` |
| Photo ID | `IdJpg` |
| Full-body photo | `FullBodyJpg` |
| Additional documents | `Attachments` |

Defaults are conservative: identity and consent on, imaging off.

Questionnaire questions are entered one per line and sent as eMedical's
documented `{ "Q1": …, "A1": …, "Q2": …, "A2": … }` object.

Uploads accept JPG, PNG and PDF only, are validated by **content** (not by
extension), and are size-limited by a setting you control.

## 7. Medical intake workflow

Both workflows are configurable under **Workflow → Intake workflow**, and both
guarantee that an incomplete consultation is never transmitted.

### Workflow A — after payment (default, recommended)

```
Product → Cart → Checkout → Payment
  → order marked "Awaiting medical intake"
  → customer gets a secure link (thank-you page, my-account order, optional email)
  → customer completes the form
  → submission is queued automatically
```

This is the default because it cannot cost you a sale: payment always succeeds
first, and eMedical never sees a partial record.

### Workflow B — before checkout

```
Product → Cart → (redirected to intake page) → Checkout → Payment
  → submission is queued immediately
```

A customer whose cart contains an eMedical treatment is redirected from checkout
to the intake page until the required fields are complete. Because this is a
page-level redirect and not a checkout field, the classic checkout and the
Checkout Block behave identically.

### Intake link security

The link is `?wc_emed_order={id}&key={order_key}&token={64-hex token}`. Access
requires **all** of:

* a matching order key (constant-time compare),
* a matching per-order token (constant-time compare),
* and, when a visitor is logged in, that they own the order.

Changing the order id in the URL therefore cannot expose another customer's
medical information.

### Using Gravity Forms instead of the built-in form (optional)

**WooCommerce → Settings → eMedical → Gravity Forms**

If Gravity Forms is active you can use one of your own forms as the intake form.
It renders on the *same* secure, token-protected page, and its answers are
written into the *same* `_emed_intake` order meta — so validation, payload
building, log redaction, upload retention, the privacy eraser and the automatic
submission trigger all behave identically. Nothing bypasses the intake layer.

Setup:

1. Build your form in Gravity Forms. Add the fields you want; mark the ones that
   matter as required there too.
2. Tick **Use Gravity Forms**, pick the form, and save.
3. Map each enabled intake field to a Gravity Forms field in the table that
   appears. Composite inputs are selectable individually (e.g. `10.1` for a
   consent field's checkbox). An unmapped field is simply not collected.
4. Leave **Move uploads to protected storage** and **Suppress form
   notifications** on.

The bridge is fail-safe: if Gravity Forms is deactivated, or the selected form
is deleted **or deactivated**, the plugin falls back to its built-in intake form
and logs a warning. Nothing breaks and no customer sees an empty page.

Verified against **Gravity Forms 3.1.0.3**. The bridge calls only long-stable
public APIs — `GFAPI::get_form()` / `get_forms()` / `delete_entry()`,
`gravity_form()`, `gravity_form_enqueue_scripts()`, and the `gform_form_tag`,
`gform_validation_{id}`, `gform_after_submission_{id}`, `gform_pre_send_email`
and `gform_disable_notification` hooks. Gravity Forms 3.x has its own minimum of
WordPress 6.5 and PHP 7.4, which is stricter than this plugin's.

> **Script loading:** Gravity Forms decides what to enqueue by scanning post
> content for its own shortcode or block. The intake page holds
> `[wc_emed_medical_intake]` instead, so the bridge calls
> `gravity_form_enqueue_scripts()` on that page explicitly. Without it the form
> would render with no JavaScript and conditional logic, date pickers and
> multi-page navigation would silently fail.

#### Why the two data-minimisation options matter

Gravity Forms is built to retain and surface submissions, which is close to the
opposite of what medical intake needs:

| Gravity Forms default | What the bridge does |
| --- | --- |
| Entries readable by anyone with `gravityforms_view_entries` — a broader group than `manage_woocommerce` | Offers **Delete the entry after transfer** (off by default, because it also removes GF's audit trail) |
| The default admin notification emails `{all_fields}` — conditions, medications and allergies in plaintext | **Suppress form notifications** blocks every notification for the mapped form (`gform_pre_send_email` + `gform_disable_notification`) |
| Uploads rest under `wp-content/uploads/gravity_forms/…`, protected by path obscurity rather than a deny rule | **Move uploads to protected storage** re-validates each file by content and moves it into the plugin's deny-all store, deleting the GF copy |

#### Details worth knowing

* **Dates are converted using the field's own `dateFormat`,** so a `dmy` field
  is not silently read as `mdy`. `11/02/1982` on a dmy field becomes
  `1982-02-11`, not `1982-11-02`. A test covers exactly this.
* **Consent is stored as an explicit boolean.** An unchecked box stores `false`
  — it is never omitted and never assumed.
* **Required intake fields are enforced at GF validation time** (via
  `gform_validation_{id}`), so an administrator who forgets to mark a field
  required in Gravity Forms cannot strand orders in *Awaiting medical intake*
  with no explanation to the customer. File fields are left to GF's own required
  logic.
* **Order context is never trusted from the form.** The hidden order/key/token
  inputs exist only for multi-page and AJAX submissions; `handle_submission()`
  re-authorises from scratch with the same constant-time order-key and token
  comparison the intake page uses.
* **Upload URLs are resolved safely.** An entry value that points outside the
  uploads directory, or contains traversal, is refused rather than read.

#### Questionnaire mapping

If the questionnaire field is enabled, each configured question gets its own row
in the mapping table (`questionnaire.0`, `questionnaire.1`, …), so one Gravity
Forms field maps to one question. The result is still assembled into eMedical's
documented `{ Q1, A1, Q2, A2, … }` object.

## 8. Webhook setup

**WooCommerce → Settings → eMedical → Webhooks** shows your exact endpoint:

```
https://your-site.example/wp-json/wc-emed/v1/webhook
```

Then, in eMedical:

1. Open the **eMedical API Portal**.
2. Go to **Webhooks**.
3. Choose **Add Webhook** and paste the HTTPS URL above.
4. Subscribe to the events you need:
   * `moct.visit.created`
   * `moct.visit.status_changed`
   * `moct.script.status_changed`
   * `moct.script.tracking_added`
   * `moct.prescription.signed`, `moct.prescription.held`,
     `moct.prescription.released` — if you use Prescription Only
   * `pharmacy.script.*` — optional, clinic-wide
5. **Copy the signing secret. eMedical shows it once.**
6. Paste it into **Webhook signing secret** and save.
7. Use the portal's test webhook feature.
8. Confirm the delivery appears in **Recent webhook deliveries** with status
   `received` or `processed`.

If nothing appears, the delivery was rejected before it was recorded — check the
`wc-emedical` log for `EMED_WEBHOOK_SIGNATURE_FAILED` (wrong secret),
`EMED_WEBHOOK_STALE_TIMESTAMP` (server clock drift over five minutes) or
`EMED_WEBHOOK_SIGNATURE_MALFORMED`.

**Rotating the secret:** eMedical's rotation takes effect on the next delivery
with no overlap. Save the new secret in WooCommerce first, then rotate.

### How verification works

Exactly as documented: parse `t=` and `v1=` from `X-eMed-Signature`, reject when
`|now − t| > 300`, compute `HMAC_SHA256(secret, t + "." + raw body)` over the
**untouched** request body, and compare with `hash_equals()`. Nothing is
processed before verification succeeds.

Duplicate deliveries are detected by `event_id` (unique index) and acknowledged
with `200` without re-running any business logic. Heavy work is queued, so the
endpoint answers well inside eMedical's 10-second timeout.

## 9. Status mapping

**Settings → eMedical → Status mapping**

By default **every** eMedical status maps to *No change* — only eMedical
metadata on the order is updated. Map a status to a WooCommerce status only when
that genuinely reflects your fulfilment process.

> An approved consultation is not a fulfilled order. Do not map
> *Approved by Prescriber* to *Completed* unless your process really ends there.

Statuses eMedical adds in future are handled safely: an unmapped status updates
metadata only, and never errors.

## 10. External Prescription mode

Off by default. Use it only when your clinic already holds a signed
prescription; it targets `POST /api/public/emed/order`.

Before enabling it, fill in **Settings → eMedical → Prescriber** with the
authorised prescriber's real name, address, phone, **NPI**, DEA (for controlled
substances) and a signature image path. The plugin **never** generates an NPI,
a DEA number, a signature or any medical credential — submission is refused with
`EMED_MISSING_PRESCRIBER` if they are absent.

Products additionally need **NDC**, **Dosage form**, **Sig**, **Quantity** and,
where applicable, **Controlled substance**.

Per eMedical's documentation, an external order *is* a MOCT visit internally and
the returned `OrderId` arrives as `data.VisitId` in webhooks. The plugin stores
it in the same `_emed_visit_id` key, so webhook routing is identical in both
modes.

## 11. Order administration

The **eMedical Health** panel on each order shows sync state, patient ID, visit
ID, mode, visit type, consultation status, prescriber, pharmacy, prescription
status, script number, shipping status, tracking number, ship date, last sync,
last webhook, attempts, the prescription lines, intake completeness and the last
error.

Actions, shown only when valid for the current state:

| Action | Available when |
| --- | --- |
| **Send to eMedical** / **Retry sync** | No visit ID yet |
| **Refresh status** | A visit ID exists |
| **Cancel eMedical visit** | A visit ID exists and it is not already cancelled |
| **Link an existing Visit ID** | State is *Needs reconciliation* |
| **No visit was created — allow resend** | State is *Needs reconciliation* |
| **View last safe API result** | A result has been stored (redacted) |

A **Send even though this order is not paid** checkbox appears for unpaid
orders; it overrides the payment check only — every other validation still runs.

The orders list gains an **eMedical** column and a **Retry eMedical sync** bulk
action. Bulk retries are queued through Action Scheduler and spaced out, so no
admin request ever fires a burst of external HTTP calls.

### Sync states

`awaiting_intake` → `queued` → `sending` → `sent`, with `retrying`, `failed`,
`cancelled` and `needs_reconciliation` as terminal or waiting branches. Each
transition is timestamped in a capped, PHI-free history on the order.

## 12. Logs and troubleshooting

**WooCommerce → Status → Logs**, source **`wc-emedical`**.

| Symptom | Likely cause |
| --- | --- |
| Nothing is ever queued | Integration disabled, no eligible product, order not paid, or no submission trigger enabled |
| Order stuck at *Awaiting medical intake* | A required intake field is unanswered — the panel names it |
| `EMED_AUTH_FAILED` | Wrong username/password |
| `EMED_FORBIDDEN` | Wrong clinic name, customer mismatch, or an action not permitted for the visit's current status |
| `EMED_RATE_LIMIT` | 60 req/min/IP exceeded; retried automatically with backoff |
| `EMED_MISSING_DRUG_CONFIG` | An eligible product has no drug name configured |
| Order stuck at *Queued* | Action Scheduler is not running — check **WooCommerce → Status → Scheduled Actions** |
| Webhooks never arrive | URL not registered, not HTTPS, or the secret does not match |
| *Needs reconciliation* | A submission timed out after transmission; see below |

### Reconciling an ambiguous submission

The documented API has no "find a visit by OrderId" lookup, so when a request
times out *after* being transmitted the plugin cannot know whether a
consultation exists. It stops, rather than risk a duplicate. To resolve:

1. Look the order reference (`WC-{order number}`) up in the eMedical portal.
2. If a visit exists → **Link an existing Visit ID** and paste it. The plugin
   verifies the ID against the API before storing it.
3. If none exists → **No visit was created — allow resend**, then send again.

## 13. Security notes

* **Credentials** live in one option with autoloading disabled, or in
  `wp-config.php` constants. They are never localized into JavaScript, printed
  in HTML, returned by REST, or written to a log. Password fields render empty.
* **Every admin entry point** checks `manage_woocommerce` and a nonce.
* **Webhook authenticity** is HMAC-SHA256 over the raw body with a 300-second
  window and `hash_equals`; replays are blocked by a unique `event_id` index.
* **Uploads** are stored outside the media library in
  `wp-content/uploads/wc-emed-secure/<random>/<32-hex>.<ext>` with
  `.htaccess`, `web.config` and `index.php` guards, `0600` permissions and no
  attachment post — so they are neither publicly enumerable nor guessable.
  **Verify this on your host**: request one of those URLs directly; you should
  get 403/404. On nginx add:

  ```nginx
  location ~* /wp-content/uploads/wc-emed-secure/ { deny all; return 404; }
  ```

  If you use a media-offload plugin, exclude this directory from it.
* **Logging** passes through a redactor that masks secrets, replaces base64
  blobs with byte counts, reduces names/emails/addresses to a presence flag and
  redacts clinical free text — in debug mode too.
* **Order notes and emails** contain status transitions and identifiers only,
  never medical content, questionnaire answers, images or full payloads.
* **The only custom SQL** in the plugin targets `wp_options` (the atomic lock)
  and the plugin's own two tables. No query ever touches `wp_posts`,
  `wp_postmeta` or the WooCommerce order tables directly.

**This plugin does not make your site HIPAA compliant.** It is designed to
minimise exposure. Hosting, encryption at rest, access control, audit logging,
backups, breach procedures, retention policy and business associate agreements
remain your responsibility.

## 14. Data retention

| Data | Default behaviour |
| --- | --- |
| Intake answers | Kept on the order as the record of what was sent |
| Uploaded documents | **Deleted after successful transmission** (setting) |
| Signed prescription PDFs | **Not retained** (setting) |
| Webhook payloads | **Never stored** — only delivery metadata |
| Webhook metadata | Pruned after 90 days (setting) |
| Guest patient mapping | A salted SHA-256 of the email, never the email itself |

**Privacy tools.** The plugin registers a WordPress personal-data **exporter**
and **eraser**. The eraser removes intake answers and uploaded documents but
retains the patient and visit identifiers so the dispensing clinic can reconcile
its records. Enabling **Retention lock** makes the eraser refuse outright — use
it where clinical or legal retention obligations apply, and say so in your
privacy policy (suggested text is added for you).

**Uninstall.** Data is preserved by default. Enabling *Remove all plugin data on
uninstall* makes deletion remove the settings, both tables, the plugin's order
and product meta, the user meta and the protected uploads. WooCommerce orders
themselves are never deleted.

## 15. Testing

### Automated

```bash
php tests/run-tests.php
```

No WordPress install, Composer package or network access is needed: the suite
ships a small WordPress stub layer and mocks HTTP through the same
`wc_emed_request_args` filter the plugin documents for mocking. **No real
patient data is used anywhere.**

182 assertions currently cover: Basic-auth and `Customer` header construction;
missing-credential refusal; 401/403 permanence; 429 with `Retry-After`; 500;
invalid JSON; timeout ambiguity on POST versus GET; eMedical's explicit
`retryable` flag; payload size capping; MOCT field names and omission of empty
optionals; `Drug` array construction and cart-quantity independence; multi-drug
orders; variation overrides; `PrescriptionOnly`; test mode; questionnaire
encoding; `OrderId`/`PatientId` filters; PatientId format and stability; DOB
validation; required-intake enforcement including explicit consent; drug
configuration validation; prescriber-credential refusal; duplicate-submission
refusal; unpaid-order refusal and admin override; webhook signature accept,
tamper, wrong secret, re-encoded body, stale, future, malformed, missing secret;
visit-id extraction for MOCT, external and pharmacy envelopes; redaction of
secrets, PHI and request args; state-history capping; and payload pruning.

For the Gravity Forms bridge: consent-to-boolean conversion; date normalisation
per `dateFormat` including the dmy/mdy distinction and impossible dates; entry
upload value parsing; upload URL resolution including traversal and off-site
refusal; full entry→intake mapping validated against the plugin's own validator;
unmapped and unchecked required fields still blocking submission; inertness when
Gravity Forms is absent; and field-map sanitisation on save.

To mock the API from your own tests or a staging site:

```php
add_filter( 'wc_emed_request_args', function ( $args, $url, $method ) {
    // Inspect $args['body'] / $args['headers'] here.
    return $args;
}, 10, 3 );

add_filter( 'pre_http_request', function ( $preempt, $args, $url ) {
    if ( false === strpos( $url, 'emedical.health' ) ) {
        return $preempt;
    }
    return array(
        'response' => array( 'code' => 200 ),
        'body'     => wp_json_encode( array( 'VisitId' => 1000123 ) ),
    );
}, 10, 3 );
```

### Manual checklist

**Setup**

- [ ] Plugin activates with no PHP notices; deactivating WooCommerce shows a
      graceful notice instead of a fatal error.
- [ ] **WooCommerce → Status** shows HPOS compatibility declared.
- [ ] **Test eMedical Connection** succeeds; a wrong password reports
      `EMED_AUTH_FAILED` and never prints the password.

**Products**

- [ ] Simple product mapping saves and round-trips.
- [ ] Variable product: a variation override wins; a blank variation inherits.
- [ ] An unmapped ordinary product in the same order is not sent.

**Checkout**

- [ ] Classic checkout completes normally with an eMedical product in the cart.
- [ ] Blocks checkout completes normally.
- [ ] Guest checkout works; a registered customer's PatientId is identical
      across two orders.
- [ ] With eMedical unreachable (block the domain in your hosts file) checkout
      still completes and the order is marked `retrying`.

**Submission**

- [ ] A paid, complete order gains a Visit ID and an order note.
- [ ] Firing `payment_complete` and a status change together creates exactly one
      visit.
- [ ] A manual gateway order that later moves to Processing submits then.
- [ ] Missing intake holds the order at *Awaiting medical intake*; completing the
      form queues submission automatically.
- [ ] **Retry sync**, **Refresh status** and **Cancel visit** all behave, and
      a cancel refusal is recorded without changing state.

**Webhooks**

- [ ] A valid signed delivery updates the order and appears in the table.
- [ ] A wrong secret returns 401 and changes nothing.
- [ ] A timestamp older than 300 s returns 400.
- [ ] Sending the same `event_id` twice returns 200 and runs the logic once.
- [ ] An unknown VisitId is recorded as `orphan` and still returns 200.

**Security**

- [ ] Changing `wc_emed_order` in the intake URL to another order is refused.
- [ ] A logged-in customer cannot open another customer's intake link.
- [ ] Requesting a file under `uploads/wc-emed-secure/` directly is refused.
- [ ] `view-source` on any admin page contains no credential.
- [ ] The `wc-emedical` log contains no password, secret, image or questionnaire
      answer after a full end-to-end run.

## 16. Hooks reference

### Filters

| Filter | Purpose |
| --- | --- |
| `wc_emed_should_submit_order` | Veto or force submission (`$should, $order, $trigger`) |
| `wc_emed_patient_id` | Substitute your own PatientId scheme (`$id, $order`) |
| `wc_emed_order_reference` | Change the `OrderId` format (`$ref, $order`) |
| `wc_emed_visit_type` | Override `VisitType` (`$type, $order`) |
| `wc_emed_drug_payload` | Rewrite one `Drug` entry (`$entry, $item, $order, $config`) |
| `wc_emed_visit_payload` | Rewrite the whole MOCT payload (`$payload, $order`) |
| `wc_emed_external_order_payload` | Rewrite the external order payload |
| `wc_emed_submission_trigger` | Change the active triggers |
| `wc_emed_retry_count` | Maximum attempts |
| `wc_emed_retry_delays` | Backoff schedule in seconds |
| `wc_emed_status_mapping` | eMedical → WooCommerce status map |
| `wc_emed_intake_fields` | Add or alter intake fields |
| `wc_emed_api_base_url` | Base URL |
| `wc_emed_request_args` | HTTP args — the documented mocking seam |
| `wc_emed_is_eligible_item` | Per-line eligibility |
| `wc_emed_log_redact_keys` | Extra keys to mask in logs |
| `wc_emed_intake_url` | The secure intake URL for an order |
| `wc_emed_intake_form_output` | Replace the intake form markup (`$html, $order, $values, $notices`) — the Gravity Forms bridge's seam |
| `wc_emed_gf_field_map` | The Gravity Forms field mapping |
| `wc_emed_gf_intake_data` | Intake data produced from a GF entry (`$data, $entry, $form, $order`) |
| `wc_emed_settings_sections` | Register an extra settings section |
| `wc_emed_settings_save_section` | Contribute sanitised values for a registered section |

### Actions

| Action | Fires |
| --- | --- |
| `wc_emed_loaded` | All services wired |
| `wc_emed_before_submit` | Immediately before transmission (`$order, $payload`) |
| `wc_emed_after_submit` | After a successful create (`$order, $visit_id, $response`) |
| `wc_emed_submission_failed` | On any failure (`$order, $error, $attempt`) |
| `wc_emed_awaiting_intake` | An order is held for intake (`$order`) |
| `wc_emed_intake_completed` | Intake became complete (`$order`) |
| `wc_emed_webhook_received` | A webhook authenticated (`$type, $id, $visit_id, $envelope`) |
| `wc_emed_status_updated` | eMedical data applied (`$order, $data, $source`) |
| `wc_emed_visit_cancelled` | A visit was cancelled (`$order, $visit_id`) |

## 17. File and class map

```
woocommerce-emedical-integration/
├── woocommerce-emedical-integration.php   Bootstrap, autoloader, HPOS/Blocks declaration
├── uninstall.php                          Opt-in data removal
├── readme.txt / README.md
├── docs/
│   ├── emed-api-notes.md                  Phase 1 research (source of truth)
│   └── architecture.md                    Phase 2 design
├── includes/
│   ├── class-plugin.php                   Container and wiring
│   ├── class-install.php                  dbDelta schema, secure dir, intake page
│   ├── class-settings.php                 Typed settings + constant overrides
│   ├── class-logger.php                   wc_get_logger() wrapper
│   ├── class-redactor.php                 Secret/PHI redaction
│   ├── class-api-client.php               All HTTP; error classification
│   ├── class-order-meta.php               Meta keys + state machine
│   ├── class-patient.php                  Stable PatientId
│   ├── class-product-mapping.php          Product/variation configuration
│   ├── class-payload-builder.php          Order → eMedical payload
│   ├── class-validator.php                Pre-flight validation
│   ├── class-order-service.php            Idempotent submission service
│   ├── class-lock.php                     Atomic cross-process lock
│   ├── class-scheduler.php                Action Scheduler jobs
│   ├── class-order-lookup.php             HPOS-safe lookups
│   ├── class-intake.php                   Intake UX, tokens, access control
│   ├── class-intake-fields.php            Field registry
│   ├── class-gravity-forms.php            Optional Gravity Forms intake bridge
│   ├── class-file-store.php               Protected uploads
│   ├── class-webhook-signature.php        HMAC verification
│   ├── class-webhook-controller.php       REST endpoint
│   ├── class-webhook-store.php            Event dedupe table
│   ├── class-status-sync.php              Applies eMedical data to orders
│   ├── class-privacy.php                  Exporter/eraser
│   ├── class-emails.php                   Notification manager
│   ├── emails/email-classes.php           4 WC_Email subclasses
│   └── admin/
│       ├── class-admin.php                Assets, notices, AJAX
│       ├── class-settings-page.php        WooCommerce → Settings → eMedical
│       ├── class-product-data.php         Product tab + variations
│       ├── class-order-ui.php             Order panel and list column
│       └── class-bulk-actions.php         Bulk retry
├── admin/{css,js}/                        Admin assets
├── public/{css,js}/                       Intake assets
├── templates/medical-intake.php           Overridable at yourtheme/wc-emed/
├── languages/
└── tests/                                 Stub layer + runnable suite
```

### Responsibility index

| Concern | File · class |
| --- | --- |
| **Outbound submission** | `includes/class-order-service.php` · `WCEMed\Order_Service` (with `class-payload-builder.php`, `class-validator.php`, `class-api-client.php`) |
| **Webhook verification** | `includes/class-webhook-signature.php` · `WCEMed\Webhook_Signature`, invoked by `includes/class-webhook-controller.php` · `WCEMed\Webhook_Controller` |
| **Retry processing** | `includes/class-scheduler.php` · `WCEMed\Scheduler` + `Order_Service::handle_failure()` / `retry_delay()` |
| **Product mapping** | `includes/class-product-mapping.php` · `WCEMed\Product_Mapping`; UI in `includes/admin/class-product-data.php` |
| **Medical intake** | `includes/class-intake.php` · `WCEMed\Intake` + `class-intake-fields.php`, `class-file-store.php`, `templates/medical-intake.php` |
| **Gravity Forms bridge** | `includes/class-gravity-forms.php` · `WCEMed\Gravity_Forms` (rendering, entry mapping, upload adoption, notification suppression, settings section) |
| **Status synchronisation** | `includes/class-status-sync.php` · `WCEMed\Status_Sync` |
| **Duplicate prevention** | `includes/class-lock.php` · `WCEMed\Lock` + `Order_Service::submit()` + `class-webhook-store.php` |

## 18. Known limitations

1. **Ambiguous timeouts need a human.** eMedical documents no lookup by
   `OrderId`, so a timeout after transmission cannot be resolved automatically.
   The plugin stops and offers *Link an existing Visit ID*. Documented above.
2. **No idempotency key is sent.** The API documents none, and the plugin does
   not invent a header the service may ignore. Duplicate prevention is local.
3. **Refills are not automated.** `POST /script-refill` is implemented on the
   API client (`Api_Client::script_refill()`) but no WooCommerce trigger — such
   as a subscription renewal — is wired to it, because eMedical does not
   document how a refill should map to a repeat order.
4. **`QuestionnairePDF` and `PDF` are not generated.** The plugin sends
   structured `Questionnaire` data instead; it will not render a PDF and claim
   it is a clinical document. A PDF supplied as an attachment is sent as one.
5. **Attachment size limits are the plugin's own.** eMedical publishes none, so
   the plugin enforces configurable limits rather than guessing at theirs.
6. **`Sex` beyond Male/Female is passed through unchanged.** eMedical documents
   only those two example values; the plugin never silently remaps a
   self-described value.
7. **Protected uploads depend on your web server.** Apache and IIS guards are
   written automatically; nginx needs the rule shown in §13, and media-offload
   plugins must exclude the directory. Verify it.
8. **One `VisitType` per visit.** eMedical accepts one; the plugin uses the
   first configured value across the order's eligible items and exposes
   `wc_emed_visit_type` to change that.
9. **Pharmacy lookup endpoints are not implemented.** `GET /escript` and
   `GET /scripts` are reporting endpoints outside an order integration's scope.
10. **Script data can lag by up to ~15 minutes**, because eMedical's pharmacy
    ETL syncs on that cycle. Reconciliation below one hour is pointless and the
    plugin does not offer it.
11. **Multisite** is configured per site; there is no network-wide settings
    screen.
12. **The Gravity Forms bridge covers the post-payment intake page only.** It
    does not attach entries to cart items or products — that needs the separate,
    third-party Gravity Forms Product Add-Ons plugin, which is not integrated
    here. Gravity Forms' own conditional logic, multi-page and Save-and-Continue
    features work, but GF *pricing* fields and payment feeds are ignored: money
    stays entirely with WooCommerce.
13. **Deleting a Gravity Forms entry is irreversible and off by default.** With
    it on, the medical answers exist only on the WooCommerce order — which is
    the point, but it also means GF's entry export no longer covers them. Use
    the plugin's own WordPress privacy exporter instead.

## 19. Upgrading

1. Back up your database.
2. Upload the new ZIP over the old plugin (or use **Plugins → Add New → Upload**
   and choose *Replace current with uploaded*).
3. On the next admin request the plugin runs `Install::maybe_upgrade()`, which
   applies any `dbDelta` schema changes and re-creates the protected upload
   directory guards. Settings, order meta and event records are preserved.
4. Re-check **WooCommerce → Settings → eMedical** — new settings adopt safe
   defaults and never enable themselves.

Downgrading is safe: no destructive migration is performed, and unknown settings
keys are ignored.
