<?php
// app/Services/PartnerBookingService.php
namespace App\Services;

use App\Http\Controllers\WebRequestController;
use App\Models\Booking;
use App\Models\Hospital;
use App\Models\PlatformSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ambulance requests from hospitals through the partner API.
 *  - create(): price from the B2B rate card, pick the nearest other partner hospital, reserve the fare
 *  - completed(): charge the requesting hospital and credit the hospital that did the trip
 *  - cancelled(): release the reserve, or charge the partner cancellation fee once a crew was assigned
 * completed()/cancelled() run from the Booking model whenever the status changes, so every path
 * (hospital portal, admin portal) bills the same way.
 */
class PartnerBookingService
{
    public const TYPES = ['emergency', 'scheduled', 'maternal'];
    public const AMBULANCE_TYPES = ['standard', 'advanced', 'wheelchair'];

    public function __construct(private OrgWalletService $wallets, private PaymentService $payments)
    {
    }

    /** Quote without booking. */
    public function quote(Hospital $requester, array $data): array
    {
        $assignee = $this->nearestOtherHospital($requester, $data['pickup_latitude'] ?? null, $data['pickup_longitude'] ?? null);
        $fare = $this->fare($data, $assignee);

        return ['fare' => $fare, 'currency' => 'NGN', 'type' => $data['type'], 'ambulance_type' => $data['ambulance_type'] ?? null];
    }

    /** Returns [booking, created]. A repeated external_reference returns the original booking. */
    public function create(Hospital $requester, array $data): array
    {
        if (!empty($data['external_reference'])) {
            $existing = Booking::where('requester_hospital_id', $requester->id)->where('external_reference', $data['external_reference'])->first();
            if ($existing) {
                return [$existing, false];
            }
        }

        $phone = WebRequestController::normalisePhone($data['patient']['phone']);
        if (!$phone) {
            throw new \DomainException('patient.phone must be a Nigerian phone number, for example 08031234567.');
        }

        $lat = $data['pickup']['latitude'] ?? null;
        $lng = $data['pickup']['longitude'] ?? null;
        $assignee = $this->nearestOtherHospital($requester, $lat, $lng);
        $flat = [
            'type' => $data['type'], 'ambulance_type' => $data['ambulance_type'] ?? null,
            'pickup_latitude' => $lat, 'pickup_longitude' => $lng,
            'destination_latitude' => $data['destination']['latitude'] ?? null, 'destination_longitude' => $data['destination']['longitude'] ?? null,
        ];
        $fare = $this->fare($flat, $assignee);

        $booking = DB::transaction(function () use ($requester, $data, $phone, $assignee, $fare, $lat, $lng) {
            $patient = WebRequestController::findPatientByPhone($phone)
                ?? WebRequestController::createGuestPatient($data['patient']['name'], $phone);

            $booking = Booking::create([
                'patient_id'            => $patient->id,
                'hospital_id'           => $assignee?->id,
                'requester_hospital_id' => $requester->id,
                'external_reference'    => $data['external_reference'] ?? null,
                'tracking_token'        => Str::random(40),
                'source'                => 'api',
                'type'                  => $data['type'],
                'ride_type'             => $data['ambulance_type'] ?? null,
                'status'                => 'pending',
                'pickup_address'        => $data['pickup']['address'],
                'pickup_latitude'       => $lat,
                'pickup_longitude'      => $lng,
                'destination_address'   => $data['destination']['address'] ?? null,
                'destination_latitude'  => $data['destination']['latitude'] ?? null,
                'destination_longitude' => $data['destination']['longitude'] ?? null,
                'incident_type'         => $data['incident_type'] ?? null,
                'needs_wheelchair'      => ($data['ambulance_type'] ?? null) === 'wheelchair',
                'weeks_pregnant'        => $data['weeks_pregnant'] ?? null,
                'notes'                 => $this->notes($requester, $data),
                'scheduled_at'          => $data['scheduled_at'] ?? null,
                'fare'                  => $fare,
            ]);

            $this->wallets->hold($this->wallets->walletFor($requester), $booking, $fare, $data['type'] === 'emergency');

            return $booking;
        });

        return [$booking, true];
    }

    public function completed(Booking $booking): void
    {
        $tx = $this->wallets->capture($booking, (float) $booking->fare, "Ambulance trip {$booking->reference}");
        if (!$tx) {
            return;
        }

        Booking::whereKey($booking->id)->update(['payment_status' => 'paid', 'amount_paid' => $booking->fare]);
        $this->payments->markPaidIfComplete($booking->fresh());
    }

