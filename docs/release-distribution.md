# Release Distribution

## Version and source

The project version is recorded in `VERSION`, matched by the private frontend manifest and its lock file. Composer uses Git version inference; its root project identity is `sasirubandara/student-management-system`. The [changelog](../CHANGELOG.md) and version-specific release notes describe the published scope.

Use the [GitHub release page](https://github.com/sasirubandara/student-management-system/releases) to select the stable version. GitHub provides source ZIP and tarball archives from the release tag. The source distribution includes the application, tests, deployment templates and documentation, but not installed dependencies or built assets. Follow the [README](../README.md#installation-and-setup) for development installation. Existing project metadata and dependency license notices are retained; no separate project license terms are established by this distribution procedure.

## Production package

The attached `student-management-<commit>.tar.gz` archive is the packaged runtime from the successful main-branch Release Automation run for that exact 40-character commit. It contains locked PHP runtime dependencies, built frontend assets and version/changelog metadata. It does not contain a deployed environment, database, private storage, tests or development dependency tree. The separate `.tar.gz.sha256` asset contains the checksum for the exact named archive.

Download both assets into a private directory. On Linux:

~~~bash
sha256sum -c student-management-REVIEWED_COMMIT.tar.gz.sha256
~~~

Replace REVIEWED_COMMIT with the full commit shown on the release page. Compare the checksum with the release notes and stop if the names, version, commit or digest differ. On PowerShell, use `Get-FileHash -Algorithm SHA256` on the downloaded archive and compare its value with the companion checksum. These checksums detect byte mismatches; they are not standalone cryptographic signatures or independent supply-chain attestations.

Follow [Deployment Automation](deployment-automation.md) to stage the package, supply the approved environment and shared storage, prepare caches, verify compatibility and activate the correct commit. Use [Production Deployment Readiness](production-deployment.md) and [Release Readiness and Acceptance](release-readiness.md) before production use. Do not run synthetic test fixtures, development seeders or destructive migration commands on real data.

## Maintainer publication

1. Update the version, private frontend manifest/lock, changelog and version-specific notes in a reviewed pull request.
2. Merge only after all eight pull-request workflows succeed. Verify all five main-branch push workflows on the resulting squash commit and locate its successful Release Automation run.
3. In GitHub Actions, run **Stable Release Publication** on main with the exact full main commit and the merged release pull request number. This explicit operation does not run on ordinary pushes or on pull requests.
4. The read-only verification job checks the merged pull request, required latest successful runs and the exact nonexpired archive artifact. It verifies the checksum, bounded archive contents, commit marker, version and changelog. The publication job rechecks the same evidence with its limited repository write permission, creates a draft, verifies both uploaded asset digests and publishes the stable tag and release only if all checks pass.
5. Verify the latest release, tag commit, archive and checksum assets and publication workflow. Record the release evidence in the issue and remove the merged feature branch.

The publication procedure refuses an existing tag or release rather than replacing an already distributed version. If an interrupted publication leaves a draft, inspect it and its assets privately before an authorized retry or manual completion. Do not retarget or overwrite a previously published stable version. CI artifacts expire, but published release assets remain available independently of the temporary Actions artifact retention.

## Release boundaries

A stable version represents the verified software distribution. No live production host, institutional sign-off, legal compliance certification or deployment-specific load capacity is asserted. Production approval requires target-environment checks and an authorized operator decision.
