<?php

use App\Models\AuditLog;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentCsvImporter;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

it('rejects invalid CSV header structures without persisting student records', function (
    string $header,
    string $row
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $file = UploadedFile::fake()->createWithContent(
        'students.csv',
        $header."\n".$row
    );

    $this->actingAs($staff)
        ->from(route('students.import.create'))
        ->post(route('students.import.store'), [
            'file' => $file,
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasErrors('file');

    $this->assertDatabaseCount('students', 0);

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'student.csv_import_processed',
    ]);
})->with([
    'duplicate column' => [
        'student_number,first_name,last_name,enrollment_date,first_name',
        'SEC-CSV-001,Alex,Perera,2026-01-15,Other',
    ],
    'case-insensitive duplicate column' => [
        'student_number,first_name,last_name,enrollment_date,FIRST_NAME',
        'SEC-CSV-001,Alex,Perera,2026-01-15,Other',
    ],
    'whitespace-normalized duplicate column' => [
        'student_number,first_name,last_name,enrollment_date, first_name ',
        'SEC-CSV-001,Alex,Perera,2026-01-15,Other',
    ],
    'empty column name' => [
        'student_number,first_name,last_name,enrollment_date,',
        'SEC-CSV-001,Alex,Perera,2026-01-15,',
    ],
    'whitespace-only column name' => [
        'student_number,first_name,last_name,enrollment_date,   ',
        'SEC-CSV-001,Alex,Perera,2026-01-15,',
    ],
    'server-controlled primary key column' => [
        'student_number,first_name,last_name,enrollment_date,id',
        'SEC-CSV-001,Alex,Perera,2026-01-15,999',
    ],
    'server-controlled archive timestamp column' => [
        'student_number,first_name,last_name,enrollment_date,deleted_at',
        'SEC-CSV-001,Alex,Perera,2026-01-15,2020-01-01',
    ],
]);

it('rejects unsupported CSV headers without reflecting uploaded column values', function (
    string $unsupportedColumn
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date,'
            .$unsupportedColumn,
        'SEC-CSV-HEADER,Alex,Perera,2026-01-15,Example',
    ]);

    $this->actingAs($staff)
        ->from(route('students.import.create'))
        ->post(route('students.import.store'), [
            'file' => UploadedFile::fake()
                ->createWithContent('students.csv', $csv),
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasErrors('file')
        ->assertSessionMissing('import_result');

    $message = session('errors')->first('file');

    expect($message)
        ->toBe(
            'The CSV header contains unsupported columns. Use the provided CSV template.'
        );

    expect(strlen($message))
        ->toBeLessThanOrEqual(512);

    expect($message)
        ->not->toContain($unsupportedColumn);

    $this->assertDatabaseCount('students', 0);

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'student.csv_import_processed',
    ]);
})->with([
    'ordinary unsupported column' => [
        'synthetic_unknown_column',
    ],
    'oversized ASCII column' => [
        str_repeat('x', 4096),
    ],
    'oversized Sinhala column' => [
        str_repeat('ක', 1024),
    ],
    'oversized Tamil column' => [
        str_repeat('க', 1024),
    ],
]);

