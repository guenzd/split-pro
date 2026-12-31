# SplitPro WordPress port

The app palette is inspired by the [Smyck Color Scheme by hukl](https://github.com/hukl/Smyck-Color-Scheme/).

Phase 1 contains the portable core schema for users, groups, memberships, expenses, and participants plus the canonical directed-balance query. `{prefix}` is replaced with `$wpdb->prefix` after validating the prefix against WordPress's identifier rules. Balance bounds are UTC `DATETIME(6)`: inclusive start, exclusive end. For unbounded sides, the repository supplies a wide date boundary because nullable prepared date parameters are not typed consistently across PostgreSQL and MySQL. Amounts remain signed minor-unit `BIGINT` values.

Run the same fixture set against all three databases with the Apple Container CLI:

```sh
sh wordpress-port/tests/apple-container-phase1.sh test
# npm run test:wordpress-db-parity
```

The runner recreates its own `phase1_` tables, inserts identical fixtures plus 3,000 load rows, and checks full and half-open date-window balances, NULL group IDs/default currencies/deletion dates, zero amounts, deleted rows, payer self-participation, multiple groups/currencies, the maximum positive signed 64-bit amount, an exact UTC boundary at the 2025 spring DST transition, and an `EXPLAIN` plan. The local Apple Container runner includes PostgreSQL as an optional portability check. GitHub Actions runs the SQL fixtures on MariaDB and MySQL and activates the plugin in a fresh WordPress installation on each database. The WordPress tests cover REST permissions and expense writes, balance transfers, recurring expenses, and account deletion.

The current loaded-fixture plans are intentionally treated as diagnostic, not as production latency measurements. PostgreSQL uses sequential scans plus a hash join, hash aggregate, and final sort across roughly 3,000 rows. MariaDB uses `deleted_date` for the expense range and the participant primary key for the join, then a temporary grouping and filesort. MySQL chooses an expense table scan at this fixture size, then the participant primary key, with temporary grouping and filesort. The plans differ because the three optimizers estimate this small workload differently; all return identical balances. Revisit index selection with production-sized data and `EXPLAIN ANALYZE` before release.

WordPress accounts are the only login and account store. App tables refer directly to `wp_users.ID`; `splitpro_users` was removed. A later Splitwise importer may add imported non-login participant records if the source contains people without WordPress accounts.

Plugin release `0.43.0` adds settlement status to the administrator-only Splitwise group import list so settled groups are easy to identify before importing. “Ausgabe ohne Gruppe” is excluded from the group selection and remains handled as an ungrouped expense. The import preview also supports per-person WordPress account assignment with exact email suggestions, persistent mappings, and relinking of imported balances and records. Groups are selected by default and can be excluded with their expenses; ungrouped expenses remain eligible. Repeat imports remain idempotent by Splitwise source ID and add new records without duplicates; existing expense contents are not overwritten on repeat imports.

Plugin release `0.44.0` makes each personal balance summary metric clickable. Its accessible dialog shows the relevant group, the other person, and the amount owed or due; details load only when opened.

Plugin release `0.46.3` hides the mobile-only quick-add button on desktop, removes its redundant group subtitle, and makes the selected group clearer in the mobile overview. Release `0.46.2` imports Splitwise's authoritative `original_debts` snapshot as clearly labeled opening-balance entries when the backup omits older expense history. The entries are dated just before the oldest imported expense and are replaced on each later import instead of accumulating. The importer preview shows the added transfers and verifies the resulting group balances. Release `0.46.1` adds recurring-series editing from any payment occurrence and corrects Splitwise import balance preview for historical repayment participants. Series changes affect future payments while prior records remain unchanged; stopping a series preserves all existing payments. Deleting a single payment requires a reason and is recorded in the group and payment audit history.

Plugin release `0.45.0` adds group debt transfers. When every person involved in the source group's open balances also belongs to an active group in the same currency, members can move those balances there. SplitPro records paired settlement entries in both groups, uses the same “Umschuldung: source → target” subject, and verifies inside one transaction that the source is clear and every participant's combined per-currency balance is unchanged. No real money is moved. Groups with different currencies or missing members are not offered as targets.

Plugin release `0.41.0` uses schema version `0.13.0`, including foreign-key-safe migration from the earlier internal-user prototype to `wp_users.ID` and stored expense payer contributions. A compact personal overall balance shows total net, amounts owed, and amounts due across groups without mixing currencies; mobile shows it on the group overview and hides it in group details. The group menu hides used groups with a settled personal balance by default, while empty groups and the special no-group fallback stay visible; a compact toggle reveals settled groups on demand and payment entry keeps the last-used group as its default. The admin page downloads a full JSON backup of all nine SplitPro tables, including receipt bytes as base64, WordPress user references, SplitPro options, and user preferences. Deletion requires that fresh backup, an unchanged-data SHA-256 check, administrator capability, the current WordPress password, an exact confirmation phrase, and a saved-backup checkbox; the data removal runs in a database transaction and preserves WordPress accounts and the SplitPro schema. The desktop workspace grows to a centered maximum width of 1780px, leaving a deliberate margin on wide displays; the group rail has an explicit 300px column and 270px minimum; a desktop E2E assertion protects it from collapsing. A persistent dark theme follows the device preference until the user chooses a theme, and its theme control works with keyboard and assistive technology. The SplitPro wordmark explicitly follows the active theme even when WordPress theme link styles are present. Light and dark color tokens are checked for at least 4.5:1 text contrast and 3:1 contrast for meaningful graphical controls, following WCAG 2.2 AA criteria. WordPress 7.2 / PHP 8.3 activation and E2E are verified against MariaDB 10.11: plugin tables are upgraded and no app-user table remains. The WordPress admin sidebar has a SplitPro entry with buttons to open the app and jump directly to the administrator-only Splitwise importer; the plugin list also links to the admin page. New groups and existing non-fallback groups without a currency default to EUR; imported groups also default to EUR when the backup has no currency; a repeated import fills missing currencies but preserves a currency already configured in SplitPro. Imported expense names are normalized to the actual database column charset and length, preserving emoji in `utf8mb4` and dropping unsupported supplementary characters on legacy `utf8mb3` tables. Failed expense imports include the database diagnostic in the admin-visible error. The interface uses the Teilefinder project’s bundled Inter variable font and its cool blue-gray surfaces with lime accents, adapted for readable SplitPro controls in both themes. Signed balance amounts use green for credits and muted red for amounts the current member owes. The interface also keeps stronger keyboard focus indicators, dense desktop cards, and a compact mobile group switcher. Group action buttons use a compact, consistently stroked inline plus icon with reduced horizontal padding while retaining touch sized controls. On narrow screens, a lone visible action expands across the available row instead of leaving an empty archive-button column. The former payment-count and open-balance counters are replaced by the signed-in member’s own balance with a direct link to the group balance panel. The group list shows larger group names and the signed personal balance without repeating a currency label; one authenticated endpoint supplies the summaries for all visible groups. That panel shows the whole group balance, simplifies pairwise balances into the minimum direct transfers per currency, and lets members record a settlement between any two group members. Settlement payer and recipient default to the suggested transfer but can be changed. Group archive controls are hidden until balances are loaded and settled, and the archive endpoint rejects requests while any group balance remains open. Payment rows use a wider desktop layout with larger type and show their date, payer, amount, and the current member’s lending/owing amount. An “All / About me” filter hides payments where the current user is neither payer nor participant; a pencil icon opens full payment editing, where attachments and comments are managed. Group currency is configurable per group. New payments default to the logged-in user as payer and keep payer selection collapsed until requested; multiple payers can be selected with explicit contributions that must add up to the total; equal selected members, percentages, weighted shares, and exact per-person amounts are supported. Exact split mode shows the amount remaining or the overage live at the bottom of the editor. Split modes use compact labels and the common payment form omits instructional paragraphs. Balance settlement opens a mobile-friendly form for payer, amount, and an optional comment. Responsive E2E checks 390, 360, and 320 CSS-pixel widths. The app hides the WordPress toolbar on its frontend route and serves the Vite app at `/splitpro/` when pretty permalinks are enabled and at `/?splitpro_app=1` otherwise. It provides an iOS Home Screen web app manifest, Apple touch icon, standalone display, and an installation hint in iOS browsers; the user adds it from Safari’s Share menu with “Add to Home Screen”. On phones, the start screen is a compact vertical list of each group with that member’s signed balance; selecting a group opens its details. A fixed expense action uses the last group in which the current WordPress user successfully recorded an expense; that preference is stored in WordPress user metadata and follows the account across devices; archived groups are skipped. Import/export move into a small action menu, and the Safari install hint can be dismissed. Group switching keeps the app shell visible, preloads the three core group queries on interaction, and uses in-panel loading placeholders instead of a full-screen interstitial. Attachments and comments load only when a payment is opened for editing; mutation refreshes are scoped to affected data. The mobile-first UI supports WordPress login, groups, adding existing WordPress users by email, admin-only Splitwise JSON import, expenses, comments, recurring payments, balances, settlement, creator/admin group archive/restore controls (archive is offered only when simplified balances are settled). The special “Ausgabe ohne Gruppe” fallback stays available for individual expenses, cannot be archived, and has no group currency or default split. The app also supports payment receipts, group default splits, and group currency conversion. New expenses entered in a currency different from the group currency are converted using the latest daily ECB reference rate. WordPress Cron refreshes and persistently stores ECB rates daily; the last valid set remains available when ECB is unreachable. The entered amount, source currency, conversion rate, and rate date are retained; balances use the group currency. Existing historic expenses are not revalued. Receipt uploads are stored as private database blobs, limited to 10 MB, and accepted only after MIME inspection as PDF, JPEG, PNG, or WebP. Downloads stream through a group-membership-protected REST route. Expense comments are limited to 4,000 UTF-8 bytes. Deleting a WordPress account replaces its identity in shared SplitPro history with a non-login participant named “Deleted member,” and removes the account from comments while preserving comment text. Default splits support equal member selection, percentages, and weighted shares. Plugin deactivation or removal preserves the database; an uninstall handler does not delete user data. REST routes expose:

- `GET|POST /wp-json/splitpro/v1/groups`
- `POST /wp-json/splitpro/v1/import/splitwise` (WordPress administrators only; JSON upload, optional Subscriber creation)
- `POST /wp-json/splitpro/v1/import/splitwise/preview` (WordPress administrators only; previews people and WordPress account matches)
- `GET /wp-json/splitpro/v1/exchange-rates` (latest ECB rates)
- `GET /wp-json/splitpro/v1/me/group-balances` (signed-in member’s balances by group and currency)
- `PATCH|DELETE /wp-json/splitpro/v1/groups/{id}` (edit or archive; archived groups are read-only)
- `POST /wp-json/splitpro/v1/groups/{id}/restore`
- `PUT|DELETE /wp-json/splitpro/v1/groups/{id}/default-split`
- `POST /wp-json/splitpro/v1/groups/{id}/members` (group creator or WordPress administrator)
- `DELETE /wp-json/splitpro/v1/groups/{id}/members/{user_id}` and `POST /wp-json/splitpro/v1/groups/{id}/leave` (open balances must be settled first; creator archives instead)
- `GET|POST /wp-json/splitpro/v1/groups/{id}/expenses`
- `GET /wp-json/splitpro/v1/groups/{id}/attachments`
- `GET /wp-json/splitpro/v1/groups/{id}/comments`
- `POST /wp-json/splitpro/v1/groups/{id}/expenses/{uuid}/comments`
- `POST /wp-json/splitpro/v1/groups/{id}/expenses/{uuid}/attachments`
- `GET /wp-json/splitpro/v1/attachments/{id}/download`
- `GET /wp-json/splitpro/v1/export` (groups, expenses, shares, comments, attachment metadata and protected download links for the signed-in user)
- `GET /wp-json/splitpro/v1/groups/{id}/members`
- `PUT|DELETE /wp-json/splitpro/v1/groups/{id}/expenses/{uuid}` (expense participant or creator)
- `POST /wp-json/splitpro/v1/groups/{id}/expenses/{uuid}/move` (expense writer; every participant must belong to the active destination group)
- `GET /wp-json/splitpro/v1/groups/{id}/balances`

They use WordPress cookie authentication plus REST nonces, check group membership, and write expense plus participant rows in one transaction. Group-row locks serialize expense writes, membership changes, archive/update operations, and group reassignment. Expense splits must total zero and every group expense participant must be in the group. Settlement expenses use `split_type: "SETTLEMENT"`; deleting an expense is a soft delete and removes its balance effect.

Build the static UI bundle and run its MariaDB-backed Apple-container mobile E2E test:

```sh
pnpm build:wordpress
WP_TEST_MEMBER_EMAIL='member@example.test' WP_TEST_PASSWORD='test-password' pnpm test:wordpress-e2e
```

The E2E test checks WordPress sign-in, group creation, adding an existing WP account, creating and settling a payment, and both 390×844 and 360×800 viewports for horizontal overflow.

For a clean local WordPress container, the test-only account helper creates and removes temporary admin/member accounts:

```sh
container exec splitpro-wp-maria-phase1 php /var/www/html/wp-content/plugins/splitpro/tests/e2e-accounts.php create
container exec splitpro-wp-maria-phase1 php /var/www/html/wp-content/plugins/splitpro/tests/e2e-accounts.php remove
```

Run the WordPress group, expense reassignment, and membership guard test inside the MariaDB-connected WordPress container after plugin activation:

```sh
container exec splitpro-wp-maria-phase1 php /var/www/html/wp-content/plugins/splitpro/tests/account-privacy.php
container exec splitpro-wp-maria-phase1 php /var/www/html/wp-content/plugins/splitpro/tests/plugin-lifecycle.php
container exec splitpro-wp-maria-phase1 php /var/www/html/wp-content/plugins/splitpro/tests/fx-scheduler.php
container exec splitpro-wp-maria-phase1 php /var/www/html/wp-content/plugins/splitpro/tests/rest-api-groups.php
container exec splitpro-wp-maria-phase1 php /var/www/html/wp-content/plugins/splitpro/tests/rest-api-write-stress.php
```

The separate write stress test starts six PHP workers together and sends 120 concurrent expense writes through the authenticated WordPress REST route. It checks that all expense and participant rows commit and reports REST failures or database deadlocks.

Recurring expenses support daily, weekly, monthly, and yearly schedules. WordPress Cron checks due dates every fifteen minutes, creates catch-up occurrences with a unique recurrence key, and clamps month-end dates (for example, January 31 to February 28). The expense form can create a recurring payment and displays its next schedule. The same REST lifecycle test checks catch-up and repeated cron runs.

ECB rates are refreshed daily through WordPress Cron and stored as a persistent last-known-good rate set plus a six-hour transient cache. Invalid responses and network outages do not overwrite the previous valid rates. WordPress Cron runs when the site receives requests; for reliable timing on a quiet production site, configure the hosting provider’s cron to request `wp-cron.php` every five minutes and set `DISABLE_WP_CRON` to `true`.

On iPhone or iPad, open SplitPro in Safari, tap Share, then choose “Add to Home Screen”. The manifest and touch icon are served at the WordPress site’s own path, including installations in subdirectories. iOS does not require a service worker for Home Screen installation; SplitPro remains online-first and uses the WordPress login cookie and REST nonce.

The initial Splitwise importer stores expenses, repayment-derived balances, group membership, and recurrence rules. Import execution is restricted to WordPress administrators (`manage_options`). The import preview lists people only from selected groups and compares each member's source balance with the balance calculated from group expenses. Repayment-only IDs in selected groups are imported as historical participants without adding them to the group's current membership. They can be manually mapped to an existing member of that group when they represent the same person; the preview recalculates balances immediately. Invalid expenses and any balance mismatch are shown in the preview; a mismatch or unknown source balance blocks import until an administrator explicitly accepts it. Participants with valid email addresses can be created as WordPress `subscriber` accounts using a random password; no welcome or reset email is sent by the importer. People without a valid email remain non-login participants. If a WordPress account is deleted later, SplitPro anonymizes its group, expense, participant, and default-split references and replaces comment attribution while preserving shared history. To run the local import test with the private backup, copy it into the ignored test fixture path and use the explicit account-creation flag:

```sh
cp docs/splitwise_backup.json wordpress-port/splitpro/tests/splitwise_backup.original.json
container exec splitpro-wp-maria-phase1 php /var/www/html/wp-content/plugins/splitpro/tests/rest-api-splitwise-import.php --create-wp-users
```

The import is idempotent by Splitwise source ID. The test container currently has all 2,000 source expenses represented as 2,015 rows, eight source groups, five archived placeholders for groups absent from the backup, nine WordPress Subscriber accounts, and 45 non-login participants. Comments and receipt files are not included in the backup; the current import preserves the net debt rows and recurrence schedules available in the file.

For a local Splitwise export placed at `docs/splitwise_backup.json`, generate the ignored test copy and run its privacy and initial-import dry-run checks:

```sh
python3 wordpress-port/tests/anonymize-splitwise.py
python3 wordpress-port/tests/test-anonymize-splitwise.py
python3 wordpress-port/tests/splitwise-import-dry-run.py
```

Both backup JSON files are ignored by Git. The dry run does not write to WordPress; it inventories the records and reports missing groups, personal expenses, receipts, and recurrence data for the importer design.
