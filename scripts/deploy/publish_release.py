#!/usr/bin/env python3
"""Publish a reviewed main-branch release using only its successful CI artifact."""

import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile

import release

ROOT = Path(__file__).resolve().parents[2]
PUSH_WORKFLOWS = (
    "ci.yml", "release-automation.yml", "browser-integration.yml",
    "load-testing.yml", "security-assurance.yml",
)
PR_WORKFLOWS = PUSH_WORKFLOWS + (
    "mysql-scheduling-integration.yml", "backup-mysql-integration.yml",
    "report-export-linux-integration.yml",
)


class PublicationError(Exception):
    pass


def require(condition, message):
    if not condition:
        raise PublicationError(message)


def metadata(root):
    version = (root / "VERSION").read_text(encoding="ascii")
    require(re.fullmatch(r"(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\n", version),
            "INVALID_RELEASE_VERSION")
    version = version.strip()
    manifest = json.loads((root / "package.json").read_text())
    lock = json.loads((root / "package-lock.json").read_text())
    require(manifest.get("private") is True
            and manifest.get("version") == lock.get("version") == lock["packages"][""].get("version") == version
            and manifest.get("name") == lock.get("name") == lock["packages"][""].get("name"),
            "VERSION_METADATA_MISMATCH")
    notes = root / "docs/releases" / (version + ".md")
    require(notes.is_file() and not notes.is_symlink()
            and (root / "CHANGELOG.md").read_text().count("## [" + version + "]") == 1,
            "MISSING_RELEASE_NOTES")
    return version, notes


def command(args):
    result = subprocess.run(args, cwd=ROOT, stdin=subprocess.DEVNULL,
                            stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                            timeout=180, check=False)
    require(result.returncode == 0, "GITHUB_OPERATION_FAILED")
    return result.stdout


def api(repo, path):
    return json.loads(command(["gh", "api", "--method", "GET", "repos/" + repo + "/" + path]))


def missing(repo, path):
    result = subprocess.run(["gh", "api", "--method", "GET", "repos/" + repo + "/" + path],
                            cwd=ROOT, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE,
                            stdin=subprocess.DEVNULL, timeout=30, check=False)
    if result.returncode == 0:
        return False
    require(b"HTTP 404" in result.stderr, "GITHUB_LOOKUP_FAILED")
    return True


def latest_success(rows, sha, event, branch):
    require(isinstance(rows, list) and rows, "MISSING_REQUIRED_WORKFLOW")
    matching = [item for item in rows if item.get("head_sha") == sha
                and item.get("event") == event and item.get("head_branch") == branch]
    require(matching, "WORKFLOW_COMMIT_MISMATCH")
    selected = max(matching, key=lambda item: (item.get("created_at", ""), item.get("id", 0)))
    require(selected.get("status") == "completed" and selected.get("conclusion") == "success"
            and type(selected.get("id")) is int and selected["id"] > 0,
            "REQUIRED_WORKFLOW_NOT_SUCCESSFUL")
    return selected["id"]


def selected_artifact(rows, name, sha):
    matches = [item for item in rows if item.get("name") == name]
    require(len(matches) == 1, "RELEASE_ARTIFACT_NOT_UNIQUE")
    item = matches[0]
    require(item.get("expired") is False
            and type(item.get("size_in_bytes")) is int and 0 < item["size_in_bytes"] <= release.MAX_BYTES
            and item.get("workflow_run", {}).get("head_sha") == sha,
            "RELEASE_ARTIFACT_NOT_AVAILABLE")
    return item


def verify_archive(directory, sha, version, project):
    name = "student-management-" + sha + ".tar.gz"
    archive, checksum = directory / name, directory / (name + ".sha256")
    require({p.name for p in directory.iterdir()} == {archive.name, checksum.name}
            and all(p.is_file() and not p.is_symlink() for p in (archive, checksum))
            and 0 < archive.stat().st_size <= release.MAX_BYTES
            and checksum.stat().st_size <= 256, "UNEXPECTED_RELEASE_FILES")
    digest = release.file_digest(archive)
    require(checksum.read_bytes() == (digest + "  " + name + "\n").encode("ascii"),
            "RELEASE_CHECKSUM_MISMATCH")
    with tempfile.TemporaryDirectory(prefix="sms-release-check-") as temporary:
        target = Path(temporary)
        release.extract_verified(archive, digest, target, sha)
        require((target / "VERSION").read_bytes() == (version + "\n").encode("ascii")
                and (target / "CHANGELOG.md").read_bytes() == (project / "CHANGELOG.md").read_bytes(),
                "ARCHIVE_VERSION_MISMATCH")
    return archive, checksum, digest


