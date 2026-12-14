<?php

declare(strict_types=1);

namespace App\Import;

final class RowValidator
{
    public const array VALID_ROLES = ['student', 'teacher', 'assistant'];
    public const array VALID_STATUSES = ['active', 'suspended'];
    public const array REQUIRED_FIELDS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    public function __construct(private readonly Normaliser $normaliser)
    {
    }

    /**
     * @param array<string, string> $rawRow
     * @return array{valid: true, row: ValidatedRow}|array{valid: false, reason: Reason, detail: string}
     */
    public function validate(int $line, array $rawRow): array
    {
        foreach (self::REQUIRED_FIELDS as $field) {
            $value = trim($rawRow[$field] ?? '');
            if ($value === '') {
                return [
                    'valid' => false,
                    'reason' => Reason::MissingField,
                    'detail' => sprintf('Missing required field: %s', $field),
                ];
            }
        }

        $email = $this->normaliser->normaliseEmail($rawRow['email']);
        if (!$this->isValidEmail($email)) {
            return [
                'valid' => false,
                'reason' => Reason::InvalidEmail,
                'detail' => sprintf('Invalid email address: %s', $rawRow['email']),
            ];
        }

        $role = $this->normaliser->normaliseEnum($rawRow['role']);
        if (!in_array($role, self::VALID_ROLES, true)) {
            return [
                'valid' => false,
                'reason' => Reason::InvalidRole,
                'detail' => sprintf('Invalid role "%s"; expected student, teacher or assistant', $rawRow['role']),
            ];
        }

        $status = $this->normaliser->normaliseEnum($rawRow['status']);
        if (!in_array($status, self::VALID_STATUSES, true)) {
            return [
                'valid' => false,
                'reason' => Reason::InvalidStatus,
                'detail' => sprintf('Invalid status "%s"; expected active or suspended', $rawRow['status']),
            ];
        }

        $startsAt = $this->normaliser->parseTimestampToUtc($rawRow['starts_at']);
        if ($startsAt === null) {
            return [
                'valid' => false,
                'reason' => Reason::BadDate,
                'detail' => sprintf('Invalid starts_at timestamp: %s', $rawRow['starts_at']),
            ];
        }

        $endsAt = $this->normaliser->parseTimestampToUtc($rawRow['ends_at']);
        if ($endsAt === null) {
            return [
                'valid' => false,
                'reason' => Reason::BadDate,
                'detail' => sprintf('Invalid ends_at timestamp: %s', $rawRow['ends_at']),
            ];
        }

        $sourceUpdatedAt = $this->normaliser->parseTimestampToUtc($rawRow['source_updated_at']);
        if ($sourceUpdatedAt === null) {
            return [
                'valid' => false,
                'reason' => Reason::BadDate,
                'detail' => sprintf('Invalid source_updated_at timestamp: %s', $rawRow['source_updated_at']),
            ];
        }

        if ($endsAt < $startsAt) {
            return [
                'valid' => false,
                'reason' => Reason::EndsBeforeStart,
                'detail' => sprintf('ends_at (%s) is before starts_at (%s)', $rawRow['ends_at'], $rawRow['starts_at']),
            ];
        }

        return [
            'valid' => true,
            'row' => new ValidatedRow(
                line: $line,
                email: $email,
                firstName: $this->normaliser->normaliseDisplayName($rawRow['first_name']),
                lastName: $this->normaliser->normaliseDisplayName($rawRow['last_name']),
                courseCode: $this->normaliser->normaliseCourseCode($rawRow['course_code']),
                role: $role,
                startsAtUtc: $startsAt,
                endsAtUtc: $endsAt,
                status: $status,
                sourceUpdatedAtUtc: $sourceUpdatedAt,
                notes: $this->normaliser->normaliseNotes($rawRow['notes'] ?? ''),
            ),
        ];
    }

    private function isValidEmail(string $email): bool
    {
        if (strlen($email) > 254) {
            return false;
        }
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}
