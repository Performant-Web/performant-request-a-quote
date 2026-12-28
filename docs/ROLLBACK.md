# Rolling back Performant Request a Quote

This page is for a store owner or developer who needs to undo an upgrade, deactivate the plugin or delete it. Each claim
was checked against `uninstall.php`, `src/Lifecycle.php` and `src/Order/ExpiryGuard.php`.

## Going back to the previous zip

1. Before upgrading, keep a copy of the zip you are running, or take a site backup.
2. Deactivate the plugin, then upload and activate the previous zip (Plugins → Add New → Upload Plugin).
3. Open WooCommerce → Quotes to check the quote list is there.

The database does not need changing to go back to v0.1. v0.2 only adds one nullable column, `reminded`, to the quotes
table, and no row is rewritten. A v0.1 install ignores that column, and its inserts leave it empty.

**Status:** this has not been tested with a v0.1 zip, because v0.1 has not been released yet. Test it on a copy of the
site before launch.

## What the plugin leaves in the database

Each site has its own copy of everything below.

| What | Where | Removed by uninstall (keep data off) |
| --- | --- | --- |
| Quote requests and their lines | `{prefix}perfquote_quotes`, `{prefix}perfquote_lines` | yes |
| Settings | option `perfquote_settings` | yes |
| Schema version and migration state | options `perfquote_db_version`, `perfquote_state` | yes |
| Rate-limit counters and one-minute notices | transients `perfquote_*` | yes |
| "Quote only" flag | `_perfquote_only` meta on products and product categories | yes |
| Quote link to an order | `_perfquote_quote_id` and `_perfquote_expires` meta on orders | no: orders are the store's records |
| Email settings | options `woocommerce_perfquote_new_request_settings`, `woocommerce_perfquote_quote_ready_settings`, `woocommerce_perfquote_reminder_settings`, written once the store saves those emails | no |
| "Request a quote" page | a page, created by the plugin | no |
| Daily job | scheduled event `perfquote_daily`, with its resume runs | cleared on deactivation and on uninstall |

Quote links are stored as a hash of the token, so the database holds no token that could open a quote.

## What deactivating stops

Deactivating keeps all data. It stops:

- the daily job: expiry, expiry reminders, the retention purge and the personal-data purge;
- the Add to quote button, the request form, the quote page, the print view and the accept links. An emailed link opens
  the quote page with no quote on it;
- the refusal of payment for an expired quote's order. While the plugin is off, an unpaid order of an expired quote can
  still be paid on its order-pay page. This is a known gap, recorded in the PR for #125 for the store owner to decide on.

Reactivating restores all of it. The next daily run catches up on anything that expired while the plugin was off.

## What uninstalling does

- **Keep data ticked** (WooCommerce → Quotes → Settings, "Keep data when the plugin is deleted"): only the daily job is
  cleared. Everything in the table above stays, so reinstalling picks up where the store left off.
- **Keep data off:** the two quote tables, the three options, the `_perfquote_only` flags and the `perfquote_` transients
  are removed. The orders, the email settings and the "Request a quote" page stay. Delete the page by hand; its block and
  shortcode do nothing once the plugin is gone.

On multisite, each site is handled separately. Network-deactivating or deleting the plugin runs the same steps on every
site.

Before deleting the plugin, tick "Keep data" if there is any chance of reinstalling it. Once uninstalled with it off,
quote requests cannot be recovered from the plugin; restore them from a backup.
