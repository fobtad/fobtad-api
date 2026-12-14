<?php
// app/Models/PlatformSetting.php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Admin-editable platform settings (commission, fares, cancellation fee).
 * Read with PlatformSetting::get('commission_percent').
 */
class PlatformSetting extends Model
{
    protected $primaryKey = 'key';
    public $incrementing  = false;
    protected $keyType    = 'string';
    protected $fillable   = ['key', 'value'];
    protected $casts      = ['value' => 'array'];

    /**
     * Defaults used until an admin changes them. Towing rates are placeholders.
     * Rates are what the ambulance team / towing company is paid. With commission_mode
     * "markup" the customer pays that plus commission_percent; with "deduct" the customer
     * pays the rate and FOBTAD's commission comes out of it.
     * Ambulance rates (BLS ₦150,000 / ALS ₦200,000 per trip) are from the first ambulance
     * company's rate card, December 2026.
     */
    public const DEFAULTS = [
        'commission_percent' => 10,
        'commission_mode'    => 'markup',
        'cancellation_fee'   => 0,
        // Waiting at the pickup or destination: free minutes at each stop, then per started
        // hour (paid to the team; the customer pays it plus commission when that's added on top).
        'waiting' => ['free_minutes' => 20, 'standard' => 15000, 'advanced' => 25000],
        'payout_interval_days' => 7,
        // Hospitals requesting ambulances through the partner API (B2B rate card)
        'partner_cancellation_fee' => 0,
        'partner_rates' => [
            'emergency'  => ['base' => 150000, 'per_km' => 0, 'floor' => 150000],
            'standard'   => ['base' => 150000, 'per_km' => 0, 'floor' => 150000],
            'advanced'   => ['base' => 200000, 'per_km' => 0, 'floor' => 200000],
            'wheelchair' => ['base' => 4000, 'per_km' => 320, 'floor' => 10000],
            'maternal'   => ['base' => 150000, 'per_km' => 0, 'floor' => 150000],
        ],
        'rates' => [
            // Ambulance rides (ride_type)
            'standard'       => ['base' => 150000, 'per_km' => 0, 'floor' => 150000], // BLS, per trip
            'advanced'       => ['base' => 200000, 'per_km' => 0, 'floor' => 200000], // ALS, per trip
            'wheelchair'     => ['base' => 4000, 'per_km' => 320, 'floor' => 10000],
            // Booking types without a ride type (BLS unless a care level is chosen)
            'emergency'      => ['base' => 150000, 'per_km' => 0, 'floor' => 150000],
            'maternal'       => ['base' => 150000, 'per_km' => 0, 'floor' => 150000],
            'mortuary'       => ['base' => 5000, 'per_km' => 300, 'floor' => 15000],
            // Towing (truck type)
            'flatbed'        => ['base' => 10000, 'per_km' => 500, 'floor' => 15000],
            'wheel_lift'     => ['base' => 8000, 'per_km' => 400, 'floor' => 12000],
            'heavy_recovery' => ['base' => 25000, 'per_km' => 1000, 'floor' => 40000],
        ],
    ];

    public static function get(string $key): mixed
    {
        // Stored as {"v": ...} so scalars round-trip through the json column.
        $stored = static::find($key)?->value;

        return $stored['v'] ?? static::DEFAULTS[$key] ?? null;
    }

    public static function put(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => ['v' => $value]]);
    }

    /**
     * What the customer pays for a partner rate, rounded up to the nearest ₦100.
     * Pass a booking's own commission terms to price extras on an existing trip.
     */
    public static function customerPrice(float $partnerAmount, ?string $mode = null, ?float $percent = null): float
    {
        $mode    ??= static::get('commission_mode');
        $percent ??= (float) static::get('commission_percent');
        $price = $mode === 'markup' ? $partnerAmount * (1 + $percent / 100) : $partnerAmount;

        return (float) (ceil(round($price, 2) / 100) * 100);
    }

    public static function snapshot(): array
    {
        return collect(array_keys(static::DEFAULTS))
            ->mapWithKeys(fn($k) => [$k => static::get($k)])
            ->all();
    }
}
