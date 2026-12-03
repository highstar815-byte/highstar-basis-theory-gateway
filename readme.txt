=== High Star Payment Gateway ===
Contributors: highstarpayments
Tags: woocommerce, payment gateway, credit card, basis theory, tokenization
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 8.2
WC requires at least: 7.0
Stable tag: 0.3.8
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WooCommerce custom payment gateway that tokenizes cards in the browser and charges through the secure High Star backend.

== Description ==

High Star Payment Gateway adds a WooCommerce credit-card payment method that
collects card details in Basis Theory hosted fields (so the raw card number
never touches the store), creates a token intent in the browser, and completes
the charge server-side through the High Star backend.

Updates are delivered straight from GitHub Releases, so merchants get the normal
"Update Now" button on the Plugins page instead of uploading a ZIP by hand.

== Installation ==

1. Upload the `highstar-basis-theory-gateway` folder to `/wp-content/plugins/`.
2. Activate the plugin through the "Plugins" menu in WordPress.
3. Go to WooCommerce > Settings > Payments > High Star Payments and enter your
   Public API Key, Private/Proxy Key, and Account ID.  

== Frequently Asked Questions ==

= How do updates work? =

The plugin checks its GitHub repository for new tagged releases and shows a
standard WordPress update notice. Patch releases (only the third number changes)
may install automatically; minor and major releases always wait for a manual
click, so a human ships every change that could affect checkout.

= Do I need a GitHub token? =

No. The repository is public, so updates download without any credentials. A
token is only needed for a private repository, and it would ship to every store
in plain text - which is why it is left empty by default.

== Changelog ==

= 0.3.8 =
* Added optional WooCommerce Subscriptions support. New setting under
  WooCommerce > Settings > Payments > High Star Payments: "WooCommerce
  Subscriptions" (off by default). When it is on and the WooCommerce
  Subscriptions plugin is active:
  * The card option is shown for subscription products (it was hidden before).
  * The customer's card is saved at checkout as a reusable Basis Theory token,
    stored on the order and its subscriptions. Orders with nothing due today
    (free trial) save the card without charging it.
  * Renewal orders are charged automatically through the new High Star
    endpoint /api/payments/renewal (same merchant account and fees), then marked
    paid or failed so WooCommerce Subscriptions applies its normal retry rules.
  * A failed renewal can be paid again at checkout with a new card, and that
    card is used for the next renewals.
  * High Star VIP recurring billing is skipped for these orders, so a
    subscription is never billed twice.
* No change when the setting is off: checkout, tokenization, idempotency,
  VIP/recurring and the backend payload are exactly as in 0.3.7.
* Classic checkout only; the WooCommerce Checkout block is not supported.

= 0.3.7 =
* Fixed disabled checkout card fields, especially on mobile Safari.
* Improved field loading, readiness checks, and automatic recovery.
* Added a manual "Reload payment fields" option.
* Kept SDK telemetry enabled for troubleshooting.
* No changes to tokenization, idempotency, VIP/recurring, or backend payload.

= 0.3.6 =
* Maintenance release: PHP 8.x compatibility checks and internal testing. Updated
  the supported WordPress version so the Plugins screen no longer shows a
  compatibility notice. No change to payment or checkout behaviour.

= 0.3.5 =
* PHP 8.2-8.4 compatibility and maintenance. The gateway's configuration
  properties are now declared explicitly on the gateway class (instead of being
  created on the fly), so the plugin runs cleanly on modern PHP 8.x and is ready
  for upcoming PHP versions. Minimum PHP set to 8.2.
* No change to payment, tokenization, recurring/VIP, or checkout behaviour. The
  card flow, idempotency nonce, token-intent handling, and backend payload are
  unchanged.

= 0.3.4 =
* Added support for VIP (recurring) products. When the cart contains a product
  tagged `VIP`, the checkout now additionally mints a reusable Basis Theory card
  token and passes its id to the backend so future billing cycles can be charged.
  Normal (non-VIP) products are unchanged - no reusable token is created. VIP
  detection is performed server-side so the browser cannot spoof it.

= 0.3.3 =
* Fixed the recurring "Failed to find one or more token intent values" error on
  retries. A Basis Theory token-intent is short-lived and single-use, but a
  failed Place Order used to keep re-sending the same (now consumed) token-intent
  on every retry. The checkout now drops the cached token-intent and its
  idempotency nonce on any checkout failure, so the next attempt tokenizes the
  card afresh. The card the shopper typed is untouched, so a retry needs no
  re-entry. Works together with the backend's new submission ledger + duplicate
  charge guard, which replay the first result for an identical resubmission and
  never charge an order twice (this also removes the Stripe "PaymentMethod was
  previously used" error).
* Note: a brief Stripe Radar Session integration was added and then removed
  during internal testing before this release, so there is no net change to Radar
  behaviour versus 0.3.2 (the checkout does not load Stripe.js).

= 0.3.2 =
* Fixed the card fields going blank/disappearing after scrolling or when the
  WooCommerce checkout re-renders (AJAX update, or a theme/Elementor re-render
  that doesn't fire WooCommerce's update event). The hosted card-field iframes
  are destroyed whenever that DOM is replaced; the checkout now watches for this
  and automatically re-mounts the fields, so they reappear without a page reload.
  No change to payment or tokenization behaviour.

= 0.3.1 =
* update plugin