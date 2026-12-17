# eMedical Health (eMed) Public API — Research Notes

Source of truth: <https://emedical.health/docs> (read 2026-09-04).
Everything in this file was taken from that documentation. Where this plugin's
original specification conflicted with the docs, the docs win and the difference
is recorded under **Deviations from the build spec**.

---

## 1. Base URL

```
https://emedical.health/api/public
```

Configurable in the plugin (Settings → API Base URL) and overridable with the
`WC_EMED_API_BASE_URL` constant or the `wc_emed_api_base_url` filter for
staging environments.

---

## 2. Authentication

Two things are required on **every** request:

| Header | Value |
| --- | --- |
| `Authorization` | `Basic ` + `base64(username . ':' . password)` |
| `Customer` | `base64(clinic_name)` |

`Customer` is **not** the raw clinic name — it is the Base64 encoding of the
clinic/account name. Documented curl example:

```bash
curl -i "https://emedical.health/api/public/ping" \
  -u "your_api_username:your_password" \
  -H "Customer: BASE64_OF_YOUR_ACCOUNT_NAME"
```

Credentials (API username, API password, clinic name) are issued by the eMed
team. They are never hard-coded in this plugin.

---

## 3. Rate limits

* **60 requests per minute per IP address.**
* Exceeding it returns **HTTP 429**.
* The docs do not specify `X-RateLimit-*` headers. The plugin reads `Retry-After`
  **if present** and otherwise falls back to its own exponential backoff.
* Consequence for design: webhooks are the primary update channel. Polling is
  limited to explicit admin action and an optional low-frequency reconciliation
  sweep with a client-side request pacer.

---

## 4. Error envelope

All errors share one shape:

```json
{ "error": "Error message describing what went wrong" }
```

| Status | Meaning | Retryable? |
| --- | --- | --- |
| 200 | Success | — |
| 401 | Missing/malformed `Authorization` header | **No** (permanent) |
| 403 | Invalid credentials, customer mismatch, or action not permitted | **No** (permanent) |
| 429 | Rate limit exceeded | **Yes** |
| 500 | Internal server error | **Yes** |

Network timeouts / DNS / connection resets are treated as retryable.

---

## 5. Endpoints

