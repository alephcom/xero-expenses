# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- **Clearer invitation sign-in errors:** If an invitee signs in with a Xero account that has a different email, the message now names both addresses instead of only saying sign-ups are disabled.

### Added

- **Account picker with suggestions:** Choose an expense account for a line, with a suggestion from how that supplier's other purchases are coded. Choices are saved in the app only and are not sent to Xero. Reconciled spend and bills with payments are locked. Run `php artisan migrate` when deploying, then sync.
- **Receipts not needed:** Mark a purchase, or everything from a supplier (such as Stripe), as needing no receipt. These show as **Not needed**, have their own receipt filter, and are left out of the missing receipts list and `find_missing_receipts`. Run `php artisan migrate` when deploying.
- **Admin area** (`/admin`, global admins): customer and user counts, suspend and restore, open sign-up switch, invitations for new customers, access requests (moved from the dashboard), a health page with retries, and an activity log. Run `php artisan migrate` when deploying.
- **Assistants can find and attach missing receipts:** New `find_missing_receipts`, `list_unmatched_receipts`, `update_receipt` and `attach_receipt` tools and a `find_receipts` prompt. With an email connector, Claude can look for the receipts in your mailbox and forward them to the organisation's receipt address. Attaching needs Full access and a confirmed preview.
- **Docker creates the assistants' signing keys:** With `MCP_ENABLED=true` and no `PASSPORT_*` keys set, `web` makes them on first start and keeps them in the `app-storage` volume.
- **Error tracking:** set `SENTRY_LARAVEL_DSN` to send errors to Sentry.

### Changed

- **Public home page:** Now summarises receipt matching and the Claude connection.
- **Expenses and receipts are one workspace:** The expense list has one row per purchase with its lines underneath and a Receipt column. Opening a purchase shows its receipt and line settings beside the list. The Documents page is now the **Unmatched receipts** tab. **Attach** replaces the separate "Mark as ready" then "Attach" steps. You can add a receipt from a purchase, search for a purchase to match by hand, and reject a suggestion with **Not this one**. Run `php artisan migrate` when deploying.

### Security

- **Dependency updates:** Upgraded Composer and npm packages with known advisories, including Laravel 13.49, Livewire 3.8, Guzzle 7.19, league/commonmark, Symfony 7.4, Vite and axios 1.22, without new major versions of direct dependencies.

### Added

- **Receipts by email:** Each organisation can have a private forwarding address. Attachments, or a receipt written in the message, become documents. Mail from unknown or unverified senders is held for an admin. Needs the Cloudflare Email Worker in `cloudflare/inbound-email`, `INBOUND_EMAIL_DOMAIN`, `INBOUND_EMAIL_SECRET` and a database migration.

- **Attach receipts to Xero:** A reviewed document is matched against synced spend money and bills, and attached to the one you choose. Nothing is sent without your click. The QST number is now only checked when QST was charged.

- **Docker image includes PHP `intl`:** Without it, the Documents page failed with a 500 error once a file was uploaded, and so did pages showing expense totals in a currency. It is now a stated requirement, so a setup without it fails at install.

- **Sync is safer with the new matching data:** A failure fetching tax rates or saving transaction totals no longer stops the expense review refreshing (the Documents page says so). `xero:sync` now takes the same lock as queued syncs, `xero:transactions` rejects unclear dates, and a reference of `0` is kept.

- **Xero data for matching receipts:** Each sync now keeps every spend money transaction and bill (with totals) and the organisation's tax rates. `php artisan xero:transactions <organisation>` summarises them. The expense review page is unchanged.
- **New Xero permissions:** The default scopes are now the granular `accounting.invoices` and `accounting.banktransactions`, plus `accounting.attachments`. Update `XERO_SCOPES` in `.env` if you set it, then reconnect Xero.

- **Review and correct documents:** Edit what was read (or type it in) beside the original. Warnings update as you edit, likely duplicates are linked, and **Mark as ready** requires warnings to be confirmed. Edits are logged, a later re-read never overwrites them, and nothing is sent to Xero.

- **Docker setup:** A `Dockerfile`, `compose.yaml` (app, worker, scheduler, MySQL and a Cloudflare Tunnel), an image published by GitHub Actions, and a `TRUSTED_PROXIES` setting for running behind a reverse proxy.

