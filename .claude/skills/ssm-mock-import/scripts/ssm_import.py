#!/usr/bin/env python3
"""Import real SSM entities (ROC / ROB / LLP) from production S3 into the ssm-mock.

Subcommands (run from the skill folder, inside its .venv):

    check-env                       env values set? S3 readable? admin_sync key accepted?
    scan REGNOS.txt [--idaman]      find each regNo's latest purchase in S3 -> work/plan.json
    build                           write case folders from the plan -> work/cases/<caseKey>/
    push --yes [--only KEY,...]     zip + POST each case to SSM_MOCK_REMOTE_URL/admin-api/cases

The case folder layout matches `php artisan ssm:import-cases` (SsmFixtureBuilder):
meta.json, {company|business|llp}-profile.json, report.pdf, idaman/list.json + {verId}.tiff.
"""

from __future__ import annotations

import argparse
import base64
import io
import json
import os
import re
import shutil
import sys
import unicodedata
import urllib.error
import urllib.request
import uuid
import zipfile
from dataclasses import dataclass, field
from datetime import datetime, timedelta, timezone
from pathlib import Path

SKILL_DIR = Path(__file__).resolve().parent.parent
DEFAULT_ENV_FILE = SKILL_DIR / ".env.local"
DEFAULT_WORK_DIR = SKILL_DIR / "work"

REQUIRED_ENV = [
    "SSM_S3_ACCESS_KEY_ID",
    "SSM_S3_SECRET_ACCESS_KEY",
    "SSM_S3_REGION",
    "SSM_S3_BUCKET",
    "SSM_MOCK_REMOTE_URL",
    "SSM_MOCK_ADMIN_SYNC_KEY",
    "SSM_MOCK_ADMIN_SYNC_SECRET",
]
SECRET_ENV = {"SSM_S3_ACCESS_KEY_ID", "SSM_S3_SECRET_ACCESS_KEY", "SSM_MOCK_ADMIN_SYNC_KEY", "SSM_MOCK_ADMIN_SYNC_SECRET"}

# The v2 profile products the mock serves, keyed by the S3 folder the BE writes them to.
PROFILE_ROOT = {
    "company": "getCompProfile",
    "business": "getBizProfile",
    "llp": "getLlpCurrentProfile",
}
# The BE uploads report.pdf just before the raw JSON; pair them by upload time.
PDF_PAIRING_WINDOW = timedelta(minutes=15)
USER_AGENT = "ssm-mock-import/1.0"
MY_TZ = timezone(timedelta(hours=8))


# --------------------------------------------------------------------------- env


def load_env(env_file: Path) -> dict[str, str]:
    """KEY=VALUE lines from env_file, overridden by real environment variables."""
    values: dict[str, str] = {}
    if env_file.is_file():
        for line in env_file.read_text().splitlines():
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            key, _, value = line.partition("=")
            value = value.strip()
            if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
                value = value[1:-1]
            values[key.strip()] = value
    for key in REQUIRED_ENV:
        if os.environ.get(key):
            values[key] = os.environ[key]
    return values


def mask(key: str, value: str) -> str:
    if not value:
        return "MISSING"
    if key in SECRET_ENV:
        return "set (hidden)"
    return value


def missing_env(env: dict[str, str]) -> list[str]:
    return [k for k in REQUIRED_ENV if not env.get(k)]


def s3_client(env: dict[str, str]):
    import boto3  # imported lazily so the pure helpers can be unit-tested without boto3

    return boto3.client(
        "s3",
        region_name=env["SSM_S3_REGION"],
        aws_access_key_id=env["SSM_S3_ACCESS_KEY_ID"],
        aws_secret_access_key=env["SSM_S3_SECRET_ACCESS_KEY"],
    )


# ------------------------------------------------------------------ pure helpers


