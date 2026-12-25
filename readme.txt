=== Performant Request a Quote ===
Tags: request a quote, quote, woocommerce, b2b, wholesale
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Shoppers ask for a price; you answer with prices and an expiry, and they accept and pay through normal WooCommerce checkout.

== Description ==

Performant Request a Quote is in development and not yet released.

== Changelog ==

= 0.1.0 =
* In development.
* Quote-only products and categories: price and Add to cart hidden, purchase blocked in the cart and the Store API.
* Settings: one stored option with the defaults from the spec, checked on save; expiry and retention filters for developers.
* Add to quote button on quote-only products (or every product, by setting) in product pages, shop loops and product blocks; the list is kept in the visitor's browser, with no request, no cookie and the same HTML for every visitor.
* Emails: "New quote request" to the store and "Your quote" to the shopper, as WooCommerce emails (WooCommerce → Settings → Emails; templates can be overridden by the theme). A failed send is recorded on the quote as "Email not sent".
* Quote to order: a Sent quote becomes one pending WooCommerce order at the quoted prices, with tax and shipping worked out by WooCommerce; accepting twice gives one order.
