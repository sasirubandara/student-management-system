<?php

namespace App\Services\StudentEnrollments;

use App\Models\StudentEnrollment;
use Illuminate\Validation\ValidationException;

class ActiveEnrollmentGuard
{
    /**
     * Recheck the unique student/class pair after acquiring the student lock.
     */
    public function assertClassAvailable(int $studentId, int $classId): void
    {
        $existing = StudentEnrollment::query()
            ->where('student_id', $studentId)
            ->where('academic_class_id', $classId)
            ->lockForUpdate()
            ->first(['id']);

        if ($existing !== null) {
            throw ValidationException::withMessages([
                'student_id' => 'The student already has an enrollment in this class.',
            ]);
        }
    }

    /**
     * Reject a second active enrollment for a student.
     *
     * Call only after locking the student row in a transaction.
     */
    public function assertCanActivate(
        int $studentId,
        ?int $exceptEnrollmentId = null
    ): void {
        $existing = StudentEnrollment::query()
            ->where('student_id', $studentId)
            ->where('status', StudentEnrollment::STATUS_ACTIVE)
            ->when(
                $exceptEnrollmentId !== null,
                fn ($query) => $query->whereKeyNot(
                    $exceptEnrollmentId
                )
            )
            ->lockForUpdate()
            ->first(['id']);

        if ($existing !== null) {
            throw ValidationException::withMessages([
                'status' => 'This student already has an active enrollment.',
            ]);
        }
    }
}
