<?php

namespace App\Support;

use App\Models\Booking;
use App\Models\Unit;
use Illuminate\Support\Collection;

/**
 * Puts a booking on one named unit of a room when that room has unit names.
 */
final class UnitNamePlacement
{
    /**
     * @return list<string>
     */
    public static function names(Unit $unit): array
    {
        $names = is_array($unit->unit_names) ? $unit->unit_names : [];
        $clean = [];
        foreach ($names as $name) {
            $value = trim((string) $name);
            if ($value !== '') {
                $clean[] = $value;
            }
        }

        return $clean;
    }

    /**
     * @param  Collection<int, Booking>|iterable<int, Booking>  $bookings
     */
    public static function assign(Unit $unit, iterable $bookings): void
    {
        $names = self::names($unit);
        if ($names === []) {
            return;
        }

        /** @var array<string, list<array{0: string, 1: string}>> $taken */
        $taken = [];
        $sorted = collect($bookings)->sortBy(function (Booking $booking): string {
            $checkIn = $booking->check_in?->toDateString() ?? '';

            return $checkIn.$booking->uuid;
        });

        foreach ($sorted as $booking) {
            if (! $booking instanceof Booking || $booking->status === Booking::STATUS_CANCELLED) {
                continue;
            }

            $checkIn = $booking->check_in?->toDateString() ?? '';
            $checkOut = $booking->check_out?->toDateString() ?? '';
            $current = trim((string) $booking->unit_name);
            $keep = $current !== ''
                && in_array($current, $names, true)
                && self::isFree($taken, $current, $checkIn, $checkOut);

            $label = $keep ? $current : (self::firstFree($names, $taken, $checkIn, $checkOut) ?? $names[0]);
            if ($booking->unit_name !== $label) {
                $booking->unit_name = $label;
                $booking->save();
            }
            $taken[$label][] = [$checkIn, $checkOut];
        }
    }

    public static function pick(Unit $unit, string $checkIn, string $checkOut): ?string
    {
        $names = self::names($unit);
        if ($names === []) {
            return null;
        }

        $existing = Booking::query()
            ->where('unit_uuid', $unit->uuid)
            ->where('status', '!=', Booking::STATUS_CANCELLED)
            ->get(['uuid', 'unit_name', 'check_in', 'check_out', 'status']);

        /** @var array<string, list<array{0: string, 1: string}>> $taken */
        $taken = [];
        foreach ($existing as $booking) {
            $label = trim((string) $booking->unit_name);
            if ($label === '' || ! in_array($label, $names, true)) {
                continue;
            }
            $taken[$label][] = [
                $booking->check_in?->toDateString() ?? '',
                $booking->check_out?->toDateString() ?? '',
            ];
        }

        return self::firstFree($names, $taken, $checkIn, $checkOut) ?? $names[0];
    }

    /**
     * @param  array<string, list<array{0: string, 1: string}>>  $taken
     * @param  list<string>  $names
     */
    private static function firstFree(array $names, array $taken, string $checkIn, string $checkOut): ?string
    {
        foreach ($names as $name) {
            if (self::isFree($taken, $name, $checkIn, $checkOut)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @param  array<string, list<array{0: string, 1: string}>>  $taken
     */
    private static function isFree(array $taken, string $name, string $checkIn, string $checkOut): bool
    {
        foreach ($taken[$name] ?? [] as [$start, $end]) {
            if ($checkIn < $end && $checkOut > $start) {
                return false;
            }
        }

        return true;
    }
}
