# InfominaAI SSM Mock

A Laravel mock of the SSM, AsiaVerify, DNB and SSM Gateway (ssmsearch.com) upstreams, for pointing
`infominaAI-BE`'s `SSM_API_URL`, `ASIAVERIFY_API_URL`, and `DNB_API_URL` at
during dev/staging instead of the real APIs.

## Endpoints

### SSM (Malaysia)

- `POST /get-search-entity`
- `POST /get-status-entity` — CIDP entity status (AE-522); see [Entity status](#entity-status-get-status-entity)
- `POST /v2/get-company-profile-document`
- `POST /v2/get-bizprofile-document`
- `POST /v2/get-llp-current-profile`
- `POST /get-order-document`
- `POST /get-image-list` — Idaman document list for a `regNo` (no `entityType`; matches any case)
- `POST /get-image` — a single Idaman document's content by `regNo` + `verId`
- `GET /reports/{caseKey}.pdf` (used internally — `documentUrl` in the `get-order-document` response points here)

### AsiaVerify (Vietnam / Thailand / China)

- `POST /token/create` — issues a short-lived token, checked via `Authorization`/`Sign` headers against an `asiaverify`-purpose `ApiClient`.
- `GET /{country}/search?keyword=...` — `{country}` is a 3-letter ISO code (`VNM`/`THA`/`CHN`); requires the `token` header from `/token/create`.
- `POST /{country}/basic` — body `{"input": "<companyId>", "language": "ALL"}`; requires the same `token` header.

All three always respond HTTP `200`; a `code` field inside the body (`"200"`/`"404"`/`"401"`) signals the outcome, matching the real gateway.

### DNB (Singapore / Indonesia)

- `POST /dnb` — single endpoint, raw XML in/out, routed internally by the body's `<PRODUCT>` tag (`XCNS`/`BCP` for Singapore, `XICNS`/`XICDS` for Indonesia). Credentials (`USER_ID`/`PASSWORD`) travel inside the XML body, checked against a `dnb`-purpose `ApiClient`; missing/invalid → real HTTP `401`. Otherwise always `200` with an XML body — an empty `<REPORT></REPORT>` or empty inner list means "not found".

### SSM Gateway (ssmsearch.com portal, for `infominaAI-BE`'s `ssm-gateway` module)

Stands in for the SSM Search reseller portal that `infominaAI-BE/src/ssm-gateway`
automates (login page + JSON API at `stage.ssmsearch.com` / `stageapi.ssmsearch.com`).
This is a different upstream from the SSM API above. All routes live under `/ssm-gateway`.

Point the BE at it:

    SSM_API_BASE_URL=https://<this host>/ssm-gateway
    SSM_LOGIN_URL=https://<this host>/ssm-gateway/login
    SSM_HTTP_USERNAME=anything     # BE insists on these outside production; the mock ignores the header
    SSM_HTTP_PASSWORD=anything

Credentials: generate an **`ssm_gateway`**-purpose pair on `/tokens`, then on the FE's
SSM Gateway → Config page enter the **key as the username** and the **secret as the
password**. Click "Login"; the captcha widget is Google's always-pass reCAPTCHA v2 test
key, so any click solves it. **Turn the WebSocket toggle off** on that page: this mock
cannot host the Pusher socket (shared hosting), and the BE's 5-minute
`init-order-page` poll completes orders instead. Expect a queued purchase to reach
COMPLETED within ~5–10 minutes. An environment that previously pointed at the real staging
portal keeps the cached real sitekey, so after switching the env vars click "Detect sitekey"
on the FE config page (or call `PUT /ssm-gateway-session/captcha-sitekey`) before logging in.

- `GET /ssm-gateway/login` — HTML with a `.g-recaptcha[data-sitekey]` (Puppeteer detection + FE captcha proxy).
- `POST /ssm-gateway/user/login` — `{email, password, recaptchaToken}` → bearer `token` + user details. Any non-empty captcha token is accepted.
- `POST /ssm-gateway/point/get-balance` — token probe; `200 {balance, is_show_point}`.
- `POST /ssm-gateway/company/search` — `{search: <regNo>}` matched against the SSM case folders above (`meta.json` `regNo`). `slug` is the case key.
- `POST /ssm-gateway/company/get-info` — `{slug}`.
- `POST /ssm-gateway/product/list`, `/product/list-by-company` — static catalogue mirroring the BE's **staging** variant-id table (`ssm-variant-ids.stg.const.ts`).
- `POST /ssm-gateway/personal-involvement/submission` — `{idType, idValue}` → `data.selectionRefNo` (`PI-<idValue>`, always the submitted IC) when the IC has its own involvement fixture or a default IC is set, else 404.
- `POST /ssm-gateway/cart/add-item` → `cart_id`; `/order/init-checkout-page`; `/payment/ssm-product` → `bill_id`; `/order/init-thank-you-page` → `ref_no`; `/order/init-order-page` → `detail.items[0].children[0].download_url`.
- `GET /reports/{caseKey}.pdf` and `GET /ssm-gateway/involvement-reports/{idValue}/{identity}.pdf` — the `download_url` targets, unauthenticated like the real pre-signed links. The involvement URL names the fixture IC that serves it and the exact variant (see below).
- `POST /ssm-gateway/file/upload`, `/helpdesk/submit` — stubs so "Report issue" works.

Every company variant id serves the case's single `report.pdf`; involvement variants serve per-variant
samples (next section). Error responses are `{"message": "..."}`
with a 4xx status, which is what the BE's error extractor reads. Not mocked (the BE never
calls them): `cart/count`, `cart/load-detail`, `order/list`. State (carts/orders) is in the
sqlite `ssm_gateway_order` table.

