<?php
// app/Models/Booking.php
namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Booking extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'reference', 'tracking_token', 'source', 'patient_id', 'hospital_id', 'provider_id',
        'requester_hospital_id', 'external_reference',
        'paramedic_id', 'ambulance_id', 'driver_id', 'tow_truck_id',
        'type', 'status',
        'pickup_address', 'pickup_latitude', 'pickup_longitude',
        'destination_address', 'destination_latitude', 'destination_longitude',
        'estimated_min_price', 'estimated_max_price',
        'incident_type', 'ride_type', 'is_high_risk', 'needs_wheelchair',
        'weeks_pregnant', 'notes', 'scheduled_at', 'confirmed_at',
        'accepted_at', 'completed_at', 'cancelled_at', 'cancellation_reason',
        'fare', 'commission_percent', 'commission_mode', 'wait_pickup_minutes', 'wait_destination_minutes', 'waiting_charge', 'payment_status', 'amount_paid', 'rating', 'rating_comment',
    ];

    /** Statuses where a crew is out on the job. */
    public const ACTIVE_STATUSES = ['accepted', 'assigned', 'en_route', 'arrived'];

    /** The website tracking link is a secret only the person who asked for help holds. */
    protected $hidden = ['tracking_token'];

    protected $casts = [
        'estimated_min_price'   => 'integer',
        'estimated_max_price'   => 'integer',
        'pickup_latitude'       => 'float',
        'pickup_longitude'      => 'float',
        'destination_latitude'  => 'float',
        'destination_longitude' => 'float',
        'is_high_risk'          => 'boolean',
        'needs_wheelchair'      => 'boolean',
        'weeks_pregnant'        => 'integer',
        'fare'                  => 'float',
        'commission_percent'    => 'float',
        'waiting_charge'        => 'float',
        'amount_paid'           => 'float',
        'rating'                => 'integer',
        'scheduled_at'          => 'datetime',
        'confirmed_at'          => 'datetime',
        'accepted_at'           => 'datetime',
        'completed_at'          => 'datetime',
        'cancelled_at'          => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();
        static::creating(function ($booking) {
            // Commission terms at booking time, so a later settings change doesn't alter this trip's split.
            $booking->commission_percent ??= (float) PlatformSetting::get('commission_percent');
            $booking->commission_mode ??= PlatformSetting::get('commission_mode');
            $booking->reference = strtoupper(substr($booking->type, 0, 3))
                . '-' . date('Y') . '-' . str_pad(rand(1, 99999), 5, '0', STR_PAD_LEFT);
        });

        // Partner-API bookings bill the requesting hospital's wallet whenever the status lands on completed/cancelled.
        static::updated(function ($booking) {
            if ($booking->source !== 'api' || !$booking->requester_hospital_id || !$booking->wasChanged('status')) {
                return;
            }
            $billing = app(\App\Services\PartnerBookingService::class);
            match ($booking->status) {
                'completed' => $billing->completed($booking),
                'cancelled' => $billing->cancelled($booking),
                'pending'   => $booking->getOriginal('status') === 'cancelled' ? $billing->reopened($booking) : null,
                default     => null,
            };
        });
    }

    /** Free the assigned paramedic/ambulance (or driver/tow truck) once the job ends. */
    public function releaseCrew(bool $countTrip = false): void
    {
        if ($this->paramedic && $this->paramedic->status === 'on_trip') {
            if ($countTrip) {
                $this->paramedic->increment('total_trips');
            }
            $this->paramedic->update(['status' => 'available']);
        }

        if ($this->ambulance && $this->ambulance->status === 'on_trip') {
            $this->ambulance->update(['status' => 'available']);
        }

        if ($this->driver && $this->driver->status === 'on_job') {
            if ($countTrip) {
                $this->driver->increment('total_jobs');
            }
            $this->driver->update(['status' => 'available']);
        }

        if ($this->towTruck && $this->towTruck->status === 'on_job') {
            $this->towTruck->update(['status' => 'available']);
        }
    }

    public function patient()    { return $this->belongsTo(Patient::class); }
    public function hospital()   { return $this->belongsTo(Hospital::class); }
    public function requesterHospital() { return $this->belongsTo(Hospital::class, 'requester_hospital_id'); }
    public function provider()   { return $this->belongsTo(Provider::class); }
    public function paramedic()  { return $this->belongsTo(Paramedic::class); }
    public function ambulance()  { return $this->belongsTo(Ambulance::class); }
    public function driver()     { return $this->belongsTo(Driver::class); }
    public function towTruck()   { return $this->belongsTo(TowTruck::class); }
    public function trip()       { return $this->hasOne(Trip::class); }
    public function payment()    { return $this->hasOne(Payment::class); }
    public function payments()   { return $this->hasMany(Payment::class); }
    public function earning()    { return $this->hasOne(Earning::class); }

    public function getAmountDueAttribute(): float
    {
        return max(0, round(($this->fare ?? 0) - $this->amount_paid, 2));
    }
}