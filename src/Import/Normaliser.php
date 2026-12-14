<?php

declare(strict_types=1);

namespace App\Import;

use DateTimeImmutable;
use DateTimeZone;
use Normalizer;

final class Normaliser
{
    public const string DEFAULT_TIMEZONE = 'Pacific/Auckland';

    private readonly DateTimeZone $institutionTz;
    private readonly DateTimeZone $utcTz;

    public function __construct(string $timezone = self::DEFAULT_TIMEZONE)
    {
        $this->institutionTz = new DateTimeZone($timezone);
        $this->utcTz = new DateTimeZone('UTC');
    }

    public function normaliseEmail(string $raw): string
    {
        $trimmed = trim($raw);
        if (class_exists(Normalizer::class)) {
            $nfc = Normalizer::normalize($trimmed, Normalizer::FORM_C);
            if ($nfc !== false) {
                $trimmed = $nfc;
            }
        }
        return mb_strtolower($trimmed, 'UTF-8');
    }

    public function normaliseDisplayName(string $raw): string
    {
        $trimmed = trim($raw);
        $collapsed = preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed;
        if (class_exists(Normalizer::class)) {
            $nfc = Normalizer::normalize($collapsed, Normalizer::FORM_C);
            if ($nfc !== false) {
                $collapsed = $nfc;
            }
        }
        return $collapsed;
    }

    public function normaliseCourseCode(string $raw): string
    {
        $trimmed = trim($raw);
        $collapsed = preg_replace('/\s+/u', '', $trimmed) ?? $trimmed;
        return strtoupper($collapsed);
    }

    public function normaliseEnum(string $raw): string
    {
        return mb_strtolower(trim($raw), 'UTF-8');
    }

    public function normaliseNotes(string $raw): string
    {
        return trim($raw);
    }

    public function parseTimestampToUtc(string $raw): ?DateTimeImmutable
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $pattern = '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?(?:\.(\d{1,6}))?(Z|[+-]\d{2}:?\d{2})?$/';
        if (preg_match($pattern, $trimmed, $m) !== 1) {
            return null;
        }

        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        $hour = (int) $m[4];
        $minute = (int) $m[5];
        $second = isset($m[6]) && $m[6] !== '' ? (int) $m[6] : 0;
        $offset = $m[8] ?? '';

        if (!checkdate($month, $day, $year)) {
            return null;
        }
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        $iso = sprintf('%04d-%02d-%02dT%02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
        if (isset($m[7]) && $m[7] !== '') {
            $iso .= '.' . $m[7];
        }

        try {
            if ($offset !== '') {
                $dt = new DateTimeImmutable($iso . $offset);
            } else {
                $dt = new DateTimeImmutable($iso, $this->institutionTz);
            }
        } catch (\Throwable) {
            return null;
        }

        return $dt->setTimezone($this->utcTz);
    }
}
