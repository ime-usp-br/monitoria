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
        return self::isOpenBetween(
            self::startOfDayInclusive($start),
            self::endOfDayInclusive($end),
            $moment
        );
    }

    public static function isOpenBetween(?Carbon $start, ?Carbon $end, ?Carbon $moment = null): bool
    {
        if ($start === null || $end === null) {
            return false;
        }

        $moment ??= self::now();

        return $start->lessThanOrEqualTo($moment) && $end->greaterThanOrEqualTo($moment);
    }

    /**
     * Formata um instante como d/m/Y H:i no fuso canônico.
     */
    public static function formatDateTime(mixed $value): string
    {
        $moment = self::toMoment($value);

        return $moment ? $moment->format('d/m/Y H:i') : '';
    }

    private static function toMoment(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->setTimezone(self::TIMEZONE);
        }

        if (! is_string($value)) {
            return Carbon::parse((string) $value, self::TIMEZONE);
        }

        if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $value) === 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return Carbon::parse($value, self::TIMEZONE);
        }

        return Carbon::parse($value)->setTimezone(self::TIMEZONE);
    }

    private static function parse(string $value): Carbon
    {
        if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $value) === 1) {
            return Carbon::createFromFormat('!d/m/Y', $value, self::TIMEZONE);
        }

        return Carbon::parse($value, self::TIMEZONE);
    }
}
