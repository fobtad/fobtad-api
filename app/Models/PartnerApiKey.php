<?php
// app/Models/PartnerApiKey.php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** A hospital's secret key for FOBTAD's partner API. Only a SHA-256 hash is stored. */
class PartnerApiKey extends Model
{
    protected $fillable = ['hospital_id', 'name', 'prefix', 'key_hash', 'created_by', 'last_used_at', 'revoked_at'];

    protected $hidden = ['key_hash'];

    protected $casts = ['last_used_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function hospital()
    {
        return $this->belongsTo(Hospital::class);
    }

    /** Create a key; returns [model, plain key]. The plain key is shown once and never stored. */
    public static function issue(Hospital $hospital, string $name, string $by): array
    {
        $plain = 'fbk_' . (str_starts_with((string) config('services.paystack.secret_key'), 'sk_live_') ? 'live_' : 'test_') . Str::random(40);
        $key = static::create([
            'hospital_id' => $hospital->id, 'name' => $name, 'prefix' => substr($plain, 0, 13),
            'key_hash' => hash('sha256', $plain), 'created_by' => $by,
        ]);

        return [$key, $plain];
    }

    public static function findActive(string $plain): ?self
    {
        return static::where('key_hash', hash('sha256', $plain))->whereNull('revoked_at')->first();
    }
}