def slugify(text: str) -> str:
    """Laravel Str::slug equivalent: the mock re-slugs the uploaded folder name with it."""
    text = text.replace("@", "-at-")
    text = unicodedata.normalize("NFKD", text).encode("ascii", "ignore").decode("ascii")
    text = re.sub(r"[-_]+", "-", text)
    text = re.sub(r"[^-a-zA-Z0-9\s]+", "", text.lower())
    text = re.sub(r"[-\s]+", "-", text)
    return text.strip("-")


def read_regnos(path: Path) -> list[str]:
    seen: dict[str, None] = {}
    for line in path.read_text().splitlines():
        value = line.split("#", 1)[0].strip().strip(",").strip()
        if value:
            seen.setdefault(value.upper(), None)
    return list(seen)


RAW_RE = re.compile(r"^ssm/(?P<uid>[^/]+)/(?P<type>company|business|llp)/raw/(?P<reg>.+)_[^_/]+\.json$")
PDF_RE = re.compile(r"^ssm/(?P<uid>[^/]+)/report/(?P<reg>.+)_[^_/]+\.pdf$")
IDAMAN_DOC_RE = re.compile(r"^ssm/(?P<uid>[^/]+)/idaman/(?P<reg>.+)_idaman_doc_(?P<ver>[^/]+)\.json$")
IDAMAN_LIST_RE = re.compile(r"^ssm/(?P<uid>[^/]+)/idaman/(?P<reg>.+)_idaman\.json$")


@dataclass
class S3Obj:
    key: str
    uid: str
    last_modified: datetime
    extra: dict = field(default_factory=dict)


@dataclass
class Found:
    raw: list[S3Obj] = field(default_factory=list)
    pdf: list[S3Obj] = field(default_factory=list)
    idaman_docs: list[S3Obj] = field(default_factory=list)
    idaman_lists: list[S3Obj] = field(default_factory=list)


def classify_keys(objects, wanted: set[str]) -> dict[str, Found]:
    """Bucket listed S3 objects ({Key, LastModified}) by regNo, keeping only wanted regNos."""
    found: dict[str, Found] = {}
    for obj in objects:
        key = obj["Key"]
        lm = obj["LastModified"]
        for regex, attr in (
            (IDAMAN_DOC_RE, "idaman_docs"),
            (IDAMAN_LIST_RE, "idaman_lists"),
            (RAW_RE, "raw"),
            (PDF_RE, "pdf"),
        ):
            m = regex.match(key)
            if not m:
                continue
            reg = m.group("reg").upper()
            if reg in wanted:
                extra = {}
                if attr == "raw":
                    extra["type"] = m.group("type")
                if attr == "idaman_docs":
                    extra["ver"] = m.group("ver")
                getattr(found.setdefault(reg, Found()), attr).append(S3Obj(key, m.group("uid"), lm, extra))
            break
    return found


def profile_name(entity_type: str, profile: dict) -> str | None:
    """Entity name from a v2 profile, or None when the JSON is not the v2 shape the mock serves."""
    root = profile.get(PROFILE_ROOT[entity_type])
    if not isinstance(root, dict):
        return None
    if entity_type == "company":
        name = (root.get("rocCompanyInfo") or {}).get("companyName")
    elif entity_type == "business":
        name = (root.get("robBusinessInfo") or {}).get("registrationName")
    else:
        name = ((root.get("llpCurrentProfile") or {}).get("llpBasicProfile") or {}).get("entityName")
    return name.strip() if isinstance(name, str) and name.strip() else None


def pair_pdf(raw: S3Obj, pdfs: list[S3Obj]) -> S3Obj | None:
    """The report uploaded by the same account closest in time to the raw JSON."""
    candidates = [
        p for p in pdfs if p.uid == raw.uid and abs(p.last_modified - raw.last_modified) <= PDF_PAIRING_WINDOW
    ]
    return min(candidates, key=lambda p: abs(p.last_modified - raw.last_modified), default=None)


def idaman_infos(listing: dict) -> list[dict]:
    """documentInfos entries from a stored get-image-list (getImageView) response."""
    view = listing.get("getImageView") or {}
    infos = (view.get("documentInfos") or {}).get("documentInfos") or []
    return [i for i in infos if isinstance(i, dict) and i.get("verId")]


