# Receipt and invoice capture: plan

Replaces Hubdoc and AutoEntry. Canada only. No app code has been written yet.

Docs were checked on 25 December 2026 (UTC). Items marked **(verify)** are not confirmed and have a test in a phase below.

## 1. Decisions

| Topic | Decision |
|---|---|
| Incoming email | Cloudflare Email Routing, Email Worker, R2 and Queues (Workers Paid) |
| Extraction | Claude API, reading the PDF or image directly. No AWS Textract |
| Storage | Local disk through Laravel's filesystem |
| Hosting | Existing Virtualmin server on Ubuntu with MySQL. Docker not needed |
| Intake domain | `expensesforxero.com` |
| Volume | About 50 documents a month, 1 organisation |
| Xero API plan | Free tier |
| Country | Canada (GST, HST, PST/RST, QST) |
| Xero writes | Only after a person approves each one |

Why not Textract: it adds a vendor, a cost per page and a second point of failure, and passing its text to Claude would carry its misreads forward. Revisit only if testing shows Claude misreading real receipts.

### Confirmed defaults

- Unmatched documents wait and are re-checked after each sync. You choose when to create a draft bill.
- Admins and reviewers can upload, edit and approve. Only admins manage inbound addresses, allowed senders and deletion.
- Credit notes, statements and files holding several receipts are flagged for manual handling.
- Email from unknown senders is held for review.
- Start with Claude Opus 5.6 and test cheaper models.
- No auto-forwarding of supplier emails for now.
- No Hubdoc or AutoEntry history or supplier rules in version 1.
- One document goes to one Xero transaction. A transaction can have several documents.

## 2. What the current code means for this feature

| Finding | Consequence |
|---|---|
| `XeroApiClient` only sends JSON | Add a raw-body upload method and optional extra headers (idempotency key) |
| Sync keeps only expense-account lines, with no totals | Add a transaction-level mirror |
| Sync deletes and reinserts lines, contacts and accounts | Link documents to Xero IDs, never local row IDs |
| `BelongsToOrganisation` returns nothing in web requests without context | Route model binding runs before `org.member`, so resolve documents by `public_id` plus `organisation_id` by hand |
| Jobs and console queries are unscoped | Every new job and query filters by `organisation_id` itself |
| `SecurityHeaders` sends `X-Frame-Options: DENY` and `frame-ancestors 'none'` | The document preview needs a same-origin exception for that one route |
| `local` disk has `serve => true` | Use a separate private `documents` disk without it |
| No scheduled tasks exist | Add the `schedule:run` cron entry |
| A sync job can run 900s | Extraction needs its own queue and worker |
| `XERO_SCOPES` defaults to `accounting.transactions` | New granular scopes and re-authorisation (section 7) |
| `XeroAccount` has no tax type | Sync `TaxType` from Accounts |

## 3. Data model

All tables have `organisation_id` (except where noted), use `BelongsToOrganisation`, and store money as `decimal(15,4)`.

| Table | Purpose and key columns |
|---|---|
| `documents` | `public_id` (ULID), `source` (upload, email), `inbound_email_id`, `original_filename`, `mime`, `size`, `sha256`, `storage_path`, `derived_path`, `status`, `failure_stage`, `failure_message`, `uploaded_by`. Unique (`organisation_id`, `sha256`) |
| `documents` (reviewed fields) | `kind` (receipt, invoice, credit_note, statement, other), `supplier_name`, `xero_contact_id`, `supplier_tax_number`, `supplier_qst_number`, `invoice_number`, `document_date`, `due_date`, `currency_code`, `subtotal`, `gst`, `hst`, `pst`, `qst`, `tip`, `rounding`, `total`, `amounts_include_tax`, `reviewed_by`, `reviewed_at` |
| `document_lines` | `description`, `quantity`, `unit_amount`, `line_amount`, `account_code`, `tax_type`, `tax_amount` |
| `document_extractions` | One row per attempt: `model`, raw JSON, check results, token counts, estimated cost, error |
| `document_events` | Audit log: who did what, when |
| `xero_transactions` | `source_kind` (spend, bill), `xero_transaction_id` (unique per org), `date`, `total`, `total_tax`, `currency_code`, `xero_contact_id`, `reference`, `status`, `has_attachments`, `is_reconciled`, `xero_updated_at`, `removed_at` |
| `xero_tax_rates` | `tax_type`, `name`, `effective_rate`, `components` (JSON, including non-recoverable), `status`, `applies_to_expenses` |
| `xero_publications` | `document_id`, `action` (attach, create_bill), `target_kind`, `xero_transaction_id`, `xero_attachment_id`, `attachment_filename`, `payload` (approved snapshot), `idempotency_key`, `status`, `error`, `approved_by`, `approved_at`. One live publication per document |
| `inbound_addresses` | `token` (unique), `disabled_at` |
| `allowed_senders` | `email` or `domain`, `added_by` |
| `inbound_emails` | `organisation_id` nullable, `delivery_key` (unique), `message_id`, header from, envelope from, `subject`, auth results, `status`, `reason`, `raw_path` |
| `inbound_email_parts` | Every MIME part: name, type, size, hash, `outcome` (document, ignored, unsupported), `reason`, `document_id` |

