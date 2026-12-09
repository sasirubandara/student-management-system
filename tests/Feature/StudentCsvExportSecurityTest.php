<?php

use App\Models\AuditLog;
use App\Models\Student;
use App\Models\User;

/**
 * Decode the exported CSV while preserving field boundaries.
 *
 * @return array<int, array<int, string|null>>
 */
function parseStudentSecurityCsv(string $content): array
{
    $handle = fopen('php://temp', 'w+');

    if ($handle === false) {
        throw new RuntimeException(
            'Unable to open the CSV test stream.'
        );
    }

    try {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        fwrite($handle, $content);

        rewind($handle);

        $rows = [];

        while (($row = fgetcsv(
            $handle,
            null,
            ',',
            '"',
            ''
        )) !== false) {
            $rows[] = $row;
        }

        return $rows;
    } finally {
        fclose($handle);
    }
}

it('preserves ordinary student text and CSV field boundaries during exports', function (
    string $firstName,
    string $lastName
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    Student::factory()->create([
        'student_number' => 'SEC-EXPORT-001',
        'first_name' => $firstName,
        'last_name' => $lastName,
        'email' => 'synthetic@example.test',
        'phone' => '+94771234567',
        'date_of_birth' => '2010-01-15',
        'enrollment_date' => '2026-01-15',
        'status' => Student::STATUS_ACTIVE,
    ]);

    $response = $this->actingAs($staff)
        ->get(route('students.export'));

    $response->assertOk()
        ->assertDownload();

    $content = $response->streamedContent();

    expect($content)
        ->toStartWith("\xEF\xBB\xBF");

    expect(mb_check_encoding($content, 'UTF-8'))
        ->toBeTrue();

    $rows = parseStudentSecurityCsv($content);

    expect($rows)->toHaveCount(2);

    expect($rows[0])->toBe([
        'student_number',
        'first_name',
        'last_name',
        'email',
        'phone',
        'date_of_birth',
        'enrollment_date',
        'status',
    ]);

    expect($rows[1])->toHaveCount(8);

    expect($rows[1][0])->toBe('SEC-EXPORT-001');
    expect($rows[1][1])->toBe($firstName);
    expect($rows[1][2])->toBe($lastName);
    expect($rows[1][3])->toBe('synthetic@example.test');
    expect($rows[1][4])->toBe('+94771234567');
    expect($rows[1][7])->toBe(Student::STATUS_ACTIVE);

    $auditLog = AuditLog::query()
        ->where('event', 'student.csv_export_requested')
        ->sole();

    expect($auditLog->user_id)
        ->toBe($staff->getKey());

    expect($auditLog->properties['records_count'])
        ->toBe(1);

    expect($auditLog->properties['search_filter_applied'])
        ->toBeFalse();
})->with([
    'ordinary English text' => [
        'Alex',
        'Perera',
    ],
    'Sinhala text' => [
        'කමල්',
        'පෙරේරා',
    ],
    'Tamil text' => [
        'அருண்',
        'குமார்',
    ],
    'embedded comma' => [
        'Alex, Junior',
        'Perera',
    ],
    'embedded quotation marks' => [
        'Alex "Junior"',
        'Perera',
    ],
    'ordinary apostrophe' => [
        'Alex',
        "O'Connor",
    ],
]);

it('preserves ordinary student identifiers and telephone numbers in exported CSV records', function (
    string $studentNumber,
    string $phone
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    Student::factory()->create([
        'student_number' => $studentNumber,
        'first_name' => 'Synthetic',
        'last_name' => 'Student',
        'phone' => $phone,
        'status' => Student::STATUS_ACTIVE,
    ]);

    $response = $this->actingAs($staff)
        ->get(route('students.export'));

    $response->assertOk()
        ->assertDownload();

    $rows = parseStudentSecurityCsv(
        $response->streamedContent()
    );

    expect($rows)->toHaveCount(2);

    expect($rows[1])->toHaveCount(8);

    expect($rows[1][0])->toBe($studentNumber);

    expect($rows[1][4])->toBe($phone);
})->with([
    'ordinary student identifier' => [
        'STU-2026-001',
        '0771234567',
    ],
    'identifier with leading zeros' => [
        '00001234',
        '0771234567',
    ],
    'international telephone number' => [
        'STU-2026-002',
        '+94771234567',
    ],
    'formatted international telephone number' => [
        'STU-2026-003',
        '+94 77 123 4567',
    ],
    'formatted local telephone number' => [
        'STU-2026-004',
        '077-123-4567',
    ],
]);