- **Receipts and invoices are read automatically:** With `ANTHROPIC_API_KEY` set, Claude reads each upload (supplier, number, date, currency, GST/HST/PST/QST, total and lines), the app checks the arithmetic and tax details, and the results show beside the document. Failed reads can be retried. HEIC photos are converted for reading and preview. `php artisan documents:evaluate` scores sample receipts. Needs a worker on the `documents` queue.

- **Receipt and invoice upload:** Each organisation has a Documents page for uploading PDFs and images (up to 25 MB each), stored privately and viewable only by members. The same file is stored once per organisation. Reading the contents and sending to Xero are not built yet.

- **AI assistant access (MCP):** With `MCP_ENABLED=true`, members can connect Claude or another assistant to `/mcp` and sign in with OAuth. Tools cover searching lines and contacts, sync status, marking lines reviewed, invoicing flags, notes and starting a sync, plus an interactive review table and two ready-made prompts. Organisation admins choose the access level on the dashboard (Off by default) and see recent assistant changes there. Invoicing and note changes need a preview and a confirmation. Users can disconnect assistants from their profile. Only for use with a Claude Team plan that is set not to train on your data.

- **Approve account requests from the dashboard:** Global admins (`users.is_admin`, set with `php artisan users:admin {email}`, `--revoke` to remove) see pending requests in an Account requests card. Approve picks any organisation and a role, and sends the normal invitation email; Decline closes the request. Who handled each request and the decision are recorded.

- **Request an account:** A public `/request-access` form (name, email, optional company and message, with Turnstile and throttling) stores each request in `account_requests` and emails it to `APP_CONTACT_EMAIL`. Repeat requests from the same address while one is pending are ignored. It is linked from the home page and sign-in page. 

- **Dashboard team management for org admins:** On the dashboard, admins can list invitations (pending, expired, accepted), resend or revoke outstanding invites, and list members with role changes or removal, while keeping at least one admin per organisation.

- **Invoice checkbox when allocated in Xero:** Lines whose billable link already has a target transaction show the Invoice? checkbox as checked and disabled (reconcile still stores `needs_invoicing` false for “not pending”).

- **SPEND sync excludes deleted bank transactions:** Bank transaction requests use `Status=="AUTHORISED"` so Xero `DELETED` spend rows are not imported or shown in review.

- **ACCPAY sync excludes deleted and voided bills:** Invoice list queries restrict to `DRAFT`, `SUBMITTED`, `AUTHORISED`, and `PAID`; `DELETED` and `VOIDED` are omitted (with an extra skip if the API ever returns them).

- **Lock billable edits when invoiced in Xero:** Linked transactions that include a `TargetTransactionID` (allocated to a sales invoice) are stored locally; reconcile sets `needs_invoicing` false, the review UI disables invoice and invoice-to controls, and write-back skips creating, updating, or deleting those links (API payloads with a target are never mutated).

- **Xero billable expense write-back:** When you mark a line for invoicing, choose an invoice-to contact, or save notes, the app queues a job that updates Xero. Billable expenses use the Linked Transactions API (SPEND and ACCPAY lines). Notes are appended via History on the parent bank transaction or bill, prefixed so multi-line parents stay distinguishable. Linked transaction sync now stores every link from Xero (including drafts without a contact) plus each link’s Xero id. Line reviews record the last pushed note text for deduplication and any push error for display in the expanded row.
- **Invoice flag from Xero:** After linked transactions are synced, any expense line with a billable link that includes a customer in Xero gets `needs_invoicing` and `selected_contact_id` updated to match. Existing notes and reviewed state on a line review are left unchanged when reconciling.

### Fixed