## LLM mock endpoint (for transformer-api's LLM_DOMAIN)

- `POST /{modelOp}/invoke` — mocks the LLM inference server `transformer-api`'s SSM service calls via its `LLM_DOMAIN` env var (`{LLM_DOMAIN}/{model}_{operation}/invoke`, e.g. `llm_summarize/invoke`, `claude_recommend/invoke`). No auth required — the real client sends none.
  - `*_summarize/invoke` and `*_search/invoke` → canned static text.
  - `*_recommend/invoke` → per-product recommendation logic (`tin`, `bir`, `nearby_companies`, and a generic fallback for anything else), tolerant of `able_to_purchase`/`purchased` as booleans or `'YES'/'NO'` strings.
  - Any other `{modelOp}` → a generic fallback response (still `200`, not an error).
  - To use: point `transformer-api`'s `services/ssm/utils/.env_ssm` → `LLM_DOMAIN` at this app's public URL instead of a real LLM host or a locally-run mock.

## Payment gateway mock (Senangpay protocol)

Stands in for Senangpay so `infominaAI-BE`'s `mock` payment gateway row can point at
this deployed app instead of the localhost-only NestJS mock (`infominaAI-mock`). Speaks
the same hosted-form protocol, so BE/FE need no code change beyond selecting the row.

- `POST /payment/{merchantId}` — the FE form-POSTs the Senangpay fields here
  (`order_id`, `amount`, `detail`, `name`, `email`, `hash`, optional `return_url`).
  Verifies the FE's submission hash (`HMAC-SHA256(key, key+detail+amount+order_id)`) the
  way the real gateway does, but only shows a green/red banner rather than rejecting, so a
  broken FE hash is visible without blocking the test.
  Renders a page where the tester picks the outcome (`1` success, `0` failed,
  `2` pending authorization) and confirms the frontend origin to return to. That origin
  is auto-detected from the browser's `Origin`/`Referer` headers on the cross-origin form
  POST, so one deployment serves dev and staging without configuration; an explicit
  `return_url` field wins, and `MOCK_REDIRECT_URL` is only the fallback. Only the origin
  (`scheme://host[:port]`) of `return_url` is kept — a path such as `/web/payment-result`
  is dropped, as real Senangpay does.
- `POST /payment/{merchantId}/complete` — signs the callback params and `302`s the
  browser to `{origin of return_url}/payment/result?status_id=&order_id=&transaction_id=&msg=&hash=`,
  exactly like Senangpay's return-URL redirect. Any path, query or trailing slash in
  `return_url` is dropped: real Senangpay ignores the per-order return URL and always
  returns to the merchant-wide `<origin>/payment/result`, whose FE page then resolves the
  order's own result page (in-app, partner, account or web checkout). The FE then POSTs
  the params to BE's `/payment/update`, which verifies the hash with its own
  `SENANGPAY_SECRET_KEY`.
- `POST /payment/generate-hash` — JSON `{statusId, orderId, transactionId, msg}` → `{hash}`;
  handy for scripting callbacks. Hash is `HMAC-SHA256(key, key+status_id+order_id+transaction_id+msg)`.

No credentials on any of these — the browser posts straight from the FE, as with the
real gateway. Access is instead restricted by frontend host: the FE is identified from
the `return_url` field / `Origin` / `Referer`, and only hosts listed in
`SENANGPAY_SECRET_KEYS` are served (`403` otherwise). That same map supplies the secret
used for that host, so one deployment signs correctly for local, dev and staging, each
of whose BE has its own key. All three endpoints answer `503` until the map is set.
`POST /payment/generate-hash` accepts an optional `origin` field to pick the key when
called from a script. Not mocked:
Senangpay's `apiv1/query_order_status` polling API (BE's pending-payment cron tolerates
the `404`; unpaid orders still time out after an hour).

To use: insert a `payment_gateway` row in the BE database with `name='mock'`,
`environment='sandbox'`, `url=<this app's public URL>`, any `merchant_id`, and have
the BE select it (today the gateway name is hardcoded to `senangpay` in the three
`saveDatasourcePayment` copies, so that needs the DB-driven provider selection first).

## Adding a test case (preferred: Sync Cases tool)

The preferred way to add a case is the **Sync Cases** admin tool, which pulls a real
entity straight out of the dev database/S3 and pushes an assembled case bundle to
wherever this app is actually deployed — no manual file assembly needed.

1. Run this app locally with `APP_ENV=local`, pointed at the dev DB and S3 bucket via
   the existing `BE_DB_*` / `SSM_S3_*` env vars (see "Environment variables" below).
2. Log in (`/login`) and visit `/admin/sync-cases` — only reachable when
   `APP_ENV=local` (404s otherwise).
3. Search by company/business/LLP name or regNo, pick a result to open it, optionally
   select which Idaman documents to include, then click **Sync to shared host**.
