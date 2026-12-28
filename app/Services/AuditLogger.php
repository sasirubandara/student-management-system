<?php

namespace App\Services;

use App\Models\ApplicationSetting;
use App\Models\AuditLog;
use App\Models\ReportExportRequest;
use App\Models\StudentAttendance;
use App\Models\User;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class AuditLogger
{
    private const PROFILE_FIELDS = [
        'first_name',
        'last_name',
        'email',
        'phone',
        'date_of_birth',
        'status',
    ];

    /**
     * Record an application activity.
     */
    public function record(
        string $event,
        ?Model $auditable = null,
        array $properties = [],
        ?User $actor = null
    ): AuditLog {
        return $this->persist($event, $auditable, $properties, $actor ?? Auth::user());
    }

    /**
     * Record system activity without inheriting an authenticated user.
     */
    public function recordSystem(
        string $event,
        ?Model $auditable = null,
        array $properties = []
    ): AuditLog {
        return $this->persist($event, $auditable, $properties, null);
    }

    private function verifiedActorId(User $actor): int
    {
        $id = $actor->getKey();

        if (
            ! $actor->exists
            || ! is_int($id)
            || $actor->getRawOriginal($actor->getKeyName()) === null
            || $actor->isDirty($actor->getKeyName())
            || ! User::query()->useWritePdo()->whereKey($id)->exists()
        ) {
            throw new RuntimeException('The audit actor identity could not be verified.');
        }

        return $id;
    }

    private function persist(
        string $event,
        ?Model $auditable,
        array $properties,
        ?User $actor,
        string $failureMessage = 'Audit entry was not saved.'
    ): AuditLog {
        $actorId = $actor === null ? null : $this->verifiedActorId($actor);

        $entry = new AuditLog([
            'user_id' => $actorId,
            'event' => $event,
            'auditable_type' => $auditable?->getMorphClass(),
            'auditable_id' => $auditable?->getKey(),
            'properties' => $this->minimizeProperties($event, $properties),
            'ip_address' => null,
            'user_agent' => null,
            'created_at' => now(),
        ]);

        if (
            ! $entry->save()
            || ! $entry->wasRecentlyCreated
            || ! $entry->exists
            || $entry->getKey() === null
        ) {
            throw new RuntimeException($failureMessage);
        }

        return $entry;
    }

    /**
     * A self-service password change must commit with its audit entry.
     */
    public function recordPasswordChange(User $profile): void
    {
        $this->recordAccountEvent(
            $profile,
            'auth.password_changed',
            'Password change audit entry was not saved.'
        );
    }

    public function recordApiTokenIssued(User $owner): void
    {
        $this->recordAccountEvent(
            $owner,
            'auth.api_token_issued',
            'API token issuance audit entry was not saved.'
        );
    }

    public function recordApiTokenRevoked(User $owner): void
    {
        $this->recordAccountEvent(
            $owner,
            'auth.api_token_revoked',
            'API token revocation audit entry was not saved.'
        );
    }

    public function recordPasswordTokenRevocations(User $owner, int $count): void
    {
        $this->recordTokenRevocations($owner, $owner, 'password_changed', $count);
    }

    public function recordDeactivationTokenRevocations(User $owner, User $administrator, int $count): void
    {
        $this->recordTokenRevocations($owner, $administrator, 'account_deactivated', $count);
    }

    private function recordTokenRevocations(User $owner, User $actor, string $reason, int $count): void
    {
        $this->recordAccountEvent(
            $owner,
            'auth.api_tokens_revoked',
            'Account-wide token revocation audit entry was not saved.',
            actor: $actor,
            properties: ['reason' => $reason, 'revoked_count' => $count]
        );
    }

    /**
     * Self-service events default to the verified account, never the ambient web guard.
     */
    private function recordAccountEvent(
        User $account,
        string $event,
        string $failureMessage,
        ?User $actor = null,
        array $properties = []
    ): void {
        $this->persist($event, $account, $properties, $actor ?? $account, $failureMessage);
    }

    public function recordWebLogin(User $actor): void
    {
        $this->recordWebSessionEvent('auth.login_succeeded', $actor);
    }

    public function recordWebLogout(User $actor): void
    {
        $this->recordWebSessionEvent('auth.logged_out', $actor);
    }

    private function recordWebSessionEvent(string $event, User $actor): void
    {
        // The guard has already changed state. An audit outage must not interrupt the response.
        try {
            $this->record($event, actor: $actor);
        } catch (Throwable) {
            $this->warnAuthenticationAuditFailure('web');
        }
    }

    public function recordFailedWebLogin(?string $ip): void
    {
        $this->recordFailedLogin('web', 'auth.login_failed', $ip);
    }

    public function recordFailedApiLogin(?string $ip): void
    {
        $this->recordFailedLogin('api', 'auth.api_login_failed', $ip);
    }

    /**
     * Claim one fixed window per channel and source, independently of request throttling.
     */
    private function recordFailedLogin(string $channel, string $event, ?string $ip): void
    {
        try {
            $source = hash_hmac('sha256', $channel.'-login:'.($ip ?? 'unknown'), config('app.key'));

            if (! Cache::add('audit:'.$channel.'-login-failed:'.$source, true, 60)) {
                return;
            }

            // A rejected login has neither a verified actor nor an account target.
            $this->persist($event, null, [], null);
        } catch (Throwable) {
            $this->warnAuthenticationAuditFailure($channel);
        }
    }

    private function warnAuthenticationAuditFailure(string $channel): void
    {
        // Never forward exception details, credentials or request data to diagnostics.
        $message = $channel === 'api'
            ? 'Unable to record an API authentication event.'
            : 'Unable to record a web authentication event.';

        rescue(
            static fn () => Log::warning($message),
            report: false
        );
    }

    /**
     * Apply the same privacy boundary to new and historical audit properties.
     * Historical records are never rewritten by this projection.
     */
    public function minimizeProperties(string $event, array $properties): array
    {
        return $this->sanitizeProperties($this->restrictEventProperties($event, $properties));
    }

    /**
     * Rebuild restricted events from permitted fields before applying the shared sanitizer.
     */
    private function restrictEventProperties(string $event, array $properties): array
    {
        if ($event === 'application_settings.updated') {
            return $this->settingsProperties($properties);
        }

        $allowed = match ($event) {
            'student.created', 'student.updated' => [...self::PROFILE_FIELDS, 'student_number', 'enrollment_date'],
            'teacher.created', 'teacher.updated' => [...self::PROFILE_FIELDS, 'teacher_number', 'employment_date'],
            'student.archived', 'student.restored', 'teacher.archived', 'teacher.restored' => ['deleted_at'],
            'examination.result_created', 'examination.result_updated' => ['marks_obtained', 'grade', 'remarks'],
            'examination.result_deleted', 'attendance.record_deleted' => ['deleted'],
            'attendance.record_created' => ['status'],
            'attendance.record_updated' => ['status', 'remarks'],
            default => null,
        };

        if ($allowed === null) {
            return $this->restrictFileEventProperties($event, $properties);
        }

        $safe = $this->changedFieldProperties($properties, $allowed);

        return match ($event) {
            'examination.result_created', 'examination.result_updated', 'examination.result_deleted' => $this->resultProperties(
                $event,
                $properties,
                $safe
            ),
            'attendance.record_updated' => $this->withAcademicChanges($safe, $properties, ['status']),
            default => $safe,
        };
    }

    /**
     * Accept both settings payload formats on write. Never copy contact values into history.
     */
    private function settingsProperties(array $properties): array
    {
        $safe = [];
        $contacts = $properties['changed_contact_fields'] ?? [];
        $changes = $properties['changes'] ?? [];

        if (! is_array($contacts) || ! array_is_list($contacts)) {
            $contacts = [];
        }

        if (! is_array($changes)) {
            $changes = [];
        }

        foreach ($changes as $field => $pair) {
            if (
                ! is_string($field)
                || ! is_array($pair)
                || ! array_key_exists('old', $pair)
                || ! array_key_exists('new', $pair)
            ) {
                continue;
            }

            $old = $pair['old'];
            $new = $pair['new'];

            if (in_array($field, ApplicationSetting::CONTACT_FIELDS, true)) {
                if (
                    (is_string($old) || $old === null)
                    && (is_string($new) || $new === null)
                    && $old !== $new
                ) {
                    $contacts[] = $field;
                }

                continue;
            }

            if ($this->validSettingValue($field, $old) && $this->validSettingValue($field, $new)) {
                $safe['changes'][$field] = ['old' => $old, 'new' => $new];
            }
        }

        foreach (ApplicationSetting::CONTACT_FIELDS as $field) {
            if (in_array($field, $contacts, true)) {
                $safe['changed_contact_fields'][] = $field;
            }
        }

        return $safe;
    }

    private function validSettingValue(string $field, mixed $value): bool
    {
        return match ($field) {
            'institution_name' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 255,
            'current_academic_year' => is_int($value) && $value >= 2000 && $value <= 2100,
            'timezone' => is_string($value) && in_array(
                $value,
                DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),
                true
            ),
            'date_format' => in_array($value, ApplicationSetting::DATE_FORMATS, true),
            default => false,
        };
    }

    /**
     * Keep operational summaries without filenames, document content, rows or filter values.
     */
    private function restrictFileEventProperties(string $event, array $properties): array
    {
        $fields = match ($event) {
            'student.document_uploaded', 'student.document_deleted' => ['student_id', 'category', 'mime_type', 'file_size'],
            'student.csv_import_processed' => ['imported_rows', 'failed_rows', 'has_errors'],
            'student.csv_export_requested' => ['records_count', 'search_filter_applied'],
            'student.csv_template_download_requested' => [],
            'reports.student.exported' => ['format', 'report_type'],
            'reports.attendance.exported', 'reports.examinations.exported' => ['format', 'report_type', 'filters_applied'],
            'reports.export.requested', 'reports.export.generated', 'reports.export.downloaded' => ['report_type', 'format'],
            default => null,
        };

        if ($fields === null) {
            return $properties;
        }

        $safe = [];

        foreach ($fields as $field) {
            $value = $properties[$field] ?? null;

            $valid = match ($field) {
                'student_id' => is_int($value) && $value > 0,
                'category' => in_array($value, ['academic', 'identification', 'consent', 'other'], true),
                'mime_type' => in_array($value, ['application/pdf', 'image/jpeg', 'image/png'], true),
                'file_size', 'imported_rows', 'failed_rows', 'records_count' => is_int($value) && $value >= 0,
                'has_errors', 'search_filter_applied', 'filters_applied' => is_bool($value),
                'format' => in_array($value, [ReportExportRequest::FORMAT_PDF, ReportExportRequest::FORMAT_XLSX], true),
                'report_type' => $this->validReportType($event, $value),
                default => false,
            };

            if ($valid) {
                $safe[$field] = $value;
            }
        }

        if ($event === 'student.document_deleted') {
            $safe += $this->changedFieldProperties($properties, ['deleted']);
        }

        return $safe;
    }

    private function validReportType(string $event, mixed $value): bool
    {
        // Direct exports and queued requests use different report identifiers.
        return match ($event) {
            'reports.student.exported' => $value === 'student_academic',
            'reports.attendance.exported' => $value === 'attendance',
            'reports.examinations.exported' => $value === 'examinations',
            'reports.export.requested', 'reports.export.generated', 'reports.export.downloaded' => in_array($value, [
                ReportExportRequest::REPORT_STUDENT,
                ReportExportRequest::REPORT_ATTENDANCE,
                ReportExportRequest::REPORT_EXAMINATION,
            ], true),
            default => false,
        };
    }

    private function changedFieldProperties(array $properties, array $allowed): array
    {
        $fields = $properties['changed_fields'] ?? null;

        if (! is_array($fields) || ! array_is_list($fields)) {
            return [];
        }

        $accepted = [];

        foreach ($fields as $field) {
            if (is_string($field) && in_array($field, $allowed, true)) {
                $accepted[$field] = true;
            }
        }

        return $accepted === [] ? [] : ['changed_fields' => array_keys($accepted)];
    }

    private function resultProperties(string $event, array $properties, array $safe): array
    {
        foreach (['examination_id', 'student_enrollment_id'] as $key) {
            $id = $properties[$key] ?? null;

            if (is_int($id) && $id > 0) {
                $safe[$key] = $id;
            }
        }

        $fields = ['marks_obtained', 'grade'];

        if ($event === 'examination.result_updated') {
            return $this->withAcademicChanges($safe, $properties, $fields);
        }

        $values = $properties['values'] ?? null;

        if (is_array($values)) {
            foreach ($fields as $field) {
                $value = $values[$field] ?? null;

                if ($this->validAcademicValue($field, $value)) {
                    $safe['values'][$field] = $value;
                }
            }
        }

        return $safe;
    }

    /**
     * Preserve complete transitions only. Remarks may appear as a field name, never as text.
     */
    private function withAcademicChanges(array $safe, array $properties, array $fields): array
    {
        $changes = $properties['changes'] ?? null;

        if (! is_array($changes)) {
            return $safe;
        }

        foreach ($fields as $field) {
            $pair = $changes[$field] ?? null;

            if (! is_array($pair) || ! in_array($field, $safe['changed_fields'] ?? [], true)) {
                continue;
            }

            $old = $pair['old'] ?? null;
            $new = $pair['new'] ?? null;

            if ($this->validAcademicValue($field, $old) && $this->validAcademicValue($field, $new)) {
                $safe['changes'][$field] = ['old' => $old, 'new' => $new];
            }
        }

        return $safe;
    }

    private function validAcademicValue(string $field, mixed $value): bool
    {
        return match ($field) {
            'marks_obtained' => is_numeric($value) && is_finite((float) $value) && $value >= 0,
            'grade' => is_string($value) && in_array(
                $value,
                array_column(config('examinations.grading_scale', []), 'grade'),
                true
            ),
            'status' => in_array($value, [
                StudentAttendance::STATUS_PRESENT,
                StudentAttendance::STATUS_ABSENT,
                StudentAttendance::STATUS_LATE,
                StudentAttendance::STATUS_EXCUSED,
            ], true),
            default => false,
        };
    }

    /**
     * Remove sensitive information from audit properties.
     */
    private function sanitizeProperties(array $properties): array
    {
        $sanitized = [];

        foreach ($properties as $key => $value) {
            if ($this->isSensitivePropertyKey((string) $key)) {
                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeProperties($value);

                continue;
            }

            if (is_string($value)) {
                $sanitized[$key] = mb_substr($value, 0, 500);

                continue;
            }

            if (
                is_int($value)
                || is_float($value)
                || is_bool($value)
                || $value === null
            ) {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    private function isSensitivePropertyKey(string $key): bool
    {
        // Compare sensitive keys across separators without rewriting stored keys.
        $compact = preg_replace('/[^a-z0-9]+/', '', strtolower($key));

        if ($compact === null) {
            return true;
        }

        // Match whole keys so academic fields such as membership_id survive.
        if (in_array($compact, [
            'ip',
            'ipaddress',
            'clientip',
            'clientipaddress',
            'remoteaddr',
            'remoteaddress',
            'useragent',
            'httpuseragent',
            'forwarded',
            'httpforwarded',
            'xforwardedfor',
            'httpxforwardedfor',
            'xrealip',
            'httpxrealip',
        ], true)) {
            return true;
        }

        if (in_array($compact, ['attendancesessionid', 'attendancesessionids'], true)) {
            return false;
        }

        if (preg_match(
            '/password|passphrase|token|secret|authorization|cookie|apikey|credential|privatekey'
            .'|sessionid|recoverycode|backupcode|twofactorcode|onetimecode/',
            $compact
        ) !== 0) {
            return true;
        }

        // Keep word boundaries for short OTP names. Compacting "snapshot_path" creates "otp".
        if (! str_contains($compact, 'otp')) {
            return false;
        }

        $words = preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', ' ', $key);

        return $words === null
            || preg_match(
                '/(?:^|[^a-z0-9])[th]?o[^a-z0-9]*t[^a-z0-9]*p|otp(?:$|[^a-z0-9]|code|value|pin)/i',
                $words
            ) !== 0;
    }
}
