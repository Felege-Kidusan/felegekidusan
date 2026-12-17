"""Byte-range resume contract for GET /app/download.

Two layers, per the update-workflow research:
  * RangeFunctionTests — executes the pure resolver (api/v1/core/http_range.php)
    against RFC 7233 cases: open/closed/suffix ranges, clamping,
    unsatisfiable positions, malformed and multi-range headers, and the
    If-Range validator rules that keep a resume from stitching two releases.
  * RangeWiringTests — pins the route wiring the resolver depends on:
    Accept-Ranges/ETag/206/416 output, the split rate limiter (fresh vs
    continuation), telemetry limited to full representations, and the
    existing keyed-UTC ip_hash block that must not regress.
"""
import json
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HELPER = ROOT / "api/v1/core/http_range.php"
ROUTE = ROOT / "api/v1/routes/app.php"

ETAG = "e" * 64


def full(size):
    return {"mode": "full", "start": 0, "length": size}


def partial(start, length):
    return {"mode": "partial", "start": start, "length": length}


def unsat():
    return {"mode": "unsatisfiable", "start": 0, "length": 0}


# (Range, If-Range, size, etag, expected)
CASES = [
    # No range → full representation
    ("", "", 100, ETAG, full(100)),
    ("   ", "", 100, ETAG, full(100)),
    # Open, closed and suffix ranges
    ("bytes=0-", "", 100, ETAG, partial(0, 100)),
    ("bytes=10-", "", 100, ETAG, partial(10, 90)),
    ("bytes=10-19", "", 100, ETAG, partial(10, 10)),
    ("bytes=0-0", "", 100, ETAG, partial(0, 1)),
    ("bytes=-20", "", 100, ETAG, partial(80, 20)),
    ("bytes=-200", "", 100, ETAG, partial(0, 100)),   # suffix > size → clamp
    ("bytes=0-999", "", 100, ETAG, partial(0, 100)),  # end clamped to size-1
    # Unsatisfiable positions → 416
    ("bytes=100-", "", 100, ETAG, unsat()),
    ("bytes=500-", "", 100, ETAG, unsat()),
    ("bytes=-0", "", 100, ETAG, unsat()),
    # Malformed / multi-range / invalid spec → ignore header, full 200
    ("bytes=abc", "", 100, ETAG, full(100)),
    ("bytes=", "", 100, ETAG, full(100)),
    ("bytes=0-9,20-29", "", 100, ETAG, full(100)),
    ("bytes=50-40", "", 100, ETAG, full(100)),
    ("items=0-9", "", 100, ETAG, full(100)),
    # If-Range: only an exact current validator enables resuming
    ("bytes=10-", '"' + ETAG + '"', 100, ETAG, partial(10, 90)),
    ("bytes=10-", ETAG, 100, ETAG, partial(10, 90)),
    ("bytes=10-", '"' + "f" * 64 + '"', 100, ETAG, full(100)),
    ("bytes=10-", 'W/"' + ETAG + '"', 100, ETAG, full(100)),
    # Zero-size object never ranges
    ("bytes=0-", "", 0, ETAG, full(0)),
]

HARNESS = """<?php
require $argv[1];
$cases = json_decode($argv[2], true);
$out = [];
foreach ($cases as $c) {
    $out[] = fkssResolveByteRange($c[0], $c[1], $c[2], $c[3]);
}
echo json_encode($out);
"""


@unittest.skipUnless(shutil.which("php"), "php-cli is required")
class RangeFunctionTests(unittest.TestCase):
    def test_all_rfc7233_cases(self):
        with tempfile.TemporaryDirectory(prefix="fkss-range-") as tmp:
            harness = Path(tmp) / "range_cases.php"
            harness.write_text(HARNESS, encoding="utf-8")
            payload = json.dumps([[r, i, s, e] for r, i, s, e, _ in CASES])
            proc = subprocess.run(
                ["php", str(harness), str(HELPER), payload],
                capture_output=True, text=True, timeout=30,
            )
            self.assertEqual(proc.returncode, 0, proc.stderr + proc.stdout)
            got = json.loads(proc.stdout)
        self.assertEqual(len(got), len(CASES))
        failures = []
        for (rng, if_range, size, etag, want), actual in zip(CASES, got):
            if actual != want:
                failures.append(
                    f"Range={rng!r} If-Range={if_range!r} size={size}: "
                    f"want {want}, got {actual}"
                )
        self.assertEqual(failures, [], "\n".join(failures))

    def test_helper_is_pure_and_self_contained(self):
        src = HELPER.read_text(encoding="utf-8")
        self.assertIn("function fkssResolveByteRange(", src)
        for banned in ("$_SERVER", "readfile", "fopen", "file_get_contents",
                       "require", "include", "header(", "exit"):
            self.assertNotIn(banned, src, banned)


class RangeWiringTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.route = ROUTE.read_text(encoding="utf-8")

    def test_route_resolves_ranges_through_the_pure_helper(self):
        self.assertIn(
            "require_once __DIR__ . '/../core/http_range.php';", self.route
        )
        self.assertIn("fkssResolveByteRange(", self.route)
        self.assertIn("$_SERVER['HTTP_RANGE']", self.route)
        self.assertIn("$_SERVER['HTTP_IF_RANGE']", self.route)
        self.assertIn("$isPartial = $range['mode'] === 'partial';", self.route)

    def test_route_advertises_and_answers_ranges(self):
        self.assertGreaterEqual(self.route.count("header('Accept-Ranges: bytes');"), 2)
        self.assertIn('header(\'ETag: "\' . $meta[\'sha256\'] . \'"\');', self.route)
        self.assertIn("http_response_code(206);", self.route)
        self.assertIn(
            "header('Content-Range: bytes ' . $start . '-' . ($start + $length - 1) . "
            "'/' . $meta['size']);",
            self.route,
        )
        self.assertIn("http_response_code(416);", self.route)
        self.assertIn("header('Content-Range: bytes */' . $meta['size']);", self.route)
        # Slice streaming stays inside the stored allowlisted file only.
        self.assertIn("fseek($handle, $start)", self.route)
        self.assertIn("readfile($file);", self.route)

    def test_rate_limit_splits_fresh_from_continuation_requests(self):
        self.assertIn("isApiRateLimited('app_download', 8)", self.route)
        self.assertIn("isApiRateLimited('app_download_range', 60)", self.route)
        self.assertIn("$rangeRequested", self.route)

    def test_telemetry_counts_full_downloads_only(self):
        self.assertIn("if (!$isPartial) {", self.route)
        # The keyed, UTC-day ip_hash block must remain intact (F1).
        self.assertIn("hash_hmac('sha256'", self.route)
        self.assertIn("gmdate('Ymd')", self.route)
        self.assertNotIn(
            "hash('sha256', ($_SERVER['REMOTE_ADDR']", self.route
        )

    def test_download_headers_keep_the_verification_contract(self):
        for pin in (
            "header('X-App-Sha256: ' . $meta['sha256']);",
            "header('Cache-Control: no-store');",
            "header('X-Content-Type-Options: nosniff');",
            "Content-Disposition: attachment",
            "application/vnd.android.package-archive",
        ):
            self.assertIn(pin, self.route, pin)


if __name__ == "__main__":
    unittest.main()
