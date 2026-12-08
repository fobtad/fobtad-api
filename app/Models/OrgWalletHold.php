<?php
// app/Models/OrgWalletHold.php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Money reserved in a hospital wallet for one partner-API booking until it completes or is cancelled. */
class OrgWalletHold extends Model
{
    protected $fillable = ['org_wallet_id', 'booking_id', 'amount', 'status', 'captured_amount'];

    protected $casts = ['amount' => 'float', 'captured_amount' => 'float'];
}
