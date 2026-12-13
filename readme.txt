=== Quote Harbor ===
Contributors: robbiecalvin
Tags: quotes, estimates, invoices, forms
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Create quotes, publish a quote request form, and share estimates using private links.

== Description ==

Create quotes with line items, taxes, discounts, and deposit amounts. Publish a quote request form with [quote_harbor]. Administrators can review incoming requests, manage quote statuses, and customize the estimate layout.

With Form Harbor 1.0.1 or later installed, you can configure prices for selected fields and generate an estimate when a saved form submission is received. Enable the integration in Quote Harbor Settings and enable estimates individually under Form Builder. The visitor is redirected to a token-protected estimate for that submission.

With WooCommerce active, a positive amount due on an automatic estimate can produce a WooCommerce payment order. Quote Harbor does not charge the customer during form submission. Customers follow the payment link and use a payment method configured in WooCommerce. Quotes linked to WooCommerce orders stay fixed so the estimate and payment amount agree.

== Installation ==

1. Upload and activate Quote Harbor.
2. Open Quote Harbor in WordPress admin to create or manage quotes.
3. Use [quote_harbor] if you want to publish the optional quote request form.

If you are upgrading from Quick Quotes, deactivate it before activating Quote Harbor. Existing quote records, settings, invoice view links, and [quick_quote_form] shortcodes carry over. To collect payment for a legacy quote that used a cart link, use a new payment link or create a new estimate.

== Privacy ==

The plugin stores client names, email addresses, quote details, and optional billing order references in the site's database. Treat estimate URLs as private links. When store notification emails are enabled, quote request details are sent through WordPress mail to the configured recipient. Optional WooCommerce payment orders store the billing name and email. Signed links to a local Schedule Harbor page carry the quote ID and handoff token. Contact details are retrieved inside WordPress after token validation.

== Changelog ==

= 1.0.1 =
* Added signed consultation handoffs for Schedule Harbor.

= 1.0.0 =
* Initial standalone WordPress.org edition.
