# Deploying to cPanel Shared Hosting (no SSH)

## 1. Build the release

    cd infominaAI-ssm-mock
    ./build-release.sh

The script scans the repo root for release env files (`.env.*`, except `.env.example`;
`.env` itself is the local dev config and is never offered) and asks which one to load.
Keep the per-deployment settings in a gitignored file such as `.env.production`:

    APP_URL=https://<your-domain>
    SENANGPAY_SECRET_KEYS='localhost=<local BE key>;dev-aiexe.infomina.ai=<dev BE key>'
    ADMIN_EMAIL=<admin login>
    ADMIN_PASSWORD=<admin password>

Values already exported in the shell win over the file, so
`APP_URL=https://other ./build-release.sh` still overrides. For scripted builds pass
`RELEASE_ENV_FILE=.env.production` to skip the prompt, or `RELEASE_ENV_FILE=none` to use
the shell environment only. `DRY_RUN=1` prints the resolved settings (secrets masked) and
exits without building.

Requires `php`, `composer`, `npm`, `zip`, `git`, `openssl` on your machine. It runs the
test suite, vendors production dependencies, builds frontend assets, generates `APP_KEY`,
migrates a fresh `database/database.sqlite` and seeds the single admin account (via
`php artisan ssm:make-admin`) — all *inside* the build directory, before zipping, since
the cPanel target has no SSH access to run these afterward. It then writes
`release/ssm-mock-release-<timestamp>.zip` (gitignored). Only committed changes are
packaged — commit first.

The generated `ADMIN_EMAIL` / `ADMIN_PASSWORD` are printed at the end; save them for
step 4 — they log into the admin UI, not `infominaAI-BE`. Pass your own instead of a
random password with `ADMIN_EMAIL=... ADMIN_PASSWORD=... APP_URL=... ./build-release.sh`.

To also enable the payment gateway mock (see `README.md`), pass its env at build time so
it lands in the baked `.env` (the cPanel target has no shell to add it afterward):

    SENANGPAY_SECRET_KEYS='localhost=<local BE key>;dev-aiexe.infomina.ai=<dev BE key>;staging-aiexe.infomina.ai=<staging BE key>' \
    APP_URL=https://<your-domain> ./build-release.sh

Only the listed frontend hosts can use the payment mock, and each is signed with its own
BE's key, so one deployment serves local, dev and staging. `MOCK_REDIRECT_URL` may be
added as a fallback for callers that send no `Origin`/`Referer`; the browser flow does
not need it.

