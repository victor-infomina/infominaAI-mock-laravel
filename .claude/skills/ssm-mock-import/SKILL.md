---
name: ssm-mock-import
description: Use when someone wants to add, upload, import or refresh real SSM entities (ROC company, ROB business, LLP) in the ssm-mock from a list of registration numbers, optionally with their Idaman documents, or asks how to get new SSM test data into ssm-mock.xandarcraft.com.
---

# Import SSM entities into the ssm-mock

Turns a list of registration numbers into ssm-mock cases. It finds each entity's latest
real purchase in production S3, builds the case folder the mock serves, and pushes it to the
deployed mock (`POST /admin-api/cases`). Python only: no PHP, no BE database access.

Everything below runs from this skill's folder:

```bash
cd .claude/skills/ssm-mock-import        # inside infominaAI-ssm-mock
```

Commands below use `$PY`; set it first with `PY=.venv/bin/python` (Windows: `.venv\Scripts\python`).

## Setup (once per machine)

1. Python 3.10+ and the one dependency:

   ```bash
   python3 -m venv .venv
   .venv/bin/pip install -r requirements.txt
   ```

2. Create the env file and fill in the blanks:

   ```bash
   cp .env.example .env.local
   ```

   | Variable | What to put | Where it comes from |
   |---|---|---|
   | `SSM_S3_ACCESS_KEY_ID` | AWS access key | Team lead. Read access to the production bucket is enough |
   | `SSM_S3_SECRET_ACCESS_KEY` | AWS secret | Same as above |
   | `SSM_S3_REGION` | `ap-southeast-5` | Pre-filled |
   | `SSM_S3_BUCKET` | `infomina-ai-production` | Pre-filled |
   | `SSM_MOCK_REMOTE_URL` | `https://ssm-mock.xandarcraft.com` | Pre-filled |
   | `SSM_MOCK_ADMIN_SYNC_KEY` | your admin_sync key | Log in to the mock's `/tokens` page, create a token with purpose `admin_sync`. The key and secret are shown once |
   | `SSM_MOCK_ADMIN_SYNC_SECRET` | your admin_sync secret | Same as above |

   `.env.local` is gitignored. Values exported in the shell override it.

3. Verify:

   ```bash
   $PY scripts/ssm_import.py check-env
   ```

   It prints which values are set (secrets as `set (hidden)`), lists one S3 key, and sends an
   empty upload to the mock: `admin_sync key accepted` means the credential works. Nothing is
   written anywhere.

**Agent:** when a value is missing, tell the user which variable and where it comes from (table
above). Never ask them to paste a secret into the chat, and never print, `cat` or echo `.env.local`.

## Import workflow

1. **List** the regNos, one per line, in `work/regnos.txt` (`mkdir -p work` first; `#` comments allowed). New 12-digit
   numbers work best. The S3 file names use whatever number the buyer searched with, so an
   old-format number only matches purchases made with that exact old number.

2. **Scan** (add `--idaman` to include purchased Idaman documents):

   ```bash
   $PY scripts/ssm_import.py scan work/regnos.txt [--idaman] [--user-id <BE user id>]
   ```

   Lists every key under `ssm/` once (all accounts; `--user-id` limits it to one account's folder
   and is much faster), picks the newest v2 profile per regNo, pairs the report PDF uploaded with
   it, and writes `work/plan.json`. The printed table is the report to show the user:

   | Column / status | Meaning |
   |---|---|
   | `ok` | Importable |
   | `not_found` | Nobody bought it in prod (or bought it under another regNo format). Cannot be imported this way |
   | `no_v2_profile` | Only old v1-shape purchases exist. The mock cannot serve those |
   | `pdf NO` | Imports without `report.pdf` |
   | `on mock REPLACE` | A case with that key already exists; pushing replaces it |

3. **Build** the case folders locally (the dry run):

   ```bash
   $PY scripts/ssm_import.py build
   ```

   Writes `work/cases/<caseKey>/` (`meta.json`, `<type>-profile.json`, `report.pdf`,
   `idaman/list.json` + `<verId>.tiff`).

4. **Ask the user before pushing.** Show the scan table, the build output and every `REPLACE`
   line, and wait for an explicit yes. The deployed mock is shared by the whole team and the
   BE dev environment.

5. **Push** once approved:

   ```bash
   $PY scripts/ssm_import.py push --yes [--only key1,key2]
   ```

   Each case is zipped and posted, then `GET /reports/<caseKey>.pdf` is checked. Pushed case
   folders are deleted locally; failed ones are kept for a retry.

6. **Clean up** and record:

   ```bash
   $PY scripts/ssm_import.py clean        # removes work/ (plan, regNos, any leftover cases)
   ```

   Then tell the user to add the new entities (and Idaman verIds/forms) to the Confluence page
   "SSM mock: available entities (LLP / ROC / ROB), Idaman documents and PIR samples".

## Rules

- `work/` holds real company data. It is gitignored; never copy it into the repo, a ticket or a chat.
- Never push without the user's yes on this run's report, even if they approved a previous run.
- A case's `meta.json` regNo and name may deliberately differ from its profile in existing
  hand-made cases (it avoids exposing real data). Do not "fix" those when you see them.
- Director / shareholder / secretary (PIR) samples are a different import: see
  `php artisan ssm:import-involvements` in the repo `README.md`.

## Troubleshooting

| Symptom | Cause / fix |
|---|---|
| `check-env` S3 `AccessDenied` | Key lacks `s3:ListBucket` / `s3:GetObject` on `infomina-ai-production` |
| `check-env` mock `HTTP 401` | Wrong key/secret, or the token's purpose is not `admin_sync` |
| Scan is slow | Listing all of `ssm/` takes minutes; pass `--user-id` when the buying account is known |
| `pdf NO` but a report exists | The PDF was uploaded more than 15 min from the profile, or by another account; the case still imports |
| Idaman `form unknown` note | The doc's list entry was not saved; the doc imports with an empty form type |
| Same `caseKey` for two regNos | Two entities share a name; the later one overwrites the earlier one. Push them separately with `--only` and decide which to keep |
