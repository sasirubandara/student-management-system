import contextlib
import io
from pathlib import Path
import tempfile
import unittest
import sys
from unittest.mock import patch
sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "scripts/deploy"))

import publish_release as publication
import release

SHA = "a" * 40
VERSION = "1.0.0"


class PublicationContractTest(unittest.TestCase):
    def test_reviewed_repository_metadata_is_consistent(self):
        version, notes = publication.metadata(publication.ROOT)
        self.assertEqual(notes.name, version + ".md")

    def test_latest_exact_successful_run_is_required(self):
        row = {"id": 42, "head_sha": SHA, "event": "push", "head_branch": "main",
               "status": "completed", "conclusion": "success", "created_at": "2026-12-29T00:00:00Z"}
        self.assertEqual(publication.latest_success([row], SHA, "push", "main"), 42)
        for update in ({"head_sha": "b" * 40}, {"head_branch": "feature/x"}, {"event": "pull_request"},
                       {"status": "in_progress"}, {"conclusion": "failure"}):
            with self.subTest(update=update), self.assertRaises(publication.PublicationError):
                publication.latest_success([{**row, **update}], SHA, "push", "main")
        with self.assertRaisesRegex(publication.PublicationError, "NOT_SUCCESSFUL"):
            publication.latest_success([row, {**row, "id": 43, "conclusion": "failure"}], SHA, "push", "main")

    def test_artifact_must_be_unique_current_and_nonexpired(self):
        name = "student-management-release-" + SHA
        item = {"name": name, "expired": False, "size_in_bytes": 100,
                "workflow_run": {"head_sha": SHA}}
        self.assertEqual(publication.selected_artifact([item], name, SHA), item)
        for rows in ([], [item, item], [{**item, "expired": True}],
                     [{**item, "workflow_run": {"head_sha": "b" * 40}}]):
            with self.subTest(rows=rows), self.assertRaises(publication.PublicationError):
                publication.selected_artifact(rows, name, SHA)

    def test_evidence_requires_every_workflow_and_the_merged_pull_request(self):
        repo = "example/project"
        head = "b" * 40
        pr = {"merged": True, "merge_commit_sha": SHA, "base": {"ref": "main"},
              "head": {"sha": head, "ref": "feature/release", "repo": {"full_name": repo}}}

        def api_fixture(_repo, path):
            if path == "branches/main":
                return {"commit": {"sha": SHA}}
            if path == "pulls/106":
                return pr
            if path == "actions/runs/42/artifacts?per_page=100":
                return {"artifacts": [{"name": "student-management-release-" + SHA,
                                       "expired": False, "size_in_bytes": 100,
                                       "workflow_run": {"head_sha": SHA}}]}
            event = "pull_request" if "event=pull_request" in path else "push"
            return {"workflow_runs": [{"head_sha": head if event == "pull_request" else SHA,
                                       "event": event, "head_branch": "feature/release" if event == "pull_request" else "main",
                                       "id": 42, "status": "completed", "conclusion": "success"}]}

        with patch.object(publication, "api", side_effect=api_fixture):
            with contextlib.redirect_stdout(io.StringIO()):
                run_id, runs = publication.verify_evidence(repo, SHA, "106")
            self.assertEqual(run_id, 42)
            self.assertEqual(len(runs), 13)
            pr["merged"] = False
            with self.assertRaisesRegex(publication.PublicationError, "MERGE_MISMATCH"):
                publication.verify_evidence(repo, SHA, "106")

    def test_publication_refuses_existing_tag_or_draft(self):
        with patch.object(publication, "missing", return_value=False):
            with self.assertRaisesRegex(publication.PublicationError, "TAG_ALREADY_EXISTS"):
                publication.no_existing_release("example/project", "v1.0.0")
        with patch.object(publication, "missing", return_value=True), patch.object(
                publication, "api", return_value=[{"tag_name": "v1.0.0", "draft": True}]):
            with self.assertRaisesRegex(publication.PublicationError, "RELEASE_ALREADY_EXISTS"):
                publication.no_existing_release("example/project", "v1.0.0")

    def test_version_and_checksum_are_verified_against_the_real_archive(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            project, output = root / "source", root / "output"
            project.mkdir()
            output.mkdir()
            for name in release.REQUIRED - {".release-id"}:
                path = project / name
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text("fixture")
            (project / "VERSION").write_text(VERSION + "\n")
            (project / "CHANGELOG.md").write_text("## [1.0.0]\n")
            name = "student-management-" + SHA + ".tar.gz"
            archive = output / name
            with contextlib.redirect_stdout(io.StringIO()):
                release.package(project, archive, SHA)
            checksum = output / (name + ".sha256")
            valid = release.file_digest(archive) + "  " + name + "\n"
            checksum.write_text(valid)
            self.assertEqual(publication.verify_archive(output, SHA, VERSION, project)[0], archive)
            with self.assertRaises(publication.PublicationError):
                publication.verify_archive(output, SHA, "2.0.0", project)
            checksum.write_text("0" * 64 + "  " + name + "\n")
            with self.assertRaisesRegex(publication.PublicationError, "CHECKSUM_MISMATCH"):
                publication.verify_archive(output, SHA, VERSION, project)
            checksum.write_text(valid)
            (output / "unexpected.txt").write_text("fixture")
            with self.assertRaisesRegex(publication.PublicationError, "UNEXPECTED_RELEASE_FILES"):
                publication.verify_archive(output, SHA, VERSION, project)


if __name__ == "__main__":
    unittest.main()