To give the Mock Partner page its AIExe environments, pass `MOCK_PARTNER_TARGETS` the same
way (the cPanel target has no shell, and every upgrade replaces `.env`, so it must be baked
in at build time). It is one JSON object keyed by target name (format in the README's "Mock
Partner (AIExe SSO)" section), in the release env file or the shell:

    MOCK_PARTNER_TARGETS='{"dev":{"label":"AIExe dev","fe_url":"https://...","api_url":"https://...","sign_host":"...","public_id":"...","key_id":"...","secret":"...","clash_email":"..."}}' \
    APP_URL=https://<your-domain> ./build-release.sh

The script refuses to build if the value is not a valid JSON object or contains a single
quote, writes it single-quoted into `.env`, and never prints it (`DRY_RUN=1` shows only
`<set, N targets>`). Unset, the build warns and the page lists no environments.

## 1b. Upgrading an existing deployment

The zip contains a **fresh** `database/database.sqlite` (empty API-credential table, new
admin password) and a new `.env`. Extracting it over a live install therefore wipes every
credential generated at `/tokens`, and `infominaAI-BE`'s `SSM_API_KEY`/`SSM_API_SECRET`
stop working. Before extracting:

1. In File Manager, rename the live `~/laravel-ssm-mock/database/database.sqlite` to
   `database.sqlite.keep`.
2. Extract the new zip over the folder.
3. Delete the freshly extracted `database/database.sqlite` and rename
   `database.sqlite.keep` back. Existing credentials and the admin login keep working;
   the admin password printed by the build is then irrelevant.
4. Case folders under `storage/app/*-fixtures/cases/` that were added on the server are
   untouched by the extract (only same-named committed files are overwritten).

If a release adds migrations, run them by uploading the zip's fresh sqlite instead and
re-generating credentials — or diff the two schemas first; there is no shell to run
`php artisan migrate` on the host.

The webhook inbox (`README.md` → "Webhook inbox") stores everything under
`storage/app/webhook-inbox/`, which the extract leaves untouched like the case folders —
no schema change, nothing to migrate, and the inbox tokens survive the upgrade. Delete that
folder if you want a clean inbox after an upgrade.

## 2. Upload and extract

1. In cPanel File Manager, create a folder **outside** `public_html`, e.g. `~/laravel-ssm-mock/`.
2. Upload the zip into it and extract — `~/laravel-ssm-mock/app`, `~/laravel-ssm-mock/vendor`,
   `~/laravel-ssm-mock/public`, etc. should exist afterward.

## 3. Point a subdomain at `public/`

In cPanel > Domains (or Subdomains), create/edit the subdomain for `APP_URL` and set its
**Document Root** to `~/laravel-ssm-mock/public`. No file copying or path editing needed.

## 4. Generate an API credential and point infominaAI-BE at the mock

1. Log into `https://<your-domain>/login` with the `ADMIN_EMAIL` / `ADMIN_PASSWORD`
   printed at the end of step 1.
2. Go to `/tokens` and generate a new API credential pair — this is what gateway
   requests actually authenticate against (the admin login itself is only for the
   `/tokens` UI).
3. Set, in infominaAI-BE's env:

       SSM_API_URL=https://<your-domain>/
       SSM_API_KEY=<key from the token you just generated>
       SSM_API_SECRET=<secret from the token you just generated>

   The secret is only shown once at generation time — copy it immediately.

4a. **(Optional) Point infominaAI-BE's payment gateway at the payment mock.** In the
target BE's database:

    update payment_gateway set url='https://<your-domain>'
     where name='senangpay' and environment='sandbox';

Revert by setting `url` back to `https://sandbox.senangpay.my`. The BE reads this row per
purchase, no restart needed. Never do this on the `live` row / a production BE.

4b. **(Optional) Enable the Sync Cases tool for this deployment.** If you'll be adding
cases via the local Sync Cases admin UI (`/admin/sync-cases`, see `README.md`) instead
of manual FTP uploads, generate a second credential here for it to push against:

1. While still logged into `https://<your-domain>/tokens` on this **deployed**
   instance, generate another API credential, this time selecting `admin_sync` as
   the purpose (rather than the default `gateway`). This is the credential the
   receiving `POST /admin-api/cases` endpoint on this instance checks.
2. On your **local** machine, running this same app with `APP_ENV=local` against
   the dev DB/S3 (see `README.md`'s "Environment variables"), set in its `.env`:

       SSM_MOCK_REMOTE_URL=https://<your-domain>/
       SSM_MOCK_ADMIN_SYNC_KEY=<key from the admin_sync credential you just generated>
       SSM_MOCK_ADMIN_SYNC_SECRET=<secret from the admin_sync credential you just generated>

   Local Sync Cases requests will now push case bundles to this deployed instance.

## 5. Adding a new case afterward

**Preferred:** use the local Sync Cases tool (`/admin/sync-cases`, requires the
`APP_ENV=local` setup and `SSM_MOCK_REMOTE_URL`/`SSM_MOCK_ADMIN_SYNC_KEY`/
`SSM_MOCK_ADMIN_SYNC_SECRET` from step 4b above) — search for the entity, pick Idaman
documents, and click Sync; it lands directly on this deployed instance via
`POST /admin-api/cases`, no FTP or redeploy needed. See `README.md` for the full flow.

**Fallback (manual FTP/File Manager):** upload a new folder under
`storage/app/ssm-fixtures/cases/{caseKey}/` via FTP/File Manager (see `README.md` for
the folder contents). No rebuild or redeploy of app code is needed either way.

## 6. If permissions get reset

If you hit permission errors after extracting, set `storage/` and `bootstrap/cache/` to
`775` (recursively) via File Manager — `build-release.sh` sets this before zipping, but
some extractors don't preserve it.

## Appendix: fixed `public_html`, no custom document root

If your hosting can't point a subdomain at an arbitrary folder, the app must live outside
`public_html` with only `public/index.php` + `public/.htaccess` exposed, their `require`
paths rewritten to absolute paths:

1. Copy `~/laravel-ssm-mock/public/index.php` and `~/laravel-ssm-mock/public/.htaccess`
   into `public_html/` (or `public_html/ssm-mock/` if sharing the domain with another app).
2. Edit the copied `index.php`: change

       require __DIR__.'/../vendor/autoload.php';

   to

       require '/home/<cpanel-username>/laravel-ssm-mock/vendor/autoload.php';

   and change

       $app = require_once __DIR__.'/../bootstrap/app.php';

   to

       $app = require_once '/home/<cpanel-username>/laravel-ssm-mock/bootstrap/app.php';

3. Set `APP_URL` in `.env` to the actual public URL (e.g. `https://<domain>/ssm-mock`),
   matching wherever you copied `index.php` to.
