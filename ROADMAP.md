# Roadmap

**Now: v0.1, then v0.2.**

**v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle` and the lab (§12). Then the components of §9 in their listed order, each with the tests for the features it serves (§8): the logic before the screen that shows it. The admin screen, REST and WP-CLI follow the components they call. Copy diagnostics, the privacy tools, uninstall and the multisite suite come last. Anything in §6 Must never is tested in the same PR as the component it constrains.

**v0.2** (SPEC §7 "v0.2", features F10 and F11). v0.2 issues do not wait for a v0.1 release (Mike, 2026-12-25); they are taken after the v0.1 milestones above, in this order:
1. `Accept\QuoteDocument` and its tests (F10): the print view on the accept page first, then the editor's Print, then the filter and the email attachment pass-through.
2. The `reminded` column and its C12 migration, with `MigrationTest`.
3. The `reminder_days` setting (F11, F9's Settings tab).
4. `Mail\ExpiryReminders` and `Mail\ReminderEmail` with their tests, then `reminder.spec`.
5. SPEC §15.8 to §15.10 checks with the real PDF plugin, and the readme and changelog for v0.2.

Decided 2026-12-30, not planned: a PDF file made by us (not doing), negotiation (not doing; a Pro candidate), role-based prices (not here; Performant Wholesale Prices). "My quotes": not now, revisit after feedback from the first users.

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