it('preserves multilingual UTF-8 student information during CSV imports', function (
    string $firstName,
    string $lastName,
    string $prefix
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $csv = $prefix
        ."student_number,first_name,last_name,enrollment_date\n"
        ."SEC-CSV-UTF8,{$firstName},{$lastName},2026-01-15\n";

    $file = UploadedFile::fake()->createWithContent(
        'students.csv',
        $csv
    );

    $this->actingAs($staff)
        ->post(route('students.import.store'), [
            'file' => $file,
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('import_result', function (
            array $result
        ): bool {
            return $result['imported'] === 1
                && $result['failed'] === 0
                && $result['errors'] === []
                && $result['file_error'] === null;
        });

    $this->assertDatabaseHas('students', [
        'student_number' => 'SEC-CSV-UTF8',
        'first_name' => $firstName,
        'last_name' => $lastName,
        'status' => Student::STATUS_ACTIVE,
    ]);
})->with([
    'English UTF-8' => [
        'Alex',
        'Perera',
        '',
    ],
    'Sinhala UTF-8' => [
        'කමල්',
        'පෙරේරා',
        '',
    ],
    'Tamil UTF-8' => [
        'அருண்',
        'குமார்',
        '',
    ],
    'English UTF-8 with BOM' => [
        'Alex',
        'Perera',
        "\xEF\xBB\xBF",
    ],
    'Sinhala UTF-8 with BOM' => [
        'කමල්',
        'පෙරේරා',
        "\xEF\xBB\xBF",
    ],
    'Tamil UTF-8 with BOM' => [
        'அருண்',
        'குமார்',
        "\xEF\xBB\xBF",
    ],
]);

it('supports normalized and reordered permitted CSV headers', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $csv = implode("\n", [
        ' FIRST_NAME ,LAST_NAME, ENROLLMENT_DATE ,STUDENT_NUMBER',
        'Alex,Perera,2026-01-15,SEC-CSV-REORDERED',
    ]);

    $this->actingAs($staff)
        ->post(route('students.import.store'), [
            'file' => UploadedFile::fake()
                ->createWithContent('students.csv', $csv),
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('import_result', function (
            array $result
        ): bool {
            return $result['imported'] === 1
                && $result['failed'] === 0;
        });

    $this->assertDatabaseHas('students', [
        'student_number' => 'SEC-CSV-REORDERED',
        'first_name' => 'Alex',
        'last_name' => 'Perera',
        'status' => Student::STATUS_ACTIVE,
    ]);
});

it('rejects unsupported CSV encodings before importing any student records', function (
    string $invalidValue
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $existingStudent = Student::factory()->create([
        'student_number' => 'SEC-CSV-EXISTING',
    ]);

    $originalAttributes = $existingStudent
        ->fresh()
        ->getAttributes();

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        'SEC-CSV-VALID,Alex,Perera,2026-01-15',
        "SEC-CSV-INVALID,{$invalidValue},Silva,2026-01-15",
    ]);

    $file = UploadedFile::fake()
        ->createWithContent('students.csv', $csv);

    $this->actingAs($staff)
        ->from(route('students.import.create'))
        ->post(route('students.import.store'), [
            'file' => $file,
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasErrors('file')
        ->assertSessionMissing('import_result');

    $this->assertDatabaseCount('students', 1);

    $this->assertDatabaseMissing('students', [
        'student_number' => 'SEC-CSV-VALID',
    ]);

    $this->assertDatabaseMissing('students', [
        'student_number' => 'SEC-CSV-INVALID',
    ]);

    expect($existingStudent->fresh()->getAttributes())
        ->toBe($originalAttributes);

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'student.csv_import_processed',
    ]);
})->with([
    'invalid UTF-8 byte' => ["Name\xFF"],
    'invalid UTF-8 sequence' => ["Name\xC3\x28"],
    'truncated UTF-8 sequence' => ["Name\xE2\x82"],
    'embedded null byte' => ["Name\x00Value"],
]);

it('rejects CSV files encoded as UTF-16', function (
    string $encoding,
    string $bom
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        'SEC-CSV-UTF16,Alex,Perera,2026-01-15',
    ]);

    $content = $bom.mb_convert_encoding(
        $csv,
        $encoding,
        'UTF-8'
    );

    $file = UploadedFile::fake()
        ->createWithContent('students.csv', $content);

    $this->actingAs($staff)
        ->from(route('students.import.create'))
        ->post(route('students.import.store'), [
            'file' => $file,
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasErrors('file')
        ->assertSessionMissing('import_result');

    $this->assertDatabaseCount('students', 0);

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'student.csv_import_processed',
    ]);
})->with([
    'UTF-16 little endian' => [
        'UTF-16LE',
        "\xFF\xFE",
    ],
    'UTF-16 big endian' => [
        'UTF-16BE',
        "\xFE\xFF",
    ],
]);

it('preserves valid quoted UTF-8 fields during CSV imports', function (
    string $firstName,
    string $lastName,
    string $csvFields
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        "SEC-CSV-QUOTED,{$csvFields},2026-01-15",
    ]);

    $this->actingAs($staff)
        ->post(route('students.import.store'), [
            'file' => UploadedFile::fake()
                ->createWithContent('students.csv', $csv),
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('import_result', function (
            array $result
        ): bool {
            return $result['imported'] === 1
                && $result['failed'] === 0
                && $result['errors'] === [];
        });

    $this->assertDatabaseHas('students', [
        'student_number' => 'SEC-CSV-QUOTED',
        'first_name' => $firstName,
        'last_name' => $lastName,
    ]);
})->with([
    'quoted comma' => [
        'Alex, Junior',
        'Perera',
        '"Alex, Junior",Perera',
    ],
    'escaped quotation marks' => [
        'Alex "Junior"',
        'Perera',
        '"Alex ""Junior""",Perera',
    ],
    'quoted Sinhala text' => [
        'කමල්',
        'පෙරේරා',
        '"කමල්","පෙරේරා"',
    ],
    'quoted Tamil text' => [
        'அருண்',
        'குமார்',
        '"அருண்","குமார்"',
    ],
]);

