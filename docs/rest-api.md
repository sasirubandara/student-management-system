# REST API (v1)

The Student Management System exposes a **read-only JSON API** for selected academic directories. It uses Laravel Sanctum personal access tokens. API access is limited to active administrator and staff accounts; the existing web login remains session-based.

**Base URL (local):** `http://127.0.0.1:8000/api/v1`

## Authentication and token lifecycle

### Issue a token

`POST /api/v1/auth/token` — public endpoint, rate-limited to five requests per minute.

```json
{
  "email": "staff@example.test",
  "password": "<account-password>"
}
```

A successful request responds with HTTP `201` and fields `message`, `token_type` (`Bearer`), `access_token`, and `expires_at`. The token is issued with the `read` ability and expires in **seven days**. The raw token is shown only at issuance; the database stores its hash.

Credential failures, inactive accounts, and unsupported roles receive a generic validation error rather than disclosing account eligibility.

Send the token in an `Authorization: Bearer <access-token>` header with `Accept: application/json`. **Use HTTPS in production.** Never commit or share real tokens or passwords.

### Authenticated account

`GET /api/v1/auth/me` — returns `data.id`, `data.name`, `data.email`, and `data.role` for the authenticated user. A valid bearer token and active, supported account are required.

### Revoke current token

`POST /api/v1/auth/logout` — revokes only the bearer token used for the request, without revoking the user's other tokens. Logout does not require a `read` ability.

## Academic directory endpoints

| Method | Path | Supported query parameters | Returned record fields |
|---|---|---|---|
| GET | `/api/v1/students` | `search`, `status`, `page`, `per_page` | `id`, `student_number`, `first_name`, `last_name`, `status`, `enrollment_date` |
| GET | `/api/v1/teachers` | `search`, `status`, `page`, `per_page` | `id`, `teacher_number`, `first_name`, `last_name`, `status` |
| GET | `/api/v1/academic-classes` | `search`, `status`, `academic_year`, `page`, `per_page` | `id`, `name`, `code`, `grade_level`, `academic_year`, `status` |
| GET | `/api/v1/subjects` | `search`, `status`, `page`, `per_page` | `id`, `name`, `code`, `status` |

All four endpoints require Sanctum bearer authentication, an active administrator or staff account, the token's `read` ability, and the relevant Laravel resource policy's `viewAny` permission.

- `search`: optional string, maximum 255 characters; searches names and record codes/numbers.
- `status`: optional, `active` or `inactive`.
- `academic_year`: optional numeric year from 2000 to 2100, for academic classes only.
- `page`: positive integer.
- `per_page`: integer from 1 to 100; default 15.

All results are paginated as JSON with `data`, `links`, and `meta`. Soft-deleted (archived) records are excluded. Student and teacher email addresses, phone numbers, birth dates, and other nonapproved fields are not returned by the directory resources.

Example:

`GET /api/v1/students?status=active&per_page=10&page=1`

```json
{
  "data": [
    {
      "id": 1,
      "student_number": "STU-001",
      "first_name": "Example",
      "last_name": "Student",
      "status": "active",
      "enrollment_date": "2026-11-01"
    }
  ],
  "links": {
    "first": "http://127.0.0.1:8000/api/v1/students?status=active&per_page=10&page=1",
    "last": "http://127.0.0.1:8000/api/v1/students?status=active&per_page=10&page=1",
    "prev": null,
    "next": null
  },
  "meta": {
    "current_page": 1,
    "from": 1,
    "last_page": 1,
    "links": [],
    "path": "http://127.0.0.1:8000/api/v1/students",
    "per_page": 10,
    "to": 1,
    "total": 1
  }
}
```

The response is illustrative; Laravel computes the actual pagination links and metadata.

## HTTP error responses

| Code | Meaning |
|---|---|
| 200 | Successful read or token revocation |
| 201 | Token issued |
| 401 | Missing, invalid, expired, or revoked token |
| 403 | Inactive/unsupported account or insufficient access permission |
| 405 | Unsupported HTTP method on a registered API path |
| 422 | Invalid credentials, body, or query parameters |
| 429 | Token issuance rate limit exceeded |

API failures use JSON rather than browser-login redirects. There are no academic write endpoints in this version.

## PowerShell local usage

Start the application with `php artisan serve`, and use a dedicated test account and synthetic academic data.

```powershell
$baseUrl = 'http://127.0.0.1:8000/api/v1'
$credentials = @{
    email = 'staff@example.test'
    password = '<account-password>'
} | ConvertTo-Json

$auth = Invoke-RestMethod -Method Post -Uri "$baseUrl/auth/token" `
    -ContentType 'application/json' -Body $credentials

$headers = @{
    Authorization = "Bearer $($auth.access_token)"
    Accept = 'application/json'
}

$students = Invoke-RestMethod -Method Get -Uri "$baseUrl/students?per_page=10" -Headers $headers
$students.data

Invoke-RestMethod -Method Post -Uri "$baseUrl/auth/logout" -Headers $headers
```

Do not print the plaintext token or save it in a repository file. These local HTTP examples must use HTTPS when deployed.

## Automated verification

```powershell
php -d memory_limit=512M artisan test tests/Feature/Api/V1
php -d memory_limit=512M artisan test
php vendor/bin/pint --test
```

The API feature suite covers token issuance, expiry, revocation, role eligibility, authorization, filtering, pagination, archived records, response-field restrictions, and unsupported write attempts. A full post-API regression run is required before merging Issue #55.