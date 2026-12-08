<?php
// app/Http/Controllers/Hospital/PartnerKeyController.php
namespace App\Http\Controllers\Hospital;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\PartnerApiKey;
use App\Services\PartnerBookingService;
use Illuminate\Http\Request;

/** Hospital portal: partner API keys (admins) and the ambulance requests this hospital sent through the API. */
class PartnerKeyController extends Controller
{
    public function index(Request $request)
    {
        return response()->json(['success' => true, 'data' => PartnerApiKey::where('hospital_id', $request->user()->hospital_id)
            ->latest()->get(['id', 'name', 'prefix', 'created_by', 'last_used_at', 'revoked_at', 'created_at'])]);
    }

    public function store(Request $request)
    {
        $this->ensureAdmin($request);
        $data = $request->validate(['name' => 'required|string|max:100']);

        if (PartnerApiKey::where('hospital_id', $request->user()->hospital_id)->whereNull('revoked_at')->count() >= 5) {
            return response()->json(['success' => false, 'message' => 'You can have up to 5 active keys. Revoke one first.'], 422);
        }

        $user = $request->user();
        [$key, $plain] = PartnerApiKey::issue($user->hospital, $data['name'], trim("{$user->first_name} {$user->last_name}") ?: $user->email);

        return response()->json([
            'success' => true,
            'message' => 'Copy this key now. You won\'t be able to see it again.',
            'data'    => ['key' => $plain, 'id' => $key->id, 'name' => $key->name, 'prefix' => $key->prefix],
        ], 201);
    }

    public function destroy(Request $request, int $id)
    {
        $this->ensureAdmin($request);
        $key = PartnerApiKey::where('hospital_id', $request->user()->hospital_id)->findOrFail($id);
        $key->update(['revoked_at' => $key->revoked_at ?? now()]);

        return response()->json(['success' => true, 'message' => 'Key revoked. Anything using it will stop working.']);
    }

    /** GET /partner-requests — ambulances this hospital requested through the API. */
    public function requests(Request $request, PartnerBookingService $partners)
    {
        $page = Booking::where('requester_hospital_id', $request->user()->hospital_id)->where('source', 'api')
            ->when($request->status, fn($q, $s) => $q->whereIn('status', explode(',', $s)))
            ->with('patient:id,first_name,last_name,phone')
            ->latest()->paginate(min((int) $request->input('per_page', 20), 100));

        return response()->json(['success' => true, 'data' => [
            'items' => collect($page->items())->map(fn($b) => $partners->present($b) + [
                'patient' => $b->patient ? trim("{$b->patient->first_name} {$b->patient->last_name}") : null,
            ])->all(),
            'page' => $page->currentPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]]);
    }

    private function ensureAdmin(Request $request): void
    {
        if ($request->user()->role !== 'admin') {
            abort(response()->json(['success' => false, 'message' => 'Only administrators can manage API keys.'], 403));
        }
    }
}