def parse_doc_date(value: str) -> datetime:
    value = (value or "").strip()
    if re.fullmatch(r"\d{8}", value):
        return datetime(int(value[:4]), int(value[4:6]), int(value[6:8]), tzinfo=MY_TZ)
    parsed = datetime.fromisoformat(value.replace("Z", "+00:00"))
    return parsed if parsed.tzinfo else parsed.replace(tzinfo=MY_TZ)


def idaman_list_entry(reg_no: str, ver_id: str, form: str, document_date: str) -> dict:
    """Mirror SsmFixtureBuilder::assembleIdamanDocuments (the real gateway's documentInfos shape)."""
    date = parse_doc_date(document_date).astimezone(MY_TZ)
    ymd = date.strftime("%Y%m%d")
    return {
        "batchId": str(uuid.uuid4()),
        "comments": "",
        "companyNo": reg_no,
        "dateFiler": date.strftime("%Y-%m-%dT%H:%M:%S") + "+08:00",
        "documentDate": ymd,
        "formType": form,
        "imageName": f"{ver_id}.TIF",
        "receivedDate": ymd,
        "sourceData": "",
        "stateCode": "",
        "totalPage": "1",
        "verId": ver_id,
    }


def meta_json(meta: dict) -> str:
    """PHP json_encode(JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL, as SsmFixtureBuilder writes meta.json."""
    return json.dumps(meta, indent=4) + "\n"


def idaman_list_json(listing: list[dict]) -> str:
    """PHP json_encode(JSON_PRETTY_PRINT), as SsmFixtureBuilder writes idaman/list.json: "/" is escaped."""
    return json.dumps(listing, indent=4).replace("/", "\\/")  # "/" can only occur inside JSON strings


def zip_case(case_dir: Path, case_key: str) -> bytes:
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, "w", zipfile.ZIP_DEFLATED) as zf:
        for path in sorted(case_dir.rglob("*")):
            if path.is_file():
                zf.write(path, f"{case_key}/{path.relative_to(case_dir).as_posix()}")
    return buf.getvalue()


def multipart(field_name: str, filename: str, payload: bytes) -> tuple[bytes, str]:
    boundary = uuid.uuid4().hex
    body = (
        f"--{boundary}\r\n"
        f'Content-Disposition: form-data; name="{field_name}"; filename="{filename}"\r\n'
        "Content-Type: application/zip\r\n\r\n"
    ).encode() + payload + f"\r\n--{boundary}--\r\n".encode()
    return body, f"multipart/form-data; boundary={boundary}"


# ------------------------------------------------------------------------- http


def http(method: str, url: str, body: bytes | None = None, headers: dict | None = None, timeout=120):
    req = urllib.request.Request(url, data=body, method=method, headers={"User-Agent": USER_AGENT, **(headers or {})})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            return resp.status, resp.read()
    except urllib.error.HTTPError as e:
        return e.code, e.read()


def admin_headers(env: dict[str, str]) -> dict[str, str]:
    return {
        "x-Gateway-APIKey": env["SSM_MOCK_ADMIN_SYNC_KEY"],
        "x-Gateway-APISecret": env["SSM_MOCK_ADMIN_SYNC_SECRET"],
        "Accept": "application/json",
    }


def remote(env: dict[str, str]) -> str:
    return env["SSM_MOCK_REMOTE_URL"].rstrip("/")


def report_exists(env: dict[str, str], case_key: str) -> bool:
    status, _ = http("GET", f"{remote(env)}/reports/{case_key}.pdf", timeout=30)
    return status == 200


# --------------------------------------------------------------------- commands