4. This requires `SSM_MOCK_REMOTE_URL` plus an `admin_sync`-purpose credential
   (`SSM_MOCK_ADMIN_SYNC_KEY` / `SSM_MOCK_ADMIN_SYNC_SECRET`) pointed at wherever this
   app is actually deployed (the instance `infominaAI-BE`'s `SSM_API_URL` points at).
   Generate that credential from the `/tokens` UI on the **deployed** instance — pick
   `admin_sync` as the purpose — and copy the plaintext key/secret into the **local**
   instance's `.env` (see `DEPLOY.md` step 4 for details). The push lands on
   `POST /admin-api/cases` on the deployed instance, which writes the case folder
   there directly — no rebuild/redeploy needed.

### From a list of regNos: the `ssm-mock-import` Claude skill

To import real entities that were purchased in production, starting from nothing but their
registration numbers, use the [`ssm-mock-import`](.claude/skills/ssm-mock-import/SKILL.md)
skill. It is Python only: no PHP, no local app and no BE database access. Ask Claude Code to
"import these regNos into the ssm-mock", or run the script yourself:

```bash
cd .claude/skills/ssm-mock-import
python3 -m venv .venv && .venv/bin/pip install -r requirements.txt   # once
cp .env.example .env.local                                            # once: fill in the blanks
.venv/bin/python scripts/ssm_import.py check-env
.venv/bin/python scripts/ssm_import.py scan work/regnos.txt [--idaman]  # one regNo per line
.venv/bin/python scripts/ssm_import.py build                           # dry run: work/cases/
.venv/bin/python scripts/ssm_import.py push --yes                      # to SSM_MOCK_REMOTE_URL
.venv/bin/python scripts/ssm_import.py clean                           # delete work/
```

`scan` finds each regNo's newest v2 profile purchase (ROC / ROB / LLP) in the production S3
bucket, with its report PDF and, with `--idaman`, its purchased Idaman documents. It also says
whether a case with that key already exists on the mock (a push replaces it). `build` writes
the same case folders as `ssm:import-cases` below. `.env.local` needs a read-only key for the
production bucket and an `admin_sync` credential from the deployed instance's `/tokens` page;
the variables are listed in the skill's `SKILL.md`. `.env.local` and `work/` (real company
data) are gitignored.

### Bulk import from a CSV export (e.g. from the prod database)

When the entities you want aren't in the dev DB, export them from whichever BE database
has them and feed the CSV to `ssm:import-cases`. It needs no BE database connection —
only the `SSM_S3_*` env vars (pointed at the bucket the exported URLs live in) and, for
pushing, the same `SSM_MOCK_REMOTE_URL` / `SSM_MOCK_ADMIN_SYNC_*` env as the Sync Cases
tool.

1. Export a CSV with the header `company_name,reg_no,entity_type,raw_s3_url,pdf_s3_url`:

       select distinct on (dr.subject_reg_no)
              dr.subject_name   as company_name,
              dr.subject_reg_no as reg_no,
              lower(dr.type)    as entity_type,
              dp.raw_s3_url,
              drep.s3_url       as pdf_s3_url
       from datasource_requests dr
       join datasource_transactions dt on dt.request_id_id = dr.id
       join datasource_purchased dp on dp.transaction_id_id = dt.id
       join datasources ds on ds.id = dp.datasource_id
       left join datasource_reports drep on drep.id = dp.report_id
       where ds.item in ('company_profile_v2', 'business_profile_v2', 'llp_profile')
         and dp.raw_s3_url is not null
         and dp.deleted_at is null
         and dp.purchase_date >= '2026-01-01'          -- adjust the date range
         and dp.purchase_date <  '2026-02-01'
       order by dr.subject_reg_no, dp.purchase_date desc
       limit 50;

   `distinct on (dr.subject_reg_no)` keeps one row per entity — the most recent
   purchase in the range, because of the `purchase_date desc` ordering. The two
   `purchase_date` bounds and the `limit` are the knobs to adjust per export.
   The `ds.item` filter keeps only the three SSM profile products this mock serves
   (`company_profile_v2`, `business_profile_v2`, `llp_profile`); the v1, CTC and
   involvement products write a different JSON shape and are not served here.
   `entity_type` must be `company`, `business` or `llp`. The URL columns accept the
   full `https://{bucket}.s3.{region}.amazonaws.com/{key}` form stored in the DB or a
   bare object key (expanded with `SSM_S3_BUCKET` / `SSM_S3_REGION`). `pdf_s3_url` may
   be empty. Columns may appear in any order.

2. Dry run locally — each row becomes a folder under the local cases path:

       php artisan ssm:import-cases /path/to/export.csv

3. Push to the deployed instance instead (same `POST /admin-api/cases` endpoint the
   Sync Cases tool uses; an existing case with the same key is replaced):

       php artisan ssm:import-cases /path/to/export.csv --push

The CSV is validated up front, so a bad header or entity type fails before anything is
downloaded. Download or push failures are reported per row, the remaining rows still
run, and the exit code is non-zero if any row failed.

#### Including Idaman documents