def main_commit(repo, sha):
    branch = api(repo, "branches/main")
    require(branch.get("commit", {}).get("sha") == sha, "MAIN_COMMIT_CHANGED")


def verify_evidence(repo, sha, pr_number):
    main_commit(repo, sha)
    pr = api(repo, "pulls/" + pr_number)
    require(pr.get("merged") is True and pr.get("merge_commit_sha") == sha
            and pr.get("base", {}).get("ref") == "main"
            and pr.get("head", {}).get("repo", {}).get("full_name") == repo,
            "PULL_REQUEST_MERGE_MISMATCH")
    head = pr["head"]["sha"]
    branch = pr["head"]["ref"]
    require(re.fullmatch(r"[0-9a-f]{40}", head), "INVALID_PULL_REQUEST_HEAD")
    runs = {}
    for event, commit, branch_name, workflows in (
        ("pull_request", head, branch, PR_WORKFLOWS),
        ("push", sha, "main", PUSH_WORKFLOWS),
    ):
        for workflow in workflows:
            response = api(repo, "actions/workflows/" + workflow + "/runs"
                           + "?head_sha=" + commit + "&event=" + event + "&per_page=100")
            runs[(event, workflow)] = latest_success(response["workflow_runs"], commit, event, branch_name)
    print("PASS: eight pull-request and five main-branch workflows", flush=True)
    run_id = runs[("push", "release-automation.yml")]
    artifacts = api(repo, f"actions/runs/{run_id}/artifacts?per_page=100")
    selected_artifact(artifacts["artifacts"], "student-management-release-" + sha, sha)
    return run_id, runs


def no_existing_release(repo, tag):
    require(missing(repo, "git/ref/tags/" + tag), "RELEASE_TAG_ALREADY_EXISTS")
    # Drafts might not be discoverable by tag; check the release collection too.
    rows = api(repo, "releases?per_page=100")
    require(isinstance(rows, list) and len(rows) < 100
            and not any(row.get("tag_name") == tag for row in rows), "RELEASE_ALREADY_EXISTS")


def check_uploaded(repo, tag, sha, files):
    rows = api(repo, "releases?per_page=100")
    matches = [row for row in rows if row.get("tag_name") == tag]
    require(len(matches) == 1, "DRAFT_RELEASE_MISSING")
    draft = matches[0]
    require(draft.get("draft") is True and draft.get("prerelease") is False
            and draft.get("target_commitish") == sha, "DRAFT_RELEASE_MISMATCH")
    assets = draft.get("assets", [])
    require(len(assets) == len(files) and {a.get("name") for a in assets} == {p.name for p in files},
            "DRAFT_ASSETS_MISMATCH")
    for path in files:
        asset = next(a for a in assets if a["name"] == path.name)
        require(asset.get("state") == "uploaded" and asset.get("size") == path.stat().st_size,
                "RELEASE_ASSET_UPLOAD_INCOMPLETE")
        expected = "sha256:" + release.file_digest(path)
        if asset.get("digest"):
            require(asset["digest"] == expected, "UPLOADED_ASSET_DIGEST_MISMATCH")
        else:
            # Some API responses do not expose a digest. Verify the bytes instead.
            require(type(asset.get("id")) is int, "INVALID_RELEASE_ASSET_ID")
            with tempfile.TemporaryFile() as copy:
                result = subprocess.run(["gh", "api", "-H", "Accept: application/octet-stream",
                                         f"repos/{repo}/releases/assets/{asset['id']}"],
                                        cwd=ROOT, stdout=copy, stderr=subprocess.DEVNULL,
                                        stdin=subprocess.DEVNULL, timeout=180, check=False)
                copy.seek(0)
                require(result.returncode == 0
                        and "sha256:" + hashlib.file_digest(copy, "sha256").hexdigest() == expected,
                        "UPLOADED_ASSET_DIGEST_MISMATCH")