### Connectivity

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/ping` | Verify credentials |

Response:

```json
{
  "authenticated": true,
  "account": "your_api_username",
  "clinic": "Your Clinic Name",
  "time": "2026-06-04T12:00:00.000Z"
}
```

### MOCT (telemedicine consultation) — the plugin's default mode

| Method | Path | Purpose |
| --- | --- | --- |
| POST | `/moct/visit` | Create **or update** a consultation visit |
| GET | `/moct/visit/:VisitId` | Visit status + prescriptions |
| GET | `/moct/visit/:VisitId/prescriptions` | Signed Rx for `PrescriptionOnly` visits |
| DELETE | `/moct/visit/:VisitId` | Cancel an unapproved visit |

### External Prescription (pre-signed) — optional, off by default

| Method | Path | Purpose |
| --- | --- | --- |
| POST | `/emed/order` | Submit an externally signed prescription order |
| GET | `/emed/order/:OrderId` | Order status |
| GET | `/emed/rx/:RxId` | Individual prescription status |
| DELETE | `/emed/order/:OrderId` | Cancel (only while `ShipStatus = "Not Shipped"`) |

### Refill

| Method | Path | Purpose |
| --- | --- | --- |
| POST | `/script-refill` | Refill by `VisitId` + `DrugName`, or by `LibertyScriptNumber` |

### Pharmacy (not used by this plugin)

`GET /escript`, `GET /scripts` — prescription lookup/reporting. Out of scope
for an order-integration plugin; the API client does not implement them.

---

## 6. `POST /moct/visit` — request schema

Documented example request, verbatim:

```json
{
  "PatientId": "bfb1da3c-47b6-4a74-a1df-62333ca8912c",
  "VisitId": null,
  "FirstName": "John",
  "MiddleName": "Paul",
  "LastName": "Smith",
  "Sex": "Male",
  "DateOfBirth": "02/11/1982",
  "Phone": "305-283-2182",
  "Email": "john.smith@example.com",
  "Address": "123 Main Street",
  "City": "Miami",
  "State": "FL",
  "Zip": "33128",
  "VisitType": "Weightloss",
  "OrderId": "ORD-2026-0001",
  "Height": "74 inches",
  "Weight": "190 lbs",
  "Allergies": "Penicillin",
  "MedicalConditions": "Hypertension",
  "CurrentMedications": "Lisinopril 10mg daily",
  "DrugHistoryConsent": true,
  "Drug": [
    {
      "Name": "Semaglutide 2.5mg/mL",
      "Notes": "For weight loss management",
      "Strength": "2.5mg/mL",
      "Quantity": "3",
      "Metric": "mL",
      "Refills": 2
    }
  ],
  "Questionnaire": [
    { "Q1": "Are you healthy?", "A1": "Yes", "Q2": "Do you smoke?", "A2": "No" }
  ],
  "QuestionnairePDF": "JVBERi0xLjQKJe4...",
  "IdJpg": "/9j/4AAQSkZJRgABAQAAAQABAAD...",
  "FullBodyJpg": "/9j/4AAQSkZJRgABAQAAAQABAAD...",
  "PDF": "JVBERi0xLjQKJe4...",
  "Attachments": [
    { "FileName": "LabResults.pdf", "Base64_Data": "JVBERi0xLjQKJe4..." }
  ],
  "ShippingName": "John Smith",
  "ShippingPhone": "305-283-2182",
  "ShippingAddress": "123 Main Street",
  "ShippingCity": "Miami",
  "ShippingState": "FL",
  "ShippingZip": "33128"
}
```

Field notes from the docs:

| Field | Required | Notes |
| --- | --- | --- |
| `PatientId` | **Yes** | Unique, stable patient identifier supplied by the integrator |
| `VisitId` | No | Omit to create; supply to update an existing visit |
| `Sex` | No | e.g. `"Male"`, `"Female"` |
| `DateOfBirth` | No | Flexible format, converted server-side to `yyyy-mm-dd` |
| `Height` | No | Free text, e.g. `"74 inches"` or `"6'2\""` |
| `Weight` | No | Free text, e.g. `"136 lbs"` or `"136"` |
| `PrescriptionOnly` | No | Boolean. `true` ⇒ signed Rx returned instead of dispensing |
| `DrugHistoryConsent` | No | Boolean |
| `Drug` | No | Single object **or array** of objects |
| `Questionnaire` | No | JSON object or array |
| `QuestionnairePDF` / `IdJpg` / `FullBodyJpg` / `PDF` | No | Base64-encoded, no data-URI prefix in the example |
| `Attachments` | No | Array of `{ FileName, Base64_Data }` |

`Drug` object fields: `Name`, `Notes`, `Strength`, `Quantity`, `Metric`,
`Refills` (integer). Note `Quantity` is shown as a **string** (`"3"`) in the
MOCT example but as an **integer** (`3`) in the External Prescription example —
the plugin sends MOCT `Quantity` as a string exactly as documented and
`/emed/order` `Quantity` as an integer.

Response:

```json
{ "VisitId": 1000123 }
```

No documented request-size or attachment-size limit. The plugin therefore
enforces its **own** configurable limits (default 8 MB per file, 20 MB total
Base64 payload) and refuses to submit beyond them rather than guessing.

---

## 7. `GET /moct/visit/:VisitId` — response schema

```json
{
  "LastModified": "2025-07-29T20:50:56.827Z",
  "VisitId": 1000164,
  "Clinic": "Test Clinic",
  "VisitType": "Weightloss",
  "Status": "Approved by Prescriber",
  "Prescriber": "John Smith",
  "Pharmacy": "Rx Compound Store",
  "DateCreated": "2025-07-15T20:44:00.747Z",
  "Prescriptions": [
    {
      "LastModified": "2025-07-16T19:32:12.220Z",
      "OrderStatus": "Shipped",
      "ScriptNumber": 349511,
      "RefillNumber": 0,
      "DrugKey": "AHJO",
      "DrugName": "INSULIN SYRG MIS 0.5/31G",
      "Sigs": "SEMA",
      "PosPickupDateTime": null,
      "DateDispensedSQL": "2025-07-16",
      "ShipDate": "2025-07-17",
      "ShippedPhone": "5552245074",
      "ShipmentType": "FedEx: FedEx 2Day",
      "ShippingAddress": "Test\n6058 SHADY LN \nMiami, FL 53027",
      "PackageCount": 1,
      "TrackingNumber": "391177795461"
    }
  ]
}
```

**No field is guaranteed present.** The plugin treats every key as optional.

### Documented visit statuses

```
Received, Missing Forms, Needs Clarification, Pending Consultation,
Approved by Prescriber, Approved OTC, Approved Refills,
Externally Prescribed, Rejected, Cancelled, RTS Refill Too Soon
```

These seed the status-mapping UI, but the mapping table also accepts any status
string returned at runtime, so a newly added eMed status does not break the
plugin.

---

## 8. Update and cancellation rules

* **Update:** `POST /moct/visit` with a `VisitId` updates the visit. Visits in
  **Approved**, **Pending Consultation**, or **Externally Prescribed** status
  **cannot** be updated and return **403 Forbidden**.
* **Cancel:** `DELETE /moct/visit/:VisitId`. "Visits that have already been
  approved cannot be cancelled and will return an error."
  Success: `{ "message": "Successfully cancelled VisitId: 1000123" }`
* **External orders:** `DELETE /emed/order/:OrderId` only while
  `ShipStatus = "Not Shipped"`. `"Shipped"` / `"Picked Up"` cannot be cancelled
  automatically; pharmacy staff are notified for manual review.

The plugin never auto-cancels. A 403 on cancel is surfaced verbatim-but-sanitized
to the admin and never retried.

---

## 9. `GET /moct/visit/:VisitId/prescriptions` (PrescriptionOnly)

Returns `VisitId`, `Clinic`, `VisitType`, `Status`, `Pharmacy`, a `Prescriber`
**object** (`Name`, `NPI`, `DEA`, `Phone`, `Address`, `City`, `State`, `Zip`), a
`Patient` object, and `Prescriptions[]` with
`RxId`, `DrugName`, `NDC`, `DosageForm`, `Sig`, `Quantity`, `Refills`,
`ScriptNumber`, `RefillNumber`, `SignedAt`, `Filename`, `SignedPdfBase64`.

> Note the shape change: in `GET /moct/visit/:VisitId` **`Prescriber` is a
> string**; in `/prescriptions` **`Prescriber` is an object**. The plugin
> normalises both.

`SignedPdfBase64` is a full signed prescription. The plugin **never** logs it,
never writes it to order notes, and only stores it in protected storage when the
administrator has explicitly enabled signed-Rx retention.

---

## 10. External Prescription — `POST /emed/order`

Request objects: `Patient`, `Shipping`, `Prescriber`, `Drug[]`, `Attachments[]`.

* `Patient.UniqueId` — required.
* `Prescriber.FirstName`, `LastName`, `Phone`, `Address`, `City`, `State`,
  `Zip`, `NPI`, `SignatureJpg` — required. `DEA` required for controlled
  substances. `Patient.IdJpg` required for controlled substances.
* `Drug[]` entries: `NDC`, `IsControlled`, `Name`, `DosageForm`, `Sig`,
  `Notes`, `Quantity` (integer), `Refills`.

Response:

```json
{ "OrderId": 1000931, "Status": "Processing", "Rx": [ { "Id": 3844, "Drug": "Semaglutide 2.5mg/mL" } ] }
```

> **Critical for webhook routing:** "An order submitted here **is a MOCT visit
> under the hood**" and fires MOCT webhook events using the returned `OrderId`
> as the `VisitId`. The plugin therefore stores the returned `OrderId` in the
> **same** `_emed_visit_id` order-meta key so one lookup path serves both modes,
> and records the mode separately in `_emed_mode`.

`GET /emed/order/:OrderId` adds order-level `ShipStatus`, `ShipDate`,
`ShippedPhone`, `ShipmentType`, `ShippingAddress`, `PackageCount`,
`TrackingNumber` alongside a `Prescriptions[]` array whose entries carry `RxId`.

The plugin **never** fabricates `NPI`, `DEA`, or `SignatureJpg`. They come only
from explicit clinic configuration; if absent, external mode refuses to submit
with `EMED_MISSING_PRESCRIBER`.

---

## 11. `POST /script-refill`

Two mutually exclusive options (supplying both or neither is an error):

1. `VisitId` + `DrugName` + `Quantity` + `Shipping{}` (recommended)
2. `LibertyScriptNumber` + `Pharmacy` + `FirstName` + `LastName` +
   `DateOfBirth` + `Quantity` + `Shipping{}`

Errors can carry `"reason": "script_number_not_yet_assigned"` and
`"retryable": true`. The API client honours an explicit `retryable` flag when
present, overriding its own status-code heuristics.

Refills are **not** wired to any automatic WooCommerce trigger in this release —
see *Known limitations* in README.md. The client method exists so a site can
call it from custom code.

---

## 12. Webhooks

### Registration (eMed API Portal → Webhooks)

Add Webhook → enter HTTPS endpoint URL → select event types → save. **The
signing secret is shown once.** "Rotate Secret" generates a new secret which
takes effect on the next delivery with no overlap period.

### Event types

| Event | Meaning |
| --- | --- |
| `moct.visit.created` | New MOCT visit registered (includes External Prescription orders) |
| `moct.visit.status_changed` | Visit status transition |
| `moct.script.status_changed` | Pharmacy script `OrderStatus` change |
| `moct.script.tracking_added` | Tracking number assigned |
| `moct.prescription.signed` | PrescriptionOnly Rx signed and ready |
| `moct.prescription.held` | Prescription stopped by a pre-clarification rule |
| `moct.prescription.released` | Held prescription reviewed and released |
| `pharmacy.script.created` | Any script created at the clinic |
| `pharmacy.script.status_changed` | Any script status change clinic-wide |
| `pharmacy.script.tracking_added` | Any script receives tracking |

The plugin handles all ten and **does not reject unknown event types** — an
unrecognised event is recorded and acknowledged with 200 so a future eMed event
never causes delivery failures or auto-disabling.

### Envelope

```json
{
  "event_id": "550e8400-e29b-41d4-a716-446655440000",
  "event_type": "moct.visit.status_changed",
  "occurred_at": "2026-05-04T14:23:11Z",
  "clinic": "Your Clinic Name",
  "change": { },
  "data": { }
}
```

`data` mirrors the corresponding GET endpoint response. For
`moct.prescription.signed`, `data` matches `GET /moct/visit/:VisitId/prescriptions`.

`change` blocks by `kind`:

| Event | `change` |
| --- | --- |
| `moct.visit.created` | `{ kind: "visit_created", initial_status }` |
| `moct.visit.status_changed` | `{ kind: "status", previous_status, new_status }` |
| `moct.script.status_changed` | `{ kind: "script_status", pharmacy, script_number, fill_number, rx_id, previous_order_status, new_order_status }` |
| `moct.script.tracking_added` | `{ kind: "tracking", pharmacy, script_number, fill_number, tracking_number, ship_date }` |
| `moct.prescription.signed` | `{ kind: "prescription_signed", rx_ids: [] }` |
| `moct.prescription.held` | `{ kind: "prescription_held", drug_rx_id, rule_id, rule_name, reason, channel }` |
| `moct.prescription.released` | `{ kind: "prescription_released", drug_rx_id, rule_id, overridden, released_by }` |
| `pharmacy.script.*` | `{ kind: "script_status", pharmacy, script_number, fill_number, rx_id, visit_id, clinic, previous_order_status, new_order_status }` |

### Headers

| Header | Value |
| --- | --- |
| `Content-Type` | `application/json` |
| `X-eMed-Signature` | `t=1730735100, v1=ab3f...c7d2` |
| `X-eMed-Event-Id` | UUID matching `event_id` |
| `X-eMed-Event-Type` | Echoes `event_type` |
| `User-Agent` | `eMed-Webhook/1.0` |

### Signature algorithm (implemented exactly)

1. Parse `t` (Unix seconds) and `v1` (hex) from `X-eMed-Signature` with
   `/t=(\d+),\s*v1=([0-9a-f]+)/`.
2. Reject if `abs(now - t) > 300`.
3. `expected = HMAC_SHA256(secret, t . "." . RAW_BODY)` — hex digest.
4. Constant-time compare with `v1`.

The plugin uses `WP_REST_Request::get_body()` (the untouched raw body) and
**never** re-encodes parsed JSON before verifying.

### Delivery guarantees

* 2xx required within **10 seconds**.
* Retries: immediate, 60s, 2m, 4m, then exponential doubling capped at 6 hours;
  dead after 8 failures (~12 hours).
* Auto-disable after **20 consecutive failures**.
* **No ordering guarantee** — use `occurred_at` to resolve order.

Consequences implemented in the plugin: verify → dedupe → persist → enqueue →
return 200 (target well under 1s), and every status write is guarded by an
`occurred_at` / `LastModified` monotonic check so an out-of-order delivery
cannot roll a visit backwards.

---

## 13. Other documented behaviour worth knowing

* eMed integrates with internal pharmacies via **Liberty PharmacyOne**.
* **ETL syncs pharmacy data every 15 minutes** — so script/tracking data can lag
  the real world by up to ~15 minutes. Reconciliation intervals below 15 minutes
  are pointless; the plugin's minimum reconcile age is 1 hour.
* Test submissions should use `FirstName: "Test"` so staff recognise them as
  non-production. The plugin exposes this as **Test Mode → force FirstName
  "Test"** and never invents any other sandbox behaviour.

---

## 14. Deviations from the build spec

| Build spec said | Documentation says | What the plugin does |
| --- | --- | --- |
| Webhook events list of 6 | 10 events, incl. `moct.prescription.released` and 3 `pharmacy.script.*` | Handles all 10 + tolerates unknown ones |
| `create_external_order` / `get_external_order` / `cancel_external_order` | `POST /emed/order`, `GET /emed/order/:OrderId`, `DELETE /emed/order/:OrderId` (+ `GET /emed/rx/:RxId`) | Implemented under those names against the documented paths, plus `get_rx()` |
| `update_visit()` as a distinct endpoint | Update is `POST /moct/visit` **with** `VisitId` | `update_visit()` posts to the same endpoint with `VisitId`, and pre-checks the local status against the documented non-updatable statuses |
| "Prescription Status", "Shipping Status" as visit-level fields | Visit-level `Status`; per-prescription `OrderStatus`; `ShipStatus` only on `/emed/order` | Admin panel shows visit `Status`, a derived per-script `OrderStatus` summary, and `ShipStatus` when in external mode |
| `X-eMed-Signature` HMAC over `timestamp + "." + body` | Confirmed identical | Implemented as documented |
| Rate limit "respect `Retry-After`" | `Retry-After` is not documented as returned | Honoured **if** present; otherwise plugin backoff |

## 15. Things the documentation does **not** define (and how the plugin stays safe)

| Gap | Safe fallback chosen |
| --- | --- |
| No "find visit by OrderId" lookup endpoint | After an **ambiguous** POST (timeout after transmission) the plugin marks the order `needs_reconciliation`, refuses to auto-resubmit, and requires an admin decision. Documented in README. |
| No idempotency-key header documented | Duplicate prevention is entirely local: an atomic options-table lock + a `_emed_visit_id` guard + Action Scheduler unique actions. No fabricated `Idempotency-Key` header is sent. |
| No attachment size / MIME limits published | Plugin enforces its own configurable limits and validates MIME with `finfo`/`wp_check_filetype_and_ext`. |
| No documented `Sex` enumeration beyond "Male"/"Female" | Intake offers Male/Female plus a free-text "Other/Prefer to self-describe" that is passed through unchanged; nothing is auto-mapped. |
| No documented `VisitType` enumeration | `VisitType` is free text set per product by the administrator. The plugin never infers it. |
| No documented pagination on any endpoint | None assumed. |
| Refill triggers | Client method only; no automatic trigger wired. |