it('accepts CSV uploads with supported filename extension casing', function (
    string $filename
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        'SEC-CSV-EXTENSION,Alex,Perera,2026-01-15',
    ]);

    $file = UploadedFile::fake()->createWithContent(
        $filename,
        $csv
    );

    $this->actingAs($staff)
        ->post(route('students.import.store'), [
            'file' => $file,
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('import_result', function (
            array $result
        ): bool {
            return $result['imported'] === 1
                && $result['failed'] === 0
                && $result['errors'] === []
                && $result['file_error'] === null;
        });

    $this->assertDatabaseHas('students', [
        'student_number' => 'SEC-CSV-EXTENSION',
        'first_name' => 'Alex',
        'last_name' => 'Perera',
    ]);
})->with([
    'lowercase CSV extension' => ['students.csv'],
    'uppercase CSV extension' => ['students.CSV'],
    'mixed-case CSV extension' => ['students.Csv'],
]);

it('rejects CSV uploads with unsupported original filename extensions', function (
    string $filename
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        'SEC-CSV-EXTENSION,Alex,Perera,2026-01-15',
    ]);

    $path = tempnam(
        sys_get_temp_dir(),
        'student-csv-'
    );

    expect($path)->not->toBeFalse();

    try {
        file_put_contents($path, $csv);

        $file = new UploadedFile(
            $path,
            $filename,
            null,
            UPLOAD_ERR_OK,
            true
        );

        $this->actingAs($staff)
            ->from(route('students.import.create'))
            ->post(route('students.import.store'), [
                'file' => $file,
            ])
            ->assertRedirect(route('students.import.create'))
            ->assertSessionHasErrors('file')
            ->assertSessionMissing('import_result');

        $this->assertDatabaseCount('students', 0);

        $this->assertDatabaseMissing('audit_logs', [
            'event' => 'student.csv_import_processed',
        ]);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
})->with([
    'plain text extension' => ['students.txt'],
    'Excel extension' => ['students.xlsx'],
    'PDF extension' => ['students.pdf'],
    'missing extension' => ['students'],
]);

it('rejects student CSV uploads exceeding the maximum permitted file size', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $file = UploadedFile::fake()->create(
        'students.csv',
        2049,
        'text/csv'
    );

    $this->actingAs($staff)
        ->from(route('students.import.create'))
        ->post(route('students.import.store'), [
            'file' => $file,
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasErrors('file')
        ->assertSessionMissing('import_result');

    $this->assertDatabaseCount('students', 0);

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'student.csv_import_processed',
    ]);
});

it('defines the default student CSV resource limits', function (): void {
    expect(config('student_csv.max_file_size_kib'))
        ->toBe(2048);

    expect(config('student_csv.max_records'))
        ->toBe(5000);

    expect(config('student_csv.max_detailed_errors'))
        ->toBe(100);

    expect(config('student_csv.max_error_message_bytes'))
        ->toBe(512);
});

