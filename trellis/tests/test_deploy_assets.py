import grp
from http.client import HTTPMessage
import json
import os
from pathlib import Path
import stat
import sys
import tempfile
import unittest
from unittest.mock import Mock, patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "deploy-hooks"))
from asset_permissions import SAGE, normalize
from verify_assets import VIDEO, verify

CSS = SAGE / "assets/app-v1.css"
JS = SAGE / "assets/app-v1.js"
EXTRA = SAGE / "assets/extra.css"
VENDOR = SAGE / "assets/vendor.js"
FILES = (CSS, JS, EXTRA, VENDOR, VIDEO / "view.js", VIDEO / "style-index.css")
HOME = f"""
    <link rel="stylesheet" href="/app/{CSS}">
    <link rel="stylesheet" href="/app/{EXTRA}">
    <script type="module" src="https://example.org/app/{JS}"></script>
""".encode()


class DeployAssets(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.addCleanup(os.chdir, Path.cwd())
        os.chdir(temp.name)
        self.group = grp.getgrgid(os.getgid()).gr_name
        previous = os.umask(0o077)
        try:
            for path in (*FILES, VIDEO / "render.php", CSS.with_suffix(".woff2")):
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_bytes(b"/* build */")
            (SAGE / "manifest.json").write_text(json.dumps({
                "resources/css/app.css": {"file": "assets/app-v1.css"},
                "resources/js/app.js": {"file": "assets/app-v1.js", "css": ["assets/extra.css"],
                                        "imports": ["vendor"]},
                "vendor": {"file": "assets/vendor.js"},
            }))
        finally:
            os.umask(previous)

    def test_restrictive_umask_and_idempotence(self):
        self.assertGreater(normalize(self.group), 0)
        self.assertEqual(normalize(self.group), 0)
        for path in (SAGE, CSS.parent, VIDEO, VIDEO.parent):
            self.assertEqual(stat.S_IMODE(path.stat().st_mode), 0o750)
        for path in (*FILES, CSS.with_suffix(".woff2")):
            self.assertEqual(stat.S_IMODE(path.stat().st_mode), 0o640)
        for path in (VIDEO / "render.php", SAGE / "manifest.json"):
            self.assertEqual(stat.S_IMODE(path.stat().st_mode), 0o600)

    def test_missing_entry(self):
        CSS.unlink()
        with self.assertRaisesRegex(ValueError, "app-v1.css"):
            normalize(self.group)

    def test_symlink_does_not_change_target(self):
        private = Path("private")
        private.write_text("test")
        private.chmod(0o600)
        (VIDEO / "foreign.js").symlink_to(private.resolve())
        with self.assertRaisesRegex(ValueError, "foreign.js"):
            normalize(self.group)
        self.assertEqual(stat.S_IMODE(private.stat().st_mode), 0o600)

    def test_home_and_assets(self):
        with patch("verify_assets.download", side_effect=[HOME, HOME] + [b"/* build */"] * len(FILES)) as get:
            verify(Mock(host="example.org"), "123")
            self.assertEqual({call.args[1] for call in get.call_args_list},
                             {"/", "/?trellis_release=123", *(f"/app/{p}" for p in FILES)})

    def test_preloads_missing_script_and_stale_html(self):
        for bad in (HOME.replace(b"stylesheet", b"preload"), HOME.split(b"<script")[0],
                    HOME.replace(b"app-v1", b"app-old")):
            for pages in ([bad], [HOME, bad]):
                with self.subTest(pages=pages), patch("verify_assets.download", side_effect=pages):
                    with self.assertRaisesRegex(ValueError, "portada"):
                        verify(Mock(host="example.org"), "123")

    def test_rejects_http_errors_html_empty_and_wrong_content(self):
        def response(status, mime, body):
            headers = HTTPMessage()
            headers["Content-Type"] = mime
            return Mock(status=status, headers=headers, read=Mock(return_value=body))

        page = response(200, "text/html", HOME)
        for target in FILES:
            mime = "text/css" if target.suffix == ".css" else "text/javascript"
            for bad in [(404, mime, b"error"), (200, "text/html", HOME),
                        (200, mime, b" "), (200, mime, b"previous build")]:
                with self.subTest(target=target, bad=bad):
                    conn = Mock(host="example.org")
                    conn.getresponse.side_effect = [page, page] + [
                        response(*bad) if p == target else
                        response(200, "text/css" if p.suffix == ".css" else "text/javascript", p.read_bytes())
                        for p in (CSS, EXTRA, JS, VENDOR, VIDEO / "style-index.css", VIDEO / "view.js")
                    ]
                    with self.assertRaisesRegex(ValueError, target.name):
                        verify(conn, "123")


if __name__ == "__main__":
    unittest.main()