- **Reviewer access sync off the login request, without races:** The Xero SSO reviewer access check runs as a queued job after sign-in (600s timeout) instead of inside the login request. Admin removal, invitation acceptance and the sync share a per-user, per-organisation lock, removal writes its exclusion before detaching, and the sync re-reads membership and exclusions right before attaching or revoking, so a removal or invitation made during the Xero call wins.
- **Invitation links for signed-in users:** `invite/{token}` is no longer limited to guests, so signed-in users reach the Accept invitation button.
- **Double-click on Refresh from Xero:** A short per-organisation lock around the in-progress check stops a double-click queueing two syncs.
- **Xero rate limits and overlapping jobs:** 429 responses are retried after a `Retry-After` of 60s or less. Sync and write-back jobs share one per-organisation lock (write-back previously only excluded other write-backs), write-back has a 120s timeout, and the Redis and Beanstalkd `retry_after` defaults now match the database queue's 960s.
- **Invoice? flag after a link is removed in Xero:** Line reviews record the Xero link they last saw (`xero_billable_link_id`); when that link disappears, `needs_invoicing` is cleared. Unpushed Invoice? choices are left alone.
- **Xero sign-in edge cases:** An invitation link only lets the invited email create an account, and an email change in Xero that collides with another account is refused with a clear message instead of failing with a server error (the stored email is always the one Xero last verified).
- **Organisation scope leaking between queued jobs:** The queue resets `OrganisationContext` before and after every job, and `SyncXeroOrganisationJob` clears it when done. `Organisation::xeroConnection()` is unscoped, so a write-back for one organisation no longer fails with "No Xero connection" after a sync of another on the same worker, and token refreshes during a sync now reach batch peer connections.
- **Non-admins could re-batch an existing organisation:** Connecting Xero as a non-admin no longer updates an already-linked organisation's `oauth_batch_id` or name (previously done before the admin check, which let the non-admin's refreshed tokens overwrite the admin's connection).
- **Concurrent Xero token refreshes:** Refreshes take a cache lock per OAuth batch and re-read the stored token, so two workers no longer spend the same single-use refresh token and break the connection.
- **Failed syncs deleting local data:** Expense lines and linked transactions are fetched from Xero before local rows are replaced, and accounts, contacts, expense lines, and linked transactions are swapped inside a database transaction. A Xero error mid-sync now leaves the previous data (and invoiced-line locks) intact.
- **Xero SSO reviewer access is now kept in step with Xero:** Memberships record how they were created. Reviewer access granted automatically at sign-in is removed on a later sign-in once Xero no longer lists the user with an allowed role (never on a failed Xero request). Members added by invitation, Connect Xero, or an admin role change are not touched. When an admin removes a member, sign-in no longer re-adds them; accepting a new invitation lifts that. Existing memberships are treated as manual.
- **Currency fallback:** Sync stores each organisation's Xero base currency and uses it for transactions without a currency code, instead of USD.
- **Contact picker payload:** Archived Xero contacts are kept for display but hidden from the Invoice to picker, and the contact list is fetched once when the page loads instead of being embedded in every render (including the two-second sync polling).
- **`reviewed_at` preserved:** Reconciling billable links from Xero no longer overwrites when a person last edited a line, and rows created by sync leave it empty.
- **`composer.lock`** content hash refreshed to match `composer.json`.
- **Write-back API usage:** After a push, only the affected transaction's billable links are re-fetched instead of every link in the organisation. Pushes for the same organisation no longer run concurrently (prevents duplicate links).
- **Stuck syncs:** Queued or running sync runs untouched for 20 minutes are marked failed so **Refresh from Xero** is not blocked forever after a worker crash. The sync job sets a 900s timeout and the database queue's default `retry_after` is raised to 960s to match.
- **Sync date range validation:** **Refresh from Xero** rejects invalid ranges and ranges over 366 days.
- **Xero callback errors:** Cancelling on Xero's consent screen, or a failed token exchange when connecting, now returns a friendly message instead of a validation bounce or server error.

### Changed

- **Dashboard invitations UI:** The separate invite-only Livewire block is replaced by **Team and invitations** (`ManageOrganisationTeam`), which keeps sending invites and adds invitation and member management for admins.

- **Invoice? for open billable links:** If a line is linked to a customer in Xero but not yet on a sales invoice, the Invoice? checkbox remains enabled. Unchecking clears `needs_invoicing` and write-back deletes the Xero linked transaction (removing the customer link).

## [0.1.0] - 2026-04-06

First released version: Laravel application to connect Xero tenants, sync expense-related data, review lines in the browser, invite organisation members, and sign in with Xero SSO where configured.

### Fixed

- **Organisation URLs on the dashboard:** Avoid `UrlGenerationException` (missing `organisation` route parameter) when `organisations.public_id` is null or empty. A ULID is assigned on save, existing rows are repaired when the route key is read, and migration `2026_04_07_000000_backfill_missing_organisation_public_ids` backfills any remaining null or blank values.

[Unreleased]: https://github.com/alephcom/xero-expenses/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/alephcom/xero-expenses/releases/tag/v0.1.0
