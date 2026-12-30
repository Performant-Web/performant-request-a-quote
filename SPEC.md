# SPEC: Performant Request a Quote

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-request-a-quote` (free on WordPress.org: not confirmed, the plugin URL redirected when checked 2026-12-25; recheck before submission) |
| Status | approved 2026-12-25 |
| Category | store-operations |
| Last updated | 2026-12-28 |
| Minimum versions | WordPress 6.8, PHP 8.0, WooCommerce: the current release and the one before it (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-request-a-quote.md` (figures of 2026-12-25) |
| Prefix | `perfquote_` (options, hooks, tables, order meta); namespace `Performant\RequestAQuote`; REST `performant-quote/v1` (two public routes, §9) |

## 1. One-liner

Shoppers ask for a price; you answer with prices and an expiry, and they accept and pay through normal WooCommerce checkout.

(150 characters or fewer; the developer counts and trims at readme time.)

## 2. The problem and who has it

Some stores can't show one price: building products, trade, bulk, made-to-measure. Today the owner swaps emails and spreadsheets, retypes the agreed prices into a manual order, and sends a pay link by hand. The costs are time, mistakes (a wrong price, a forgotten tax line) and a shopper who pays an old price after stock or costs changed.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Store owner or shop manager | Receive requests, set prices, send one link, get a normal paid order | The order has the quoted prices, correct tax and shipping; an expired quote can't be paid; no site slowdown |
| Shopper (guest) | Ask for a price on several products, then accept and pay | One short form, an email with a clear link, normal checkout with the payment methods the store already has |

## 3. Evidence: the pains we fix

