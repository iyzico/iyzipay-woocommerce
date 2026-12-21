=== iyzico for WooCommerce ===
Contributors: iyzico,mehmetselim,sozgat,feyzullahdemir,tarikkamat
Tags: payment, ecommerce, credit card, checkout woocommerce, iyzico
Tested up to: 7.2
Stable tag: 3.6.2
Requires at least: 6.6.2
Requires PHP: 8.2
License: LGPL v3.0
License URI: https://www.gnu.org/licenses/lgpl-3.0.en.html

iyzico latest payment processing solution. Accept credit/debit cards, alternative digital wallets and bank accounts.

== Description ==
- This is a WooCommerce module developed by iyzico Integration team.

- After the integration you will be able to use pay with iyzico (iyzico's alternative payment method) automatically

- You can easily integrate iyzico WooCommerce module into your e-commerce website and start receiving payment seamlessly and securely.
Check out some of other advantages of iyzico WooCommerce Modul from below;

- You can embed iyzico check-out form either as responsive or pop-up onto your payment screen and increase your sales conversion.

- The module controlled by SUCURI and it is totally secure.

- With the open source code, you can make easily make new developments on your website.

- iyzico WooCommerce module supports SEO tools and is 100% compatible with Google.

- You can test your website in Sandbox, one of the best test environments.

- iyzico WooCommerce module allows you to sell with installments on your website.

- After iyzico WooCommerce integration, with iyzico’s Buyer Protection feature you can offer your customers 24/7 live support as well as order tracking.

- iyzico WooCommerce module is 100% compatible with WooCommerce and Wordpress systems.

- After the integration you can offer manually created orders and payment support to your customers.


Requirements
PHP 8.2 and greater.
cURL
WooCommerce 9.3.3 and greater, WordPress 6.6.2 and greater.


== Installation ==
iyzico WooCommerce Plugin Download ZIP file and then Install with wordpress extension installer page

Wordpress Marketplace in search "iyzico WooCommerce" and install

== Screenshots ==

1. Settings Page
2. iyzico Settings Page
3. Basket Page
4. Payment Page
5. Order Result Page
6. Order List Page
7. Order Management

== Frequently Asked Questions ==

= Does deactivating the plugin delete my payment records? =

No. Deactivation only stops scheduled tasks. Payment records (used for refunds and webhooks) and settings are kept. They are only removed when the plugin is deleted and `define('IYZICO_REMOVE_ALL_DATA', true);` is set in wp-config.php; that also drops the unused `wp_iyzico_card` table created by older versions.

= Where are the request logs stored? =

Logs are written through the WooCommerce logger and can be viewed under WooCommerce > Status > Logs (sources `iyzico` and `iyzico-webhook`). WooCommerce stores them in its own protected location and deletes them after its log retention period. Buyer names, e-mail addresses, phone numbers, addresses and IP addresses are masked before they are logged. Older versions wrote logs to a `log_files` folder in the plugin directory; that folder, and the `iyzico-logs-*` folder used by 3.6.x, are deleted automatically.

= What is the product feed setting? =

The product feed is disabled by default. When enabled, enter the feed URL shown in the settings into the iyzico merchant panel. See the Privacy section below.

== Privacy ==

This plugin sends order, buyer and basket data to iyzico (https://www.iyzico.com) to process payments, and loads the iyzico Buyer Protection script from cdn.iyzipay.com when the Buyer Protection logo is enabled.

If you enable the optional "Product Feed" setting, a daily XML feed of your published products (names, descriptions, prices, stock status and images) is published under `wp-content/uploads/iyzico-google-products/`. The plugin does not send the feed URL anywhere: you enter it yourself in the iyzico merchant panel (Settings > Company Settings), and iyzico then fetches the feed from your site. Disabling the setting stops the schedule and deletes the published feed.

Developers can let the plugin register the feed URL automatically by adding `define('IYZICO_FEED_AUTO_REGISTER', true);` to wp-config.php (or returning true from the `iyzico_feed_auto_register` filter). The plugin then sends only the feed URL and the fetch interval to the iyzico API host selected in the settings (api.iyzipay.com or sandbox-api.iyzipay.com), signed with your iyzico API keys. iyzico privacy policy: https://www.iyzico.com/en/privacy-policy

== Changelog ==

= 3.6.2 =
  * Security : Logs are no longer written to files inside the plugin or uploads folders. All logging goes through the WooCommerce logger (WooCommerce > Status > Logs), which keeps them in a protected location and applies its retention setting. Fixes log files being downloadable on servers that ignore .htaccess (e.g. Nginx).
  * Security : The old log_files/ folder and the uploads/iyzico-logs-* folder are deleted on update and on uninstall; their content is not copied.
  * Security : Buyer names, e-mail addresses, phone numbers, identity numbers, addresses and IP addresses are masked in every log line, including refund and webhook logs.
  * Privacy : The product feed URL and store URL are no longer sent to an external server. The merchant enters the feed URL in the iyzico merchant panel (it is shown in the settings); automatic registration through the iyzico API is available behind the IYZICO_FEED_AUTO_REGISTER flag, off by default.
  * Security : An older iyzico payment form's failed or pending result (a late or repeated webhook or callback) can no longer fail, hold or revive an order that was cancelled, switched to another payment method or opened a newer payment form.
  * Security : Password-protected products are no longer included in the public product feed.
  * New : "Update webhook URL in iyzico" link in the settings registers the store's webhook URL with iyzico; regenerating the webhook key re-registers it automatically.
  * Change : iyzipay-php SDK updated to 2.0.64.
  * New : The setup screen from 3.5.28 (enter existing API keys or apply for an iyzico account) is back. It opens once after activation when no API keys are set. Only administrators can open it or save keys, and the environment can only be one of the two iyzico API addresses.
  * New : Buyer Protection can show only the page overlay or only the product detail widget ("Only Overlay Script", "Only Product Detail Script"), as in 3.5.28.
  * New : Order notes when an iyzico payment is started, when the customer is redirected to the iyzico payment page, and when the payment form has loaded in the customer's browser (as in 3.5.28). The form-loaded note is accepted only with the order's key, so it cannot be added to other orders.
  * Change : Tested up to WordPress 7.2.

= 3.6.1 =
  * Security : Signed webhooks no longer trust the payload; every webhook re-reads the payment from iyzico before changing an order.
  * Security : Payments are completed only when the basket, currency and amounts reported by iyzico match the order and, when iyzico signs the response, the signature matches (enforcement can be turned off with the iyzico_enforce_response_signature filter); mismatches put the order on hold with a note.
  * Security : The API environment accepts only the two iyzico URLs; API keys and environment can be changed only by administrators; the secret key is no longer printed in the settings page or the REST API.
  * Security : Checkout error messages are no longer taken from the URL; the webhook route is hidden from the REST index and its key can be regenerated from the settings page.
  * Fix : Timeouts on every iyzico API call; an unanswered or failed request is treated as "unknown" (retried, never recorded as a payment result) and webhooks answer 503 so iyzico retries.
  * Fix : The iyzico payment ID is stored on every settle path, so refunds work when the webhook arrives before the browser; refunds fall back to the order's transaction ID; a lost refund response is reported as unknown.
  * Fix : One payment record per checkout token: older tokens, webhooks and second tabs no longer overwrite or lose each other; a second successful payment on the same order is flagged instead of replacing the first.
  * Fix : Failed or pending results can no longer move a paid order back to failed or on-hold; order cache is cleared before the locked re-check; locks have owners.
  * Fix : Multibyte-safe truncation of basket and buyer fields; order currency used for the payment request; price formatting independent of PHP precision.
  * Fix : Database migration runs from the admin or cron behind a lock instead of the first visitor request.
  * Fix : Redirect-mode checkout no longer fatals when iyzico rejects the request; Buyer Protection overlay settings are sent correctly; settings page tooltips and placeholders restored.
  * Change : Buyer Protection script loads only on WooCommerce pages by default (restore site-wide with the iyzico_buyer_protection_enabled filter).
  * Change : The product feed is generated in batches across several cron runs.
  * Change : Logs are pruned after 30 to 60 days, buyer contact data is masked in request logs, and uninstall (with IYZICO_REMOVE_ALL_DATA) also removes the log folders.
  * Change : Removed the non-functional saved-card code; unused files and SDK sample scripts are no longer shipped.
  * Change : Requires PHP 8.2 or newer.

= 3.6.0 =
  * Fix : Deactivation no longer deletes payment and saved-card tables; destructive cleanup moved to uninstall (opt-in).
  * Fix : Product feed and its external submission are now opt-in and disabled by default.
  * Fix : Successful payments use WooCommerce payment_complete() with the iyzico payment ID as transaction ID.
  * Fix : Callback/webhook processing is idempotent and locked per order; installment fee is added only once.
  * Fix : Basket items are built from the saved order lines and always sum to the order total.
  * Fix : Checkout Blocks script dependencies.
  * Fix : Webhook errors return proper HTTP status codes; timing-safe signature check.
  * Fix : Custom table indexes, paged product feed generation, security hardening.

= 3.5.27 =
  * Fix : Bug fix

= 3.5.26 =
  * Feature: Buyer Protected v2
  * Fix : Bug fix

= 3.5.25 =
  * Fix : Bug fix

= 3.5.24 =
  * Fix : Bug fix

= 3.5.23 =
  * Fix : Bug fix
  * Feature : Google XML

= 3.5.22 =
  * Fix : Bug fix
  * Feature : Google XML

= 3.5.21 =
  * Fix : Bug fix

= 3.5.20 =
  * Fix : Bug fix

= 3.5.19 =
  * Fix : Table migration

= 3.5.18 =
  * Fix : Table migration

= 3.5.17 =
  * Fix : Table migration

= 3.5.16 =
  * Fix : Table migration

= 3.5.15 =
  * Fix : Table migration

= 3.5.14 =
  * Fix : Table migration

= 3.5.13 =
  * Fix : Table migration

= 3.5.12 =
  * Fix : Table migration

= 3.5.11 =
  * Fix : Table bug fixes

= 3.5.10 =
  * Fix : Table bug fixes

= 3.5.9 =
  * Fix : Table bug fixes

= 3.5.8 =
  * New : X-Iyz-Signature-V3 added.
  * New : Response Signature Validation added.
  * Fix : Composite product support
  * WooCommerce + Wordpress latest version tested update

= 3.5.7 =
  * Fix : The amount sent must be equal to the total amount of all breakdowns
  * WooCommerce + Wordpress latest version tested update

= 3.5.6 =
  * New : Payment Request Log Added iyzico-wocommerce/log_files
  * Fix : basketItemCategory1 is a mandatory parameter error fixed.
  * Fix : shippingAddress parameter error fixed.
  * Fix : BasketItemPrice bug fixed.
  * WooCommerce + Wordpress latest version tested update

= 3.5.5 =
  * New : WooCommerce HPOS Support
  * New : Refund Support
  * Fix : PHP functions fixed.
  * Fix : White page error fixed.

= 3.5.2 =
  * New : WooCommerce HPOS Support
  * Fix : PHP functions fixed.
  * Fix : White page error fixed.

= 3.4.0 =
  * New : WooCommerce Blocks Support
  * Fix : PHP end() functions fixed.

= 3.2.6 =
  * New : High-Performance Order Storage (HPOS)
  * Fix : installment OrderID
  * Fix : iyzico order PaymentID Type
  * Fix : PHP8.1 Null Value
  * WooCommerce + Wordpress latest version tested update

= 3.2.4 =
  * PWİ Currency USD
  * WooCommerce + Wordpress latest version tested update

= 3.2.3 =
  * Fix : HTTPS CURL BUG

= 3.2.1 =
  * Fix: HTTPS method

= 3.2.0 =
  * Dev: shopping credit
  * Dev: automatic webhook integration
  * Fix: Failed payment callback
  * Fix: shipping method

= 3.1.3 =
  * Dev: Checkout and pwi language
  * Fix: Buyer Protection Logo
  * Fix: Checkout Translation
  * Fix: Order Status
  * WooCommerce + Wordpress latest version tested up

= 3.1.1 =
  * Dev: Custom Links for Setting,Docs,Support
  * Dev: CoForm Loading Bar Css
  * Fix: iyzico overlayscript css
  * Fix: PWI Translation
  * WooCommerce + Wordpress latest version tested up

= 3.1.0 =
  * New: Webhook notification
  * New: Settings button on plugin page
  * Dev: iyzico logos updated on admin panel
  * Dev: iyzico buyer protection logo is updated for pwi
  * Fix: Price and commission bug of installment fee
  * Fix: Variation product price bug
  * Fix: Currency problem except TRY in pay with iyzico
  * Fix: iyzico overlayscript header problem on mobile
  * Fix: Payment source length limit
  * Fix: Translation
  * WooCommerce + Wordpress latest version tested up

= 3.0.1 =
  * PWI Name Field bug fix.
  * PWI - logo + text updated.
  * Credit Card - logo text updated.
  * WooCommerce + Wordpress latest version tested up

= 3.0.0 =
  * After the integration you will be able to use pay with iyzico (iyzico's alternative payment method) automatically
  * WooCommerce latest version tested up

= 2.0.1 =
  * Hot Fix: Google Chrome SameSite Solution added.
  * WooCommerce latest version tested up

= 2.0.0 =
  * Protected Bank Transfer added.
  * WordPress + WooCommerce latest version tested up

= 1.1.6 =
  * Hot fix performance updated.
  * New parameters added for iyziCargoTrackingSave func.

= 1.1.5 =
  * Affiliate Network Field added.

= 1.1.4 =
  * Auto requirements control updated.
  * WordPress + WooCommerce latest version tested up

= 1.1.3 =
  * New feature, iyzico protected shopping, shipping tracking added.

= 1.1.2 =
  * Auto requirements control
  * Fail payments management
  * WordPress + WooCommerce latest version tested up
  * Code Structure review and update
  * Wordpress.org/iyzico-woocommerce image/text updated.

= 1.1.0 =
  * New feature to 'Order Status' added.

= 1.0.9 =
  * Order Status changed to 'processing'

= 1.0.8 =
  * Order Status changed to 'completed'

= 1.0.7 =
  * BasketItemPrice bug fixed.

= 1.0.6 =
  * Event handler load JavaScript event updated.

= 1.0.5 =
  * Bug fixed PKI String Builder
  * CSS and JS revision

= 1.0.4 =
 * Bug fixed

= 1.0.3 =
  * Bug fixed and New Features

= 1.0.2 =
  * bug fixed installment fee

= 1.0.1 =
  * bug fixed

= 1.0.0 =
 * Initial Release