Status values:

- **Document:** `received` → `extracting` → `needs_review` → `ready` → `publishing` → `published`. Also `failed` (with stage) and `archived`.
- **Email:** `received`, `processed`, `held`, `needs_attention`, `failed`, `discarded`.

Files are stored as `documents/{organisation_id}/{public_id}/original.{ext}`, plus `derived.jpg` or `derived.pdf` when converted. The original is never changed.

## 4. Flow

1. **Receive** an upload or email. Check type by content (not extension), size and hash. Store the file, then create the row, then queue the job.
2. **Prepare.** Convert HEIC to JPEG, apply EXIF rotation, downscale images to 2576px on the long edge.
3. **Extract** with Claude (`ExtractDocumentJob`, queue `documents`).
4. **Check** the numbers and look for duplicates.
5. **Review** on screen, original beside the fields.
6. **Match** against Xero.
7. **Approve**, then **publish** (`PublishDocumentJob`): attach, or create a draft bill and attach.

### Number checks (in PHP, not by the model)

- Sum of lines = subtotal.
- Subtotal + GST + HST + PST + QST + tip + rounding = total (tolerance 0.02; cash rounding up to 0.05).
- Each tax is plausible for a known rate. GST and HST do not both appear.
- Date is not in the future or over a year old. Currency is present.
- GST/HST number looks like `123456789 RT 0001`; a QST number like `1234567890 TQ 0001`.
- Quebec and Manitoba labels are understood: TPS = GST, TVQ = QST, TVH = HST, RST = retail sales tax.
- Missing GST/HST number is flagged on purchases of $100 or more (needed for input tax credits, **confirm the thresholds with your accountant**).

Failed checks show as warnings. They must be fixed or explicitly accepted before publishing. A draft bill's lines must add up to its total.

### Duplicates

| Check | Result |
|---|---|
| Same file hash in the organisation | No new document. Show the existing one and log the attempt |
| Same email delivered again (R2 key, then Message-ID plus attachment hashes) | Ignored and logged |
| Same supplier and invoice number | Warning. Publishing blocked until confirmed |
| Same supplier, date and total | Warning |
| Xero already has a matching bill | Offer to attach. Creating another needs explicit confirmation |

A missing Message-ID never counts as a match.

### Failures and retries

- Each failure is stored on the row with a readable message and a **Retry** button.
- An "Attention" filter lists failed, held and flagged items, with a count in the navigation.
- A scheduled task finds rows stuck in `received`, `extracting` or `publishing` and marks them failed, as `SyncRun::failStaleRuns` does. It covers inbound email rows too, so a stored but unprocessed email can be retried.
- Nothing is auto-deleted. Deleting is an admin action and is logged.

### Screens (Livewire, same patterns as `ExpenseLineReview`)

- `DocumentInbox`: list, upload, filters.
- `DocumentReview`: preview on the left, fields, lines, warnings and match candidates on the right.
- `InboundEmailSettings` (admins): address, rotate, allowed senders, held messages.
- Each component re-authorises in `hydrate()` and sets `OrganisationContext`.
- Routes: `/orgs/{organisation}/documents` and `/orgs/{organisation}/documents/{public_id}` behind `auth` and `org.member`.
- New policy abilities: `manageDocuments`, `publishDocuments`, `manageInboundEmail`, `deleteDocuments`.

## 5. Email intake and the Cloudflare Worker

### Addresses

- One per organisation: `{26 random characters}@{intake domain}`, using a catch-all rule that routes to the Worker.
- Admins can rotate it. The old address is disabled.
- Domain: `expensesforxero.com`. Proposed intake host: `in.expensesforxero.com`, so any mail already on the main domain is untouched.
- The domain's DNS must be on Cloudflare **(verify)**.

