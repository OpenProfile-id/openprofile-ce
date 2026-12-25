"""Reproduce Composer security fixes using only the trusted main checkout."""
import base64
import difflib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile

BOT = 49699333  # dependabot[bot] on github.com
LOCK = "composer.lock"
SECTIONS = ("packages", "packages-dev")


def version(value):
    match = re.fullmatch(r"v?(\d+)\.(\d+)\.(\d+)", value)
    return tuple(map(int, match.groups())) if match else None


def patch_only(before, after, affected):
    """Every change must be a stable patch for a vulnerable package, in place."""
    if not affected or before.keys() != after.keys():
        return False
    if any(before[k] != after[k] for k in before if k not in SECTIONS):
        return False
    changed = set()
    for section in SECTIONS:
        if len(before[section]) != len(after[section]):
            return False
        for old, new in zip(before[section], after[section]):
            if old == new:
                continue
            name = old["name"]
            if name != new["name"] or name not in affected or name in changed:
                return False
            a, b = version(old["version"]), version(new["version"])
            if not a or not b or a[:2] != b[:2] or b <= a:
                return False
            changed.add(name)
    return changed == affected


def resolve(directory):
    """Generate an independent candidate without installing any dependencies."""
    def composer(*args, check=True):
        return subprocess.run(
            ["composer", "--no-plugins", "--no-scripts", "--no-interaction", *args],
            cwd=directory, text=True, stdout=subprocess.PIPE, check=check,
            env={k: v for k, v in os.environ.items() if k not in ("GH_TOKEN", "GITHUB_TOKEN")},
        )

    for name in ("composer.json", LOCK):
        shutil.copyfile(name, directory / name)
    audit = composer("audit", "--locked", "--format=json", check=False)
    if audit.returncode not in (0, 1):
        audit.check_returncode()
    affected = set(json.loads(audit.stdout)["advisories"])
    if not affected or audit.returncode != 1:
        return set()

    lock = directory / LOCK
    before = json.loads(lock.read_text())
    versions = {p["name"]: p["version"] for key in SECTIONS for p in before[key]}
    constraints = []
    for name in sorted(affected):
        current = versions[name]
        if not re.fullmatch(r"[a-z0-9._-]+/[a-z0-9._-]+", name) or not version(current):
            raise ValueError("Manual review required for a non-standard package or version")
        constraints.append(f"{name}:>{current.lstrip('v')}")

    composer("update", "--prefer-lowest", "--minimal-changes", "--no-install",
             "--no-progress", "--no-audit", "--", *constraints)
    # --prefer-lowest is for this resolution only, not a change to project policy.
    if not before["prefer-lowest"]:
        lock.write_text(lock.read_text().replace('\n    "prefer-lowest": true,',
                                                 '\n    "prefer-lowest": false,'))
    composer("validate", "--strict")
    composer("audit", "--locked")
    return affected


def eligible(pr, repo, head, base):
    return (
        pr["state"] == "open" and not pr["draft"] and pr["user"]["id"] == BOT
        and pr["base"]["ref"] == "main" and pr["base"]["sha"] == base
        and pr["base"]["repo"]["full_name"] == repo
        and (pr["head"]["repo"] or {}).get("full_name") == repo
        and pr["head"]["ref"].startswith("dependabot/composer/")
        and pr["head"]["sha"] == head
    )


def lock_commit(commit, base):
    return (
        [p["sha"] for p in commit["parents"]] == [base]
        and (commit["author"] or {}).get("id") == BOT
        and commit["commit"]["verification"]["verified"]
        and [(f["filename"], f["status"]) for f in commit["files"]] == [(LOCK, "modified")]
    )


def inspect_run():
    """Only parse API data. Never check out a PR or execute its contents."""
    run = json.loads(Path(os.environ["GITHUB_EVENT_PATH"]).read_text())["workflow_run"]
    repo, base, head = os.environ["GITHUB_REPOSITORY"], os.environ["GITHUB_SHA"], run["head_sha"]
    if not re.fullmatch("[0-9a-f]{40}", head):
        raise ValueError("Invalid head SHA")

    def get(path):
        return json.loads(subprocess.check_output(["gh", "api", f"repos/{repo}/{path}"]))

    prs = [p for p in get(f"commits/{head}/pulls") if eligible(p, repo, head, base)]
    if len(prs) != 1:
        print("No unique current Dependabot PR. Skipping.")
        return
    number = int(prs[0]["number"])
    output = Path(os.environ["GITHUB_OUTPUT"])
    with output.open("a") as out:
        print(f"number={number}", file=out)
    if run["conclusion"] != "success":
        return
    if not lock_commit(get(f"commits/{head}"), base):
        print("Manual review required for changes beyond a signed lock update.")
        return
    blob = get(f"contents/{LOCK}?ref={head}")
    candidate = json.loads(base64.b64decode(blob["content"]))
    original = json.loads(Path(LOCK).read_text())
    with tempfile.TemporaryDirectory() as temp:
        directory = Path(temp)
        affected = resolve(directory)
        if not patch_only(original, candidate, affected):
            print("Manual review required. Not a pure security patch.")
            return
        if candidate != json.loads((directory / LOCK).read_text()):
            print("Manual review required. Composer produced a different lock.")
            return
    with output.open("a") as out:
        print("patch=true", file=out)


def propose(destination):
    with tempfile.TemporaryDirectory() as temp:
        directory = Path(temp)
        if not resolve(directory):
            raise RuntimeError("No actionable advisory. Check the original audit log.")
        diff = difflib.unified_diff(
            Path(LOCK).read_text().splitlines(True), (directory / LOCK).read_text().splitlines(True),
            fromfile="a/composer.lock", tofile="b/composer.lock",
        )
        Path(destination).write_text("".join(diff))


if __name__ == "__main__":
    if sys.argv[1:] == ["inspect"]:
        inspect_run()
    elif len(sys.argv) == 3 and sys.argv[1] == "propose":
        propose(sys.argv[2])
    else:
        sys.exit("Usage: security_updates.py inspect | propose PATCH_PATH")
