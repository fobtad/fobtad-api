<?php
// app/Services/FareCalculator.php
namespace App\Services;

use App\Models\Hospital;
use App\Models\PlatformSetting;

/**
 * Fixed fares from the admin-editable rate card: base + per_km × distance, never below
 * the floor. The rate card is what the partner is paid; PlatformSetting::customerPrice()
 * adds FOBTAD's commission when it's charged on top, and rounds up to the nearest ₦100.
 */
class FareCalculator
{
    /** Which rate applies: the ride/truck type if it has a rate, else the booking type. */
    public static function rateKey(string $bookingType, ?string $rideType): string
    {
        $rates = PlatformSetting::get('rates');

        if ($rideType && isset($rates[$rideType])) {
            return $rideType;
        }

        return match ($bookingType) {
            'emergency' => 'emergency',
            'maternal'  => 'maternal',
            'mortuary'  => 'mortuary',
            'towing'    => 'flatbed',
            default     => 'standard',
        };
    }

    public static function fare(string $rateKey, float $distanceKm): float
    {
        $rate = PlatformSetting::get('rates')[$rateKey] ?? PlatformSetting::DEFAULTS['rates']['standard'];
        $raw  = $rate['base'] + max(0, $distanceKm) * $rate['per_km'];

        return PlatformSetting::customerPrice(max($rate['floor'], $raw));
    }

    /**
     * Distance used for pricing: pickup → destination when both are known; for
     * emergencies (no destination) the hospital → pickup leg; otherwise 0 (floor).
     */
    public static function distanceKm(?float $pLat, ?float $pLng, ?float $dLat, ?float $dLng, ?Hospital $hospital = null): float
    {
        if ($pLat !== null && $pLng !== null && $dLat !== null && $dLng !== null) {
            return Hospital::distanceKm($pLat, $pLng, $dLat, $dLng);
        }

        if ($pLat !== null && $pLng !== null && $hospital?->latitude !== null) {
            return Hospital::distanceKm($pLat, $pLng, $hospital->latitude, $hospital->longitude);
        }

        return 0;
    }

    /** Hospital partner-API fare from the separate B2B rate card. */
    public static function partnerFare(string $type, ?string $ambulanceType, float $distanceKm): float
    {
        $rates = PlatformSetting::get('partner_rates');
        $rate  = $rates[$ambulanceType ?? ''] ?? $rates[$type] ?? $rates['standard'] ?? PlatformSetting::DEFAULTS['partner_rates']['standard'];
        $raw   = $rate['base'] + max(0, $distanceKm) * $rate['per_km'];

        return PlatformSetting::customerPrice(max($rate['floor'], $raw));
    }

    public static function forBooking(string $type, ?string $rideType, ?float $pLat, ?float $pLng, ?float $dLat, ?float $dLng, ?Hospital $hospital = null): float
    {
        return static::fare(static::rateKey($type, $rideType), static::distanceKm($pLat, $pLng, $dLat, $dLng, $hospital));
    }
}