Idaman documents come from a second CSV passed via `--idaman`, since one entity can
have many documents. Export it from the same database with the header
`reg_no,version_id,form,document_date,s3_url`:

       select d.entity_number                      as reg_no,
              d.version_id,
              d.form,
              to_char(d.document_date, 'YYYY-MM-DD') as document_date,
              d.s3_url
       from idaman_document d
       where d.status = 'ready'                      -- the BE stores this lowercase
         and d.s3_url is not null
         and d.deleted_at is null
         and d.entity_number in ('199401031473', '...')   -- the reg_no values from the cases CSV
       order by d.entity_number, d.document_date desc;

Then run either form with the extra option:

       php artisan ssm:import-cases /path/to/export.csv --idaman=/path/to/idaman.csv
       php artisan ssm:import-cases /path/to/export.csv --idaman=/path/to/idaman.csv --push

Rows are matched to cases by `reg_no`, which must equal the cases CSV value exactly.
Documents whose `reg_no` has no case row are reported as a warning and skipped. `s3_url`
is the key of the stored `get-image` JSON envelope (the `docContent` inside is decoded
to `idaman/{version_id}.tiff`); a full `https://...amazonaws.com/{key}` URL is reduced to
its key, and the bucket is always `SSM_S3_BUCKET`. Both CSVs are validated before any
download starts. A document download failure fails that entity's row (nothing partial is
written), and the remaining rows still run. Without `--idaman`, behaviour is unchanged
and cases are written without an `idaman/` folder.

If you can't run this app locally against the dev DB (or need to hand-craft a case
that doesn't exist in the dev DB), fall back to the manual method below.

### Manual fallback: hand-crafted case folder

Create a folder under `storage/app/ssm-fixtures/cases/{caseKey}/` containing:

- `meta.json` — `{ "regNo": "...", "companyName": "...", "entityType": "company" | "business" | "llp" }`
- One of `company-profile.json` / `business-profile.json` / `llp-profile.json`, matching `entityType` — the raw JSON body SSM would return for that endpoint (its `requestRefNo` field is rewritten to `{caseKey}` automatically on every response).
- `report.pdf` — the report file returned via `get-order-document` → `/reports/{caseKey}.pdf`.
- Optionally, an `idaman/` subfolder for Idaman document endpoints:
  - `idaman/list.json` — a JSON array of `documentInfos` entries as the real gateway returns them. The fields the BE and FE read are `verId`, `formType` and `documentDate` (`YYYYMMDD`); `dateFiler` (ISO-8601, `+08:00`), `companyNo`, `imageName`, `receivedDate`, `totalPage`, `batchId`, `comments`, `sourceData`, `stateCode` complete the shape. A hand-written entry may give just `{ "verId", "formType", "dateFiler": "YYYY-MM-DD" }` — `documentDate` and the ISO `dateFiler` are derived when served.
  - `idaman/{verId}.<any-extension>` — the raw document content for each entry, base64-encoded automatically when served via `get-image`.
  - Cases without an `idaman/` folder simply have no Idaman documents — `get-image-list` returns a "not found" response for them.

No rebuild or redeploy is needed — drop a new folder in and it's immediately queryable.

## Entity status (`get-status-entity`)

Mirrors CIDP's `POST /get-status-entity` (SSM Search CIDP API spec v1.6.1, AE-522). The response has prod's exact shape:

```json
{ "getStatusEntity": { "clientRefNo": "", "requestRefNo": "{caseKey}",
  "statusEntity": { "data": { "companyName": "TOYYIBPAY SDN. BHD.", "companyNo": "201901024255",
    "oldCompanyNo": "1333584-H", "entityType": "Company", "companyStatus": "EXISTING" } } } }
```

- **Request:** `regNo` (required) matches the case's `meta.regNo` or its old-format number from the profile (ROC `companyNo-checkDigit`, ROB `registrationNo-checkDigit`, LLP `entityNo`), case-insensitively. `entityType` (optional) is `company`, `business` or `limited_liability_partnerships`; any other value, a missing/blank `regNo`, or no match returns `404 {"error":"not_found"}`.
- **Identity:** `companyName` and `companyNo` always come from `meta.json`, even when the saved profile belongs to another entity. Some cases do this on purpose so the test environment does not expose real data.
- **`companyStatus`**, first rule that applies:
  1. `meta.json` `"status"`, if non-blank, returned verbatim. Use it to force a value no fixture has (e.g. `REMOVED`, `TERMINATED`) or to match prod when a snapshot is stale.
  2. Company: `rocCompanyInfo.statusOfCompany` through SSM's ROC table — E `EXISTING`, W `WINDING UP`, D `DISSOLVED`, R `REMOVED`, C `CEASED BUSINESS`, X `NULL & VOID PURSUANT COURT ORDER`, B `DISSOLVED (CONVERSION TO LLP)`, Y `STRUCK-OFF & WINDING-UP VIA COURT ORDER`, F `WINDING UP (UNDER CVA)`, G `EXISTING (UNDER CVA)`, J `EXISTING (UNDER JM)`, V `Existing (Under CVS)`.
  3. Business: `robBusinessInfo.status` through the ROB table — A `ACTIVE`, L `EXPIRED`, T `TERMINATED`, B `DISSOLVED-CONVERSION TO LIMITED LIABILITY PARTNERSHIP(LLP)`. An `A` whose `endBusinessDate` is now or in the past is `EXPIRED`, as prod reports it.
  4. LLP: `llpBasicProfile.entityStatusDesc`, as-is.
  5. Otherwise (no profile, empty value, unknown code): `EXISTING`, or `ACTIVE` for a business.
