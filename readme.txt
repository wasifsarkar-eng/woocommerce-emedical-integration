=== WooCommerce eMedical Health Integration ===
Contributors: muhammadwasif
Tags: woocommerce, telehealth, emedical, prescriptions, integration
Requires at least: 6.2
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.1.14
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sends eligible paid WooCommerce orders and medical intake data to the eMedical Health API, stores the returned VisitId, and keeps consultation, prescription and shipping status in sync through signed webhooks.

== Description ==

This plugin connects a WooCommerce store to the eMedical Health (eMed) public API
so that treatment orders and medical intake can be turned into eMedical
consultation visits automatically.

**What it does**

* Sends eligible paid orders to `POST /api/public/moct/visit` in the background.
* Stores the returned `VisitId` on the WooCommerce order.
* Receives signed webhooks and keeps consultation, prescription, pharmacy and
  tracking information on the order.
* Gives administrators a panel on each order with manual send, retry, refresh
  and cancel controls.
* Collects medical intake data on a secure page of its own, so both the classic
  checkout and the Cart/Checkout Blocks keep working untouched.

**What it does not do**

It is a data transport layer. It makes no clinical decisions: it does not
calculate eligibility, recommend or alter a dose, substitute a drug, approve a
patient, or invent prescriber credentials. All clinical decision-making stays
with authorised healthcare professionals and eMedical.

**Compliance**

This plugin reduces how much protected health information is stored and exposed.
It does **not** make a website HIPAA compliant. Determining your legal and
regulatory obligations — hosting, encryption, access control, audit logging,
retention and business associate agreements — remains your responsibility.

== Installation ==

1. In WordPress admin go to **Plugins → Add New → Upload Plugin**.
2. Upload `woocommerce-emedical-integration.zip` and click **Install Now**.
3. Click **Activate**.
4. Go to **WooCommerce → Settings → eMedical** and enter your API credentials.
5. Click **Test eMedical Connection** to confirm the credentials work.
6. Configure your products on the **eMedical** tab of each product.
7. Register the webhook URL shown on the **Webhooks** tab in the eMedical API
   Portal and paste the signing secret back into the settings.

Requires WooCommerce 8.0 or newer. Action Scheduler, which ships with
WooCommerce, is used for all background work.

== Frequently Asked Questions ==

= Does this work with High-Performance Order Storage? =

Yes. HPOS compatibility is declared with WooCommerce's compatibility API and all
order access uses the WooCommerce CRUD API. There is no direct `wp_postmeta`
access anywhere in the plugin.

= Does it work with the Cart and Checkout Blocks? =

Yes. The plugin adds no fields to either checkout. Medical intake lives on its
own page, so nothing about the Blocks checkout changes.

= Will a customer ever be charged and then have no consultation created? =

An order whose intake is incomplete is held in the "Awaiting medical intake"
state and the customer gets a secure link to finish it. Nothing partial is ever
sent. If eMedical is unavailable, submission retries in the background — the
payment and the WooCommerce order are never cancelled or refunded by the plugin.

= Can it create duplicate consultations? =

No. Three independent guards prevent it: a stored `VisitId` check, an atomic
database lock, and an Action Scheduler pending-action check. If a request times
out after being transmitted — where the outcome is genuinely unknown — the order
moves to "Needs reconciliation" and an administrator decides what happened.

= Can I use Gravity Forms for the medical intake form? =

Yes. If Gravity Forms is active, WooCommerce → Settings → eMedical → Gravity
Forms lets you use one of your forms as the intake form. It renders on the same
secure, token-protected page and its answers are written into the same place the
built-in form writes to, so nothing downstream changes.

Because Gravity Forms retains and surfaces submissions by design, the bridge
also moves entry uploads into the plugin's protected storage, suppresses the
form's notifications (the default admin notification emails every field in
plaintext), and can optionally delete the entry once the consultation exists.
If Gravity Forms is deactivated, the built-in intake form is used again
automatically.

= Is medical data included in order notes or emails? =

No. Order notes carry status transitions and identifiers only. The optional
customer emails carry no medical content. Logs are passed through a redactor
that removes credentials and protected health information even in debug mode.

== Screenshots ==

1. WooCommerce → Settings → eMedical, connection tab with the connection test.
2. The eMedical product data tab with the medication mapping.
3. The eMedical panel on a WooCommerce order.
4. The webhook tab with the URL, registration steps and recent deliveries.
5. The customer-facing medical intake form.

== Changelog ==

= 1.1.14 =
* Show the exact required medical intake field names when checkout preparation
  is blocked, instead of a generic cart failure message.

