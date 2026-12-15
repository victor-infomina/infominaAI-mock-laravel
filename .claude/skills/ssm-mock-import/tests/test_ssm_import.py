"""Unit tests for the pure helpers. Run: python -m unittest discover -s tests (from the skill folder)."""

import io
import json
import sys
import unittest
import zipfile
from datetime import datetime, timedelta, timezone
from pathlib import Path
from tempfile import TemporaryDirectory

sys.path.insert(0, str(Path(__file__).resolve().parent.parent / "scripts"))

import ssm_import as m  # noqa: E402

T0 = datetime(2026, 11, 18, 10, 0, tzinfo=timezone.utc)


def obj(key, minutes=0):
    return {"Key": key, "LastModified": T0 + timedelta(minutes=minutes)}


class SlugifyTest(unittest.TestCase):
    def test_matches_laravel_str_slug(self):
        cases = {
            "1ST WELL PHARMACY PLT": "1st-well-pharmacy-plt",
            "A & B SDN. BHD.": "a-b-sdn-bhd",
            "  TEOH  CONSULTANCY  ": "teoh-consultancy",
            "ABC_DEF--GHI": "abc-def-ghi",
            "X@Y TRADING": "x-at-y-trading",
            "CAFÉ (M) SDN BHD": "cafe-m-sdn-bhd",
        }
        for name, slug in cases.items():
            self.assertEqual(m.slugify(name), slug, name)


class ReadRegnosTest(unittest.TestCase):
    def test_dedupes_uppercases_and_skips_comments(self):
        with TemporaryDirectory() as d:
            p = Path(d) / "r.txt"
            p.write_text("# list\n201901021468\n\n1234567-x\n201901021468  # dup\n202104001175,\n")
            self.assertEqual(m.read_regnos(p), ["201901021468", "1234567-X", "202104001175"])


class ClassifyKeysTest(unittest.TestCase):
    def test_buckets_by_regno_and_kind(self):
        objects = [
            obj("ssm/u1/company/raw/201901021468_20261118100000.json"),
            obj("ssm/u2/business/raw/201703098094_20261118.json"),
            obj("ssm/u1/report/201901021468_REQ123.pdf"),
            obj("ssm/u1/idaman/201901021468_idaman.json"),
            obj("ssm/u1/idaman/201901021468_idaman_doc_5326625.json"),
            obj("ssm/u1/idaman/markdown/201901021468_idaman_doc_5326625_20261118.md"),
            obj("ssm/u1/company/raw/999999999999_20261118.json"),  # not wanted
            obj("ssm/u1/company/transform/201901021468.json"),  # not a raw profile
        ]
        found = m.classify_keys(objects, {"201901021468", "201703098094"})
        a = found["201901021468"]
        self.assertEqual([o.key for o in a.raw], ["ssm/u1/company/raw/201901021468_20261118100000.json"])
        self.assertEqual(a.raw[0].extra["type"], "company")
        self.assertEqual(len(a.pdf), 1)
        self.assertEqual([o.extra["ver"] for o in a.idaman_docs], ["5326625"])
        self.assertEqual(len(a.idaman_lists), 1)
        self.assertEqual(found["201703098094"].raw[0].extra["type"], "business")
        self.assertNotIn("999999999999", found)

    def test_matching_is_case_insensitive(self):
        found = m.classify_keys([obj("ssm/u1/company/raw/1234567-x_2026.json")], {"1234567-X"})
        self.assertIn("1234567-X", found)


class ProfileNameTest(unittest.TestCase):
    def test_reads_each_v2_shape(self):
        self.assertEqual(
            m.profile_name("company", {"getCompProfile": {"rocCompanyInfo": {"companyName": "ACME SDN BHD "}}}),
            "ACME SDN BHD",
        )
        self.assertEqual(
            m.profile_name("business", {"getBizProfile": {"robBusinessInfo": {"registrationName": "DIU TRADING"}}}),
            "DIU TRADING",
        )
        llp = {"getLlpCurrentProfile": {"llpCurrentProfile": {"llpBasicProfile": {"entityName": "X PLT"}}}}
        self.assertEqual(m.profile_name("llp", llp), "X PLT")

    def test_rejects_other_shapes(self):
        self.assertIsNone(m.profile_name("company", {"companyInfo": {"companyName": "OLD V1"}}))
        self.assertIsNone(m.profile_name("company", {"getCompProfile": {"rocCompanyInfo": {"companyName": ""}}}))