def run(action):
    version, notes = metadata(ROOT)
    if action == "metadata":
        print("PASS: version metadata and release notes")
        return
    repo = os.environ.get("GITHUB_REPOSITORY", "")
    sha = os.environ.get("RELEASE_COMMIT", "")
    pr_number = os.environ.get("RELEASE_PR", "")
    tag = "v" + version
    require(os.environ.get("GITHUB_ACTIONS") == "true"
            and os.environ.get("GITHUB_EVENT_NAME") == "workflow_dispatch"
            and os.environ.get("GITHUB_REF") == "refs/heads/main"
            and os.environ.get("GITHUB_SHA") == sha
            and re.fullmatch(r"[0-9a-f]{40}", sha)
            and re.fullmatch(r"[1-9][0-9]*", pr_number)
            and re.fullmatch(r"[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+", repo),
            "INVALID_PUBLICATION_CONTEXT")
    require(command(["git", "rev-parse", "HEAD"]).decode().strip() == sha,
            "CHECKOUT_COMMIT_MISMATCH")
    run_id, runs = verify_evidence(repo, sha, pr_number)
    no_existing_release(repo, tag)
    with tempfile.TemporaryDirectory(prefix="sms-release-publication-") as temporary:
        directory = Path(temporary)
        command(["gh", "run", "download", str(run_id), "--repo", repo,
                 "--name", "student-management-release-" + sha, "--dir", str(directory)])
        archive, checksum, digest = verify_archive(directory, sha, version, ROOT)
        print("PASS: exact tested archive, checksum and version", flush=True)
        if action == "verify":
            with open(os.environ["GITHUB_OUTPUT"], "a", encoding="ascii") as output:
                output.write(f"run_id={run_id}\ndigest={digest}\n")
            return
        require(os.environ.get("VERIFIED_RUN") == str(run_id)
                and os.environ.get("VERIFIED_DIGEST") == digest, "VERIFICATION_EVIDENCE_CHANGED")
        main_commit(repo, sha)
        no_existing_release(repo, tag)
        # Draft first so an incomplete or mismatched asset upload is never published.
        release_notes = directory / "release-notes.md"
        release_notes.write_text(notes.read_text() + "\n## Verified engineering evidence\n\n"
                                 + f"- Commit: `{sha}`\n"
                                 + f"- [Pull request #{pr_number}](https://github.com/{repo}/pull/{pr_number})\n"
                                 + f"- [Laravel CI](https://github.com/{repo}/actions/runs/{runs[('push', 'ci.yml')]})\n"
                                 + f"- [Release Automation](https://github.com/{repo}/actions/runs/{run_id})\n"
                                 + f"- Archive SHA-256: `{digest}`\n", encoding="utf-8")
        command(["gh", "release", "create", tag, str(archive), str(checksum), "--repo", repo,
                 "--target", sha, "--title", "Student Management System " + tag,
                 "--notes-file", str(release_notes), "--draft"])
        check_uploaded(repo, tag, sha, (archive, checksum))
        main_commit(repo, sha)
        # Reject a tag introduced during the draft interval unless it targets the reviewed commit.
        if not missing(repo, "git/ref/tags/" + tag):
            obj = api(repo, "git/ref/tags/" + tag)["object"]
            require(obj.get("type") == "commit" and obj.get("sha") == sha, "RELEASE_TAG_MISMATCH")
        command(["gh", "release", "edit", tag, "--repo", repo, "--draft=false", "--latest"])
        published = api(repo, "releases/tags/" + tag)
        obj = api(repo, "git/ref/tags/" + tag)["object"]
        require(published.get("draft") is False and published.get("prerelease") is False
                and published.get("tag_name") == tag and obj.get("type") == "commit"
                and obj.get("sha") == sha, "PUBLISHED_RELEASE_MISMATCH")
        require(api(repo, "releases/latest").get("id") == published.get("id"), "RELEASE_NOT_LATEST")
        print("PASS: published " + tag + " for " + sha + " (SHA-256 " + digest + ")", flush=True)


if __name__ == "__main__":
    try:
        require(len(sys.argv) == 2 and sys.argv[1] in ("metadata", "verify", "publish"), "INVALID_ACTION")
        run(sys.argv[1])
    except PublicationError as error:
        print("FAIL: " + str(error), file=sys.stderr)
        sys.exit(1)
    except Exception:
        print("FAIL: release publication could not complete", file=sys.stderr)
        sys.exit(1)
