<?php

declare(strict_types=1);

namespace App\Modules\Students\Actions;

use App\Core\Audit\ScopedActivity;
use App\Modules\Identity\Contracts\CreatesStudentUserContract;
use App\Modules\Students\Exceptions\StudentConflictException;
use App\Modules\Students\Models\BatchEnrollment;
use App\Modules\Students\Models\StudentImportBatch;
use App\Modules\Students\Models\StudentImportRow;
use App\Modules\Students\Services\StudentIdentifierFormatter;
use App\Modules\Students\Services\StudentScopeAuthorizer;
use DateTimeImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

final class PreviewStudentImportAction
{
    public function __construct(
        private readonly StudentScopeAuthorizer $authorizer,
        private readonly StudentIdentifierFormatter $formatter,
        private readonly CreatesStudentUserContract $studentUserCreator,
    ) {}

    public function execute(
        Authenticatable $actor,
        string $actorUserId,
        string $batchId,
        UploadedFile $file,
    ): StudentImportBatch {
        $batch = $this->authorizer->authorizeBatch($actor, $batchId, 'students.student.import');

        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, ['csv', 'xlsx'], true)) {
            throw new StudentConflictException(
                'Only .csv and .xlsx files are supported.',
                'unsupported-import-format',
                422,
            );
        }

        $parsedRows = $this->parseSpreadsheet($file->getRealPath(), $extension);
        if ($parsedRows === []) {
            throw new StudentConflictException(
                'The uploaded spreadsheet contains no data rows.',
                'empty-import-file',
                422,
            );
        }
        if (count($parsedRows) > 1000) {
            throw new StudentConflictException(
                'Import files are limited to 1,000 rows per batch.',
                'import-row-limit-exceeded',
                422,
            );
        }

        $existingRolls = BatchEnrollment::query()
            ->where('batch_id', $batchId)
            ->whereRaw('is_active is true')
            ->whereNotNull('roll_number')
            ->pluck('roll_number')
            ->map(static fn ($r): int => (int) $r)
            ->all();
        $existingRollSet = array_flip($existingRolls);

        $seenAdmission = [];
        $seenReg = [];
        $seenSbte = [];
        $seenEmail = [];
        $seenRoll = [];

        $allCandidateHandles = [];
        $staged = [];

        foreach ($parsedRows as $index => $raw) {
            $rowNumber = $index + 2; // 1-based header + 1-based data row
            $errors = [];
            $warnings = [];

            $adm = trim((string) ($raw['admission_number'] ?? ''));
            $name = trim((string) ($raw['name'] ?? ''));
            $rawType = trim((string) ($raw['admission_type'] ?? ''));
            $admissionType = $rawType === '' ? 'regular' : strtolower($rawType);

            if ($adm === '') {
                $errors[] = 'Missing required admission_number.';
            }
            if ($name === '') {
                $errors[] = 'Missing required name.';
            }
            if (! in_array($admissionType, ['regular', 'let'], true)) {
                $errors[] = "Invalid admission_type [{$rawType}]; expected Regular or LET.";
                $admissionType = 'regular';
            }

            $rawAdmYear = trim((string) ($raw['admission_year'] ?? ''));
            $admissionYear = $rawAdmYear !== '' && ctype_digit($rawAdmYear)
                ? (int) $rawAdmYear
                : ($batch['start_year'] + ($admissionType === 'let' ? 1 : 0));

            $rawReg = trim((string) ($raw['registration_number'] ?? ''));
            $regNo = $rawReg !== ''
                ? strtoupper($rawReg)
                : ($adm !== '' ? $this->formatter->deriveRegistrationNumber(
                    batchStartYear: $batch['start_year'],
                    departmentCode: $batch['department_code'],
                    admissionNumber: $adm,
                    admissionType: $admissionType,
                ) : '');

            $rawRoll = trim((string) ($raw['roll_number'] ?? ''));
            $rollNo = null;
            if ($rawRoll !== '') {
                if (! ctype_digit($rawRoll) || (int) $rawRoll <= 0) {
                    $errors[] = "Invalid roll_number [{$rawRoll}]; must be a positive integer.";
                } else {
                    $rollNo = (int) $rawRoll;
                }
            }

            $rawSbte = trim((string) ($raw['sbte_number'] ?? ''));
            $sbteNo = $rawSbte !== '' ? strtoupper($rawSbte) : null;

            $rawEmail = trim((string) ($raw['email'] ?? ''));
            $email = null;
            if ($rawEmail !== '') {
                if (filter_var($rawEmail, FILTER_VALIDATE_EMAIL) === false) {
                    $errors[] = "Invalid email [{$rawEmail}].";
                } else {
                    $email = strtolower($rawEmail);
                    if ($this->formatter->isSyntheticEmail($email)) {
                        $warnings[] = "Synthetic placeholder email [{$email}] detected.";
                    }
                }
            }

            $phoneNorm = $this->formatter->normalisePhone(
                isset($raw['phone']) ? (string) $raw['phone'] : null,
                'phone',
            );
            if ($phoneNorm['warning'] !== null) {
                $warnings[] = $phoneNorm['warning'];
            }

            $guardNorm = $this->formatter->normalisePhone(
                isset($raw['guardian_mobile']) ? (string) $raw['guardian_mobile'] : null,
                'guardian_mobile',
            );
            if ($guardNorm['warning'] !== null) {
                $warnings[] = $guardNorm['warning'];
            }

            $dob = $this->parseDate($raw['date_of_birth'] ?? null, 'date_of_birth', $errors);
            $doj = $this->parseDate($raw['date_of_joining'] ?? null, 'date_of_joining', $errors);

            // In-file duplicate checks
            $isDuplicate = false;
            if ($adm !== '') {
                $normAdm = strtolower($adm);
                if (isset($seenAdmission[$normAdm])) {
                    $isDuplicate = true;
                    $errors[] = "Duplicate admission_number [{$adm}] in import file.";
                }
                $seenAdmission[$normAdm] = true;
                $allCandidateHandles[] = $normAdm;
            }
            if ($regNo !== '') {
                $normReg = strtolower($regNo);
                if (isset($seenReg[$normReg])) {
                    $isDuplicate = true;
                    $errors[] = "Duplicate registration_number [{$regNo}] in import file.";
                }
                $seenReg[$normReg] = true;
                $allCandidateHandles[] = $normReg;
            }
            if ($sbteNo !== null) {
                $normSbte = strtolower($sbteNo);
                if (isset($seenSbte[$normSbte])) {
                    $isDuplicate = true;
                    $errors[] = "Duplicate sbte_number [{$sbteNo}] in import file.";
                }
                $seenSbte[$normSbte] = true;
                $allCandidateHandles[] = $normSbte;
            }
            if ($email !== null) {
                if (isset($seenEmail[$email])) {
                    $isDuplicate = true;
                    $errors[] = "Duplicate email [{$email}] in import file.";
                }
                $seenEmail[$email] = true;
                $allCandidateHandles[] = $email;
            }
            if ($rollNo !== null) {
                if (isset($seenRoll[$rollNo]) || isset($existingRollSet[$rollNo])) {
                    $isDuplicate = true;
                    $errors[] = "Duplicate roll_number [{$rollNo}] in target batch.";
                }
                $seenRoll[$rollNo] = true;
            }

            $staged[] = [
                'row_number' => $rowNumber,
                'is_duplicate' => $isDuplicate,
                'errors' => $errors,
                'warnings' => $warnings,
                'payload' => [
                    'home_department_id' => $batch['department_id'],
                    'admission_number' => $adm,
                    'registration_number' => $regNo,
                    'sbte_number' => $sbteNo,
                    'name' => $name,
                    'admission_type' => $admissionType,
                    'admission_year' => $admissionYear,
                    'roll_number' => $rollNo,
                    'email' => $email,
                    'phone' => $phoneNorm['value'],
                    'date_of_birth' => $dob,
                    'date_of_joining' => $doj,
                    'gender' => trim((string) ($raw['gender'] ?? '')) ?: null,
                    'quota' => ($q = trim((string) ($raw['quota'] ?? ''))) !== '' ? strtoupper($q) : null,
                    'guardian_name' => trim((string) ($raw['guardian_name'] ?? '')) ?: null,
                    'guardian_relationship' => trim((string) ($raw['guardian_relationship'] ?? '')) ?: null,
                    'guardian_mobile' => $guardNorm['value'],
                ],
            ];
        }

        // Batch-check existing DB identifiers once
        $existingHandles = array_flip(
            $this->studentUserCreator->findExistingIdentifierValues(array_values(array_unique($allCandidateHandles)))
        );

        $validCount = 0;
        $warningCount = 0;
        $invalidCount = 0;
        $duplicateCount = 0;
        $rowRecords = [];

        foreach ($staged as $item) {
            $payload = $item['payload'];
            $errors = $item['errors'];
            $warnings = $item['warnings'];
            $isDuplicate = $item['is_duplicate'];

            foreach (['admission_number', 'registration_number', 'sbte_number', 'email'] as $key) {
                $val = $payload[$key];
                if (is_string($val) && $val !== '' && isset($existingHandles[strtolower($val)])) {
                    $isDuplicate = true;
                    $errors[] = "{$key} [{$val}] already exists.";
                }
            }

            if ($isDuplicate) {
                $status = 'duplicate';
                $duplicateCount++;
            } elseif ($errors !== []) {
                $status = 'invalid';
                $invalidCount++;
            } elseif ($warnings !== []) {
                $status = 'warning';
                $warningCount++;
            } else {
                $status = 'valid';
                $validCount++;
            }

            $rowRecords[] = [
                'id' => (string) Str::ulid(),
                'row_number' => $item['row_number'],
                'status' => $status,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'warnings' => $warnings !== [] ? json_encode($warnings, JSON_THROW_ON_ERROR) : null,
                'errors' => $errors !== [] ? json_encode($errors, JSON_THROW_ON_ERROR) : null,
            ];
        }

        $fileHash = hash_file('sha256', $file->getRealPath()) ?: hash('sha256', $file->getClientOriginalName());

        /** @var StudentImportBatch $importBatch */
        $importBatch = DB::connection('tenant')->transaction(function () use (
            $actorUserId,
            $batch,
            $batchId,
            $file,
            $fileHash,
            $staged,
            $validCount,
            $warningCount,
            $invalidCount,
            $duplicateCount
        ): StudentImportBatch {
            /** @var StudentImportBatch $created */
            $created = StudentImportBatch::query()->create([
                'uploaded_by_user_id' => $actorUserId,
                'batch_id' => $batchId,
                'filename' => $file->getClientOriginalName(),
                'file_hash' => $fileHash,
                'status' => 'previewed',
                'total_rows' => count($staged),
                'valid_rows' => $validCount,
                'warning_rows' => $warningCount,
                'invalid_rows' => $invalidCount,
                'duplicate_rows' => $duplicateCount,
            ]);

            ScopedActivity::log(
                'students',
                departmentScopeLabel: $batch['managing_department_scope_label'],
                batchScopeLabel: $batch['scope_label'],
            )
                ->event('student_import.previewed')
                ->performedOn($created)
                ->withProperties([
                    'batch_id' => $created->id,
                    'target_batch_id' => $batchId,
                    'total_rows' => $created->total_rows,
                ])
                ->log("Previewed student import [{$created->filename}].");

            return $created;
        });

        // Insert staging rows in per-chunk transactions (audit.bypass_transaction route)
        foreach (array_chunk($rowRecords, 200) as $chunk) {
            DB::connection('tenant')->transaction(static function () use ($chunk, $importBatch): void {
                $now = now()->toDateTimeString();
                $inserts = array_map(static function (array $r) use ($importBatch, $now): array {
                    $r['batch_id'] = $importBatch->id;
                    $r['created_at'] = $now;
                    $r['updated_at'] = $now;

                    return $r;
                }, $chunk);

                StudentImportRow::query()->insert($inserts);
            });
        }

        return $importBatch;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseSpreadsheet(string $path, string $extension): array
    {
        $reader = $extension === 'xlsx' ? new XlsxReader : new CsvReader;
        $reader->open($path);

        $headers = null;
        $rows = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $cells = $row->toArray();
                    if ($headers === null) {
                        $headers = array_map(
                            static fn (mixed $h): string => strtolower(str_replace([' ', '-'], '_', trim(is_scalar($h) ? (string) $h : ''))),
                            $cells
                        );

                        continue;
                    }

                    $nonEmpty = array_filter($cells, static fn (mixed $v): bool => $v instanceof \DateTimeInterface || (is_scalar($v) && trim((string) $v) !== ''));
                    if ($nonEmpty === []) {
                        continue;
                    }

                    $assoc = [];
                    foreach ($headers as $idx => $key) {
                        if ($key !== '') {
                            $assoc[$key] = $cells[$idx] ?? null;
                        }
                    }
                    $rows[] = $assoc;
                }
                break;
            }
        } finally {
            $reader->close();
        }

        return $rows;
    }

    /**
     * @param  list<string>  $errors
     */
    private function parseDate(mixed $raw, string $field, array &$errors): ?string
    {
        if ($raw instanceof \DateTimeInterface) {
            return $raw->format('Y-m-d');
        }

        $trimmed = trim((string) $raw);
        if ($trimmed === '') {
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y'] as $format) {
            $dt = DateTimeImmutable::createFromFormat('!'.$format, $trimmed);
            if ($dt !== false && $dt->format($format) === $trimmed) {
                return $dt->format('Y-m-d');
            }
        }

        $errors[] = "Invalid {$field} [{$trimmed}]; expected YYYY-MM-DD or DD/MM/YYYY.";

        return null;
    }
}
