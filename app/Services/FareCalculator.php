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

    /**
     * Waiting charge for a BLS/ALS ambulance trip (emergency and maternal count as BLS):
     * the first free_minutes at each stop are free, then every started hour is charged.
     * Returns [what the customer pays, what the team is paid]. Other services: no charge.
     */
    public static function waitingCharge(\App\Models\Booking $booking, int $pickupMinutes, int $destinationMinutes): array
    {
        if ($booking->type === 'towing' || $booking->type === 'mortuary' || in_array($booking->ride_type, ['wheelchair', 'neonatal'], true)) {
            return [0.0, 0.0];
        }

        $terms    = PlatformSetting::get('waiting');
        $free     = (int) ($terms['free_minutes'] ?? 0);
        $billable = max(0, $pickupMinutes - $free) + max(0, $destinationMinutes - $free);
        if ($billable === 0) {
            return [0.0, 0.0];
        }

        $perHour = (float) ($booking->ride_type === 'advanced' ? $terms['advanced'] : $terms['standard']);
        $team    = (int) ceil($billable / 60) * $perHour;

        return [PlatformSetting::customerPrice($team, $booking->commission_mode, $booking->commission_percent), $team];
    }

    public static function forBooking(string $type, ?string $rideType, ?float $pLat, ?float $pLng, ?float $dLat, ?float $dLng, ?Hospital $hospital = null): float
    {
        return static::fare(static::rateKey($type, $rideType), static::distanceKm($pLat, $pLng, $dLat, $dLng, $hospital));
    }
}