- `entityType` is `Company`, `Business` or `Limited Liability Partnerships`; `clientRefNo` echoes the `x-Client-Ref-No` header.

## Adding an AsiaVerify test case

Create a folder under `storage/app/asiaverify-fixtures/cases/{caseKey}/` containing:

- `meta.json` — `{ "country": "VNM" | "THA" | "CHN", "companyId": "...", "companyName": "..." }`.
- `profile.json` — the `result` object a real `basic` response would return for this company (not the full envelope — `code`/`orderNo`/`lastUpdated` are regenerated fresh on every request).

There is no separate search fixture — search results are built from `meta.json` alone (`companyId`/`companyName`), matching how the SSM search endpoint already works.

## Adding a DNB test case

Create a folder under `storage/app/dnb-fixtures/cases/{caseKey}/` containing:

- `meta.json` — `{ "country": "singapore", "regNo": "...", "companyName": "..." }` or `{ "country": "indonesia", "companyId": "...", "companyName": "..." }`.
- `profile.xml` — the full captured profile XML response, stored verbatim.

## Adding an SSM Gateway involvement test case

Company purchases need no extra fixtures — they reuse the SSM case folders. Director, Shareholder
and Secretary involvement purchases look up `storage/app/ssm-gateway-fixtures/involvements/{idValue}/`
containing:

- `meta.json` — `{ "idType": "MYKAD", "idValue": "111111111111", "name": "SAMPLE (NO INFORMATION)" }`. `idValue` must equal
  the folder name and all three fields must be non-empty strings, otherwise the folder is unusable.
- One PDF per purchased variant, named `{product}-{ctc|plain}-{en|my}.pdf` with product `director`,
  `shareholder` or `secretary` — 12 names in all, e.g. `director-plain-en.pdf`, `shareholder-ctc-my.pdf`.

The order's **staging** variant id picks the file. Nothing is substituted: if the exact file is
missing, or the variant is another involvement product (Partner, Auditor, Liquidator, Business
Ownership), the order reports `download_url: null` with a `gen_error` naming what is missing, once
the report delay has elapsed.

**Default IC.** `involvements/default.json` (`{"idValue":"111111111111"}`) names the IC whose samples
serve any submitted IC without its own folder. An IC with its own folder always uses it, even when
that folder is incomplete or its `meta.json` is broken — it never falls back. The order keeps the
submitted IC (`PI-<submitted IC>`, `personal_involvement.id_value`, `reg_no`); name and ID type come
from the sample's `meta.json`, and the PDF is served unchanged. A returned `download_url` names the
source IC, so changing the default later does not change what that URL serves.

**Shared fallback PDF.** If `involvements/default.pdf` exists, it is served whenever the default IC
has no exact file for what was bought, including Partner, Auditor, Liquidator and Business
Ownership. This covers ICs served by the default and the default IC itself; an IC with its own
folder never uses it. URL: `/ssm-gateway/involvement-reports/default.pdf`. Remove the file to go
back to `gen_error` for missing variants.

The shipped default `111111111111` is a real SSM Director Involvement (English, non-CTC) report for
a non-existent IC, so it shows "NO INFORMATION" and holds no personal data. It ships as
`111111111111/director-plain-en.pdf` and as the shared `default.pdf`, so a fresh install serves it for
every involvement product. Importing with `--default` moves the marker to an imported IC. The legacy
single `report.pdf` per IC and its `/involvement-reports/{idValue}.pdf` route are no longer served.

### Importing involvement samples from production