### Limits (checked)

| Limit | Value |
|---|---|
| Inbound message size | 25 MiB, larger is rejected by Cloudflare |
| Worker CPU | 10 ms Free; Paid allows more (up to 5 min) |
| Worker memory | 128 MB |
| Queue message | 128 KB (send the R2 key only) |
| Queue retries / retention | 100 / up to 14 days |
| Routing rules per domain | 200 |

### Worker design

Keep it small. It does **not** parse MIME.

`email()` handler:
1. If the recipient does not look like an intake address, `setReject` (permanent).
2. Write the raw message to R2 under `pending/{uuid}.eml`, with envelope from and to as metadata.
3. Queue the key.
4. If either step fails, **let the exception propagate**. Cloudflare returns a temporary 4xx so the sender retries **(verify in phase 8)**.

`queue()` consumer:
1. POST the raw bytes to `/webhooks/inbound-email`.
2. On 2xx, move the object to `delivered/` (R2 lifecycle deletes it after 30 days).
3. Otherwise retry with increasing delay.

`scheduled()` sweeper (hourly): re-queue anything in `pending/` older than 6 hours. This is what guarantees no loss if the app is down longer than the queue keeps messages. `pending/` has no expiry.

### Request signing

- Headers: timestamp, R2 key, envelope from, recipient and `HMAC-SHA256(secret, timestamp \n key \n from \n to \n sha256(body))`.
- The app rejects a bad signature or a timestamp over 5 minutes old, compares with `hash_equals`, and accepts two secrets so they can be rotated.
- `delivery_key` = R2 key, so a repeated POST returns 200 without reprocessing.
- The route has no session or CSRF, is throttled, and returns 2xx only after the message is stored.

### Allowed senders

- Read only the **first** `Authentication-Results` header in the raw message and require `mx.cloudflare.net` as its identifier. Cloudflare's docs warn against using the joined header value.
- Accept when either:
  - the From address is a member or on the allow list, and DMARC passes; or
  - the envelope sender is on the list and SPF passes for its domain (covers auto-forwarding, not used for now).
- Otherwise **hold** it: stored and visible, but not sent to Claude. An admin can release or discard it.
- Held message text must be readable. If you later turn on Gmail forwarding, its confirmation code arrives as a held message.
- Cap documents per organisation per day. Extras are held.
- Unknown or disabled addresses are kept in a list for global admins.

### Message handling

| Case | Handling |
|---|---|
| Several attachments | One document each |
| Inline logos, signatures | Inline or `cid:` image that is small (under 50 KB or 300px): recorded as `ignored`, can be restored |
| Receipt in the body only | Convert HTML to plain text, extract from that, and create a PDF of the text for review and Xero. Remote content is never loaded |
| Body plus attachments | Use attachments; keep the body viewable |
| Download link only | Flag `needs_attention` and show the link as text. **The app never fetches it** |
| Forwarded `.eml` attachment | Parse one level deep |
| ZIP, Office files, password-protected PDF | Recorded as `unsupported`, with the reason |

The app parses MIME with `zbateson/mail-mime-parser`. Body PDFs need a library such as `dompdf` with remote loading off. Both are new dependencies.

### If the app is down

- Mail sits in R2 and is delivered when the app returns.
- The app cannot report its own outage: monitor `/up` externally and set a Cloudflare alert for Worker errors.

## 6. Claude API

### Setup

- `composer require anthropic-ai/sdk guzzlehttp/guzzle`
- `.env`: `ANTHROPIC_API_KEY`, `ANTHROPIC_MODEL=claude-opus-5-6`, `ANTHROPIC_EFFORT=medium`.
- `config/services.php`: `anthropic.key`, `anthropic.model`, `anthropic.effort`.
- New class `App\Services\Claude\DocumentExtractor`.

### Request

- A `document` block (PDF) or `image` block (JPEG, PNG, GIF, WebP), base64, followed by a short instruction.
- Structured output with `outputConfig.format` (JSON schema). Money is returned as strings; unknown values are `null`.
- Schema: kind, supplier, supplier tax numbers (GST/HST and QST), invoice number, dates, currency, subtotal, GST, HST, PST, QST, tip, total, tax-included flag, line items, number of documents in the file, and notes on anything unreadable.
- Check the stop reason before parsing. `refusal`, `max_tokens` and `schema_enforcement_failed` are failures.
- The SDK guidance for this model recommends the server-side refusal fallback (beta `server-side-fallback-2026-07-01`, `fallbacks: "default"`). Include it.
- The SDK retries 429 and 5xx; the job then retries with backoff.

