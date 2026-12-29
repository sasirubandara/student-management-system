# Student Management System (Laravel and MySQL)

[![Laravel CI](https://github.com/sasirubandara/student-management-system/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/sasirubandara/student-management-system/actions/workflows/ci.yml)
[![Latest release](https://img.shields.io/github/v/release/sasirubandara/student-management-system?label=release)](https://github.com/sasirubandara/student-management-system/releases/latest)

Manage enrollment, timetables, attendance and exam results in one web application. Staff can check for scheduling conflicts and export PDF or Excel reports. Role-based permissions control access to academic records.

**[Stable release v1.0.0](#stable-release)** · [Run locally](#installation-and-setup) · [Explore the REST API](docs/rest-api.md) · [Review the test results](#engineering-verification)

This portfolio project runs locally with synthetic data. There is no hosted demo.

[Features](#features) · [Technology stack](#technology-stack) · [Documentation](#documentation)

## Application preview

![Dashboard showing attendance and exam pass rates, average marks and enrollment distribution](docs/screenshots/overview.png)

*Captured in Chromium with fictional records. The dashboard summarizes 90 enrollments, attendance entries and graded results.*

<details>
<summary>Student directory and mobile registration</summary>

**Find a student** by name, number or email, then narrow the list by status or enrollment date.

![Student directory with search filters, CSV controls and sample records](docs/screenshots/directory.png)

**Register a student on mobile** using the single-column form.

<img src="docs/screenshots/mobile.png" width="320" alt="Student registration form on a phone with identity, contact and enrollment fields">

</details>

<details>
<summary>Attendance reports and exports</summary>

Filter by class, subject or date range. The six demo sessions include 84 present and six absent entries, giving the 93.33% attendance rate shown above.

![Attendance summary with class and date filters, PDF and Excel downloads and background export options](docs/screenshots/reports.png)

[How background exports work](docs/report-export-center.md)

</details>

## Features

| Module | Capabilities |
| --- | --- |
| Student management | Registration, profiles, search, status, archive/restore, CSV import/export and private document management |
| Teacher management | Profiles, employment status, directory, archive/restore and academic assignments |
| Academic administration | Academic years and terms, classes, subjects, class-subject and teaching assignments |
| Enrollment and progression | Enrollment history, grade advancement and repetition with preservation of historical academic records |
| Timetables and attendance | Weekly class/teacher schedules, conflict-aware scheduling, attendance sessions and student attendance records |
| Examinations and results | Exam schedules, marks, grade calculations, examination and attendance reports |
| Reporting | Synchronous PDF/XLSX reports and a private asynchronous Export Center with status tracking |
| Administration | Dashboard analytics, advanced filtering, notifications, institution settings, account management and audit history |
| REST API | Versioned read-only academic directories with scoped, expiring Sanctum tokens and rate limits |

The application supports two active-account roles. **Administrators** manage academic configuration, student progression, user accounts and audit history. **Staff** maintain permitted student, attendance and examination records, and access authorized reports. Both roles are subject to record-level policies, account eligibility and business rules; the REST API does not provide academic write operations. The full [v1.0.0 role permissions and feature reference](https://github.com/sasirubandara/student-management-system/blob/v1.0.0/README.md#role-permissions) remains available.

## Technology stack

| Layer | Technologies |
| --- | --- |
| Backend | PHP 8.4.1 or later (compatible PHP 8.x), Laravel 13, Eloquent, Laravel Sanctum 4 |
| Frontend | Blade, HTML, CSS, Tailwind CSS 4, JavaScript, Vite 8 |
| Database | MySQL 8.0 / InnoDB, SQLite for local setup and isolated tests |
| Reporting | DomPDF, optional Chromium rendering through Spatie Laravel PDF, Laravel Excel / PhpSpreadsheet |
| Testing and quality | Pest 5, Laravel Pint, Playwright (Chromium, Firefox and WebKit) |
| Delivery and operations | Git, GitHub Actions, Composer, npm, nginx/PHP-FPM and systemd deployment templates |

## Architecture and engineering

- **Application structure:** Laravel MVC with form requests, policies, dedicated domain services, Eloquent relationships, migrations and database factories.
- **Data integrity:** transactions, database constraints and coordinated MySQL row locking protect participating enrollment, promotion, scheduling and other academic mutation paths.
- **Security:** account lifecycle and session revocation, scoped API tokens, rate limiting, CSRF protection, input validation, private files, configurable security headers and confidential exception reporting.
- **Privacy:** authorization-controlled report and document access, minimized audit properties and repository privacy checks.
- **Operational readiness:** database-backed queues, cache and sessions, health monitoring, backup/recovery tooling, bounded diagnostics and verified release staging/activation.
- **Performance:** query-budget checks, indexed date ranges, dashboard aggregation, pagination and synthetic load-testing workflows.

For limitations and deployment-specific requirements, see the dedicated technical guides below. The automated checks do not constitute a security certification or proof of exhaustive concurrency safety.

## Requirements

- PHP 8.4.1 or later, with extensions required by the committed Composer lockfile
- Composer 2
- Node.js 24 and npm
- Git
- SQLite, or a configured MySQL database

## Installation and Setup

These instructions are for a **fresh local development installation using synthetic data**. Do not run the setup against a production database or commit credentials.

### 1. Clone and install

```bash
git clone --branch v1.0.0 --single-branch https://github.com/sasirubandara/student-management-system.git
cd student-management-system
composer install
composer check-platform-reqs
```

Clone without `--branch v1.0.0 --single-branch` to work on the current development branch.

### 2. Configure the environment and database

The local environment template uses SQLite by default.

**macOS / Linux**

```bash
cp .env.example .env
touch database/database.sqlite
```

**Windows PowerShell**

```powershell
Copy-Item .env.example .env
New-Item -ItemType File database/database.sqlite
```

For MySQL, create a dedicated database and configure the `DB_*` settings in your local `.env` instead. Keep `.env` private and generate the application key only for the new installation.

### 3. Prepare the application

```bash
php artisan key:generate
php artisan migrate
npm ci
npm run build
```

### 4. Create an administrator account

```bash
php artisan app:create-admin
```

Follow the interactive name, email and password prompts. There are no default public administrator credentials. An existing user can be promoted interactively with `php artisan app:promote-admin`.

### 5. Run locally

```bash
php artisan serve
```

Open [http://localhost:8000](http://localhost:8000) and sign in with the administrator account created above.

For background report generation and other queued work, start the following commands in separate terminals from the project directory:

```bash
php artisan queue:work database --queue=report-exports
php artisan queue:work database --queue=default
```

See the [Export Center guide](docs/report-export-center.md) and [report export performance guide](docs/report-export-performance.md) for worker options and renderer requirements. Use `npm run dev` for frontend development.

## Engineering verification

The published **v1.0.0** release was verified on December 29, 2026 at commit [407cd19](https://github.com/sasirubandara/student-management-system/commit/407cd19d4f30aed53691d50bdd0cd4d3f04f330a).

| Verification | Release result |
| --- | --- |
| Pest regression suite | 4,638 tests passed; 26,446 assertions |
| Laravel Pint | 490 files passed |
| Composer and npm dependency audits | No known vulnerabilities reported at the release checkpoint |
| Pull request workflows | 8/8 passed |
| Post-merge push workflows | 5/5 passed |
| Packaged production acceptance | 23 automated checkpoints passed |
| Stable release publication | Exact verified artifact and SHA-256 checksum published |

[Laravel CI evidence](https://github.com/sasirubandara/student-management-system/actions/runs/52486459336) · [Release automation evidence](https://github.com/sasirubandara/student-management-system/actions/runs/52486459246) · [Publication evidence](https://github.com/sasirubandara/student-management-system/actions/runs/52487056971) · [Release milestone](https://github.com/sasirubandara/student-management-system/issues/105)

Additional workflows cover independent MySQL concurrency, backup/recovery, Linux queue workers and Chromium report rendering, cross-browser/accessibility checks, synthetic load testing and locked-dependency security assurance. All integration tests use isolated synthetic data.

### Running tests

From the local development installation:

```bash
php -d memory_limit=512M vendor/bin/pest
vendor/bin/pint --test
composer validate
npm run build
```

Run a focused test using `php artisan test tests/Feature/UserManagementTest.php`. For optional MySQL, browser, report-export and load integrations, follow the respective documentation and use disposable test environments. Do not run integration fixtures against a real student database.

## Project structure

```text
app/                   Controllers, models, policies, services, jobs and commands
config/                Application, security, database and operational settings
database/              Migrations, factories and seeders
resources/             Blade views, JavaScript and CSS
routes/                Web, API and console routes
tests/                 Unit, feature, integration and benchmark suites
docs/                  Technical guides and release documentation
deploy/                Linux infrastructure configuration templates
scripts/               Release, backup, security and load tooling
.github/workflows/     CI, integration and release automation
```

## Documentation

| Area | Guides |
| --- | --- |
| Academic workflows | [Academic calendar](docs/academic-calendar.md), [MySQL scheduling and concurrency](docs/mysql-scheduling-integration.md), [full v1.0.0 feature reference](https://github.com/sasirubandara/student-management-system/blob/v1.0.0/README.md#features) |
| API and reporting | [REST API](docs/rest-api.md), [Export Center](docs/report-export-center.md), [Report export performance and reliability](docs/report-export-performance.md) |
| Security and privacy | [Security documentation](docs/security.md), [Content Security Policy](docs/content-security-policy.md), [Vulnerability reporting policy](SECURITY.md) |
| Quality and scale | [Application performance](docs/application-performance.md), [Load testing](docs/load-testing.md), [Browser testing and accessibility](docs/browser-testing-accessibility.md) |
| Operations and recovery | [Backup and disaster recovery](docs/backup-recovery.md), [Operational monitoring](docs/operational-monitoring.md), [Production deployment](docs/production-deployment.md), [Deployment automation](docs/deployment-automation.md) |
| Releases | [Changelog](CHANGELOG.md), [Distribution guide](docs/release-distribution.md), [Release acceptance and readiness](docs/release-readiness.md) |

The detailed historical development checkpoints, business rules, role matrix and test commands are preserved in the [original tagged v1.0.0 README](https://github.com/sasirubandara/student-management-system/blob/v1.0.0/README.md).

## Stable release

[Download v1.0.0 from GitHub Releases](https://github.com/sasirubandara/student-management-system/releases/tag/v1.0.0).

The release includes tagged source, a verified production archive containing locked PHP runtime dependencies and built frontend assets, and a companion SHA-256 checksum. Follow the [release distribution guide](docs/release-distribution.md) to verify the archive.

The application is finalized for its portfolio scope. Production deployment templates and checklists are maintained for optional future use. No live hosting, institutional acceptance, formal compliance or production workload capacity is claimed.

## Maintenance and security

The initial development milestone is complete. Ongoing changes may be handled through versioned maintenance releases and reviewed GitHub issues. Report suspected vulnerabilities privately according to the [security policy](SECURITY.md). Use synthetic records when demonstrating the application.