def cmd_check_env(env: dict[str, str], args) -> int:
    print(f"env file: {args.env_file}{'' if Path(args.env_file).is_file() else '  (not found)'}")
    for key in REQUIRED_ENV:
        print(f"  {key:28} {mask(key, env.get(key, ''))}")
    missing = missing_env(env)
    if missing:
        print(f"\nFill in: {', '.join(missing)}  (see SKILL.md 'Setup')")
        return 1

    ok = True
    try:
        s3_client(env).list_objects_v2(Bucket=env["SSM_S3_BUCKET"], Prefix="ssm/", MaxKeys=1)
        print("S3: can list ssm/ in", env["SSM_S3_BUCKET"])
    except Exception as e:  # noqa: BLE001 - report any boto/network error plainly
        ok = False
        print(f"S3: FAILED ({type(e).__name__}: {e})")

    # Empty POST: 401 = key rejected, 422 = key accepted (bundle missing). Writes nothing.
    status, body = http("POST", f"{remote(env)}/admin-api/cases", b"", admin_headers(env), timeout=30)
    if status == 422:
        print("Mock: admin_sync key accepted by", remote(env))
    else:
        ok = False
        print(f"Mock: FAILED (HTTP {status}: {body[:200].decode(errors='replace')})")
    return 0 if ok else 1


def list_all(s3, bucket: str, prefix: str):
    pages = s3.get_paginator("list_objects_v2").paginate(Bucket=bucket, Prefix=prefix)
    count = 0
    for page in pages:
        for obj in page.get("Contents", []):
            count += 1
            if count % 20000 == 0:
                print(f"  ...listed {count} keys", file=sys.stderr)
            yield obj
    print(f"  listed {count} keys under {prefix}", file=sys.stderr)


def get_json(s3, bucket: str, key: str):
    return json.loads(s3.get_object(Bucket=bucket, Key=key)["Body"].read())


def cmd_scan(env: dict[str, str], args) -> int:
    if missing := missing_env(env):
        print(f"Missing env: {', '.join(missing)}. Run check-env.")
        return 1
    regnos = read_regnos(Path(args.regnos))
    if not regnos:
        print("No regNos in", args.regnos)
        return 1
    bucket = env["SSM_S3_BUCKET"]
    s3 = s3_client(env)
    prefix = f"ssm/{args.user_id}/" if args.user_id else "ssm/"
    print(f"Scanning s3://{bucket}/{prefix} for {len(regnos)} regNo(s)...", file=sys.stderr)
    found = classify_keys(list_all(s3, bucket, prefix), set(regnos))

    entries = []
    for reg in regnos:
        f = found.get(reg, Found())
        entry = {"regNo": reg, "status": "not_found", "notes": []}
        entries.append(entry)
        if not f.raw:
            entry["notes"].append("no profile purchase in S3 (never bought, or bought under another regNo format)")
            continue

        chosen = None
        for raw in sorted(f.raw, key=lambda o: o.last_modified, reverse=True):
            etype = raw.extra["type"]
            try:
                name = profile_name(etype, get_json(s3, bucket, raw.key))
            except Exception as e:  # noqa: BLE001
                entry["notes"].append(f"skipped unreadable {raw.key}: {e}")
                continue
            if name:
                chosen = (raw, etype, name)
                break
            entry["notes"].append(f"skipped {raw.key}: not the v2 {etype} profile shape (old v1 product?)")
        if not chosen:
            entry["status"] = "no_v2_profile"
            continue

        raw, etype, name = chosen
        pdf = pair_pdf(raw, f.pdf)
        case_key = slugify(name) or slugify(reg)
        entry.update(
            status="ok",
            entityType=etype,
            companyName=name,
            caseKey=case_key,
            rawKey=raw.key,
            rawLastModified=raw.last_modified.isoformat(),
            pdfKey=pdf.key if pdf else None,
            idaman=[],
        )
        if not pdf:
            entry["notes"].append("no report PDF found next to the profile; case will have no report.pdf")

        if args.idaman:
            entry["idaman"] = scan_idaman(s3, bucket, f, entry["notes"])

        entry["existsOnMock"] = report_exists(env, case_key)

    keys = [e["caseKey"] for e in entries if e["status"] == "ok"]
    for e in entries:
        if e["status"] == "ok" and keys.count(e["caseKey"]) > 1:
            e["notes"].append(f"case key {e['caseKey']} is shared with another regNo in this list; the later one wins")

    work = Path(args.work_dir)
    work.mkdir(parents=True, exist_ok=True)
    plan = {"createdAt": datetime.now(timezone.utc).isoformat(), "bucket": bucket, "entries": entries}
    (work / "plan.json").write_text(json.dumps(plan, indent=2) + "\n")
    print_plan(plan)
    print(f"\nPlan written to {work / 'plan.json'}")
    return 0


