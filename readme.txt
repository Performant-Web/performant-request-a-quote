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
* Quotes screen: a notice at the top of every tab for a failed table install or update (with the error), missing tables, and a store at the 20,000-quote cap that is refusing requests; each says what happened and how to fix it.
* Quote-only products and categories: price and Add to cart hidden, purchase blocked in the cart and the Store API.
* Settings: one stored option with the defaults from the spec, checked on save; expiry and retention filters for developers.
* Add to quote button on quote-only products (or every product, by setting) in product pages, shop loops and product blocks; the list is kept in the visitor's browser, with no request, no cookie and the same HTML for every visitor.
* Quote page: a block and a `[perfquote_page]` shortcode with the shopper's list (names and images from WooCommerce's Store API, quantities, Remove) and the request form; works without JavaScript for one product (`?product=ID`); a product that was made draft or private or moved to the trash shows "This product is no longer available." instead. A "Request a quote" page is made the first time a product or category is saved as quote-only.
* Emails: "New quote request" to the store and "Your quote" to the shopper, as WooCommerce emails (WooCommerce → Settings → Emails; templates can be overridden by the theme). A failed send is recorded on the quote as "Email not sent".
* Quote to order: a Sent quote becomes one pending WooCommerce order at the quoted prices, with tax and shipping worked out by WooCommerce; accepting twice gives one order.
* Accept page: the emailed link shows the quote's lines, quoted prices, the store's note and the expiry date on the quote page; the shopper enters their address, presses "Accept and continue" and pays on WooCommerce's order-pay page. A wrong, expired, declined or closed link shows "This quote is no longer available." The page is never cached, indexed or sent as a referrer.
* WooCommerce → Quotes: the list of quote requests (number, date, name, email, total, status, expiry), filtered by status, searched by name, email or number, 20 per page, newest first. A quote whose email failed shows "Email not sent". With no quotes yet, the screen says where the Add to quote button appears. Only users who can manage WooCommerce can open it.
* Quote editor: each line shows the current shop price for reference and a quoted price; add an optional fixed shipping amount, a note to the customer and a Valid until date (default from the expiry setting). Save, Send quote (Send again on a Sent quote, which makes the earlier link stop working), Decline or Close. A missing or negative price, a past date, a missing quote page or a deleted product is refused with a notice naming the field. Accepted, paid, declined, closed and expired quotes are read-only.
* Settings tab (WooCommerce → Quotes → Settings): where the Add to quote button shows, the quote page (choose one or create "Request a quote"), how many days quotes are valid, after how many months of no change quote requests are deleted, the address new requests go to, and whether to keep data when the plugin is deleted. A wrong value is refused with a notice naming the field, and nothing is saved. Showing the button on every product with no quote page creates the page. A notice says when subscription or composite products can't be quoted.
* Copy diagnostics: a read-only block on the Settings tab with the plugin, WooCommerce, WordPress and PHP versions, the settings (the shop address shown only as set or default), quote counts and any detected problem, with a Copy button; the same fields appear in Tools → Site Health → Info. It holds no shopper data and is never sent anywhere.
* Privacy: quote requests are included in Tools → Export Personal Data (number, date, name, email, note, lines, status) and anonymised by Tools → Erase Personal Data (name, email and note replaced, the accept link stops working; orders are left to WooCommerce). Suggested privacy-policy text is added to Settings → Privacy.
* Retention: once a day, quote requests of any status whose last change is older than the retention setting (24 months by default) are deleted with their lines, 200 at a time; a long run continues a minute later. Orders made from them are kept.