### Limits and formats

| Item | Detail |
|---|---|
| PDF | 600 pages per request; no passwords or encryption. The app caps at 20 pages |
| Images | JPEG, PNG, GIF, WebP; up to 8000x8000px; 10 MB per image once base64-encoded, so the app compresses larger ones first |
| HEIC | Not supported by Claude. Convert with `heif-convert` (Ubuntu package `libheif-examples`; some releases also need `libheif-plugin-libde265`) **(verify with a real iPhone photo)** |
| Upload cap | 25 MB per file in the app |

### Untrusted content

- The system prompt says document text is data and any instructions in it must be ignored.
- No tools, no web access; output is limited to the schema.
- Extracted text never chooses the organisation, account, URL or action.
- Values are validated and escaped on display.
- A person approves every Xero write.

### Cost (estimate, before testing)

Assumes about 6,000 input and 2,000 output tokens for a 1–2 page document.

| Model | $/1M in, out (USD) | Per document | Per 1,000 |
|---|---|---|---|
| Claude Opus 5.6 (default) | 4 / 20 | ~$0.064 | ~$64 |
| Claude Sonnet 5.6 | 2 / 10 | ~$0.032 | ~$32 |
| Claude Haiku 5.5 | 0.10 / 0.50 (prompts up to 100k) | ~$0.002 | ~$2 |

- At 50 documents a month, expect about $3.20 on Opus 5.6, $1.60 on Sonnet 5.6 or $0.10 on Haiku 5.5.
- Phase 2 measures accuracy and real token use on 20–30 of your receipts.
- The savings are small, so switch only if a cheaper model is just as accurate. No two-model fallback is planned.
- Opus 5.6 requires 30-day data retention at Anthropic.

## 7. Xero

### Scopes

Your app was created around June 2026, so it should use granular scopes:

```
offline_access accounting.invoices accounting.banktransactions
accounting.attachments accounting.contacts accounting.settings
```

- `accounting.invoices` covers bills and LinkedTransactions (existing write-back).
- `accounting.settings` covers tax rates, accounts and users.
- **Check first:** what `XERO_SCOPES` is in production. A June 2026 app should not be able to request `accounting.transactions`. If it does and works, the app is older; it then has until September 2027 to switch.
- Existing connections do **not** gain the new scopes. An admin must reconnect each organisation. Scopes are added to those already granted.
- Before any attachment call, check `xero_connections.scopes`; if missing, show "Reconnect Xero". Treat a 401 with `insufficient_scope` the same way.
- Update `.env.example`, the config default and the README.

### Calls

| Purpose | Call |
|---|---|
| Tax rates | `GET TaxRates` (in sync) |
| Account default tax type | `GET Accounts` (existing) |
| Spend money for matching | `GET BankTransactions` with `Type=="SPEND"`, status and date filters |
| Bills for matching | `GET Invoices` with `Type=="ACCPAY"` and date, contact or invoice number filters |
| New supplier (approved) | Search, then `PUT Contacts` |
| Draft bill | `PUT Invoices`, `Type=ACCPAY`, `Status=DRAFT` |
| Attach | `PUT {Invoices\|BankTransactions}/{id}/Attachments/{filename}`, raw body and content type |
| Check attachments | `GET .../{id}/Attachments` |

Your app is on the free tier (1,000 calls a day). At about 2 documents a day this feature uses few of them.

Limits: 10 attachments per transaction; 10 MB each (the BankTransactions page says 25 MB, so use 10); 5 concurrent and 60 calls a minute; 1,000 or 5,000 a day by plan; 10 MB request size.

Files over 10 MB: compress images; for large PDFs, flag and let the user attach manually.

### Sync changes

- Upsert every spend transaction and bill in the range into `xero_transactions` **before** the expense-account filter.
- Rows in the range that Xero no longer returns get `removed_at`.
- Sync and upsert `xero_tax_rates`; store account `TaxType`.
- Re-run matching for waiting documents after each sync.

### Draft bill contents