Read 2026-12-25. Review text is quoted without names; counts are of the review titles read on the first page (a sample, not all reviews).

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | "Free version is useless"; "an unsuccessful prototype" (3 of 11 titles read on the leader) | [leader's reviews](https://wordpress.org/support/plugin/yith-woocommerce-request-a-quote/reviews/?filter=1) | The free version does the whole job: request, price, expiry, link, order, emails (F1 to F7) |
| P2 | "Break composite products or slow the website down" (3 of 11) | same | Zero work on pages without a button (§10); no change to the cart or product price calculation; variable products tested (F1) |
| P3 | "Crashed my site twice in the last 2 weeks"; broken updates (3 of 7 titles read on the second plugin) | [reviews](https://wordpress.org/support/plugin/woo-rfq-for-woocommerce/reviews/?filter=1) | Versioned, idempotent upgrades (§14); any failure shows a message and never a fatal (F8) |
| P4 | Poor, slow or no support (3 of 11; 3 of 7) | both pages above | "Copy diagnostics" block (CORE C8) on our screen |
| P5 | No right-to-left support (1 of 11) | leader's reviews | Admin screen uses WordPress components, which flip; form uses logical CSS properties; one RTL test (F1) |
| P6 | A quote turns into an order at the wrong price, tax or stock | Our reading of the problem; no review found asking for it. Not shown demand | Order created through `WC_Order` at the quoted prices, tax and shipping recalculated, stock rechecked, expiry enforced (F5, F6) |
| P7 | A public form attracts bots, and personal data sits in a plugin's tables | Follows from how forms work; no review found | Honeypot, timing, signed token and rate limit, no CAPTCHA service (F2); exporter, eraser and retention (§13) |

## 4. Competitors and our angle

Public facts from the WordPress.org plugin API, fetched 2026-12-25. The plugin pages were not each read in full (§15.1).

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [YITH WooCommerce Request a Quote](https://wordpress.org/plugins/yith-woocommerce-request-a-quote/) | 10,000+ | 2026-12-01 | 66% (66 ratings) | The best known; a quote list and request form | 27 of 66 ratings are 1 or 2 stars; reviewers call the free version useless or a prototype |
| [Request for Quote for WooCommerce](https://wordpress.org/plugins/woo-rfq-for-woocommerce/) | 8,000+ | 2026-12-15 | 92% (88) | Well rated | 7 of 88 are 1 or 2 stars: updates, a crash, support |
| [Get a Quote Button for WooCommerce](https://wordpress.org/plugins/get-a-quote-button-for-woocommerce/) | 6,000+ | 2026-12-22 | 100% (25) | A quote button | Not read for the order step |
| [Quotes for WooCommerce](https://wordpress.org/plugins/quotes-for-woocommerce/) | 4,000+ | 2026-11-12 | 92% (61) | Quotes | Not read for the order step |
| [GM WooCommerce Quote Popup](https://wordpress.org/plugins/gm-woocommerce-quote-popup/) | 3,000+ | 2026-11-27 | 90% (29) | A popup form | Not read for the order step |
| [ELEX Request a Quote](https://wordpress.org/plugins/elex-request-a-quote/) | 2,000+ | 2026-12-09 | 94% (23) | Quotes | Not read for the order step |

**Our angle in one sentence:** a free quote plugin that finishes the job: the shopper accepts an emailed link and pays a normal WooCommerce order at the quoted prices, with tax and shipping right and an expiry that holds.

**Parity with the closest competitor's free version** (the leader, YITH; built from the research and the API, 2026-12-25, not from its page or code; the developer re-reads it, §15.1):

| Their free version | Ours (v0.1 / later / not doing) | Where (§ or F-number) |
| --- | --- | --- |
| Add products to a quote list | v0.1 | F1 |
| Request form sent by email | v0.1, and stored as a quote in the store | F2 |
| Hide price and add to cart on chosen products | v0.1, per product, and by category | F1 |
| Store answers with prices | v0.1 | F4 |
| Quote to order | v0.1, by the shopper's accept link | F5, F6 |
| Quote as PDF | Not in v0.1; works with PDF Invoices when present (later) | none |
| "My quotes" for logged-in customers | Not in v0.1 (guests only); later | none |
| Negotiation thread, expiry reminders, role-based prices | Not in v0.1 | none |
| Quote as PDF (the shopper keeps or prints a copy) | **v0.2**, as a print view of the quote that any browser saves as PDF, plus a hook for PDF plugins; no PDF library | F10 |
| Expiry reminders | **v0.2**, one reminder email before expiry | F11 |
| A PDF file made by us | **Not doing**: the print view (F10) and the PDF-plugin hook cover it; a library adds weight and upkeep | none |
| "My quotes" for logged-in customers | **Not now**: revisit after feedback from the first users; needs a change to §6.6 and to the exporter and eraser (F7) first | none |
| Negotiation thread | **Not doing**: the store replies by email as it does today; a Pro candidate | none |
| Role-based prices | **Not doing here**: the job of the sibling plugin Performant Wholesale Prices | none |

Their free version's full feature list was not read: rows may be added after §15.1.

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | request a quote |
| Tags (up to 5) | request a quote, quote, woocommerce, b2b, wholesale |
| Other phrases for the readme | woocommerce quote plugin, hide price, add to quote, quote to order, price on request |

How these were chosen: the six plugins in §4 and the seed searches of 2026-12-25 (`woocommerce request a quote`, `woocommerce quote plugin free`, `woocommerce hide price request quote`). Search volumes were not measured. The name may take "for WooCommerce" at the end (NAMING rule 4; the lead decides).

## 6. Must never

Each has a test in §12.

1. Never send any data to an outside service. The only outgoing messages are emails through the site's own `wp_mail`.
2. Never run a payment of our own. Payment is WooCommerce's order-pay page and the store's gateways.
3. Never write to the posts table. Quotes live in our own tables; orders are created through `WC_Order` and its data store (HPOS-safe).
4. Never let an expired, declined or already-paid quote be paid or accepted again, including from an order-pay page opened before the expiry.
5. Never trust a price from the browser. Prices come from the store's quote, stock and tax are recomputed on the server.
6. Never reveal a quote to anyone without its link. The token is random, stored only as a hash, compared in constant time, and the link shows one quote only.
7. Never use a CAPTCHA service, cookie or third-party script on the request form.
8. Never load our scripts or styles on a page without a quote button, list or form.
9. Never change a product's normal price, the cart, or checkout totals of products that are not marked quote-only.
10. Never email anyone but the address on the quote and the store's own address; never put the token in an email to the store.
11. Never show quote data to a user without `manage_woocommerce`.

## 7. Scope

Everything below is free and complete: the free tier does the whole job from request to paid order.

| Capability | In v0.1 |
| --- | --- |
| "Add to quote" button on product pages and shop loops; quote list in the browser | yes |
| Quote-only products: hide price and add to cart, per product and per category | yes |
| Request form: name, email, note; spam protection without a service | yes |
| Quotes screen under WooCommerce: list, filter by status, search | yes |
| Quote editor: unit price per line, store note, expiry, optional fixed shipping | yes |
| Emails: new request to the store, quote ready to the shopper (WooCommerce email templates) | yes |
| Accept page by emailed link, address entry, order creation, pay link | yes |
| Expiry: expired quotes can't be accepted or paid; unpaid orders cancelled and stock released | yes |
| Personal-data exporter, eraser, retention | yes |
| Guests only | yes |
| Quote PDF, "my quotes", expiry reminders, negotiation, role prices | no, later |
| Quote request through the block cart ("request quote instead of checkout") | no |

**Not doing (v1), and why:** no accounts in v0.1; no payment code (WooCommerce does it); no back-and-forth messages (the store replies by email as it does today); no price rules (the store types prices); no PDF file made by us (no PDF library); no negotiation thread; no role-based prices (Performant Wholesale Prices); no CAPTCHA service (privacy).

**v0.2** (built from the later items above; free, complete, and still inside §6):

| Capability | In v0.2 |
| --- | --- |
| Print view of a quote on the accept page and in the editor; the browser saves it as PDF; a filter hands the quote's data to a PDF plugin (F10) | **v0.2**, yes |
| One reminder email before a quote or its unpaid order expires, to the quote's email only; a setting for the days, 0 turns it off (F11) | **v0.2**, yes |

**Decided for v0.2 (Mike, 2026-12-30; nothing here is built):** a PDF file made by us: not doing (the print view in F10 and `perfquote_quote_document_data` already cover it, and a PDF library is a new dependency). "My quotes" for logged-in customers: not now; revisit after feedback from the first users, and change §6.6 and the exporter and eraser (F7) first if it is ever built. Negotiation thread: not doing (new free-text personal data and a new kind of email); a Pro candidate. Role-based prices: not doing here; Performant Wholesale Prices does it. Pro candidates stay where they are.

## 8. User flows and acceptance criteria

1. **F1. Add to quote.** Shopper clicks "Add to quote" → list kept in the browser → opens the quote page.
   - [ ] Given a simple product and the button shown, when the shopper clicks it, then the product is in the list with quantity 1 and a notice with a link to the quote page appears; no request to the server is made for the add.
   - [ ] Given a variable product with no variation chosen, when they click, then it asks for the options; with a variation chosen, then that variation is added.
   - [ ] Given a product marked quote-only (or in a quote-only category), then its price and "Add to cart" are hidden on single product, loops, and the Add to Cart and Product Price blocks, and the product cannot be bought through the cart or the Store API; the button remains.
   - [ ] Given a product not marked quote-only and "button on all products" off, then no button and no change to the page.
   - [ ] Given a full-page cache, then the cached HTML is identical for every visitor (the list is read in the browser).
   - [ ] Given a right-to-left locale, then the list and form render without overlap.
   - [ ] Given JavaScript off, then the quote page opened with `?product=ID` shows that one product and the form works.
2. **F2. Send the request.** Shopper fills name, email and note → request stored → emails sent.
   - [ ] Given a list of 3 products and a valid name and email, when sent, then one quote with status New and 3 lines is stored, the shopper sees "Request sent", and the store gets the "New quote request" email.
   - [ ] Given an empty list, then the form says the list is empty and sends nothing.
   - [ ] Given a hidden honeypot field filled, a submission under 3 seconds after the page loaded, a missing or invalid signed token, or the same email or IP hash over 5 requests in an hour, then nothing is stored and the shopper sees a neutral message; the reason is kept as a counter only.
   - [ ] Given a name or note with HTML, then it is stored as text and escaped everywhere.
   - [ ] Given a product removed or made private since it was added, then it is dropped from the request with a notice.
   - [ ] Given `wp_mail` fails, then the quote is still stored and the Quotes screen shows "Email not sent" with the error.
3. **F3. The store's list.** Shop manager opens WooCommerce → Quotes.
   - [ ] Given quotes in several statuses, then the list shows number, date, name, email, total, status and expiry; it filters by status and searches by name, email or number; 20 per page.
   - [ ] Given a user without `manage_woocommerce`, when they open the screen or post any action, then they get a capability error and nothing is shown.
   - [ ] Given no quotes, then it says "No quote requests yet" and shows where the button appears.
4. **F4. Price and send.** Shop manager opens a quote → sets prices, note, expiry → sends.
   - [ ] Given a New quote, then each line shows the product, quantity, the current shop price for reference and an empty quoted unit price field.
   - [ ] Given prices entered for all lines and an expiry date in the future (default: 14 days, setting), when "Send quote" is pressed, then the status becomes Sent, a price and stock snapshot is stored, and the shopper gets the "Your quote" email with lines, note, expiry and the accept link.
   - [ ] Given a line without a price, a negative price or an expiry in the past, then it is not sent and says which field.
   - [ ] Given a Sent quote, when the store edits prices, then it must be sent again, the old link stops working, and a new link is sent.
   - [ ] Given the store marks a quote Declined or Closed, then its link shows "This quote is no longer available".
5. **F5. Accept.** Shopper opens the emailed link → sees the quote → enters addresses → accepts.
   - [ ] Given a valid link before expiry, then the page shows lines, quoted prices, the store's note and expiry date.
   - [ ] Given they enter billing (and shipping, if the store ships these products) and press "Accept and continue", then one WooCommerce order is created with status Pending payment, each line at the quoted unit price, and they are sent to the order-pay page.
   - [ ] Given the store charges tax, then tax on the order is calculated by WooCommerce for the entered address and shows on the pay page; given shipping applies, then the order has the shipping line (§9) and the total shows it.
   - [ ] Given a product is out of stock or less than the quoted quantity at accept, then the order is not created and the page says which line is short.
   - [ ] Given the shopper presses Accept twice, or opens the link in two tabs, then only one order exists.
   - [ ] Given an expired, declined, or already accepted quote, then no order is created; an accepted quote with an unpaid, unexpired order sends them to that order's pay page.
   - [ ] Given a wrong or malformed token, then the page is the same generic "not available" page and takes the same time (no way to guess a valid quote).
6. **F6. Pay and expire.** Shopper pays on the order-pay page → order completes as normal; an unpaid order expires.
   - [ ] Given the order-pay page of a quote order before expiry, then the store's gateways work and the order follows the store's normal status flow; the quote becomes Paid.
   - [ ] Given the expiry passes before payment, when the shopper submits the pay form, then payment is refused with "This quote has expired" and no gateway is called; the same on the pay page opened before expiry.
   - [ ] Given the daily job runs after expiry, then unpaid quote orders are set to Cancelled, reserved stock is released, and the quote is Expired.
   - [ ] Given the site runs the classic and the block cart and checkout, then F5 and F6 work the same, and a normal purchase of a non-quote product through both is unchanged.
7. **F7. Personal data.**
   - [ ] Given the WooCommerce privacy tools, when an export is requested for an email, then every quote with that email is included (number, date, name, note, lines, status).
   - [ ] Given an erase request, then name, email and note of those quotes are anonymised and their tokens are cleared; orders are left to WooCommerce's own eraser.
   - [ ] Given quotes older than the retention (24 months after last change, setting), then the daily job deletes them with their lines.
8. **F8. Failure.**
   - [ ] Given order creation throws (a fixture forces it), then the shopper sees "We could not create your order, please try again or contact the store", the quote stays Sent, no half-built order is left (it is deleted) and the store sees the reason on the quote.
   - [ ] Given WooCommerce is inactive or too old, then the plugin shows one notice on the Plugins screen and does nothing else.
9. **F9. Settings and states.**
   - [ ] Given the Settings tab (WooCommerce → Quotes → Settings), then it holds: the Add to quote button on quote-only products or on every product; quote page; "Quotes are valid for" (days); "Delete quote requests after" (months of no change); "Send new requests to" (the store address, blank for the admin email); "Keep data when the plugin is deleted"; and reminder days (F11). Defaults work with no change.
   - [ ] Given any state in F1 to F8, then text a screen reader can follow is shown, and no meaning is colour-only (status has a word).
10. **F10. Print or save the quote (v0.2).** Shopper or shop manager prints the quote; the browser's "Save as PDF" makes the file.
   - [ ] Given a valid accept link, then the page has a "Print or save this quote" button that opens the browser's print dialog; the printed page shows the store name, quote number, lines, quoted prices, tax note, shipping amount, store note and expiry date, and hides the address form and buttons.
   - [ ] Given the quote editor, then "Print" shows the same document for that quote to a user with `manage_woocommerce`.
   - [ ] Given an expired, declined, closed or wrong-token link, then there is no print button and no document, only the generic "not available" page (same page and time as F5).
   - [ ] Given a PDF plugin hooked to `perfquote_quote_document_data`, then it receives the quote's data as an array (never the token) and may return a file path; given none, nothing changes. Our code makes no PDF and calls no service.
   - [ ] Given the `Quote ready` email is sent, then the file path (if any) is passed through WooCommerce's email attachments filter for that email only, and the attachment is removed after sending.
   - [ ] Given JavaScript off, then the button is hidden (print is still available from the browser's menu) and the page prints correctly.
   - [ ] Given a right-to-left locale, then the printed page is mirrored without overlap.
   - [ ] Given the document, then the accept page's headers still send `noindex`, `no-store` and `Referrer-Policy: no-referrer`; the document holds no token and no link to the accept page's token.
11. **F11. Expiry reminders (v0.2).** The daily job emails the shopper once before a quote, or its unpaid order, expires.
   - [ ] Given a Sent quote not yet accepted, expiring within the reminder days (setting, default 3, 0 = off) and with no reminder sent for this version of the quote, when the daily job runs, then the quote's email gets one "Your quote expires on <date>" email that names the quote number and says to use the link in the earlier quote email; it holds no token and no accept link; the quote records the time the reminder was sent.
   - [ ] Given an accepted quote whose order is still Pending payment and expires within the reminder days, then the quote's email gets one reminder with WooCommerce's pay link for that order (the order's own key, not our token).
   - [ ] Given the store edits and re-sends a quote (F4), then it counts as a new version and may be reminded once again.
   - [ ] Given a quote that is Paid, Declined, Closed, Expired or already reminded, or an order that is paid, cancelled or refunded, then no reminder is sent.
   - [ ] Given the reminder days are 0, then no reminder is sent and the job does nothing extra.
   - [ ] Given the job finds more than 200 due reminders, then it sends 200 and resumes at the next run, without sending twice.
   - [ ] Given `wp_mail` fails, then the quote's `last_error` is `Reminder not sent: …`, the reminder time is not set, the next run tries again, and the Quotes screen shows the error.
   - [ ] Given the reminder email, then the only recipient is the quote's email, and it is a WooCommerce email the store can edit under WooCommerce → Settings → Emails and override in the theme.
   - [ ] Given the Settings tab, then it also holds "Reminder days before expiry" (0 to 30); the default works with no change; a non-number or a number out of range is refused with a message that names the field.

## 9. Design

**Components** (one job each; CORE components excluded):

| Component | Responsibility | Depends on |
| --- | --- | --- |
| `Quote\Repository` | Reads and writes quotes and lines in our two tables (prepared SQL, row cap) | none |
| `Quote\Status` | The allowed status moves (New, Sent, Accepted, Paid, Declined, Closed, Expired) and who may make each | Repository |
| `Quote\TokenService` | Makes the random token, stores its hash, checks it in constant time, revokes on resend | Repository |
| `Request\FormHandler` | Validates and stores a request, runs the spam checks, triggers emails | Repository, SpamGuard |
| `Request\SpamGuard` | Honeypot, timing, signed token, rate limit (counters in short transients keyed by a salted hash) | none |
| `Catalog\QuoteOnly` | Product and category flag; hides price and add to cart; blocks purchase | none |
| `Catalog\QuoteOnlyFields` | Quote only checkbox on the product General tab and the category screens | QuoteOnly |
| `Frontend\ButtonAndList` | "Add to quote" button, list in browser storage; loads assets only where used | QuoteOnly |
| `Frontend\QuotePage` | Quote page block (`performant-request-a-quote/quote-page`) and `[perfquote_page]` shortcode: the list, the request form sent to the REST route, the no-JavaScript fallback (`?product=ID`, posted to `admin-post.php`, uncached), and the "Request a quote" page made on the first quote-only save in the admin; its own script and style, loaded only by the page | FormHandler, SpamGuard, Settings |
| `Order\Converter` | Builds the WooCommerce order from a Sent quote: quoted line prices, address, tax and shipping recalculated, stock check; one order per quote (lock) | Repository, TokenService |
| `Order\ExpiryGuard` | Refuses payment of an expired quote order; cancels and releases stock on expiry | Converter |
| `Mail\QuoteEmails` | Two WooCommerce email classes (`Mail\NewRequestEmail` to the shop email, reply-to the shopper, no token or accept link; `Mail\QuoteReadyEmail` to the quote's email only, with the accept link the `perfquote_quote_sent` action passes), templates in `templates/emails/` overridable by the theme under `woocommerce/emails/`; a failed send sets the quote's `last_error` to `Email not sent: …`, a later successful send clears it | Repository, Settings |
| `Privacy\Handlers` | Exporter, eraser and retention purge via CORE C13 | Repository |
| `Admin\QuotesScreen` | List, editor, settings, actions, capability and nonce checks (its parts: `QuotesListTable` the list, `QuoteEditor` the editor, `QuoteForm` the editor's input checks, `QuoteActions` the admin-post actions, `Problems` the detected problems with cause and fix at the top of every tab, `Diagnostics` the Copy diagnostics block on the Settings tab and in Site Health → Info) | Repository, Status, TokenService |
| `Accept\AcceptPage` | The public accept page and its form | TokenService, Converter |
| `Accept\AcceptView` | The accept page's HTML: the quote's lines at the quoted prices, note and expiry, WooCommerce's address fields and the refusal messages; decides nothing | Repository, AcceptPage |
| `Plugin\Bootstrap` | Requirement check, HPOS and block checkout declarations, loads each part only where needed | none |
| `Accept\QuoteDocument` (v0.2) | The printable document of one quote: store name, lines at quoted prices, tax note, shipping, note, expiry; one print stylesheet in the page; the print button; the `perfquote_quote_document_data` filter and the email attachment pass-through; shown only for a quote that can still be accepted, and in the editor to `manage_woocommerce` | Repository, AcceptView, TokenService |
| `Mail\ExpiryReminders` (v0.2) | The daily job's reminder step (batches of 200, resumable) and the `Mail\ReminderEmail` WooCommerce email class with its template in `templates/emails/`; sends to the quote's email only; records the send time per quote version; sets `last_error` on failure | Repository, Settings, Converter |

(17 components.)

(17 components in v0.1; v0.2 adds `Accept\QuoteDocument` and `Mail\ExpiryReminders`, 19 in all.)

**v0.2 design notes.**
- **Print view:** the document is plain HTML with a `@media print` stylesheet, inline in the accept page's own style (no new file, no script beyond the one button calling `window.print()`). It is the same data as F5, read from the same quote, so no price comes from the browser. We write no PDF; a PDF plugin may use the filter.
- **Reminders:** a reminder is sent from the existing `perfquote_daily` event, no new event. The reminder for an unsent-to-accepted quote carries no token because only a hash is stored (§6.6, §6.10); a reminder with a fresh link would revoke the one in the shopper's first email, so it is not done (§15.9).
- **v0.2 data:** one new nullable column `reminded` (the time the reminder for the quote's current version was sent) on `{prefix}perfquote_quotes`, added by a CORE C12 versioned, idempotent migration; no existing row is changed, and the column is cleared when the quote is re-sent. One new setting `reminder_days` in `perfquote_settings` (default 3), which makes six settings; `perfquote_settings` autoload stays on. Removed on uninstall with the table and the option, as in the data table above. Nothing else is stored.
- **v0.2 hooks:** filters `perfquote_reminder_days` and `perfquote_quote_document_data`; action `perfquote_reminder_sent`.

**Quote to order (the hard part).**
- Order creation: `wc_create_order()` then `WC_Order` methods only (never `wp_insert_post`). Each line is added with `add_product()` and then its subtotal and total are set to quantity × quoted unit price, so no pricing rule, sale or discount changes it. Billing and shipping are the shopper's entry; the order records the quote number in order meta `_perfquote_quote_id`, shown on the order screen and in order notes.
- Tax and shipping: `calculate_taxes()` (WooCommerce, from the entered address and the store's settings) then, for shipping, the store's fixed amount from the quote if one was entered, otherwise the cheapest matching rate from the store's shipping zones for the order's package (§15.2); then `calculate_totals()`. Nothing is added by hand.
- Prices are entered as the store enters product prices (WooCommerce's "prices entered with or without tax" setting); the snapshot stores that flag so a later change of the setting does not change a sent quote.
- Stock: at Send, the snapshot records stock for reference only (not reserved). At Accept, WooCommerce stock and purchasability are checked; the order is then created so WooCommerce's normal stock reduction and reservation apply.
- Expiry: the quote's expiry is copied to order meta `_perfquote_expires`. `ExpiryGuard` hooks `woocommerce_before_pay_action` and the pay page render, and refuses payment after that time; the daily job cancels unpaid expired orders.
- One order per quote: a database unique key on the quote's order id and a lock while converting.

**Spam and token.** Honeypot named per site; a signed token fetched by the page's script when the form first gets focus (no cookie); timing under 3 seconds refused; rate limit 5 per hour per email and per salted IP hash, counters in transients that expire in 1 hour. The accept token is 32 random bytes, shown in the URL as base64url, stored as SHA-256, valid until the quote closes.

**Data:**

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Quotes: number, status, name, email, note, created, sent, expires, token hash, order id, currency, prices-include-tax flag, shipping amount, store note, last error | custom table `{prefix}perfquote_quotes`; indexes on status, email, expires | none | yes |
| Quote lines: quote id, product id, variation id, quantity, name snapshot, quoted unit price, stock snapshot | custom table `{prefix}perfquote_lines`, index on quote id | none | yes |
| Settings (the five in F9) | one option `perfquote_settings`, autoload on (six small values read on product pages) | see F9 | yes |
| Quote-only flag | product meta and term meta `_perfquote_only` (`yes` = on), through WooCommerce CRUD; a variation follows its parent, a category's flag covers its subcategories' products | off | yes |
| Order link | order meta `_perfquote_quote_id`, `_perfquote_expires` | none | no (orders are the store's records) |
| Rate-limit counters | transients, 1 hour | none | expire |
| Daily job | one WP-Cron event `perfquote_daily` | scheduled on activation | removed on deactivation |

Row cap: 20,000 quotes; at the cap the oldest closed quotes are purged first, and if still full new requests are refused with a message and a notice to the store.

- **Hooks and REST:** `GET performant-quote/v1/token` (public, returns a signed form token, no data stored) and `POST performant-quote/v1/request` (public, nonce-free by design: it is the form, protected by §9 spam checks and rate limit; it creates only a New quote). Everything that changes quote or order state from admin is an `admin-post` action with `manage_woocommerce` and a nonce. The accept page posts with a nonce tied to the token. Filters for developers: `perfquote_default_expiry_days`, `perfquote_button_html`, `perfquote_quote_only`, `perfquote_retention_months`. Actions: `perfquote_request_created`, `perfquote_quote_sent`, `perfquote_order_created`.
- **Admin UI:** WooCommerce → Quotes (one submenu) with a list, the editor and a Settings tab, using the native list table. Quote-only checkbox in the product's General tab and the category edit screen. Diagnostics button (CORE C8). Empty, error and email-failed states per F3, F8.
- **Component → flows map** (exploratory QA, factory#51):

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Quote/Repository`, `Status`, `TokenService` | F2 to F7 | guest, shop_manager |
| `src/Request/*` | F2 | guest |
| `src/Catalog/QuoteOnly` | F1 | guest, shop_manager |
| `src/Settings` | F9 (read by F1, F2, F4, F7) | shop_manager, administrator (the Settings tab) |
| `src/Frontend/ButtonAndList` | F1, F2 | guest |
| `src/Frontend/QuotePage` | F1, F2, §14 page creation | guest, shop_manager |
| `src/Order/Converter`, `ExpiryGuard` | F5, F6, F8 | guest, shop_manager |
| `src/Mail/QuoteEmails` | F2, F4 | guest, shop_manager |
| `src/Privacy/Handlers` | F7 | administrator |
| `src/Admin/QuotesScreen` | F3, F4, F9 | shop_manager, administrator, subscriber (denied) |
| `src/Accept/AcceptPage` | F5 | guest |
| `src/Plugin/Bootstrap` | F1, F8 | administrator |
| `src/Accept/QuoteDocument` (v0.2) | F10 | guest, shop_manager |
| `src/Mail/ExpiryReminders` (v0.2) | F11 | guest (the recipient), shop_manager, administrator (the setting) |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page with no button, list or form (active vs inactive) | +0 queries, 0 bytes of our code output, no script or style (PR gate); time recorded, judged nightly | QUALITY.md §5 |
| Product or shop page with the button | +0 queries beyond product meta already loaded; ≤ 3 KB script, ≤ 1 KB style, loaded only there | query count and asset size tests |
| Sending a request (the request where the product does its job) | ≤ 12 queries, ≤ 150 ms on the standard fixture, excluding mail delivery | a test on that request |
| Accept: order creation | ≤ 550 queries, ≤ 1.5 s for a 10-line quote (measured 545; nearly all are WooCommerce's order and item-meta writes, a SELECT and an INSERT per meta; ours are a few reads of the quote, lines and products) | a test on that request; recorded nightly, not a PR gate |
| Our Quotes screen | ≤ 25 queries, ≤ 400 ms with 20,000 quotes | the large fixture, nightly |
| Background work | one daily event; batches of ≤ 200 quotes or ≤ 20 s, resumable | a test with 5,000 expired quotes |
| Accept page with the print view (v0.2) | +0 queries over F5; ≤ 1 KB of style and ≤ 0.2 KB of script added, only on the accept page | query count and asset size tests |
| Reminders in the daily job (v0.2) | one extra indexed query per batch of ≤ 200 quotes, within the existing job's 20 s; 0 extra queries on any page load | a test with 5,000 quotes due a reminder |
| Page without a button, list, form or accept page (v0.2) | unchanged: +0 queries, no script or style | as the first row |

Numbers are starting values, not measured; the first measured run may change them, with the reason in the PR.

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md` floors and matrix.
- Runs alongside: full-page caches (the list is read in the browser), Elementor and block themes (button through hooks and a block), WooCommerce Subscriptions and composite products (quote-only products of those types are not supported in v0.1: the button is not shown, a notice in settings says so; tested not to break them), PDF Invoices and a customer portal (not required).
- Multisite: supported per site; network-activated installs keep separate tables per site.
- Block editor, classic editor, shortcodes: a quote page block and a `[perfquote_page]` shortcode.
- WooCommerce: HPOS declared and tested on and off; block cart and checkout declared and tested, classic and block both; order-pay is WooCommerce's own page in both.

## 12. Tests that prove it

Fixtures: `tests/fixtures/` with a simple, a variable and an out-of-stock product; a store with tax on and off, two shipping zones; a quote with 10 lines.

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| §6.1, §13 | PHPUnit `NoOutboundTest` with a request logger | zero HTTP requests in every flow |
| §6.2 | PHPUnit `NoPaymentCodeTest` | no gateway is registered or called by our code; order-pay uses WooCommerce's handlers |
| §6.3, P6 | PHPUnit `NoPostsWriteTest`, run with HPOS on and off | no row in the posts table for quotes; orders exist through `wc_get_order` |
| §6.4, F6 | PHPUnit `ExpiryGuardTest`, Playwright `expiry.spec` | after expiry pay is refused, no gateway called; daily job cancels and releases stock |
| §6.5, P6, F5 | PHPUnit `ConverterTest` | line totals equal quantity × quoted price despite a sale price or a coupon rule; tax and shipping match WooCommerce's calculation for two addresses; prices-include-tax both ways |
| §6.6, F5 | PHPUnit `TokenServiceTest` | token stored hashed; wrong tokens give the same page and similar time; resend revokes the old link |
| §6.7, §6.8, P7, F2 | PHPUnit `SpamGuardTest`, `RequestTest`; Playwright `form.spec` | each F2 refusal; no cookie set; no third-party host in the page |
| §6.8 | Playwright `assets.spec` | no script or style on a page without button, list or form |
| §6.9, P2, F1 | PHPUnit `QuoteOnlyTest`; Playwright `catalog.spec` | non-quote products unchanged; quote-only products unpurchasable via cart and Store API |
| §6.10, F4 | PHPUnit `MailTest` | recipients and token placement as listed |
| §6.11, F3 | PHPUnit `CapabilityTest` | subscriber, customer and guest denied on every action and route |
| P1, F1 to F6 | Playwright `quote-to-paid.spec`, once classic and once block checkout, HPOS on | request → price → send → accept → pay → paid order with quoted prices |
| P3, F8 | PHPUnit `FailureTest` | forced throw leaves no order and shows the message |
| P5, F1 | Playwright `rtl.spec` | no overlap in an RTL locale |
| F7 | PHPUnit `PrivacyTest` | exporter, eraser and retention as listed |
| F5 | PHPUnit `ConcurrencyTest` | two parallel accepts give one order |
| §14 | Playwright `lifecycle.spec` | deactivate keeps data; uninstall removes tables, options, meta and the event |
| F3, F9 | Playwright `screen.spec` | main flow, empty state; axe has no serious issue |
| F10 (v0.2) | PHPUnit `QuoteDocumentTest` | document holds the listed fields and no token; absent for expired, declined, closed, wrong token; the filter gets data without the token; the attachment is removed after sending; no HTTP request |
| F10 (v0.2) | Playwright `print.spec` | the print button shows on a valid link only; print media hides the form; RTL print has no overlap |
| F11 (v0.2) | PHPUnit `ExpiryRemindersTest` | each F11 line: once per version, recipients, no token, failure and retry, days 0, batches of 200 with no double send, no send for paid or cancelled |
| F11, §6.10 (v0.2) | PHPUnit `MailTest` (extended) | the reminder goes to the quote's email only; no token in any reminder |
| F11, §14 (v0.2) | PHPUnit `MigrationTest` | the `reminded` column is added once, twice is harmless, a failed migration leaves the old version running |
| F11 (v0.2) | Playwright `reminder.spec` | with the clock moved, the daily job sends the reminder and the quote screen shows no error |

Edge cases to test: product deleted or price changed after sending; variation out of stock at accept; quote for 100 lines; quantity change by the store; currency switcher or a currency change after sending (order uses the snapshot currency; refuse if different, §15.3); expiry at midnight in the store's time zone; shopper email with plus sign or uppercase; link opened after the order was cancelled by the store; multisite; very long note (cap 2,000 characters); duplicate request double-click.

v0.2 edge cases: quote re-sent after a reminder; expiry changed after a reminder; reminder days changed from 3 to 7 with reminders already sent; order paid between the job's read and its send; quote with the email erased (F7) before the reminder; print of a quote with 100 lines; a PDF plugin that returns a missing file path.

## 13. Privacy, security and outside connections

- **External requests:** none. Mail goes through `wp_mail` to the shopper and the store only. No telemetry. The readme says "No external services".
- **Personal data:** name, email and note (free text, may hold anything) are stored in our table, kept at most the retention (default 24 months after last change), exported and erased through the WooCommerce privacy tools (CORE C13), and covered by suggested privacy-policy text. Rate-limit counters use a salted hash of the IP and expire in an hour. No cookie is set; the list lives in the browser's own storage and is not sent until the shopper presses send.
- **Security:** the token rules in §6.6 and §9; capability `manage_woocommerce` and a nonce on every admin action; the two public routes do only what §9 says and are tested for abuse; every output escaped; all SQL prepared; the order-pay and accept pages send `noindex` and `no-store` headers and `Referrer-Policy: no-referrer` so the token does not leak.

## 14. Install, upgrade, deactivate, uninstall

- **Install:** creates two tables and one daily event; adds a "Request a quote" page (with the quote page block) when a product or category is first saved as quote-only in the admin and no published quote page is chosen; nothing is created by default (provisional, #31).
- **Upgrade:** v0.1 has no earlier release. Table changes go through CORE C12 versioned, idempotent migrations; a failed migration leaves the old version running and says so on our screen.
- **Upgrade to v0.2:** adds the nullable `reminded` column through a C12 migration; no row is rewritten, and a site that has not migrated yet keeps working with reminders off.
- **Deactivate:** removes the daily event; the Add to quote button, the quote page, print and the accept links stop working until reactivated (an emailed link opens the quote page with no quote on it, not the "no longer available" message); quotes, orders and tokens remain. While inactive, the expiry checks and the daily job do not run, so an unpaid order of an expired quote can still be paid. This is a known gap against §6.4, recorded in the PR for #125 for Mike to decide.
- **Uninstall:** removes both tables, `perfquote_settings`, `perfquote_db_version`, `perfquote_state`, the `_perfquote_only` flag meta, the `perfquote_` transients and the daily event; with "keep data" ticked it removes nothing else. Orders created from quotes stay (they are the store's records) and keep their `_perfquote_*` meta. The "Request a quote" page and the store's email settings (`woocommerce_perfquote_*_settings`) are not removed; the page's block and shortcode then do nothing, so the store can delete the page. See `docs/ROLLBACK.md`.

## 15. Open questions

1. **Competitor pages.** §4 and the parity table come from the research and the API, not each page and free plugin. The developer reads the leader's page and free code before the readme claims anything; rows are added to the table. *The developer, in the first issue.*
2. **Shipping when no fixed amount is entered.** v0.1 uses the cheapest matching rate; whether stores with several rates or pickup need a choice on the accept page is unknown. *The developer tests with two real zone setups and may add one issue.*
3. **Currency switchers and multi-currency.** v0.1 uses the order currency at accept and refuses when the shop currency differs from the quote's. How common this is, is not measured. *The developer.*
4. **Price hiding on blocks.** Whether the Product Price and Add to Cart blocks and the Store API always respect the filters used in F1 is untested across themes. *The developer tests classic and block themes.*
5. **Subscriptions and composite products.** v0.1 hides the button for them; whether they can be supported is untested. *The developer, as later issues.*
6. **Gateways that confirm late.** A payment started before expiry that completes after it (bank redirect, delayed webhook) is accepted if WooCommerce received it; whether any gateway holds the cart in a way that bypasses `woocommerce_before_pay_action` is untested. *The developer tests with the store's test gateways.*
7. **Memory and time budgets** in §10 are starting values. *The developer, after the first measured run.*
8. **PDF plugins (v0.2).** Whether the PDF Invoices plugin named in §4, or any other, reads our `perfquote_quote_document_data` filter or attaches a file to our `Quote ready` email through WooCommerce's attachments filter is unknown; no claim about it goes in the readme until tested. *The developer, with the real plugin.* Result 2026-12-27: not tested; the PDF Invoices plugin (`woocommerce-pdf-invoices-packing-slips`) could not be installed in the dev stack (WordPress.org not reachable from the sandbox). No compatibility claim is made; the readme names no PDF plugin. Sandbox result 2026-12-30: a stand-in callback on `woocommerce_email_attachments` receives `perfquote_quote_ready` and `null` as its email object, and its file is attached (PHPUnit `QuoteDocumentDataTest`). The real plugin is still untested.
9. **Reminder link (v0.2).** The reminder for a quote not yet accepted has no link, because the token is stored only as a hash and a fresh one would kill the link in the first email. Whether shoppers find that enough is not measured. *The lead, after the first users.*
10. **Reminder days (v0.2).** The default of 3 days is a starting value. *The developer, after the first measured run.*

## 16. Sources

- Research: factory `research/performant-request-a-quote.md`, 2026-12-25 (WordPress.org plugin API; review titles read the same day).
- Plugin pages in §4, read through the WordPress.org API on 2026-12-25.
- WooCommerce developer documentation for `WC_Order`, HPOS and order-pay hooks, cited from the developer's own knowledge and not re-fetched for this draft; the developer rechecks hook names (`woocommerce_before_pay_action`, `woocommerce_valid_order_statuses_for_payment`) against the current release before the first build.
