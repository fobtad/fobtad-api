<?php
// app/Http/Middleware/PartnerApiKey.php
namespace App\Http\Middleware;

use App\Models\PartnerApiKey as Key;
use Closure;
use Illuminate\Http\Request;

/** Authenticates partner hospitals by their secret key: "Authorization: Bearer fbk_..." */
class PartnerApiKey
{
    public function handle(Request $request, Closure $next)
    {
        $plain = (string) $request->bearerToken();
        $key = str_starts_with($plain, 'fbk_') ? Key::findActive($plain) : null;

        if (!$key) {
            return response()->json(['success' => false, 'message' => 'Missing or invalid API key.'], 401);
        }

        $hospital = $key->hospital;
        if (!$hospital || $hospital->status !== 'active') {
            return response()->json(['success' => false, 'message' => 'This hospital account is not active on FOBTAD.'], 403);
        }

        if (!$key->last_used_at || $key->last_used_at->lt(now()->subMinute())) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $request->attributes->set('partner_hospital', $hospital);
        $request->attributes->set('partner_key', $key);

        return $next($request);
    }
}