= 1.1.13 =
* Ensure the WooCommerce customer cart and session are loaded before a normal
  Gravity Forms submission stores intake data and adds its treatment product.

= 1.1.12 =
* Added a dedicated eMedical checkout product flow: the verified Gravity Forms
  plan selection sets the WooCommerce cart-line price before standard checkout.

= 1.1.11 =
* Direct Gravity Forms assessments now add the treatment to the WooCommerce
  cart, store mapped medical data in the WooCommerce session, and redirect to
  the standard checkout. The completed order receives the intake at checkout.

= 1.1.10 =
* Restored Gravity Forms' native pre-output confirmation redirect for direct
  assessment submissions, so the browser receives the WooCommerce payment
  redirect response instead of a confirmation page.

= 1.1.9 =
* Made the post-assessment payment redirect work reliably when Gravity Forms
  is rendered directly inside a page, including normal and Ajax confirmations.

= 1.1.8 =
* Added a reliable browser redirect and visible payment-link fallback after a
  pre-checkout assessment creates its WooCommerce order.

= 1.1.7 =
* Return a customer to the exact earlier assessment page containing a missing
  required mapped field, with its field-level validation message visible.

= 1.1.6 =
* Prevented a Gravity Forms duplicate-submission lock on direct assessment
  pages by using the stable normal multi-page submission method.

= 1.1.5 =
* Redirect customers directly to the secure WooCommerce order-payment page
  after a successful pre-order assessment submission.

= 1.1.4 =
* Fixed multi-page Gravity Forms assessments: custom medical and order
  validation now runs only on the final submission, not on each Next click.

= 1.1.3 =
* Fixed direct assessment pages so the mapped Gravity Form is printed rather
  than returned without output.

= 1.1.2 =
* Made `[wc_emed_start_intake]` render the mapped assessment directly on a
  page, with its selected WooCommerce product context and normal multi-page
  submission. Product pages retain the separate modal launcher.

= 1.1.1 =
* Fixed the product-page Gravity Forms modal rendering inside WooCommerce's
  cart form. The modal now renders in the page footer, so multi-page forms
  retain their correct steps and pre-order data can be submitted.

= 1.1.0 =
* Added an optional product-page Gravity Forms medical-assessment modal that
  creates a pending WooCommerce order before checkout.
* Added mapped contact and address fields for pre-order creation.
* Added an explicit Test-mode-only option to submit an unpaid test order to
  eMedical for end-to-end automation verification.

= 1.0.0 =
* Initial release.
* MOCT consultation submission with idempotency, retries and reconciliation.
* Optional External Prescription mode.
* Signed webhook endpoint with replay and duplicate protection.
* Configurable medical intake with protected file storage.
* Optional Gravity Forms intake bridge with field mapping, upload adoption and
  notification suppression.
* Order admin panel, bulk retry, status mapping and privacy tools.

== Upgrade Notice ==

= 1.1.14 =
Update to see which required medical field blocked checkout preparation.

= 1.1.13 =
Update if an assessment completed but did not add its treatment to the cart.

= 1.1.12 =
Update to price the dedicated eMedical cart product from the selected Gravity
Forms treatment plan.

= 1.1.11 =
Update to use standard WooCommerce checkout and payment after the assessment.

= 1.1.10 =
Update to ensure completed direct assessments move to secure WooCommerce
payment using Gravity Forms' supported redirect flow.

= 1.1.9 =
Update if a completed assessment did not automatically open its WooCommerce
payment page.

= 1.1.8 =
Update if a completed assessment created an order but remained on its form
confirmation instead of moving to payment.

= 1.1.7 =
Update if final assessment submission showed only a generic error on the
payment step.

= 1.1.6 =
Update if the assessment showed “Another submission is already in progress”.

= 1.1.5 =
Assessment submissions now go directly to WooCommerce payment instead of
showing an intermediate payment button.

= 1.1.4 =
Update to restore normal Next-button navigation in direct multi-page medical
assessments.

= 1.1.3 =
Update if a direct `[wc_emed_start_intake]` page showed its introduction but
not the assessment fields.

= 1.1.2 =
Use `[wc_emed_start_intake product_id="123"]` when a direct assessment page is
preferred over a product-page modal.

= 1.1.1 =
Update to prevent invalid nested forms from disrupting Gravity Forms medical
assessments on product pages.

= 1.1.0 =
Configure the new Gravity Forms pre-order field mappings before enabling the
product-page assessment modal.

= 1.0.0 =
Initial release.
