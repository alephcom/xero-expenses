# Inbound email Worker

Cloudflare Email Routing → this Worker → R2 and Queues → `POST /webhooks/inbound-email` on the app.

A message stays in R2 under `pending/` until the app accepts it, so mail is kept while the app is down.

## Before you start

- The intake domain's DNS is on Cloudflare.
- Check what mail the domain already receives. The steps below use a subdomain (`in.`), which leaves it alone.
- A Workers Paid plan.

## 1. App

In the app's `.env`:

```
INBOUND_EMAIL_DOMAIN=in.expensesforxero.com
INBOUND_EMAIL_SECRET=   # openssl rand -hex 32
```

Then:

- Run `php artisan migrate` (the Docker `web` container does this on start).
- Rebuild the config and route caches if you use them, and restart the queue workers.
- Let the web server accept request bodies of at least 26 MB.
- Make sure no firewall, Cloudflare Access rule or bot challenge blocks `/webhooks/inbound-email`.

## 2. Worker

Set `INTAKE_DOMAIN` and `APP_WEBHOOK_URL` in `wrangler.jsonc`, then from this folder:

```
npx wrangler login
npx wrangler r2 bucket create xero-expenses-mail
npx wrangler queues create xero-expenses-mail
npx wrangler deploy
npx wrangler secret put INBOUND_EMAIL_SECRET   # the same value as the app
```

Add an R2 lifecycle rule that deletes objects under `delivered/` after 30 days. Do not expire `pending/`.

```
npx wrangler r2 bucket lifecycle add xero-expenses-mail delivered delivered/ --expire-days 30
```

## 3. Email Routing

In the Cloudflare dashboard, open the domain's **Email Routing**:

1. Add the subdomain `in` and accept the DNS records it asks for.
2. Set the catch-all action to **Send to a Worker** and choose `xero-expenses-inbound-email`.

The catch-all covers the whole zone, including mail to the main domain if it also uses Email Routing. The Worker rejects anything that is not an intake address, so add explicit routing rules for any other addresses you need.

## 4. Test

1. In the app: **Documents → Email settings → Create address**.
2. Forward a receipt from your sign-in email. It should appear under Documents.
3. If it is held, your domain probably has no DMARC record, or the check failed. Accept it, and add DMARC to your domain.
4. Send from an unrelated address. It should be held.
5. Stop the app, send another, start it again. It should arrive (`npx wrangler tail` shows the retries).

Also check once, on a real message, that the app saw the `Authentication-Results` header Cloudflare adds (`inbound_emails.auth_results` starts with `mx.cloudflare.net`). If it does not, every message is held.

## Changing the secret

Put the old value in `INBOUND_EMAIL_PREVIOUS_SECRET` and the new one in `INBOUND_EMAIL_SECRET`, then update the Worker's secret. Remove the old one afterwards.

## Worker tests

```
npm test
```