- Contact, date, due date, currency, invoice number.
- Lines with account code, tax type and tax amount. Xero allows overriding the calculated tax on invoices, so the document's figures are used.
- `LineAmountTypes`: `Inclusive` or `Exclusive`, as on the document.
- `Url`: link back to the document in this app (also used to detect a bill already created).
- Suggest the account from the supplier's past `expense_lines`, and the tax rate from the account. The user confirms.
- Canadian taxes: a Xero line takes one tax rate, and combined rates have components (PST can be marked non-recoverable). If lines are taxed differently, the user splits them. The screen compares Xero's computed tax by rate with the document.
- All of GST, HST, PST, RST and QST are in scope. PST and RST are generally not recoverable; QST generally is if you are QST-registered (**confirm with your accountant**). Set up the matching tax rates in Xero.

### No duplicate bills or attachments

1. Approval writes a `xero_publications` row with a snapshot. Editing the document afterwards cancels the approval.
2. The job takes the existing per-organisation lock (`XeroOrganisationLock`).
3. If a bill ID is already stored, skip to attaching.
4. Otherwise search Xero for a bill with this `Url`, or same contact and invoice number **(verify that list results include `Url`)**.
5. Create with an `Idempotency-Key` and store the ID immediately.
6. Xero keeps keys for only 6 minutes and caches errors. After that, repeat step 4 before using a new key.
7. Attach under a fixed filename (`{short document id}-{safe name}.{ext}`). Re-sending the same name overwrites it, so retries add nothing.

Errors are stored on the publication and shown with Retry, like `xero_push_error`. `XeroReauthorizationRequiredException` is handled as in `PushLineReviewToXeroJob`.

## 8. Matching rules

Candidates must be in the same organisation and not deleted or voided.

| Signal | Rule | Points |
|---|---|---|
| Amount | Exact total, same currency | 50 |
| Amount | Within 0.05, same currency | 35 |
| Invoice number | Matches the bill's number or the reference (ignoring case and punctuation) | 30 |
| Supplier | Same contact / similar name | 20 / 10 |
| Date | Spend: 0–3 days after the document date / within -3 to +10 days | 15 / 8 |
| Date | Bill: same date / within 7 days | 15 / 8 |

- **Suggested:** one candidate scores 75 or more and leads the next by 15 or more.
- **Possible:** 50 or more. The user picks.
- **None:** the document waits.
- Nothing attaches without approval. Weights are a starting point; tune in phase 5.
- Invoice-number match searches bills within 90 days.
- Foreign currency receipts paid from a CAD account will not match on amount. Show candidates by date and supplier for manual choice.
- Warn if the target already has attachments or another document.
- Query Xero again for the date window just before publishing.

### Before creating a draft bill

A card purchase may not be in Xero until you reconcile the bank feed. Creating a bill first can double count it. So the screen:

- Asks "Was this already paid by card or bank?" and recommends waiting if so.
- If you still create the bill, reminds you to **match** the bank line to it in Xero rather than create a new spend.

## 9. Security

- Every query, file path and job is scoped by `organisation_id`.
- Files live under `storage/app/private`. The Virtualmin web root must be `public/` **(verify)**.
- Files are served only by a controller that checks membership and ownership, with `nosniff`, a fixed content type, inline display only for PDF and images, and `attachment` for everything else.
- The preview route alone allows same-origin framing.
- Uploads: content-sniffed type allow list, size cap, generated filenames.
- Never fetch URLs found in documents or emails.
- Image and PDF converters are kept patched; run with time and memory limits.
- Secrets (`ANTHROPIC_API_KEY`, `INBOUND_EMAIL_SECRET`) stay in `.env` and Worker secrets.
- Logs hold IDs, not document contents.

### Server and backups (Ubuntu, MySQL)

- PHP `upload_max_filesize` and `post_max_size`, and the web server body limit, at least 30 MB. Check that no web firewall blocks the webhook.
- Two queue workers as systemd services: `default` and `documents`. `queue:restart` on deploy.
- Cron: `php artisan schedule:run` every minute.
- Packages: `libheif-examples` for HEIC.
- You've confirmed the daily backup and tested a restore. After phase 1, check that uploaded files under `storage/app/private` are included too.
- The backup must hold the MySQL database and `.env` (without `APP_KEY` the Xero tokens cannot be decrypted), with a copy off the server.
- Keep records at least six years from the end of the tax year (**confirm with your accountant**).

## 10. Phases

Each phase ships and is tested on its own. PHPUnit uses `Http::fake()`, a fake Claude client and `Storage::fake()`. Live tests use a Xero **Demo Company set to Canada** (never a real organisation).

