<?php
// app/Models/OrgWallet.php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Prepaid balance of a hospital or provider. Change it only through OrgWalletService. */
class OrgWallet extends Model
{
    protected $fillable = ['owner_type', 'owner_id', 'balance', 'held', 'credit_limit', 'currency', 'status'];

    protected $casts = ['balance' => 'float', 'held' => 'float', 'credit_limit' => 'float'];

    /** What can be spent now: balance minus money reserved for open bookings. */
    public function available(): float
    {
        return round($this->balance - $this->held, 2);
    }

    public function transactions()
    {
        return $this->hasMany(OrgWalletTransaction::class);
    }

    public function virtualAccounts()
    {
        return $this->hasMany(OrgVirtualAccount::class);
    }

    public function owner()
    {
        return $this->owner_type === 'hospital'
            ? Hospital::withTrashed()->find($this->owner_id)
            : Provider::withTrashed()->find($this->owner_id);
    }
}
