<?php

namespace App\Support;

use Carbon\Carbon;

class CalendarWindow
{
    public const TIMEZONE = 'America/Sao_Paulo';

    public static function timezone(): string
    {
        return self::TIMEZONE;
    }

    public static function now(): Carbon
    {
        return Carbon::now(self::TIMEZONE);
    }

    public static function startOfDayInclusive(?string $date): ?Carbon
    {
        if ($date === null || $date === '') {
            return null;
        }

        return self::parse($date)->startOfDay();
    }

    /**
     * A data final de uma janela civil vale até 23:59:59 do último dia.
     */
    public static function endOfDayInclusive(?string $date): ?Carbon
    {
        if ($date === null || $date === '') {
            return null;
        }

        return self::parse($date)->endOfDay();
    }

    public static function isOpen(?string $start, ?string $end, ?Carbon $moment = null): bool
    {
        $startAt = self::startOfDayInclusive($start);
        $endAt = self::endOfDayInclusive($end);

        if ($startAt === null || $endAt === null) {
            return false;
        }

        $moment ??= self::now();

        return $startAt->lessThanOrEqualTo($moment) && $endAt->greaterThanOrEqualTo($moment);
    }

    private static function parse(string $value): Carbon
    {
        if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $value) === 1) {
            return Carbon::createFromFormat('!d/m/Y', $value, self::TIMEZONE);
        }

        return Carbon::parse($value, self::TIMEZONE);
    }
}
