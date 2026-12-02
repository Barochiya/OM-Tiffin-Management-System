"""Exercise actual code installation against a disposable hosting layout."""
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch
from zipfile import ZipFile

import deploy


class CodeOnlyInstallTest(unittest.TestCase):
    def test_install_and_application_rollback_preserve_concurrent_data(self):
        with tempfile.TemporaryDirectory(prefix="omt-deploy-test-") as temp:
            root = Path(temp)
            private, public = root / "private", root / "public"
            previous, version = "a" * 40, "b" * 40
            active = public / "current"
            previous_web = public / "releases" / previous / "web"
            previous_web.mkdir(parents=True)
            active.symlink_to(previous_web, target_is_directory=True)
            (private / "releases" / previous / "php").mkdir(parents=True)
            (private / "private").mkdir()
            (private / "uploads").mkdir()
            config = private / "private/config.local.json"
            upload = private / "uploads/synthetic.pdf"
            database = private / "synthetic-database"
            current = private / "current-release.txt"
            current.write_text(previous)
            config.write_bytes(b"synthetic config")
            upload.write_bytes(b"synthetic upload")
            database.write_bytes(b"existing rows\n")
            backup = database.read_bytes()

            archive = root / "release.zip"
            with ZipFile(archive, "w") as release:
                release.writestr("manifest.json", json.dumps({
                    "project": "omtiffinservices.com", "revision": version, "format": 1, "codeOnly": True,
                }))
                for name in ("web/index.php", "web/index.html", "web/.htaccess",
                             "php/entry.php", "php/config.php", "php/health.php", "render/renderer.cjs"):
                    release.writestr(name, "synthetic code")

            def run_php(args, **_kwargs):
                if args[1] != "-l":
                    with database.open("ab") as rows:
                        rows.write(b"order received during deployment\n")
                return deploy.subprocess.CompletedProcess(args, 0, b"OM_TIFFIN_RELEASE_HEALTH_OK", b"")

            with patch.multiple(deploy, PRIVATE=private, PUBLIC=public), patch.object(deploy.subprocess, "run", run_php):
                deploy.install(archive, version)
            self.assertEqual(current.read_text(), version)
            self.assertEqual(active.resolve(), public / "releases" / version / "web")
            self.assertEqual(Path((private / "previous-release.txt").read_text()), previous_web)
            rollback = public / "rollback-next"
            rollback.symlink_to(previous_web, target_is_directory=True)
            os.replace(rollback, active)
            current.write_text(previous)
            self.assertEqual(active.resolve(), previous_web)
            self.assertEqual(database.read_bytes(), backup + b"order received during deployment\n")
            self.assertEqual(config.read_bytes(), b"synthetic config")
            self.assertEqual(upload.read_bytes(), b"synthetic upload")


if __name__ == "__main__":
    unittest.main()
