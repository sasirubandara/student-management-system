<?php

namespace App\Services;

use Illuminate\Http\Request;

/**
 * Keep only the bounded, non-credential form values needed to recover from
 * a failed production web submission. Never copy the entire request.
 */
final class ValidationFlashInput
{
    private const MAX_VALUE_BYTES = 8192;

    private const MAX_FLASH_BYTES = 65536;

    private const MAX_ROWS = 1000;

    public function forRequest(Request $request): array
    {
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return [];
        }

        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        $route = $request->route()?->getName();
        $budget = self::MAX_FLASH_BYTES;

        $fields = match ($route) {
            'login.store' => ['email'],
            'profile.update' => ['name', 'email'],
            'users.store' => ['name', 'email', 'role'],
            'users.role.update' => ['role'],
            'users.status.update' => ['is_active'],
            'students.store', 'students.update' => ['student_number', 'first_name', 'last_name', 'email', 'phone', 'date_of_birth', 'enrollment_date', 'status'],
            'teachers.store', 'teachers.update' => ['teacher_number', 'first_name', 'last_name', 'email', 'phone', 'date_of_birth', 'employment_date', 'status'],
            'students.documents.store' => ['title', 'category', 'description'],
            'academic-years.store', 'academic-years.update' => ['year', 'name', 'start_date', 'end_date'],
            'academic-years.terms.store', 'academic-terms.update' => ['academic_year_id', 'name', 'term_number', 'start_date', 'end_date'],
            'academic-classes.store', 'academic-classes.update' => ['name', 'code', 'grade_level', 'academic_year', 'description', 'status'],
            'subjects.store', 'subjects.update' => ['name', 'code', 'description', 'status'],
            'student-enrollments.store' => ['student_id', 'academic_class_id', 'enrollment_date', 'status', 'notes'],
            'student-enrollments.update' => ['enrollment_date', 'status', 'notes'],
            'student-promotions.store' => ['source_enrollment_id', 'destination_class_id', 'promotion_type', 'promotion_date', 'notes'],
            'teaching-assignments.store', 'teaching-assignments.update' => ['teacher_id', 'academic_class_id', 'subject_id'],
            'timetables.store', 'timetables.update' => ['academic_term_id', 'teaching_assignment_id', 'day_of_week', 'start_time', 'end_time'],
            'attendance-sessions.store' => ['teaching_assignment_id', 'attendance_date'],
            'examinations.store', 'examinations.update' => ['teaching_assignment_id', 'title', 'exam_type', 'exam_date', 'academic_term_id', 'start_time', 'end_time', 'maximum_marks', 'pass_marks', 'description'],
            'settings.update' => ['institution_name', 'institution_email', 'institution_phone', 'institution_address', 'current_academic_year', 'timezone', 'date_format'],
            'reports.exports.store' => ['report_type', 'format', 'student_id'],
            default => [],
        };

        $safe = $this->values($body, $fields, $budget);

        if ($route === 'academic-classes.subjects.store' && is_array($body['subject_ids'] ?? null)) {
            $safe['subject_ids'] = $this->rows($body['subject_ids'], [], $budget);
        }

        if ($route === 'attendance-sessions.student-attendances.save' && is_array($body['attendances'] ?? null)) {
            $safe['attendances'] = $this->rows($body['attendances'], ['student_enrollment_id', 'status', 'remarks'], $budget);
        }

        if ($route === 'examinations.results.save' && is_array($body['results'] ?? null)) {
            $safe['results'] = $this->rows($body['results'], ['student_enrollment_id', 'marks_obtained', 'remarks'], $budget);
        }

        if ($route === 'reports.exports.store' && is_array($body['filters'] ?? null)) {
            $safe['filters'] = $this->values($body['filters'], ['academic_class_id', 'subject_id', 'start_date', 'end_date'], $budget);
        }

        return $safe;
    }

    private function values(array $input, array $fields, int &$budget): array
    {
        $safe = [];

        foreach ($fields as $field) {
            if (array_key_exists($field, $input) && $this->admit($input[$field], $budget)) {
                $safe[$field] = $input[$field];
            }
        }

        return $safe;
    }

    private function rows(array $input, array $fields, int &$budget): array
    {
        $safe = [];

        foreach (array_slice($input, 0, self::MAX_ROWS, true) as $index => $row) {
            // The submitted form uses numeric array indices, not arbitrary keys.
            if (! is_int($index) || $index < 0 || $index >= self::MAX_ROWS || $budget < 64) {
                continue;
            }

            if ($fields === []) {
                if ($this->admit($row, $budget)) {
                    $safe[$index] = $row;
                }
            } elseif (is_array($row)) {
                $budget -= 64;
                $values = $this->values($row, $fields, $budget);

                if ($values !== []) {
                    $safe[$index] = $values;
                }
            }
        }

        return $safe;
    }

    private function admit(mixed $value, int &$budget): bool
    {
        if (is_string($value)) {
            // Do not truncate a value that could later be submitted as if complete.
            if (strlen($value) > self::MAX_VALUE_BYTES || preg_match('//u', $value) !== 1) {
                return false;
            }
        } elseif ($value !== null && ! is_int($value) && ! is_bool($value) && (! is_float($value) || ! is_finite($value))) {
            return false;
        }

        // Charge representation bytes as well as a conservative key/structure allowance.
        $encoded = json_encode($value);

        if (! is_string($encoded) || ($cost = strlen($encoded) + 64) > $budget) {
            return false;
        }

        $budget -= $cost;

        return true;
    }
}