it('exports nullable student fields as empty CSV cells without shifting columns', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    Student::factory()->create([
        'student_number' => 'SEC-EXPORT-NULL',
        'first_name' => 'Synthetic',
        'last_name' => 'Student',
        'email' => null,
        'phone' => null,
        'date_of_birth' => null,
        'enrollment_date' => '2026-01-15',
        'status' => Student::STATUS_ACTIVE,
    ]);

    $response = $this->actingAs($staff)
        ->get(route('students.export'));

    $response->assertOk()
        ->assertDownload();

    $rows = parseStudentSecurityCsv(
        $response->streamedContent()
    );

    expect($rows)->toHaveCount(2);

    expect($rows[1])->toHaveCount(8);

    expect($rows[1][0])->toBe('SEC-EXPORT-NULL');

    expect($rows[1][1])->toBe('Synthetic');

    expect($rows[1][2])->toBe('Student');

    expect($rows[1][3])->toBe('');

    expect($rows[1][4])->toBe('');

    expect($rows[1][5])->toBe('');

    expect($rows[1][7])->toBe(Student::STATUS_ACTIVE);
});

it('returns student CSV exports as private non-cacheable downloads', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $response = $this->actingAs($staff)
        ->get(route('students.export'));

    $response->assertOk()
        ->assertDownload()
        ->assertHeader(
            'Content-Type',
            'text/csv; charset=UTF-8'
        )
        ->assertHeader(
            'X-Content-Type-Options',
            'nosniff'
        );

    $cacheControl = $response->headers->get(
        'Cache-Control'
    );

    expect($cacheControl)
        ->toContain('no-store');

    expect($response->headers->get(
        'Content-Disposition'
    ))->toStartWith('attachment');
});

it('applies text protection independently of telephone formatting exceptions', function (
    string $field,
    int $column,
    string $value
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $student = Student::factory()->create([
        'student_number' => 'SEC-EXPORT-TEXT',
        'first_name' => 'Synthetic',
        'last_name' => 'Student',
        'email' => 'synthetic@example.test',
        'phone' => '+94771234567',
        'status' => Student::STATUS_ACTIVE,
        $field => $value,
    ]);

    $originalAttributes = $student
        ->fresh()
        ->getAttributes();

    ksort($originalAttributes);

    $response = $this->actingAs($staff)
        ->get(route('students.export'));

    $response->assertOk()
        ->assertDownload();

    $rows = parseStudentSecurityCsv(
        $response->streamedContent()
    );

    expect($rows)->toHaveCount(2);

    expect($rows[1])->toHaveCount(8);

    expect($rows[1][$column])
        ->toBe("'".$value);

    expect($rows[1][4])
        ->toBe('+94771234567');

    $currentAttributes = $student
        ->fresh()
        ->getAttributes();

    ksort($currentAttributes);

    expect($currentAttributes)
        ->toBe($originalAttributes);
})->with([
    'plus-prefixed student identifier' => [
        'student_number', 0, '+12345',
    ],
    'negative-prefixed student identifier' => [
        'student_number', 0, '-12345',
    ],
    'plus-prefixed first name' => [
        'first_name', 1, '+12345',
    ],
    'negative-prefixed first name' => [
        'first_name', 1, '-12345',
    ],
    'plus-prefixed last name' => [
        'last_name', 2, '+12345',
    ],
    'negative-prefixed last name' => [
        'last_name', 2, '-12345',
    ],
]);

it('preserves legitimate international telephone formatting in CSV phone cells', function (
    string $phone
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $student = Student::factory()->create([
        'student_number' => 'SEC-EXPORT-PHONE',
        'first_name' => 'Synthetic',
        'last_name' => 'Student',
        'phone' => $phone,
        'status' => Student::STATUS_ACTIVE,
    ]);

    $response = $this->actingAs($staff)
        ->get(route('students.export'));

    $response->assertOk()
        ->assertDownload();

    $rows = parseStudentSecurityCsv(
        $response->streamedContent()
    );

    expect($rows)->toHaveCount(2);

    expect($rows[1])->toHaveCount(8);

    expect($rows[1][4])->toBe($phone);

    expect($student->fresh()->phone)
        ->toBe($phone);
})->with([
    'international telephone number' => [
        '+94771234567',
    ],
    'space-separated telephone number' => [
        '+94 77 123 4567',
    ],
    'hyphen-separated telephone number' => [
        '+94-77-123-4567',
    ],
    'parenthesized area code' => [
        '+94 (77) 123 4567',
    ],
]);

it('preserves ordinary student text without unnecessary export prefixes', function (
    string $value
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    Student::factory()->create([
        'student_number' => 'SEC-EXPORT-ORDINARY',
        'first_name' => $value,
        'last_name' => 'Student',
        'status' => Student::STATUS_ACTIVE,
    ]);

    $response = $this->actingAs($staff)
        ->get(route('students.export'));

    $response->assertOk()
        ->assertDownload();

    $rows = parseStudentSecurityCsv(
        $response->streamedContent()
    );

    expect($rows)->toHaveCount(2);

    expect($rows[1])->toHaveCount(8);

    expect($rows[1][1])->toBe($value);
})->with([
    'ordinary alphabetic text' => ['Alex'],
    'ordinary numeric text' => ['12345'],
    'leading zero text' => ['000123'],
    'embedded hyphen' => ['Anne-Marie'],
    'embedded plus sign' => ['Grade A+'],
    'embedded apostrophe' => ["O'Connor"],
    'Sinhala text' => ['කමල්'],
    'Tamil text' => ['அருண்'],
]);