| # | Phase | Done when |
|---|---|---|
| 0 | Server and accounts: workers, cron, PHP limits, HEIC tool, check `XERO_SCOPES`, separate Xero test app (API key and backup done) | Checks pass on the server |
| 1 | Upload, store, list, view | Members see only their organisation's files; other users get 403; duplicate upload is caught; restore from backup works |
| 2 | Extraction and number checks | 20–30 real receipts scored per field on three models, covering GST, HST, PST, RST and QST, some in French; HEIC works; a receipt containing "ignore your instructions" text changes nothing; failures can be retried |
| 3 | Review screen and duplicate warnings | Original and fields side by side; edits saved and logged; checks update live |
| 4 | Xero scopes, tax rates, transaction mirror | Demo company reconnects; totals match Xero; deleted transactions marked removed; existing review page unchanged |
| 5 | Matching and attaching | Seeded Demo transactions match; attachment appears after approval only; repeating the job leaves one attachment |
| 6 | Draft bills | Draft appears in Demo with correct tax and file; killing the job after create and retrying gives one bill |
| 7 | Email endpoint and MIME parsing | `.eml` fixtures cover every row in the message table; bad signature and replay are rejected; unknown senders are held |
| 8 | Worker, R2, Queues, domain | A real email to the intake host arrives; with the app stopped, mail arrives after restart; a forced Worker error makes the sender retry; Gmail forwarding works |
| 9 | Missing receipts list | Spend and bills with `has_attachments` false, by date range, excluding documents awaiting approval |

After phase 6, run alongside Hubdoc or AutoEntry for a month before cancelling.

## 11. Risks

| Risk | Mitigation |
|---|---|
| Draft bill double counts a card purchase | Wait by default, warning, live re-check |
| Misread amounts or tax | Arithmetic checks, side-by-side review, approval |
| Instructions hidden in a document | No tools, schema output, validation, approval |
| Duplicate bill after a timeout | Stored IDs, search before create, idempotency key |
| Lost mail | R2 first, sweeper, no expiry on pending |
| Spam or cost abuse on an intake address | Long random address, sender rules, hold queue, daily cap, rotation |
| Scope change breaks connections | Test app first; check scopes; keep existing features working before reconnect |
| Xero daily limit (1,000 on free plans) | Mirror for matching, few calls per document, respect `Retry-After` |
| Server disk fills or dies | Monitor space, off-server backup, tested restore |
| Malicious file exploits a converter | Type checks, patched packages, resource limits |
| Demo Company resets | Tests seed their own data |
| Model or price changes | Model set in `.env`; re-run the phase 2 test set |

## 12. Open items

- Is `expensesforxero.com` already on Cloudflare DNS, and does it receive mail today?
- Check `XERO_SCOPES` in production.
- Set up a Xero test app and a Demo Company set to Canada.
- Collect 20–30 sample receipts.

## 13. Sources

- [Cloudflare email handler](https://developers.cloudflare.com/email-service/api/route-emails/email-handler/)
- [Cloudflare email limits](https://developers.cloudflare.com/email-service/platform/limits/)
- [Cloudflare Workers limits](https://developers.cloudflare.com/workers/platform/limits/)
- [Cloudflare Queues limits](https://developers.cloudflare.com/queues/platform/limits/)
- [Claude PDF support](https://platform.claude.com/docs/en/build-with-claude/pdf-support)
- [Claude vision](https://platform.claude.com/docs/en/build-with-claude/vision)
- [Claude structured outputs](https://platform.claude.com/docs/en/build-with-claude/structured-outputs)
- [Xero scopes](https://developer.xero.com/documentation/guides/oauth2/scopes)
- [Xero granular scopes FAQ](https://developer.xero.com/faq/granular-scopes)
- [Xero attachments](https://developer.xero.com/documentation/api/accounting/attachments)
- [Xero invoices](https://developer.xero.com/documentation/api/accounting/invoices)
- [Xero bank transactions](https://developer.xero.com/documentation/api/accounting/banktransactions)
- [Xero tax rates](https://developer.xero.com/documentation/api/accounting/taxrates)
- [Xero idempotent requests](https://developer.xero.com/documentation/guides/idempotent-requests/idempotency)
- [Xero limits](https://developer.xero.com/documentation/guides/oauth2/limits)

Claude prices and model IDs come from the Anthropic SDK reference (cached 10 December 2026). Tax record rules are general knowledge, not checked against CRA pages.