def scan_idaman(s3, bucket: str, f: Found, notes: list[str]) -> list[dict]:
    meta: dict[str, dict] = {}
    for listing in sorted(f.idaman_lists, key=lambda o: o.last_modified):  # newest listing wins
        try:
            for info in idaman_infos(get_json(s3, bucket, listing.key)):
                meta[str(info["verId"])] = info
        except Exception as e:  # noqa: BLE001
            notes.append(f"skipped unreadable Idaman list {listing.key}: {e}")
    docs: dict[str, S3Obj] = {}
    for doc in sorted(f.idaman_docs, key=lambda o: o.last_modified):
        docs[doc.extra["ver"]] = doc
    out = []
    for ver, doc in sorted(docs.items()):
        info = meta.get(ver)
        if info:
            form, date = str(info.get("formType", "")), str(info.get("documentDate", ""))
        else:
            form, date = "", doc.last_modified.astimezone(MY_TZ).strftime("%Y%m%d")
            notes.append(f"Idaman {ver}: no list entry found, form unknown, date taken from upload time")
        out.append({"verId": ver, "form": form, "documentDate": date, "key": doc.key})
    if not out:
        notes.append("no purchased Idaman documents in S3")
    return out


def print_plan(plan: dict) -> None:
    ok = [e for e in plan["entries"] if e["status"] == "ok"]
    print(f"\n{len(ok)} of {len(plan['entries'])} regNo(s) importable\n")
    print(f"{'regNo':14} {'status':14} {'type':9} {'pdf':4} {'idaman':6} {'on mock':8} caseKey / name")
    for e in plan["entries"]:
        if e["status"] == "ok":
            print(
                f"{e['regNo']:14} {e['status']:14} {e['entityType']:9} {'yes' if e['pdfKey'] else 'NO':4} "
                f"{len(e['idaman']):<6} {'REPLACE' if e['existsOnMock'] else 'new':8} {e['caseKey']} / {e['companyName']}"
            )
        else:
            print(f"{e['regNo']:14} {e['status']:14}")
        for note in e["notes"]:
            print(f"{'':16}- {note}")


def load_plan(work: Path) -> dict:
    path = work / "plan.json"
    if not path.is_file():
        raise SystemExit(f"No {path}. Run scan first.")
    return json.loads(path.read_text())


def cmd_build(env: dict[str, str], args) -> int:
    work = Path(args.work_dir)
    plan = load_plan(work)
    s3 = s3_client(env)
    bucket = plan["bucket"]
    cases = work / "cases"
    failures = 0
    for e in plan["entries"]:
        if e["status"] != "ok":
            continue
        case_dir = cases / e["caseKey"]
        try:
            build_case(s3, bucket, e, case_dir)
            extra = f", {len(e['idaman'])} Idaman" if e["idaman"] else ""
            print(f"built {case_dir.relative_to(work)} ({e['entityType']}{', pdf' if e['pdfKey'] else ''}{extra})")
        except Exception as ex:  # noqa: BLE001
            failures += 1
            shutil.rmtree(case_dir, ignore_errors=True)
            print(f"FAILED {e['regNo']}: {type(ex).__name__}: {ex}")
    return 1 if failures else 0


