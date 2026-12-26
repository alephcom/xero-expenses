# Expense Review for Xero

A [Laravel](https://laravel.com/) app that connects to [Xero](https://www.xero.com/) so your team can link organisations (tenants), sync bank spend and accounts-payable lines, and review expenses in the browser—with **Sign in with Xero** and organisation-scoped roles.

**Stack:** Laravel 13, PHP 8.3, [Laravel Breeze](https://laravel.com/docs/starter-kits#laravel-breeze) (Livewire + Volt), Tailwind CSS, Vite.

## Features

- **Sign in with Xero** (OpenID Connect)—no local passwords for normal users.
- **Connect Xero** (OAuth 2) to store API tokens per organisation; tokens are encrypted at rest.
- **Organisations & roles:** admins connect tenants and invite reviewers by email; members only see orgs they belong to.
- **Expense review UI:** one row per purchase with its lines and receipt status; filter, sort, and update line-level review state synced from Xero.
- **Account coding:** choose an expense account per line, with suggestions from the supplier's history. Saved in the app only; reconciled items are left alone.
- **Receipts:** upload or email them, have them read, and attach them to the matching purchase in Xero.
- **AI assistants** can search and review expenses through an optional [MCP server](#ai-assistants-mcp).
- **Background sync** via the database queue (`SyncXeroOrganisationJob`), with authorization re-checked when the job runs.

## Requirements

- PHP 8.3+ with the `intl` extension
- [Composer](https://getcomposer.org/)
- Node.js and npm (for frontend assets)
- A [Xero developer app](https://developer.xero.com/) with **Sign in with Xero** enabled and a registered redirect URI

## Quick start

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
# Create database/database.sqlite if using SQLite, then:
php artisan migrate
npm run build
```

For a scripted first-time setup (deps, `.env`, key, migrate, build): `composer run setup`.

## Configuration

### Database

Set `DB_*` in `.env`. SQLite is the default; create `database/database.sqlite` if it does not exist.

### Xero

In the Xero developer portal, register **one** redirect URL used for both OpenID sign-in and accounting OAuth. It must match `.env` exactly (scheme, host, path):

- **`${APP_URL}/xero/callback`** — same value as `XERO_REDIRECT_URI` (see `.env.example`).

| Variable | Purpose |
|----------|---------|
| `XERO_CLIENT_ID` / `XERO_CLIENT_SECRET` | Shared by SSO and Connect Xero |
| `XERO_REDIRECT_URI` | Callback for both flows |
| `XERO_ALLOW_OPEN_SIGNUP` | Default `false`: blocks self-serve sign-up unless the DB has no users yet or the user has a valid invitation. Set `true` only if you want a public, self-serve app. A global admin can change this under **Admin → Access**, which then takes priority. |
| `XERO_SSO_SCOPES` | OpenID (default `openid profile email`) |
| `XERO_SCOPES` | Accounting API scopes. Default `offline_access accounting.invoices accounting.banktransactions accounting.attachments accounting.contacts accounting.settings`. After changing it, an admin must **reconnect Xero** for each organisation; existing connections do not gain new scopes by themselves. `accounting.attachments` is for attaching receipts. |

### Mail

Invitations are sent from the dashboard. Configure `MAIL_*` in `.env`. For local dev, `MAIL_MAILER=log` writes messages to the log.

### Global admin

Sign in once, then run `php artisan users:admin you@example.com` (`--revoke` to remove). An **Admin** link appears in the navigation:

- **Overview:** customer (Xero organisation) and user counts.
- **Organisations** and **Users:** search, suspend and restore. Suspending blocks access and background work; nothing is deleted.
- **Access:** open sign-up, invitations (including new customers) and access requests.
- **Health:** failed syncs, emails, documents and queue jobs, with retry.
- **Activity:** what admins have done.

Admins see statuses and errors, not customers' expense data.

### Error tracking

Set `SENTRY_LARAVEL_DSN` to send errors to Sentry. Request bodies, log lines, SQL values and outgoing request details are left out. `SENTRY_DASHBOARD_URL` adds a link on the health page.

## Running locally

| Command | Use |
|---------|-----|
| `composer run dev` | HTTP server, queue worker, log tail, and Vite (recommended) |
| `php artisan serve` | App only |
| `npm run dev` | Vite watch mode |

Use `QUEUE_CONNECTION=database` (default in `.env.example`) so sync jobs can run; `composer run dev` includes `queue:listen`.

## Using the app

1. Open `/` or go to **`/login`** and **Sign in with Xero**.
2. On the **Dashboard**, organisation **admins** use **Connect Xero** to authorize tenants. **Reviewers** see orgs they belong to; the Connect button appears when they admin at least one org or have no orgs yet.
3. **Admins** use **Team and invitations** on the dashboard (per organisation): send invites by email, **view** pending, expired, and accepted invitations, **resend** or **revoke** pending/expired invites, and **manage members** (promote to admin, demote to reviewer, or remove from the organisation). The org must always keep at least one admin. Removing a member also stops **Sign in with Xero** from re-adding them automatically; sending them a new invitation lifts that.
4. Invitees use the email link and sign in with Xero using the **invited email** (already signed-in users can accept from the link directly).
5. Open **Review expenses** for an organisation (`/orgs/{public_id}/expenses`). Route keys use an opaque **`public_id`** (ULID), not the internal numeric id.
6. The **Expenses** tab lists purchases. **Receipt** shows Missing, Not needed (marked in the panel, for the purchase or its supplier), Match found, Attached, or File in Xero (a file added some other way, which cannot be previewed here). Click a purchase to open it beside the list: check the receipt and attach it, add one if it is missing, and review its lines.
7. The **Unmatched receipts** tab lists what is not attached yet, with a search to match one by hand. A receipt can also match a transaction that has no expense-account line; it is attached from this tab and does not appear under Expenses (choose **Attached** to find it again).
8. Xero users in a connected organisation get **reviewer** access automatically after signing in with Xero (a background job), and lose it once Xero no longer lists them. Someone an admin **removes** is not re-added this way; send them a new invitation to bring them back.

## Syncing data

- Sync is triggered from the app (e.g. after connection / review flows) and runs via queued jobs where configured.
- **`SyncXeroOrganisationJob`** always includes an **initiating user id**; `handle()` verifies that user is still a **member** of the organisation before calling Xero.
- **CLI:** `php artisan xero:sync {public_id-or-slug}` — pass **`--acting-user={id}`** with a user who belongs to that org. Optional: `--from=YYYY-MM-DD`, `--to=YYYY-MM-DD`, `--queue` to dispatch instead of running inline.

## Receiving receipts by email

Members can forward receipts to an address for their organisation. A Cloudflare Email Worker passes each message to the app. Setup steps are in [`cloudflare/inbound-email/README.md`](cloudflare/inbound-email/README.md).

- Attachments become documents. A receipt written in the message itself is saved as a PDF. Links are never followed.
- A message is read automatically when its From address is a member's sign-in email or an allowed sender and passes DMARC, or when an allowed envelope sender passes SPF. Everything else is **held** until an admin accepts it.
- Admins create or replace the address, manage allowed senders and handle held messages from **Unmatched receipts → Email settings**.
- At most `INBOUND_EMAIL_DAILY_LIMIT` (default 50) emailed documents are accepted per organisation per day; the rest are held.
- Needs a worker on the `documents` queue, and the scheduler to mark abandoned messages as failed.
- Stored messages are in `storage/app/private/documents/inbound`. Discarding a message deletes its file, and mail for unknown addresses is listed without being saved. Nothing else deletes them.

## AI assistants (MCP)

Members can review expenses from Claude, through an MCP server at `/mcp`. It is off by default.

> **Only use this with a Claude Team plan that is set not to train on your data.** Xero's [developer terms](https://developer.xero.com/xero-developer-platform-terms-conditions) do not allow API data to be used to train AI models. The app cannot check which plan someone connects with, so make sure every member who connects uses the Team plan.

### Set up

1. Run `php artisan migrate`.
2. With Docker, skip this step. Otherwise create signing keys with `php artisan passport:keys`, or set `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY`. Every web server needs the same keys, and they must survive deploys: replacing them disconnects every assistant.
3. Set `MCP_ENABLED=true`. If you cache config or routes, rebuild those caches.
4. On the dashboard, an organisation admin picks an access level under **AI assistants**. Each organisation starts at Off.
5. In Claude, signed in to the Team plan, add a custom connector with the address `https://your-domain/mcp`, then sign in with Xero and approve. For Claude Code: `claude mcp add --transport http expenses https://your-domain/mcp`.

Claude's web and desktop apps connect from Anthropic's servers, so the app must be reachable from the internet over HTTPS.

### Access levels

| Level | Allows |
| --- | --- |
| Off | Only the organisation's name and id, and the member's role in it |
| Read only | Search lines and contacts, totals, sync status, missing and unmatched receipts, and the address to forward receipts to |
| Read and mark as reviewed | Also marks lines reviewed or not reviewed, and corrects what was read from receipts, in this app only |
| Full | Also flags lines for invoicing, changes notes, attaches receipts and starts syncs, which reach Xero |

- **Missing receipts:** ask Claude to find missing receipts, or use the `find_receipts` prompt. With an email connector such as Gmail also connected, it looks for them in your mailbox and forwards the ones you agree to, to the organisation's receipt address ([setup](#receiving-receipts-by-email)). Forward from the address you sign in with. With Full access it can then attach them to their purchases; otherwise you do that in the app.
- Assistants act as the signed-in user. Membership, role and access level are checked on every call.
- Flagging for invoicing, changing notes and attaching receipts return a preview first, and need a second call to apply it. The assistant is told to ask the user in between, but the app cannot check that it did.
- Changes are listed on the dashboard and stored in `mcp_audit_entries`.
- Users can disconnect an assistant from their profile.
- Only assistants that return users to an address in `MCP_REDIRECT_DOMAINS` can connect. The default covers Claude and programs on the user's own computer.
- The scheduler (`php artisan schedule:run`) removes expired tokens daily.

Expense data that an assistant reads is sent to the company that runs it. Read Xero's terms in full before you turn this on in production.

## Docker with a Cloudflare Tunnel

`compose.yaml` runs the app, a queue worker, the scheduler, MySQL 8.4 and `cloudflared`. No ports are published on the host, so it works as a project in [Arcane](https://getarcane.app/) or with plain Docker Compose.

1. **Image:** GitHub Actions publishes `ghcr.io/alephcom/xero-expenses` on each push to `main` and each `v*` tag (amd64 only). A new package is private: add GitHub registry credentials where you deploy, or make the package public.
2. **Tunnel:** in Cloudflare Zero Trust, create a tunnel, add a public hostname pointing to `http://web:80`, and copy the token.
3. **Xero:** register `https://your-hostname/xero/callback` as the redirect URI.
4. **Deploy:** create a project from `compose.yaml`, with the variables in [`.env.docker.example`](.env.docker.example) as its `.env`. Migrations run when `web` starts.
5. Sign in with the `XERO_BOOTSTRAP_EMAIL` account. For global admin: `docker compose exec --user www-data web php artisan users:admin you@example.com`.

- **Update:** `docker compose pull && docker compose stop worker scheduler && docker compose up -d`. Stopping the worker first lets its current job finish while the database is still up, which can take a few minutes during a Xero sync. In Arcane, stop `worker` and `scheduler` before redeploying.
- **Backups:** the database (`db-data` volume), uploaded documents (`app-storage` volume) and `APP_KEY`, together. For example: `docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysqldump --no-tablespaces -u "$MYSQL_USER" "$MYSQL_DATABASE"' > backup.sql`
- **Other settings:** anything in `.env.example` can be added to `.env`.
- **MCP:** set `MCP_ENABLED=true`. The signing keys are created when `web` next starts and kept in the `app-storage` volume. To use your own, set `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY`; replacing keys disconnects every assistant. Cloudflare Access or bot challenges on the hostname can block Claude.
- **Build it yourself:** `docker build -t xero-expenses .`, then set `APP_IMAGE=xero-expenses`.

## Production notes

- Set **`APP_DEBUG=false`**, **`APP_URL`** to your real HTTPS origin, and **`SESSION_SECURE_COOKIE=true`** behind TLS.
- If the app sits behind a reverse proxy or load balancer, configure **trusted proxies** so Laravel generates correct HTTPS URLs and secure cookies.
- Keep open sign-up off (**`XERO_ALLOW_OPEN_SIGNUP=false`**, or **Admin → Access**) unless you intentionally allow anyone to create an account via Xero.
- Use a **shared cache store that supports locks** (e.g. `CACHE_STORE=database` or Redis) for every web server and queue worker. Xero token refreshes and the one-Xero-job-per-organisation lock depend on it.
- Keep the queue's **`retry_after`** above the sync job timeout (900s). The default is 960s; lowering it lets a long sync be picked up by a second worker.
- The default database queue saves a change and its Xero job together. With Redis, SQS or Beanstalkd the job is sent just after the change is saved, so a crash or queue outage at that moment can leave a change that never reaches Xero. Saving it again sends it.
- Run **`php artisan queue:restart`** after each deploy so workers load the new code. If a release has migrations, stop the workers before running `php artisan migrate` and start them afterwards.
- **Document uploads:** set PHP **`upload_max_filesize=30M`** and **`post_max_size=60M`** (files chosen together are sent in one request), and raise the web server's body limit to match (Apache `LimitRequestBody`, nginx `client_max_body_size`). The PHP `fileinfo` extension is required.
- Uploaded documents are stored in **`storage/app/private/documents`**. Back it up together with the database and `.env`.
- **Reading documents:** set **`ANTHROPIC_API_KEY`** to have Claude read each upload (documents are then sent to Anthropic). Without it they are stored only.
- Run a queue worker for the **`documents`** queue, for example `php artisan queue:work --queue=default,documents`, or a second worker for `documents` alone so a long Xero sync does not delay reading.
- HEIC photos need `heif-convert` (Ubuntu: `apt install libheif-examples libheif-plugin-libde265`).
- To measure accuracy on sample receipts without storing them: `php artisan documents:evaluate path/to/samples --model=claude-opus-5-6 --model=claude-haiku-5-5`. Put the right answers for `receipt.jpg` in `receipt.expected.json`, e.g. `{"supplier_name": "Corner Hardware", "document_date": "2026-03-01", "gst": "5.00", "total": "112.00"}`.
- **Attaching to Xero:** ask an assistant with Full access, or open a purchase or a receipt and click **Attach**. This marks the document ready (values must be complete and warnings confirmed) and sends it. Only transactions from your last syncs are searched. A file attached to Xero cannot be removed from this app. Attaching runs on the `default` queue.
- Run **`php artisan migrate`** after deploying to create the document tables.

## Optional: seeded test user

Set `SEED_TEST_USER=true` in `.env`, then `php artisan db:seed`. This creates `test@example.com` (password `password`) for **local/testing** only. Normal browser sign-in still uses Xero unless you authenticate in tests with `actingAs`.

## Tests

```bash
composer run test
```

## Health check

Laravel exposes **`GET /up`** for load balancers and uptime monitors.

## License

This project is open source under the [MIT license](LICENSE). [Laravel](https://laravel.com/) is [MIT licensed](https://opensource.org/licenses/MIT) as well.
