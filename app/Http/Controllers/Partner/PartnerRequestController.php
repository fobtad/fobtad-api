<?php
// app/Http/Controllers/Partner/PartnerRequestController.php
namespace App\Http\Controllers\Partner;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Hospital;
use App\Services\OrgWalletService;
use App\Services\PartnerBookingService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * FOBTAD partner API (/api/v1/partner): hospitals request ambulances from their own systems.
 * Authenticated with a hospital API key; billed from the hospital's FOBTAD wallet.
 */
class PartnerRequestController extends Controller
{
    public function __construct(private PartnerBookingService $partners, private OrgWalletService $wallets)
    {
    }

    /** GET /wallet */
    public function wallet(Request $request)
    {
        $wallet = $this->wallets->walletFor($this->hospital($request));

        return response()->json(['success' => true, 'data' => [
            'balance' => $wallet->balance, 'reserved' => $wallet->held, 'available' => $wallet->available(),
            'credit_limit' => $wallet->credit_limit, 'currency' => $wallet->currency, 'status' => $wallet->status,
        ]]);
    }

    /** POST /quote */
    public function quote(Request $request)
    {
        $data = $request->validate([
            'type'                  => ['required', Rule::in(PartnerBookingService::TYPES)],
            'ambulance_type'        => ['nullable', Rule::in(PartnerBookingService::AMBULANCE_TYPES)],
            'pickup_latitude'       => 'nullable|numeric|between:-90,90|required_with:pickup_longitude',
            'pickup_longitude'      => 'nullable|numeric|between:-180,180|required_with:pickup_latitude',
            'destination_latitude'  => 'nullable|numeric|between:-90,90|required_with:destination_longitude',
            'destination_longitude' => 'nullable|numeric|between:-180,180|required_with:destination_latitude',
        ]);

        return response()->json(['success' => true, 'data' => $this->partners->quote($this->hospital($request), $data)]);
    }

    /** POST /requests */
    public function store(Request $request)
    {
        $data = $request->validate([
            'external_reference'    => 'nullable|string|max:100',
            'type'                  => ['required', Rule::in(PartnerBookingService::TYPES)],
            'ambulance_type'        => ['nullable', Rule::in(PartnerBookingService::AMBULANCE_TYPES)],
            'patient.name'          => 'required|string|max:120',
            'patient.phone'         => 'required|string|max:20',
            'patient.age'           => 'nullable|integer|between:0,130',
            'pickup.address'        => 'required|string|max:255',
            'pickup.latitude'       => 'nullable|numeric|between:-90,90|required_with:pickup.longitude',
            'pickup.longitude'      => 'nullable|numeric|between:-180,180|required_with:pickup.latitude',
            'destination.address'   => 'nullable|string|max:255',
            'destination.latitude'  => 'nullable|numeric|between:-90,90|required_with:destination.longitude',
            'destination.longitude' => 'nullable|numeric|between:-180,180|required_with:destination.latitude',
            'incident_type'         => 'nullable|string|max:100',
            'weeks_pregnant'        => 'nullable|integer|between:1,45',
            'notes'                 => 'nullable|string|max:1000',
            'scheduled_at'          => 'required_if:type,scheduled|nullable|date|after:now',
        ]);

        try {
            [$booking, $created] = $this->partners->create($this->hospital($request), $data);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 402);
        }

        return response()->json([
            'success' => true,
            'message' => $created ? 'Request received. FOBTAD is dispatching an ambulance.' : 'Request already exists for this external_reference.',
            'data'    => $this->partners->present($booking),
        ], $created ? 201 : 200);
    }

    /** GET /requests */
    public function index(Request $request)
    {
        $page = $this->query($request)
            ->when($request->status, fn($q, $s) => $q->whereIn('status', explode(',', $s)))
            ->latest()->paginate(min((int) $request->input('per_page', 20), 100));

        return response()->json(['success' => true, 'data' => [
            'items' => collect($page->items())->map(fn($b) => $this->partners->present($b))->all(),
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]]);
    }

    /** GET /requests/{reference} — FOBTAD reference or your external_reference */
    public function show(Request $request, string $reference)
    {
        return response()->json(['success' => true, 'data' => $this->partners->present($this->find($request, $reference))]);
    }

    /** POST /requests/{reference}/cancel */
    public function cancel(Request $request, string $reference)
    {
        $data = $request->validate(['reason' => 'nullable|string|max:255']);
        $booking = $this->find($request, $reference);

        if (in_array($booking->status, ['completed', 'cancelled'], true)) {
            return response()->json(['success' => false, 'message' => "This request is already {$booking->status}."], 409);
        }
        if (in_array($booking->status, ['en_route', 'arrived'], true)) {
            return response()->json(['success' => false, 'message' => 'The crew is already on the way. Call FOBTAD to cancel.'], 409);
        }

        $booking->update([
            'status' => 'cancelled', 'cancelled_at' => now(),
            'cancellation_reason' => 'Cancelled by requesting hospital' . (!empty($data['reason']) ? ": {$data['reason']}" : ''),
        ]);
        $booking->releaseCrew();

        return response()->json(['success' => true, 'message' => 'Request cancelled.', 'data' => $this->partners->present($booking->fresh())]);
    }

    private function hospital(Request $request): Hospital
    {
        return $request->attributes->get('partner_hospital');
    }

    private function query(Request $request)
    {
        return Booking::where('requester_hospital_id', $this->hospital($request)->id)->where('source', 'api');
    }

    private function find(Request $request, string $reference): Booking
    {
        return $this->query($request)
            ->where(fn($q) => $q->where('reference', $reference)->orWhere('external_reference', $reference))
            ->firstOr(fn() => abort(response()->json(['success' => false, 'message' => 'Request not found.'], 404)));
    }
}