def build_case(s3, bucket: str, e: dict, case_dir: Path) -> None:
    shutil.rmtree(case_dir, ignore_errors=True)
    case_dir.mkdir(parents=True)

    def fetch(key: str) -> bytes:
        return s3.get_object(Bucket=bucket, Key=key)["Body"].read()

    (case_dir / f"{e['entityType']}-profile.json").write_bytes(fetch(e["rawKey"]))
    if e.get("pdfKey"):
        (case_dir / "report.pdf").write_bytes(fetch(e["pdfKey"]))
    meta = {"regNo": e["regNo"], "companyName": e["companyName"], "entityType": e["entityType"]}
    (case_dir / "meta.json").write_text(meta_json(meta))

    if e.get("idaman"):
        idaman_dir = case_dir / "idaman"
        idaman_dir.mkdir()
        listing = []
        for doc in e["idaman"]:
            envelope = json.loads(fetch(doc["key"]))
            content = (envelope.get("getImage") or {}).get("docContent")
            if not isinstance(content, str) or not content:
                raise RuntimeError(f"Idaman {doc['verId']}: stored get-image JSON has no docContent")
            (idaman_dir / f"{doc['verId']}.tiff").write_bytes(base64.b64decode(content))
            listing.append(idaman_list_entry(e["regNo"], doc["verId"], doc["form"], doc["documentDate"]))
        (idaman_dir / "list.json").write_text(idaman_list_json(listing))


def cmd_push(env: dict[str, str], args) -> int:
    work = Path(args.work_dir)
    cases = work / "cases"
    dirs = sorted(d for d in cases.iterdir() if d.is_dir()) if cases.is_dir() else []
    if args.only:
        wanted = {k.strip() for k in args.only.split(",") if k.strip()}
        dirs = [d for d in dirs if d.name in wanted]
    if not dirs:
        print("Nothing to push. Run build first.")
        return 1
    if not args.yes:
        print(f"Would push {len(dirs)} case(s) to {remote(env)}: {', '.join(d.name for d in dirs)}")
        print("Re-run with --yes once the user has approved the build report.")
        return 1

    failures = 0
    for case_dir in dirs:
        key = case_dir.name
        body, ctype = multipart("bundle", "case.zip", zip_case(case_dir, key))
        status, resp = http(
            "POST", f"{remote(env)}/admin-api/cases", body, {**admin_headers(env), "Content-Type": ctype}
        )
        if status != 200:
            failures += 1
            print(f"FAILED {key}: HTTP {status} {resp[:300].decode(errors='replace')}")
            continue
        verified = ""
        if (case_dir / "report.pdf").is_file():
            verified = ", report served" if report_exists(env, key) else ", WARNING report not served"
        print(f"pushed {key}{verified}")
        if not args.keep:
            shutil.rmtree(case_dir)  # real company data: do not leave it on disk
    if failures:
        print(f"{failures} of {len(dirs)} case(s) failed; their folders are kept under {cases}")
    return 1 if failures else 0


def cmd_clean(env: dict[str, str], args) -> int:
    work = Path(args.work_dir)
    shutil.rmtree(work, ignore_errors=True)
    print("removed", work)
    return 0


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--env-file", default=str(DEFAULT_ENV_FILE))
    parser.add_argument("--work-dir", default=str(DEFAULT_WORK_DIR))
    sub = parser.add_subparsers(dest="command", required=True)
    sub.add_parser("check-env")
    scan = sub.add_parser("scan")
    scan.add_argument("regnos", help="text file, one regNo per line (# comments allowed)")
    scan.add_argument("--idaman", action="store_true", help="also include purchased Idaman documents")
    scan.add_argument("--user-id", help="only scan ssm/<userId>/ (faster when the buyer is known)")
    sub.add_parser("build")
    push = sub.add_parser("push")
    push.add_argument("--yes", action="store_true", help="confirm the push (ask the user first)")
    push.add_argument("--only", help="comma-separated case keys to push")
    push.add_argument("--keep", action="store_true", help="keep local case folders after a successful push")
    sub.add_parser("clean")
    args = parser.parse_args(argv)

    env = load_env(Path(args.env_file))
    handlers = {"check-env": cmd_check_env, "scan": cmd_scan, "build": cmd_build, "push": cmd_push, "clean": cmd_clean}
    return handlers[args.command](env, args)


if __name__ == "__main__":
    sys.exit(main())