it('enforces the configured CSV upload size limit', function (): void {
    config([
        'student_csv.max_file_size_kib' => 1,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $file = UploadedFile::fake()->create(
        'students.csv',
        2,
        'text/csv'
    );

    $this->actingAs($staff)
        ->from(route('students.import.create'))
        ->post(route('students.import.store'), [
            'file' => $file,
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasErrors('file')
        ->assertSessionMissing('import_result');

    $this->assertDatabaseCount('students', 0);

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'student.csv_import_processed',
    ]);
});

it('enforces actual CSV byte limits at the importer boundary', function (
    int $size,
    bool $accepted
): void {
    config([
        'student_csv.max_file_size_kib' => 1,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        'SEC-CSV-SIZE,Alex,Perera,2026-01-15',
        '',
    ]);

    $content = $csv.str_repeat(
        "\n",
        $size - strlen($csv)
    );

    expect(strlen($content))->toBe($size);

    $file = UploadedFile::fake()->createWithContent(
        'students.csv',
        $content
    );

    $importer = app(StudentCsvImporter::class);

    if (! $accepted) {
        expect(fn () => $importer->import($file))
            ->toThrow(ValidationException::class);

        $this->assertDatabaseCount('students', 0);

        return;
    }

    $result = $importer->import($file);

    expect($result['imported'])->toBe(1);

    expect($result['failed'])->toBe(0);

    expect($result['errors'])->toBe([]);

    expect($result['file_error'])->toBeNull();

    $this->assertDatabaseHas('students', [
        'student_number' => 'SEC-CSV-SIZE',
    ]);
})->with([
    'one byte below the limit' => [1023, true],
    'exactly at the limit' => [1024, true],
    'one byte above the limit' => [1025, false],
]);

it('displays the configured CSV file size limit on the import page', function (): void {
    config([
        'student_csv.max_file_size_kib' => 512,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->actingAs($staff)
        ->get(route('students.import.create'))
        ->assertOk()
        ->assertSee('512 KiB')
        ->assertSee('Files must contain valid UTF-8 text.')
        ->assertSee('accept=".csv"', false);
});

it('enforces configured CSV record count boundaries before persistence', function (
    int $recordCount,
    bool $accepted
): void {
    config([
        'student_csv.max_records' => 3,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $rows = [
        'student_number,first_name,last_name,enrollment_date',
    ];

    foreach (range(1, $recordCount) as $number) {
        $rows[] = sprintf(
            'SEC-CSV-LIMIT-%03d,Alex,Perera,2026-01-15',
            $number
        );
    }

    $file = UploadedFile::fake()->createWithContent(
        'students.csv',
        implode("\n", $rows)
    );

    $response = $this->actingAs($staff)
        ->from(route('students.import.create'))
        ->post(route('students.import.store'), [
            'file' => $file,
        ])
        ->assertRedirect(route('students.import.create'));

    if (! $accepted) {
        $response->assertSessionHasErrors('file')
            ->assertSessionMissing('import_result');

        $this->assertDatabaseCount('students', 0);

        $this->assertDatabaseMissing('audit_logs', [
            'event' => 'student.csv_import_processed',
        ]);

        return;
    }

    $response->assertSessionHasNoErrors()
        ->assertSessionHas('import_result', function (
            array $result
        ) use ($recordCount): bool {
            return $result['imported'] === $recordCount
                && $result['failed'] === 0
                && $result['errors'] === []
                && $result['file_error'] === null;
        });

    $this->assertDatabaseCount('students', $recordCount);

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'student.csv_import_processed',
        'user_id' => $staff->getKey(),
    ]);
})->with([
    'one record below the limit' => [2, true],
    'exactly at the record limit' => [3, true],
    'one record above the limit' => [4, false],
]);

it('excludes empty CSV rows from the configured record limit', function (): void {
    config([
        'student_csv.max_records' => 2,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        '',
        'SEC-CSV-BLANK-001,Alex,Perera,2026-01-15',
        ',,,',
        '   ',
        '',
        'SEC-CSV-BLANK-002,Sarah,Silva,2026-01-15',
        '',
    ]);

    $this->actingAs($staff)
        ->post(route('students.import.store'), [
            'file' => UploadedFile::fake()
                ->createWithContent('students.csv', $csv),
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('import_result', function (
            array $result
        ): bool {
            return $result['imported'] === 2
                && $result['failed'] === 0
                && $result['errors'] === [];
        });

    $this->assertDatabaseCount('students', 2);
});

it('includes invalid and duplicate CSV records in the configured record limit', function (
    string $additionalRow
): void {
    config([
        'student_csv.max_records' => 2,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $existingStudent = Student::factory()->create([
        'student_number' => 'SEC-CSV-DUPLICATE',
    ]);

    $originalAttributes = $existingStudent
        ->fresh()
        ->getAttributes();

    ksort($originalAttributes);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        'SEC-CSV-VALID-001,Alex,Perera,2026-01-15',
        'SEC-CSV-VALID-002,Sarah,Silva,2026-01-15',
        $additionalRow,
    ]);

    $this->actingAs($staff)
        ->from(route('students.import.create'))
        ->post(route('students.import.store'), [
            'file' => UploadedFile::fake()
                ->createWithContent('students.csv', $csv),
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasErrors('file')
        ->assertSessionMissing('import_result');

    $this->assertDatabaseCount('students', 1);

    $this->assertDatabaseMissing('students', [
        'student_number' => 'SEC-CSV-VALID-001',
    ]);

    $this->assertDatabaseMissing('students', [
        'student_number' => 'SEC-CSV-VALID-002',
    ]);

    $currentAttributes = $existingStudent
        ->fresh()
        ->getAttributes();

    ksort($currentAttributes);

    expect($currentAttributes)
        ->toBe($originalAttributes);

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'student.csv_import_processed',
    ]);
})->with([
    'malformed row' => [
        'SEC-CSV-MALFORMED,Alex',
    ],
    'invalid student field' => [
        'SEC-CSV-INVALID,,Perera,2026-01-15',
    ],
    'duplicate student record' => [
        'SEC-CSV-DUPLICATE,Alex,Perera,2026-01-15',
    ],
]);

it('counts quoted multiline CSV fields as a single logical record', function (): void {
    config([
        'student_csv.max_records' => 2,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        "SEC-CSV-MULTILINE,\"Alex\nJunior\",Perera,2026-01-15",
        'SEC-CSV-NORMAL,Sarah,Silva,2026-01-15',
    ]);

    $this->actingAs($staff)
        ->post(route('students.import.store'), [
            'file' => UploadedFile::fake()
                ->createWithContent('students.csv', $csv),
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('import_result', function (
            array $result
        ): bool {
            return $result['imported'] === 2
                && $result['failed'] === 0;
        });

    $this->assertDatabaseHas('students', [
        'student_number' => 'SEC-CSV-MULTILINE',
        'first_name' => "Alex\nJunior",
    ]);

    $this->assertDatabaseCount('students', 2);
});

it('preserves partial CSV imports within the configured record limit', function (): void {
    config([
        'student_csv.max_records' => 3,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        'SEC-CSV-PARTIAL-001,Alex,Perera,2026-01-15',
        'SEC-CSV-INVALID,,Silva,2026-01-15',
        'SEC-CSV-PARTIAL-002,Sarah,Silva,2026-01-15',
    ]);

    $this->actingAs($staff)
        ->post(route('students.import.store'), [
            'file' => UploadedFile::fake()
                ->createWithContent('students.csv', $csv),
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('import_result', function (
            array $result
        ): bool {
            return $result['imported'] === 2
                && $result['failed'] === 1
                && count($result['errors']) === 1
                && $result['file_error'] === null;
        });

    $this->assertDatabaseCount('students', 2);

    $this->assertDatabaseMissing('students', [
        'student_number' => 'SEC-CSV-INVALID',
    ]);

    $auditLog = AuditLog::query()
        ->where('event', 'student.csv_import_processed')
        ->sole();

    expect($auditLog->properties['imported_rows'])
        ->toBe(2);

    expect($auditLog->properties['failed_rows'])
        ->toBe(1);

    expect($auditLog->properties['has_errors'])
        ->toBeTrue();
});

it('displays the configured CSV record limit on the import page', function (): void {
    config([
        'student_csv.max_records' => 250,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->actingAs($staff)
        ->get(route('students.import.create'))
        ->assertOk()
        ->assertSee('Maximum student records per import:')
        ->assertSee('250.')
        ->assertSee('Empty rows are excluded from this limit.');
});

it('preserves empty import results for header-only CSV files', function (): void {
    config([
        'student_csv.max_records' => 1,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        '',
        ',,,',
        '   ',
    ]);

    $this->actingAs($staff)
        ->post(route('students.import.store'), [
            'file' => UploadedFile::fake()
                ->createWithContent('students.csv', $csv),
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('import_result', function (
            array $result
        ): bool {
            return $result['imported'] === 0
                && $result['failed'] === 0
                && $result['errors'] === []
                && $result['file_error'] ===
                    'The CSV file does not contain any student records.';
        });

    $this->assertDatabaseCount('students', 0);
});

it('reports duplicate CSV records without exposing supplied student numbers in error details', function (
    bool $archived
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $studentNumber = 'SEC-CSV-PRIVATE';

    $existingStudent = Student::factory()->create([
        'student_number' => $studentNumber,
    ]);

    if ($archived) {
        $existingStudent->delete();
    }

    $originalAttributes = $existingStudent
        ->fresh()
        ->getAttributes();

    ksort($originalAttributes);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        "{$studentNumber},Alex,Perera,2026-01-15",
        'SEC-CSV-NEW,Daniel,Silva,2026-01-15',
    ]);

    $this->actingAs($staff)
        ->post(route('students.import.store'), [
            'file' => UploadedFile::fake()
                ->createWithContent('students.csv', $csv),
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('import_result');

    $result = session('import_result');

    expect($result['imported'])->toBe(1);

    expect($result['failed'])->toBe(1);

    expect($result['omitted_errors'])->toBe(0);

    expect($result['errors'])->toHaveCount(1);

    expect($result['errors'][0])
        ->toBe(
            'Row 2: Student number already exists, including archived records.'
        )
        ->not->toContain($studentNumber);

    $currentAttributes = $existingStudent
        ->fresh()
        ->getAttributes();

    ksort($currentAttributes);

    expect($currentAttributes)
        ->toBe($originalAttributes);

    $this->assertDatabaseCount('students', 2);

    $this->assertDatabaseHas('students', [
        'student_number' => 'SEC-CSV-NEW',
    ]);

    $auditLog = AuditLog::query()
        ->where('event', 'student.csv_import_processed')
        ->sole();

    expect($auditLog->properties['imported_rows'])
        ->toBe(1);

    expect($auditLog->properties['failed_rows'])
        ->toBe(1);

    expect($auditLog->properties['has_errors'])
        ->toBeTrue();
})->with([
    'active student' => [false],
    'archived student' => [true],
]);

it('bounds individual CSV validation errors while preserving valid UTF-8', function (
    string $message
): void {
    config([
        'student_csv.max_error_message_bytes' => 128,
    ]);

    app('translator')->addLines([
        'validation.required' => $message,
    ], app()->getLocale());

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        'SEC-CSV-INVALID,,Perera,2026-01-15',
        'SEC-CSV-VALID,Alex,Silva,2026-01-15',
    ]);

    $this->actingAs($staff)
        ->post(route('students.import.store'), [
            'file' => UploadedFile::fake()
                ->createWithContent('students.csv', $csv),
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('import_result');

    $result = session('import_result');

    expect($result['imported'])->toBe(1);

    expect($result['failed'])->toBe(1);

    expect($result['omitted_errors'])->toBe(0);

    expect($result['errors'])->toHaveCount(1);

    $error = $result['errors'][0];

    expect($error)->toStartWith('Row 2:');

    expect(strlen($error))
        ->toBeLessThanOrEqual(128);

    expect(mb_check_encoding($error, 'UTF-8'))
        ->toBeTrue();

    expect($error)->toEndWith('...');

    $this->assertDatabaseCount('students', 1);

    $this->assertDatabaseHas('students', [
        'student_number' => 'SEC-CSV-VALID',
    ]);
})->with([
    'long ASCII validation message' => [
        str_repeat('Invalid field. ', 100),
    ],
    'long Sinhala validation message' => [
        str_repeat('අවශ්‍ය තොරතුරු ', 100),
    ],
    'long Tamil validation message' => [
        str_repeat('தேவையான தகவல் ', 100),
    ],
]);

it('preserves ordinary CSV error messages within the configured byte limit', function (): void {
    config([
        'student_csv.max_error_message_bytes' => 512,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        'SEC-CSV-MALFORMED,Alex',
    ]);

    $this->actingAs($staff)
        ->post(route('students.import.store'), [
            'file' => UploadedFile::fake()
                ->createWithContent('students.csv', $csv),
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('import_result');

    $result = session('import_result');

    expect($result['imported'])->toBe(0);

    expect($result['failed'])->toBe(1);

    expect($result['omitted_errors'])->toBe(0);

    expect($result['errors'])->toBe([
        'Row 2: The number of columns does not match the CSV header.',
    ]);

    $this->assertDatabaseCount('students', 0);
});

it('enforces configured CSV detailed error boundaries without changing failure totals', function (
    int $failedRows,
    int $maximumErrors
): void {
    config([
        'student_csv.max_detailed_errors' => $maximumErrors,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $rows = [
        'student_number,first_name,last_name,enrollment_date',
    ];

    for ($number = 1; $number <= $failedRows; $number++) {
        $rows[] = sprintf(
            'SEC-CSV-ERROR-%03d,,Perera,2026-01-15',
            $number
        );
    }

    // Valid records must still be processed.
    $rows[] = 'SEC-CSV-VALID,Alex,Silva,2026-01-15';

    $expectedDetails = min(
        $failedRows,
        $maximumErrors
    );

    $expectedOmitted = $failedRows - $expectedDetails;

    $this->actingAs($staff)
        ->post(route('students.import.store'), [
            'file' => UploadedFile::fake()
                ->createWithContent(
                    'students.csv',
                    implode("\n", $rows)
                ),
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('import_result');

    $result = session('import_result');

    expect($result['imported'])
        ->toBe(1);

    expect($result['failed'])
        ->toBe($failedRows);

    expect($result['errors'])
        ->toHaveCount($expectedDetails);

    expect($result)
        ->toHaveKey('omitted_errors', $expectedOmitted);

    expect($result['file_error'])
        ->toBeNull();

    $this->assertDatabaseCount('students', 1);

    $this->assertDatabaseHas('students', [
        'student_number' => 'SEC-CSV-VALID',
    ]);

    $auditLog = AuditLog::query()
        ->where('event', 'student.csv_import_processed')
        ->sole();

    expect($auditLog->user_id)
        ->toBe($staff->getKey());

    expect($auditLog->properties['imported_rows'])
        ->toBe(1);

    expect($auditLog->properties['failed_rows'])
        ->toBe($failedRows);

    expect($auditLog->properties['has_errors'])
        ->toBe($failedRows > 0);
})->with([
    'no failed records' => [0, 3],
    'one below the detail limit' => [2, 3],
    'exactly at the detail limit' => [3, 3],
    'one above the detail limit' => [4, 3],
    'multiple omitted details' => [7, 3],
    'zero configured detail limit' => [4, 0],
]);

it('shares the CSV detailed error limit across all row failure categories', function (): void {
    config([
        'student_csv.max_detailed_errors' => 3,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $existingStudent = Student::factory()->create([
        'student_number' => 'SEC-CSV-EXISTING',
    ]);

    $archivedStudent = Student::factory()->create([
        'student_number' => 'SEC-CSV-ARCHIVED',
    ]);

    $archivedStudent->delete();

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',

        // Row 2: malformed column count.
        'SEC-CSV-BAD-001,Alex',

        // Row 3: invalid required field.
        'SEC-CSV-BAD-002,,Perera,2026-01-15',

        // Row 4: existing student number.
        'SEC-CSV-EXISTING,Alex,Perera,2026-01-15',

        // Row 5: archived student number.
        'SEC-CSV-ARCHIVED,Sarah,Silva,2026-01-15',

        // Row 6: another malformed row.
        'SEC-CSV-BAD-003,Alex',

        // Row 7: another invalid required field.
        'SEC-CSV-BAD-004,Alex,,2026-01-15',

        // Row 8: valid student after the detail limit.
        'SEC-CSV-NEW,Alex,Silva,2026-01-15',
    ]);

    $this->actingAs($staff)
        ->post(route('students.import.store'), [
            'file' => UploadedFile::fake()
                ->createWithContent('students.csv', $csv),
        ])
        ->assertRedirect(route('students.import.create'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('import_result');

    $result = session('import_result');

    expect($result['imported'])
        ->toBe(1);

    expect($result['failed'])
        ->toBe(6);

    expect($result['errors'])
        ->toHaveCount(3);

    expect($result)
        ->toHaveKey('omitted_errors', 3);

    expect($result['errors'][0])
        ->toStartWith('Row 2:')
        ->toContain('number of columns');

    expect($result['errors'][1])
        ->toStartWith('Row 3:');

    expect($result['errors'][2])
        ->toStartWith('Row 4:')
        ->toContain('already exists');

    $this->assertDatabaseHas('students', [
        'id' => $existingStudent->getKey(),
        'student_number' => 'SEC-CSV-EXISTING',
        'deleted_at' => null,
    ]);

    $this->assertSoftDeleted('students', [
        'id' => $archivedStudent->getKey(),
    ]);

    $this->assertDatabaseHas('students', [
        'student_number' => 'SEC-CSV-NEW',
    ]);

    $this->assertDatabaseCount('students', 3);

    $auditLog = AuditLog::query()
        ->where('event', 'student.csv_import_processed')
        ->sole();

    expect($auditLog->properties['imported_rows'])
        ->toBe(1);

    expect($auditLog->properties['failed_rows'])
        ->toBe(6);

    expect($auditLog->properties['has_errors'])
        ->toBeTrue();
});

it('returns a consistent omitted error count for empty CSV import results', function (): void {
    $file = UploadedFile::fake()->createWithContent(
        'students.csv',
        "student_number,first_name,last_name,enrollment_date\n"
    );

    $result = app(StudentCsvImporter::class)
        ->import($file);

    expect($result['imported'])
        ->toBe(0);

    expect($result['failed'])
        ->toBe(0);

    expect($result['errors'])
        ->toBe([]);

    expect($result)
        ->toHaveKey('omitted_errors', 0);

    expect($result['file_error'])
        ->toBe(
            'The CSV file does not contain any student records.'
        );

    $this->assertDatabaseCount('students', 0);
});

it('displays omitted CSV error details while preserving accurate import totals', function (): void {
    config([
        'student_csv.max_detailed_errors' => 2,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        'SEC-CSV-BAD-001,Alex',
        'SEC-CSV-BAD-002,Sarah',
        'SEC-CSV-BAD-003,Michael',
        'SEC-CSV-BAD-004,Daniel',
        'SEC-CSV-VALID,Alex,Perera,2026-01-15',
    ]);

    $this->actingAs($staff)
        ->followingRedirects()
        ->post(route('students.import.store'), [
            'file' => UploadedFile::fake()
                ->createWithContent('students.csv', $csv),
        ])
        ->assertOk()
        ->assertSee('Import Results')
        ->assertSee('Successfully Imported')
        ->assertSee('Skipped Rows')
        ->assertSee('Rows Requiring Attention')
        ->assertSee('Row 2:')
        ->assertSee('Row 3:')
        ->assertDontSee('Row 4:')
        ->assertDontSee('Row 5:')
        ->assertSee('Showing the first 2 of 4 row errors.')
        ->assertSee('2 additional error details were omitted.');

    $this->assertDatabaseCount('students', 1);

    $this->assertDatabaseHas('students', [
        'student_number' => 'SEC-CSV-VALID',
    ]);
});

it('displays the configured CSV detailed error limit before an import', function (): void {
    config([
        'student_csv.max_detailed_errors' => 25,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->actingAs($staff)
        ->get(route('students.import.create'))
        ->assertOk()
        ->assertSee(
            'Up to 25 detailed row errors will be displayed.'
        )
        ->assertSee(
            'All failed records will still be counted.'
        );
});

it('displays accurate CSV import failures when detailed errors are disabled', function (): void {
    config([
        'student_csv.max_detailed_errors' => 0,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        'SEC-CSV-BAD-001,Alex',
        'SEC-CSV-BAD-002,,Perera,2026-01-15',
        'SEC-CSV-VALID,Alex,Perera,2026-01-15',
    ]);

    $this->actingAs($staff)
        ->followingRedirects()
        ->post(route('students.import.store'), [
            'file' => UploadedFile::fake()
                ->createWithContent('students.csv', $csv),
        ])
        ->assertOk()
        ->assertSee('Import Results')
        ->assertSee('Successfully Imported')
        ->assertSee('Skipped Rows')
        ->assertSee('Showing the first 0 of 2 row errors.')
        ->assertSee('2 additional error details were omitted.')
        ->assertDontSee('Rows Requiring Attention')
        ->assertDontSee('Row 2:')
        ->assertDontSee('Row 3:');

    $this->assertDatabaseCount('students', 1);

    $this->assertDatabaseHas('students', [
        'student_number' => 'SEC-CSV-VALID',
    ]);

    $auditLog = AuditLog::query()
        ->where('event', 'student.csv_import_processed')
        ->sole();

    expect($auditLog->properties['imported_rows'])
        ->toBe(1);

    expect($auditLog->properties['failed_rows'])
        ->toBe(2);

    expect($auditLog->properties['has_errors'])
        ->toBeTrue();
});

it('renders previously flashed CSV import results without omitted error metadata', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->actingAs($staff)
        ->withSession([
            'import_result' => [
                'imported' => 1,
                'failed' => 1,
                'errors' => [
                    'Row 2: Invalid student record.',
                ],
                'file_error' => null,
            ],
        ])
        ->get(route('students.import.create'))
        ->assertOk()
        ->assertSee('Import Results')
        ->assertSee('Rows Requiring Attention')
        ->assertSee('Row 2: Invalid student record.')
        ->assertDontSee('additional error details were omitted.');
});

it('enforces exact byte boundaries for retained CSV error messages', function (
    int $maximumBytes,
    string $expectedMessage
): void {
    config([
        'student_csv.max_error_message_bytes' => $maximumBytes,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        'SEC-CSV-MALFORMED,Alex',
    ]);

    $file = UploadedFile::fake()
        ->createWithContent('students.csv', $csv);

    $result = app(StudentCsvImporter::class)
        ->import($file);

    expect($result['imported'])->toBe(0);

    expect($result['failed'])->toBe(1);

    expect($result['omitted_errors'])->toBe(0);

    expect($result['errors'])->toBe([
        $expectedMessage,
    ]);

    expect(strlen($result['errors'][0]))
        ->toBeLessThanOrEqual(max(0, $maximumBytes));

    expect(mb_check_encoding($result['errors'][0], 'UTF-8'))
        ->toBeTrue();

    $this->assertDatabaseCount('students', 0);
})->with([
    'negative byte limit' => [
        -1,
        '',
    ],
    'zero byte limit' => [
        0,
        '',
    ],
    'one byte limit' => [
        1,
        '.',
    ],
    'two byte limit' => [
        2,
        '..',
    ],
    'three byte limit' => [
        3,
        '...',
    ],
    'four byte limit' => [
        4,
        'R...',
    ],
    'ordinary truncation' => [
        10,
        'Row 2: ...',
    ],
    'exact message length' => [
        strlen('Row 2: The number of columns does not match the CSV header.'),
        'Row 2: The number of columns does not match the CSV header.',
    ],
]);

it('bounds combined retained CSV error bytes while preserving import totals', function (): void {
    config([
        'student_csv.max_detailed_errors' => 2,
        'student_csv.max_error_message_bytes' => 32,
    ]);

    $csv = implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        'SEC-CSV-BAD-001,Alex',
        'SEC-CSV-BAD-002,Sarah',
        'SEC-CSV-BAD-003,Michael',
        'SEC-CSV-BAD-004,Daniel',
        'SEC-CSV-VALID,Alex,Perera,2026-01-15',
    ]);

    $file = UploadedFile::fake()
        ->createWithContent('students.csv', $csv);

    $result = app(StudentCsvImporter::class)
        ->import($file);

    expect($result['imported'])->toBe(1);

    expect($result['failed'])->toBe(4);

    expect($result['omitted_errors'])->toBe(2);

    expect($result['errors'])->toHaveCount(2);

    foreach ($result['errors'] as $error) {
        expect(strlen($error))
            ->toBeLessThanOrEqual(32);

        expect(mb_check_encoding($error, 'UTF-8'))
            ->toBeTrue();

        expect($error)->toEndWith('...');
    }

    $totalErrorBytes = array_sum(
        array_map('strlen', $result['errors'])
    );

    expect($totalErrorBytes)
        ->toBeLessThanOrEqual(64);

    $this->assertDatabaseCount('students', 1);

    $this->assertDatabaseHas('students', [
        'student_number' => 'SEC-CSV-VALID',
    ]);
});
