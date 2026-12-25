# REST API (v1)

Active administrators and staff can read selected academic directories using Laravel Sanctum bearer tokens. A browser session alone cannot authenticate an API request. The only POST operations issue and revoke credentials.

**Base URL (local):** `http://127.0.0.1:8000/api/v1`

## Authentication and token lifecycle

### Issue a token

Send `POST /api/v1/auth/token` with `Content-Type: application/json` and `Accept: application/json`. Both fields are required strings. Supply a valid email address of up to 255 characters and a password of up to 4,096 characters.

```json
{
  "email": "staff@example.test",
  "password": "<account-password>"
}
```

A successful request returns `201 Created`. This example uses a placeholder for the secret.

```json
{
  "message": "API token issued successfully.",
  "token_type": "Bearer",
  "access_token": "<issued-token>",
  "expires_at": "2027-01-01T12:00:00+00:00"
}
```

The server selects the token owner, name, `read` ability and expiry. Extra client fields cannot override these choices. Each successful request creates a separate credential. Only this response contains the raw token. Store it securely and reuse it until revocation or expiry.

An unknown email, incorrect password, ineligible account or changed security state during issuance returns the same `422` response. Malformed inputs receive field-specific validation errors.

```json
{
  "message": "The provided credentials are invalid.",
  "errors": {
    "email": ["The provided credentials are invalid."]
  }
}
```

Send the token in an `Authorization: Bearer <access-token>` header with `Accept: application/json`. **Use HTTPS in production.** Never commit or share real tokens or passwords.

### Request limits and retries

| Scope | Limit |
|---|---|
| Client IP across all submitted identities | 5 token requests per minute |
| Normalized email and client IP together | 10 token requests per 10 minutes |

Both successful and unsuccessful requests count. Missing or malformed fields still consume the IP quota. The second limit uses a trimmed, lowercased email identifier for nonempty strings up to 255 characters. Web login has its own counters.

On `429`, wait the number of seconds in `Retry-After` before retrying. The longer window may still apply after the minute resets. Existing bearer tokens continue to work during issuance throttling.

### Expiration and account changes

Treat `expires_at` as an exclusive boundary. A token is valid for up to seven days, and use does not extend its lifetime. At or after expiry, discard it and authenticate again. Database cleanup can happen later.

| Event | Effect on issued tokens |
|---|---|
| Successful password change or deactivation | All tokens for that account are revoked |
| Reactivation | Old credentials stay revoked. Request a new token |
| Rejected or rolled-back account change | Existing tokens are preserved |
| Current-token logout | Only the presented credential is revoked |

A deleted token returns `401`. A recognized token can receive `403` if the owner is no longer eligible or the requested directory requires additional permission. Repeating the same request cannot grant missing permissions.

### Authenticated account

`GET /api/v1/auth/me` — returns `data.id`, `data.name`, `data.email`, and `data.role` for the authenticated user. A valid bearer token and active, supported account are required. The directory `read` ability is optional here.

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

Laravel computes the pagination links and metadata. The example abbreviates the links in `meta`.

## HTTP error responses

| Code | Meaning |
|---|---|
| 200 | Successful read or token revocation |
| 201 | Token issued |
| 401 | Missing, invalid, expired, or revoked token |
| 403 | Inactive/unsupported account or insufficient access permission |
| 404 | Unknown API path |
| 405 | Unsupported HTTP method on a registered API path |
| 422 | Invalid credentials, body, or query parameters |
| 429 | Token issuance rate limit exceeded |

Laravel returns JSON errors for API v1 requests. All v1 responses, including token issuance, logout, validation failures, throttling and rendered errors, carry `Cache-Control: private, no-store`. Keep bearer tokens out of URLs, logs and client-side caches.

## PowerShell local usage

Start the application with `php artisan serve`, and use a dedicated test account and synthetic academic data.

```powershell
$baseUrl = 'http://127.0.0.1:8000/api/v1'
$account = Get-Credential -UserName 'staff@example.test' -Message 'Enter test credentials'
$headers = $null
try {
    $body = @{
        email = $account.UserName
        password = $account.GetNetworkCredential().Password
    } | ConvertTo-Json

    $auth = Invoke-RestMethod -Method Post -Uri "$baseUrl/auth/token" `
        -ContentType 'application/json' -Body $body -Headers @{ Accept = 'application/json' }

    $headers = @{
        Authorization = "Bearer $($auth.access_token)"
        Accept = 'application/json'
    }

    $students = Invoke-RestMethod -Method Get -Uri "$baseUrl/students?per_page=10" -Headers $headers
    $students.data
} finally {
    try {
        if ($headers) {
            Invoke-RestMethod -Method Post -Uri "$baseUrl/auth/logout" -Headers $headers | Out-Null
        }
    } finally {
        Remove-Variable account, body, auth, headers -ErrorAction SilentlyContinue
    }
}
```

Do not print the plaintext token or save it in a repository file. These local HTTP examples must use HTTPS when deployed.

## Automated verification

```powershell
php -d memory_limit=512M vendor/bin/pest tests/Feature/Api/V1
php -d memory_limit=512M vendor/bin/pest
php vendor/bin/pint --test
```

See [API token lifecycle](security.md#api-token-lifecycle) for operational checks and [MySQL integration](mysql-scheduling-integration.md#token-issuance-and-password-changes) for simultaneous password changes and token issuance.