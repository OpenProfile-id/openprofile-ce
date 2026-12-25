"""Offline tests for the security patch decision. No token or network needed."""
import base64
from contextlib import chdir, redirect_stdout
from io import StringIO
import copy
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

import security_updates as policy


def package(name, version):
    return {"name": name, "version": version}


OLD = {
    "content-hash": "example",
    "packages": [package("app/pki", "v1.6.4"), package("app/view", "3.31.1")],
    "packages-dev": [package("app/test", "2.0.1")],
}
NEW = copy.deepcopy(OLD)
NEW["packages"][0]["version"] = "1.6.5"
BASE, HEAD, REPO = "a" * 40, "b" * 40, "test/project"
PR = {
    "number": 12, "state": "open", "draft": False, "user": {"id": policy.BOT},
    "base": {"sha": BASE, "ref": "main", "repo": {"full_name": REPO}},
    "head": {"sha": HEAD, "ref": "dependabot/composer/fixes", "repo": {"full_name": REPO}},
}
COMMIT = {
    "parents": [{"sha": BASE}], "author": {"id": policy.BOT},
    "commit": {"verification": {"verified": True}},
    "files": [{"filename": "composer.lock", "status": "modified"}],
}


class SecurityUpdates(unittest.TestCase):
    def test_patch_and_dev_patch(self):
        self.assertTrue(policy.patch_only(OLD, NEW, {"app/pki"}))
        both = copy.deepcopy(NEW)
        both["packages-dev"][0]["version"] = "2.0.2"
        self.assertTrue(policy.patch_only(OLD, both, {"app/pki", "app/test"}))
        self.assertFalse(policy.patch_only(OLD, both, {"app/pki"}))

    def test_only_advisories_can_trigger_merges(self):
        for names in (set(), {"app/view"}, {"app/pki", "app/view"}):
            self.assertFalse(policy.patch_only(OLD, NEW, names))

    def test_minor_major_prerelease_and_downgrade(self):
        for value in ("1.7.0", "2.0.0", "1.6.5-rc.1", "dev-main", "1.6.4", "1.6.3"):
            candidate = copy.deepcopy(NEW)
            candidate["packages"][0]["version"] = value
            self.assertFalse(policy.patch_only(OLD, candidate, {"app/pki"}), value)

    def test_mixed_patch_and_minor(self):
        candidate = copy.deepcopy(NEW)
        candidate["packages"][1]["version"] = "3.32.1"
        self.assertFalse(policy.patch_only(OLD, candidate, {"app/pki", "app/view"}))

    def test_extra_changes(self):
        for change in ({"content-hash": "changed"}, {"scripts": []},
                       {"packages-dev": []}, {"packages": NEW["packages"] + [package("a/b", "1.0.0")]}):
            self.assertFalse(policy.patch_only(OLD, {**NEW, **change}, {"app/pki"}))

    def test_requires_matching_bot_pr(self):
        self.assertTrue(policy.eligible(PR, REPO, HEAD, BASE))
        for change in ({"state": "closed"}, {"draft": True}, {"user": {"id": 1}},
                       {"base": {**PR["base"], "sha": HEAD}}, {"head": {**PR["head"], "sha": BASE}},
                       {"head": {**PR["head"], "repo": {"full_name": "fork/project"}}},
                       {"head": {**PR["head"], "ref": "feature"}}):
            self.assertFalse(policy.eligible({**PR, **change}, REPO, HEAD, BASE))

    def test_requires_one_signed_lock_commit_on_current_main(self):
        self.assertTrue(policy.lock_commit(COMMIT, BASE))
        for change in ({"parents": [{"sha": HEAD}]}, {"author": None},
                       {"commit": {"verification": {"verified": False}}},
                       {"files": COMMIT["files"] + [{"filename": "composer.json", "status": "modified"}]}):
            self.assertFalse(policy.lock_commit({**COMMIT, **change}, BASE))

    def inspect(self, result, candidate):
        def reproduce(directory):
            (directory / policy.LOCK).write_text(json.dumps(NEW))
            return {"app/pki"}

        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp)
            event, output = path / "event", path / "result"
            event.write_text(json.dumps({"workflow_run": {"head_sha": HEAD, "conclusion": result}}))
            env = {"GITHUB_SHA": BASE, "GITHUB_REPOSITORY": REPO,
                   "GITHUB_EVENT_PATH": str(event), "GITHUB_OUTPUT": str(output)}
            blob = {"content": base64.b64encode(json.dumps(candidate).encode()).decode()}
            original = path / "composer.lock"
            original.write_text(json.dumps(OLD))
            with (chdir(path), redirect_stdout(StringIO()), patch.dict(os.environ, env),
                  patch.object(policy, "resolve", side_effect=reproduce) as resolve,
                  patch.object(policy.subprocess, "check_output",
                               side_effect=list(map(json.dumps, [[PR], COMMIT, blob])))):
                policy.inspect_run()
                if result != "success":
                    resolve.assert_not_called()
            return output.read_text()

    def test_full_decision(self):
        self.assertEqual(self.inspect("success", NEW), "number=12\npatch=true\n")
        for state in ("failure", "cancelled", "timed_out", "skipped"):
            self.assertEqual(self.inspect(state, NEW), "number=12\n")
        unexpected = copy.deepcopy(NEW)
        unexpected["packages"][0]["dist"] = {"url": "https://example.invalid/other"}
        self.assertEqual(self.inspect("success", unexpected), "number=12\n")


if __name__ == "__main__":
    unittest.main()