    /** FOBTAD reopened a cancelled request: reserve the fare again (emergency rules: credit limit allowed). */
    public function reopened(Booking $booking): void
    {
        try {
            $this->wallets->hold($this->wallets->walletFor($booking->requesterHospital), $booking, (float) $booking->fare, true);
            Booking::whereKey($booking->id)->update(['payment_status' => 'unpaid', 'amount_paid' => 0]);
        } catch (\DomainException $e) {
            \Illuminate\Support\Facades\Log::warning("Reopened partner booking {$booking->reference} not reserved: {$e->getMessage()}");
        }
    }

    public function cancelled(Booking $booking): void
    {
        $crewAssigned = $booking->paramedic_id || $booking->ambulance_id || $booking->accepted_at;
        $fee = $crewAssigned ? (float) PlatformSetting::get('partner_cancellation_fee') : 0;

        $this->wallets->capture($booking, $fee, "Cancellation fee {$booking->reference}");
        Booking::whereKey($booking->id)->update(['payment_status' => $fee > 0 ? 'paid' : 'waived', 'amount_paid' => $fee]);
    }

    /** The shape partners see. Patient details stay out: they sent them. */
    public function present(Booking $booking): array
    {
        $booking->loadMissing(['hospital:id,name,phone', 'paramedic:id,first_name,last_name,phone', 'ambulance:id,plate_number,type']);

        return [
            'reference'          => $booking->reference,
            'external_reference' => $booking->external_reference,
            'status'             => $booking->hospital_id || $booking->status !== 'pending' ? $booking->status : 'awaiting_dispatch',
            'type'               => $booking->type,
            'ambulance_type'     => $booking->ride_type,
            'fare'               => (float) $booking->fare,
            'currency'           => 'NGN',
            'payment_status'     => $booking->payment_status,
            'waiting'            => $booking->waiting_charge > 0 ? [
                'pickup_minutes' => $booking->wait_pickup_minutes, 'destination_minutes' => $booking->wait_destination_minutes,
                'charge' => (float) $booking->waiting_charge,
            ] : null,
            'pickup'             => ['address' => $booking->pickup_address, 'latitude' => $booking->pickup_latitude, 'longitude' => $booking->pickup_longitude],
            'destination'        => $booking->destination_address ? ['address' => $booking->destination_address, 'latitude' => $booking->destination_latitude, 'longitude' => $booking->destination_longitude] : null,
            'assigned_hospital'  => $booking->hospital ? ['name' => $booking->hospital->name, 'phone' => $booking->hospital->phone] : null,
            'crew'               => $booking->paramedic ? [
                'paramedic' => trim("{$booking->paramedic->first_name} {$booking->paramedic->last_name}"),
                'phone'     => $booking->paramedic->phone,
                'ambulance' => $booking->ambulance ? ['plate_number' => $booking->ambulance->plate_number, 'type' => $booking->ambulance->type] : null,
            ] : null,
            'scheduled_at'        => $booking->scheduled_at?->toIso8601String(),
            'accepted_at'         => $booking->accepted_at?->toIso8601String(),
            'completed_at'        => $booking->completed_at?->toIso8601String(),
            'cancelled_at'        => $booking->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $booking->cancellation_reason,
            'created_at'          => $booking->created_at?->toIso8601String(),
        ];
    }

    private function fare(array $d, ?Hospital $assignee): float
    {
        $distance = FareCalculator::distanceKm(
            $d['pickup_latitude'] ?? null, $d['pickup_longitude'] ?? null,
            $d['destination_latitude'] ?? null, $d['destination_longitude'] ?? null, $assignee,
        );

        return FareCalculator::partnerFare($d['type'], $d['ambulance_type'] ?? null, $distance);
    }

    /** Nearest active partner hospital other than the one asking; null leaves it for FOBTAD to dispatch. */
    private function nearestOtherHospital(Hospital $requester, $lat, $lng): ?Hospital
    {
        $others = Hospital::where('status', 'active')->where('id', '!=', $requester->id);

        if ($lat !== null && $lng !== null) {
            $nearest = (clone $others)->whereNotNull('latitude')->whereNotNull('longitude')->get()
                ->sortBy(fn($h) => Hospital::distanceKm((float) $lat, (float) $lng, $h->latitude, $h->longitude))
                ->first();
            if ($nearest) {
                return $nearest;
            }
        }

        return null;
    }

    private function notes(Hospital $requester, array $data): string
    {
        $lines = ["Requested by {$requester->name} via partner API."];
        if (!empty($data['patient']['age'])) {
            $lines[] = "Patient age: {$data['patient']['age']}.";
        }
        if (!empty($data['notes'])) {
            $lines[] = trim($data['notes']);
        }

        return implode(' ', $lines);
    }
}