`ssm:import-involvements` builds these folders from real production purchases. Like
`ssm:import-cases` it needs no BE database connection: only `SSM_S3_BUCKET` / `SSM_S3_REGION`
(pointed at the bucket the production BE's `AWS_BUCKET_NAME` names) and, for `--push`, the
`SSM_MOCK_REMOTE_URL` / `SSM_MOCK_ADMIN_SYNC_*` env.

1. Export a CSV from the **production** BE database with the header
   `identification_type,identification_no,subject_name,variant_id,pdf_s3_key`:

       select distinct on (pip.identification_no, q.variant_id)
              pip.identification_type,
              pip.identification_no,
              pip.subject_name,
              q.variant_id,
              pip.pdf_s3_url as pdf_s3_key
       from personal_involvement_purchased pip
       join ssm_purchase_queue q on q.id = pip.ssm_purchase_queue_id
       where pip.status = 'ready'
         and pip.pdf_s3_url is not null
         and pip.deleted_at is null
         and q.variant_id in (1060,1062,1059,1061, 1057,1055,1058,1056, 1053,1051,1054,1052)
       order by pip.identification_no, q.variant_id, pip.created_at desc;

   `pdf_s3_url` holds a bare S3 key despite its name. `variant_id` is a **production** id: the
   importer maps it through the production table to the file name, while served orders carry
   **staging** ids (the two environments reuse the same numbers for different products, e.g. 1045).
   Rows for any other variant are warned about and skipped. Columns may appear in any order.

2. Import locally, naming the default IC:

       php artisan ssm:import-involvements /path/to/involvements.csv --default=<an IC in the CSV>

3. Or push to the deployed instance instead. Each IC is sent to `POST /admin-api/involvements`
   (`admin_sync` credential, multipart `bundle` zip of `{IC}/meta.json` + `{IC}/{identity}.pdf`, and
   `set_default` `0`/`1`); local fixtures and the local default are not touched:

       php artisan ssm:import-involvements /path/to/involvements.csv --default=<an IC in the CSV> --push

   With `--push`, `--default` may be left out: the ICs are published and the deployed default
   (e.g. the shipped `111111111111`) stays as it is.

The whole CSV is checked before anything is downloaded: header, empty fields, IC format (letters,
digits, `-`, `_`; leading zeroes are kept), duplicate IC/variant pairs, conflicting name/ID type for
one IC, and `--default` naming an IC with at least one supported row. Each IC is then downloaded
into a temporary folder. If any of its rows fails, the errors are listed, that IC's existing folder
(and the default, if it was that IC) are kept, and the other ICs still import; the command then
exits non-zero. A successful IC **replaces** its folder: variants absent from the CSV are removed.
The default marker moves only after the default IC is published. For every IC the command prints
the imported and missing variants. Partial coverage is allowed; missing ones `gen_error` when bought.
Imported IC folders and the importer's temporary entries are git-ignored by
`involvements/.gitignore`, which tracks only the shipped `111111111111/`, `default.json` and `default.pdf`. A local
import still changes the tracked `default.json`, so revert it before committing. Do not commit real CSV rows or production PDFs.

## Webhook inbox (partner-side receiver for `infominaAI-BE` client-API deliveries)

The BE delivers two things to a client's `api_configuration` row: a browser **callback**
(FE redirects to `callback_url?referenceId&hash&status&…` after a partner/account purchase)
and server-to-server **webhooks** (`POST` JSON to `webhook_url`: `bulk-purchase-completed`
and `extraction-completed`). This app can be the receiver for both, so dev/staging deliveries
can be observed without a tunnel.

1. Log in, open **Webhook Inbox**, create an inbox (slug e.g. `dev-myhasil`). Enter the
   client's **client key** as identifier and its **secret key** so every hash is verified
   (`hex(HMAC-SHA256(secret, identifier + secret + referenceId))`, same as the BE). The inbox
   page shows two URLs containing a random token — that token is the only thing protecting
   the inbox from strangers; **Regenerate token** rotates it.
2. Point the BE at it (DB owner, per env, for the purchase and bulk-purchase rows):

       update api_configuration
          set webhook_url  = 'https://<your-domain>/webhook-inbox/dev-myhasil/<token>',
              callback_url = 'https://<your-domain>/webhook-inbox/dev-myhasil/<token>/callback'
        where client_id = <client> and api_id in (<purchase api>, <bulk-purchase api>);

3. Trigger a purchase. The inbox page lists each delivery with event type, referenceId,
   sequence/final/retry, hash status, signature status and the HTTP status this app answered
   with. Click a row for the full stored JSON (headers include `x-signature`/`x-event-id`,
   and `raw_body` is kept verbatim).

**Signature status** (AE-479) checks the BE's payload signatures with the inbox secret:
webhooks carry `X-Signature: t=<unix>,v1=hex(HMAC-SHA256(secret, t + "." + rawBody))` and no
body `hash` (so their hash status is `unchecked`); opted-in callbacks carry `ts` + `signature`
over the sorted query parameters. `valid` / `invalid` / `stale` (signed more than 5 min before
arrival) / `unchecked` (no secret, or an unsigned delivery such as a legacy callback).

**Response mode** per inbox drives the BE's retry path: `ok` → 200; `error` → 500 (BE makes
3 attempts, then retries after 5/15/60/360 min, gives up after 24 h — re-queue with the BE's
`POST /admin/api-webhook-event/:id/resend`); `timeout` → sleeps
`SSM_MOCK_WEBHOOK_INBOX_TIMEOUT_SECONDS` (default 20, past the BE's 15 s).

**Reading from a script:** `GET /admin-api/webhook-inbox/{slug}/events?since=<ISO-8601>&reference_id=<id>`
with the same `x-Gateway-APIKey` / `x-Gateway-APISecret` headers and `admin_sync`-purpose
credential the case-sync tool uses. Returns `{ "inbox": …, "events": [ … newest first … ] }`.

Storage is `storage/app/webhook-inbox/<slug>/` (no database table, so cPanel upgrades need
no migration). Limits: bodies over 256 KB are refused (413), each inbox keeps at most 500
events, events older than 7 days are deleted on the next delivery, and both public routes
are throttled to 120 requests/min per IP. Received content is always re-serialised into a
JSON file we name, outside the web root — nothing a sender posts is ever stored under its
own name or executed. The payloads carry purchased company data — do not point production
at this.

Public routes: `POST /webhook-inbox/{slug}/{token}` and `GET /webhook-inbox/{slug}/{token}/callback`
(wrong token or unknown slug → 404, nothing stored). Admin routes live under
`/admin/webhook-inbox` and work on the deployed instance (login only, not `APP_ENV=local`).

## Mock Partner (AIExe SSO)

Plays a **Partner** for AIExe's partner SSO (AE-799, Option B: signed login code), so a tester can sign in
to a dev, staging or local AIExe through the real flow without a real Partner. The tester logs in to this
app, opens **Mock Partner** (`/mock-partner`), picks an AIExe environment and a mock user, and clicks
**Go to AIExe**:

1. The portal stores the choice in the session and sends the browser to `{fe_url}/sso/start?partner={public_id}`.
2. AIExe redirects the browser back to this app's handler, `GET /mock-partner/sso?state=…`.
3. The handler signs `POST {api_url}/api/partner/v1/sso/login-link` (`AIEXE-SSO-V1`, HMAC-SHA256 with the
   key's secret; headers `X-SSO-Key-Id`, `X-SSO-Timestamp`, `X-SSO-Request-Id`, `X-SSO-Signature`) with the
   mock user in the body, and on `201` redirects the browser to the returned `loginUrl` (only if it is on the
   target's `fe_url` origin).
4. Any other answer shows a result page with the HTTP status, AIExe's error `code` and `supportRef`.

All three routes need the admin login. The handler code (`app/Http/Controllers/MockPartnerController.php`,
`app/Services/MockPartner/LoginLinkSigner.php`) is a working reference a Partner's developers can read
when building their own handler.

**Test Partner only.** Every key configured here must belong to a clearly named test Partner, e.g.
"Mock Partner (test)", in that AIExe environment — never a real Partner's key. Anyone with this app's
login can sign in to AIExe as any mock user of that Partner.

### Setting up a target

On each AIExe environment, as an AIExe admin:

1. Create a Partner named **Mock Partner (test)**.
2. On its **SSO** tab, choose the signed login code method and set the handler URL to
   `https://<this app's host>/mock-partner/sso` (AIExe admin requires https; the deployed app's is
   `https://ssm-mock.xandarcraft.com/mock-partner/sso`). AIExe's `/sso/start` also refuses to
   redirect to a non-https handler, so a local check needs this app behind a local TLS front
   (`php artisan serve` has none).
3. Generate a key. Copy the key ID and the secret (shown once) and the Partner's SSO public ID.

Then add the target to `MOCK_PARTNER_TARGETS` on this app — one JSON object, keyed by target name
(placeholder values shown; real secrets live only in the deployment env):

```json
{
  "dev": {
    "label": "AIExe dev",
    "fe_url": "https://dev-aiexe.example",
    "api_url": "https://dev-api-aiexe.example",
    "sign_host": "dev-api-aiexe.example",
    "public_id": "<Partner SSO public ID>",
    "key_id": "<key ID>",
    "secret": "<base64 secret, 32 bytes>",
    "clash_email": "<an email that already has an AIExe account there>"
  },
  "staging": { "...": "same fields" }
}
```

- `fe_url` must equal that AIExe's `DOMAIN_URL` exactly: lowercase host, no default port (`:443`/`:80`),
  no trailing path. The handler only follows a `loginUrl` on this origin.
- `sign_host` must equal that AIExe's `PARTNER_SSO_API_HOST` (lowercase host only) — it is part of the
  signed string, so a mismatch answers `401 SSO_BAD_SIGNATURE`.
- `api_url` is the AIExe API base the handler posts to (server to server).
- Every field is required; `secret` must base64-decode to 32 bytes. A target with a problem is listed
  on the portal page with the reason (never the secret) and cannot be picked. With no valid target
  the page says "No AIExe environments are configured." and the actions answer `503`.
- In `.env` the value must be single-quoted JSON on one line (`MOCK_PARTNER_TARGETS='{"dev":{...}}'`),
  so it contains no single quote. For the cPanel release it is passed through `build-release.sh`
  (shell or release env file), which validates it and writes it; see DEPLOY.md.

### Mock users and switches

Defined in `config/mock_partner.php` (emails end in `@mock-partner.test`):

| User | External ID | Use it for |
|---|---|---|
| `alice` | `mock-alice` | First login (AIExe Terms page); sends a company with registration number `000123456789` (leading zeros) |
| `bob` | `mock-bob` | Returning login — the second time goes straight to AIExe home |
| `clash` | `mock-clash` | Email is the target's `clash_email` → AIExe's existing-account (email in use) page with a reference |
| `mover` | `mock-mover` | Email change: `mock-mover@…`, or `mock-mover-2@…` with `use_changed_email` |
| `yyc-twin` | `yyc-user-123` | Same external ID as a YYC mock user, to check identities are per Partner |

Switches (checkboxes on the portal):

- `bad_signature` — flips one hex character of the signature → `401 SSO_BAD_SIGNATURE`.
- `stale_timestamp` — signs with now − 120 s → `401 SSO_STALE_TIMESTAMP`.
- `reuse_request_id` — resends the previous request ID from this session → `409 SSO_REQUEST_REPLAYED`.
- `use_changed_email` — `mover` only: sends the changed email.

The app logs only target, mock user, HTTP status and AIExe `code` / `supportRef` — never the secret,
signature, state, code or `loginUrl`.

## Environment variables

- `APP_URL` — must be this app's real public URL; it's used to build the `documentUrl` field `infominaAI-BE` fetches directly.
- `SSM_MOCK_CASES_PATH` — optional override for the case-folder directory (defaults to `storage/app/ssm-fixtures/cases`).
- `ASIAVERIFY_MOCK_CASES_PATH` — optional override for the AsiaVerify case-folder directory (defaults to `storage/app/asiaverify-fixtures/cases`).
- `ASIAVERIFY_MOCK_TOKEN_TTL_SECONDS` — optional override for how long an issued AsiaVerify token stays valid in the cache (defaults to `3600`).
- `DNB_MOCK_CASES_PATH` — optional override for the DNB case-folder directory (defaults to `storage/app/dnb-fixtures/cases`).
- `SENANGPAY_SECRET_KEYS` — required by the payment mock: `frontend-host=secret` pairs separated by `;` (e.g. `localhost=…;dev-aiexe.infomina.ai=…;staging-aiexe.infomina.ai=…`). Each secret must equal the `SENANGPAY_SECRET_KEY` of the `infominaAI-BE` serving that frontend, since that BE verifies the callback hash. Hosts not listed cannot use the mock. Hostnames are matched case-insensitively, ignoring port.
- `MOCK_REDIRECT_URL` — optional fallback frontend origin for the mock payment page, used only when the browser sent neither `Origin` nor `Referer` (HTTPS→HTTP downgrade, or a scripted caller) and no `return_url` field was posted. Normally unnecessary: the origin is detected from the request. The tester can always edit it on the page.
- `BE_DB_HOST` / `BE_DB_PORT` / `BE_DB_DATABASE` / `BE_DB_USERNAME` / `BE_DB_PASSWORD` — read-only connection to `infominaAI-BE`'s database, used by the Sync Cases tool (and `ssm:download-response`) to look up entities/requests. Copy values from `infominaAI-BE/env/.env.devcontainer.local`.
- `SSM_S3_ACCESS_KEY_ID` / `SSM_S3_SECRET_ACCESS_KEY` / `SSM_S3_REGION` / `SSM_S3_BUCKET` — the real S3 bucket the SSM raw/transformed JSON and PDF reports live in, used by the Sync Cases tool, `ssm:download-response`, `ssm:import-cases` and `ssm:import-involvements` to pull raw JSON, PDF reports, Idaman document content and involvement samples.
- `SSM_MOCK_REMOTE_URL` / `SSM_MOCK_ADMIN_SYNC_KEY` / `SSM_MOCK_ADMIN_SYNC_SECRET` — push target and `admin_sync`-purpose credential for the local Sync Cases tool, `ssm:import-cases --push` and `ssm:import-involvements --push` (see above); unused otherwise.
- `SSM_GATEWAY_MOCK_TOKEN_TTL_SECONDS` — lifetime of bearer tokens issued by `POST /ssm-gateway/user/login` (defaults to `86400`); after expiry the FE config page shows the token as invalid and the operator logs in again.
- `SSM_GATEWAY_MOCK_REPORT_DELAY_SECONDS` — seconds after `cart/add-item` before `order/init-order-page` reports a `download_url` (defaults to `0`, i.e. immediately); set it to exercise the BE's AWAITING_PDF path.
- `SSM_GATEWAY_MOCK_INVOLVEMENTS_PATH` — optional override for the involvement fixture directory (defaults to `storage/app/ssm-gateway-fixtures/involvements`).
- `SSM_GATEWAY_MOCK_RECAPTCHA_SITEKEY` — sitekey rendered on `/ssm-gateway/login` (defaults to Google's always-pass reCAPTCHA v2 test key).
- `SSM_MOCK_WEBHOOK_INBOX_PATH` — optional override for the webhook-inbox directory (defaults to `storage/app/webhook-inbox`).
- `SSM_MOCK_WEBHOOK_INBOX_TIMEOUT_SECONDS` — how long an inbox in `timeout` response mode sleeps before answering 200 (defaults to `20`, past the BE's 15 s webhook timeout).
- `MOCK_PARTNER_TARGETS` — AIExe environments for the Mock Partner (JSON object, see "Mock Partner (AIExe SSO)"). Holds test-Partner key secrets: set it only in the deployment env.

## Admin UI and API credentials

Gateway requests authenticate against per-client `ApiClient` records (key + secret
pairs, expiring, revocable) stored in the database — there's no static shared secret
anymore.

- **Admin login** (`/login`): a single admin account, managed via a `ssm:make-admin`
  artisan command rather than self-registration.
  - Local dev: `php artisan ssm:make-admin {email} {password}`.
  - Release builds: `build-release.sh` runs this automatically (see `DEPLOY.md`),
    seeding the account into the shipped `database/database.sqlite` with an
    `ADMIN_EMAIL` / `ADMIN_PASSWORD` you pass in or that it generates.
- **Token management** (`/tokens`, requires login): generate and revoke the
  key/secret pairs that `infominaAI-BE` authenticates gateway requests with. A
  generated secret is shown only once, at creation time — copy it immediately and
  set it as `infominaAI-BE`'s `SSM_API_KEY` / `SSM_API_SECRET`.
- **Webhook inbox reads:** The same `admin_sync` credential also authorises `GET /admin-api/webhook-inbox/{slug}/events` (see "Webhook inbox").

## Deployment

See `DEPLOY.md` for the cPanel (no-SSH) deployment steps.
