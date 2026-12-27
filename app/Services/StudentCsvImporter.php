<?php

namespace App\Services;

use App\Models\Student;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class StudentCsvImporter
{
    /**
     * CSV columns accepted by the importer.
     */
    private const ALLOWED_COLUMNS = [
        'student_number',
        'first_name',
        'last_name',
        'email',
        'phone',
        'date_of_birth',
        'enrollment_date',
        'status',
    ];

    /**
     * Columns required in the CSV header.
     */
    private const REQUIRED_COLUMNS = [
        'student_number',
        'first_name',
        'last_name',
        'enrollment_date',
    ];

    /**
     * Import students from a CSV file.
     *
     * Valid rows are imported. Invalid and duplicate rows
     * are skipped and counted, with a bounded collection
     * of detailed row errors retained for user feedback.
     *
     * @return array{
     *     imported: int,
     *     failed: int,
     *     errors: array<int, string>,
     *     omitted_errors: int,
     *     file_error: ?string
     * }
     */
    public function import(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'rb');

        if ($handle === false) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded CSV file could not be opened.',
            ]);
        }

        try {
            $this->validateEncoding($handle);

            $headers = $this->readHeaders($handle);

            $this->validateRecordCount($handle);

            $imported = 0;
            $failed = 0;
            $processedRows = 0;
            $errors = [];
            $rowNumber = 1;

            $maximumDetailedErrors = max(
                0,
                (int) config('student_csv.max_detailed_errors')
            );

            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $rowNumber++;

                if ($this->isEmptyRow($row)) {
                    continue;
                }

                $processedRows++;

                if (count($row) !== count($headers)) {
                    $failed++;

                    if (count($errors) < $maximumDetailedErrors) {
                        $errors[] = $this->limitErrorMessage(
                            "Row {$rowNumber}: The number of columns does not match the CSV header."
                        );
                    }

                    continue;
                }

                $data = $this->mapRow($headers, $row);

                $validator = Validator::make($data, [
                    'student_number' => [
                        'required',
                        'string',
                        'max:20',
                    ],
                    'first_name' => [
                        'required',
                        'string',
                        'max:100',
                    ],
                    'last_name' => [
                        'required',
                        'string',
                        'max:100',
                    ],
                    'email' => [
                        'nullable',
                        'email',
                        'max:255',
                    ],
                    'phone' => [
                        'nullable',
                        'string',
                        'max:30',
                    ],
                    'date_of_birth' => [
                        'nullable',
                        'date',
                        'before:today',
                    ],
                    'enrollment_date' => [
                        'required',
                        'date',
                    ],
                    'status' => [
                        'required',
                        'string',
                        'in:active,inactive',
                    ],
                ]);

                if ($validator->fails()) {
                    $failed++;

                    if (count($errors) < $maximumDetailedErrors) {
                        $errors[] = $this->limitErrorMessage(
                            "Row {$rowNumber}: "
                            .implode(' ', $validator->errors()->all())
                        );
                    }

                    continue;
                }

                $validated = $validator->validated();

                /*
                 * The students table has a unique student_number
                 * constraint. Check archived records as well.
                 */
                $duplicateExists = Student::withTrashed()
                    ->where(
                        'student_number',
                        $validated['student_number']
                    )
                    ->exists();

                if ($duplicateExists) {
                    $failed++;

                    if (count($errors) < $maximumDetailedErrors) {
                        $errors[] = $this->limitErrorMessage(
                            "Row {$rowNumber}: Student number already exists, including archived records."
                        );
                    }

                    continue;
                }

                $student = Student::create($validated);

                if (
                    ! $student->wasRecentlyCreated
                    || ! $student->exists
                    || $student->getKey() === null
                ) {
                    throw new RuntimeException('Imported student creation was not persisted.');
                }

                $imported++;
            }

            return [
                'imported' => $imported,
                'failed' => $failed,
                'errors' => $errors,
                'omitted_errors' => $failed - count($errors),
                'file_error' => $processedRows === 0
                    ? 'The CSV file does not contain any student records.'
                    : null,
            ];
        } finally {
            fclose($handle);
        }
    }

    /**
     * Restrict a retained CSV error message to the configured byte limit.
     */
    private function limitErrorMessage(string $message): string
    {
        $maximumBytes = max(
            0,
            (int) config('student_csv.max_error_message_bytes')
        );

        if (strlen($message) <= $maximumBytes) {
            return $message;
        }

        $suffix = '...';

        if ($maximumBytes <= strlen($suffix)) {
            return substr($suffix, 0, $maximumBytes);
        }

        return mb_strcut(
            $message,
            0,
            $maximumBytes - strlen($suffix),
            'UTF-8'
        ).$suffix;
    }

    /**
     * Validate the uploaded CSV encoding before processing records.
     *
     * @param  resource  $handle
     */
    private function validateEncoding($handle): void
    {
        $maximumSizeKib = (int) config(
            'student_csv.max_file_size_kib'
        );

        $maximumSizeBytes = $maximumSizeKib * 1024;

        $content = stream_get_contents(
            $handle,
            $maximumSizeBytes + 1
        );

        if ($content === false) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded CSV file could not be read.',
            ]);
        }

        if (strlen($content) > $maximumSizeBytes) {
            throw ValidationException::withMessages([
                'file' => "The CSV file must not exceed {$maximumSizeKib} KiB.",
            ]);
        }

        if (
            ! mb_check_encoding($content, 'UTF-8')
            || str_contains($content, "\0")
        ) {
            throw ValidationException::withMessages([
                'file' => 'The CSV file must contain valid UTF-8 text without null bytes.',
            ]);
        }

        if (! rewind($handle)) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded CSV file could not be processed.',
            ]);
        }
    }

    /**
     * Validate the number of non-empty CSV records before persistence.
     *
     * @param  resource  $handle
     */
    private function validateRecordCount($handle): void
    {
        $maximumRecords = (int) config(
            'student_csv.max_records'
        );

        $dataStartPosition = ftell($handle);

        if ($dataStartPosition === false) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded CSV file could not be processed.',
            ]);
        }

        $recordCount = 0;

        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if ($this->isEmptyRow($row)) {
                continue;
            }

            $recordCount++;

            if ($recordCount > $maximumRecords) {
                throw ValidationException::withMessages([
                    'file' => "The CSV file must not contain more than {$maximumRecords} student records.",
                ]);
            }
        }

        if (! feof($handle)) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded CSV file could not be read completely.',
            ]);
        }

        if (fseek($handle, $dataStartPosition) !== 0) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded CSV file could not be processed.',
            ]);
        }
    }

    /**
     * Read and validate the CSV header.
     *
     * @param  resource  $handle
     * @return array<int, string>
     */
    private function readHeaders($handle): array
    {
        $headers = fgetcsv($handle, null, ',', '"', '');

        if ($headers === false || $headers === [null]) {
            throw ValidationException::withMessages([
                'file' => 'The CSV file is empty or has no header row.',
            ]);
        }

        $headers = array_map(
            fn ($header) => strtolower(trim((string) $header)),
            $headers
        );

        /*
         * Remove a UTF-8 byte order mark from the first header.
         */
        $headers[0] = preg_replace(
            '/^\xEF\xBB\xBF/',
            '',
            $headers[0]
        );

        if (in_array('', $headers, true)) {
            throw ValidationException::withMessages([
                'file' => 'The CSV header contains an empty column name.',
            ]);
        }

        if (count($headers) !== count(array_unique($headers))) {
            throw ValidationException::withMessages([
                'file' => 'The CSV header contains duplicate column names.',
            ]);
        }

        $unknownColumns = array_diff(
            $headers,
            self::ALLOWED_COLUMNS
        );

        if ($unknownColumns !== []) {
            throw ValidationException::withMessages([
                'file' => 'The CSV header contains unsupported columns. Use the provided CSV template.',
            ]);
        }

        $missingColumns = array_diff(
            self::REQUIRED_COLUMNS,
            $headers
        );

        if ($missingColumns !== []) {
            throw ValidationException::withMessages([
                'file' => 'Missing required CSV columns: '
                    .implode(', ', $missingColumns),
            ]);
        }

        return $headers;
    }

    /**
     * Map a CSV row to the accepted student fields.
     *
     * @param  array<int, string>  $headers
     * @param  array<int, string|null>  $row
     * @return array<string, mixed>
     */
    private function mapRow(array $headers, array $row): array
    {
        $data = [];

        foreach ($headers as $index => $header) {
            $value = isset($row[$index])
                ? trim((string) $row[$index])
                : null;

            $data[$header] = $value === '' ? null : $value;
        }

        /*
         * Status is optional in the CSV. Default new records to active.
         */
        if (empty($data['status'])) {
            $data['status'] = Student::STATUS_ACTIVE;
        }

        return $data;
    }

    /**
     * Determine whether a CSV row is empty.
     */
    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }
}