class PairPdfTest(unittest.TestCase):
    def test_picks_same_user_closest_in_time(self):
        raw = m.S3Obj("raw", "u1", T0)
        pdfs = [
            m.S3Obj("far", "u1", T0 - timedelta(minutes=30)),
            m.S3Obj("near", "u1", T0 - timedelta(seconds=20)),
            m.S3Obj("other-user", "u2", T0),
        ]
        self.assertEqual(m.pair_pdf(raw, pdfs).key, "near")

    def test_none_outside_window(self):
        raw = m.S3Obj("raw", "u1", T0)
        self.assertIsNone(m.pair_pdf(raw, [m.S3Obj("old", "u1", T0 - timedelta(hours=2))]))


class IdamanTest(unittest.TestCase):
    def test_list_entry_matches_php_builder(self):
        e = m.idaman_list_entry("201901021468", "5326625", "557", "20250630")
        self.assertEqual(e["documentDate"], "20250630")
        self.assertEqual(e["receivedDate"], "20250630")
        self.assertEqual(e["dateFiler"], "2025-06-30T00:00:00+08:00")
        self.assertEqual(e["imageName"], "5326625.TIF")
        self.assertEqual(e["companyNo"], "201901021468")
        self.assertEqual(e["totalPage"], "1")

    def test_accepts_iso_dates(self):
        self.assertEqual(m.idaman_list_entry("r", "v", "f", "2025-06-30")["documentDate"], "20250630")

    def test_infos_from_listing(self):
        listing = {"getImageView": {"documentInfos": {"documentInfos": [{"verId": "1", "formType": "557"}, {}]}}}
        self.assertEqual(m.idaman_infos(listing), [{"verId": "1", "formType": "557"}])


class PhpJsonTest(unittest.TestCase):
    """Byte-for-byte match with SsmFixtureBuilder's json_encode flags."""

    def test_meta_escapes_unicode_but_not_slashes(self):
        # JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES, plus PHP_EOL
        out = m.meta_json({"regNo": "1/2", "companyName": "CAF\u00c9 \u2013 A", "entityType": "company"})
        self.assertEqual(
            out,
            '{\n    "regNo": "1/2",\n    "companyName": "CAF\\u00c9 \\u2013 A",\n    "entityType": "company"\n}\n',
        )

    def test_idaman_list_escapes_slashes_and_unicode(self):
        # JSON_PRETTY_PRINT only, no trailing newline
        out = m.idaman_list_json([{"formType": "24/58", "comments": "\u00e9"}])
        self.assertEqual(out, '[\n    {\n        "formType": "24\\/58",\n        "comments": "\\u00e9"\n    }\n]')


class ZipTest(unittest.TestCase):
    def test_single_top_level_dir(self):
        with TemporaryDirectory() as d:
            case = Path(d) / "acme"
            (case / "idaman").mkdir(parents=True)
            (case / "meta.json").write_text(json.dumps({"regNo": "1"}))
            (case / "idaman" / "list.json").write_text("[]")
            names = zipfile.ZipFile(io.BytesIO(m.zip_case(case, "acme-sdn-bhd"))).namelist()
            self.assertEqual(sorted(names), ["acme-sdn-bhd/idaman/list.json", "acme-sdn-bhd/meta.json"])


class EnvTest(unittest.TestCase):
    def test_loads_file_strips_quotes_and_masks_secrets(self):
        with TemporaryDirectory() as d:
            p = Path(d) / ".env.local"
            p.write_text('# c\nSSM_S3_BUCKET="b"\nSSM_MOCK_ADMIN_SYNC_SECRET=s3cr3t\n')
            env = m.load_env(p)
            self.assertEqual(env["SSM_S3_BUCKET"], "b")
            self.assertEqual(m.mask("SSM_MOCK_ADMIN_SYNC_SECRET", env["SSM_MOCK_ADMIN_SYNC_SECRET"]), "set (hidden)")
            self.assertIn("SSM_S3_REGION", m.missing_env(env))


if __name__ == "__main__":
    unittest.main()
