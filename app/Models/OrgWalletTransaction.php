<?php
// app/Models/OrgWalletTransaction.php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrgWalletTransaction extends Model
{
    protected $fillable = [
        'org_wallet_id', 'type', 'amount', 'balance_before', 'balance_after',
        'reference', 'description', 'source', 'status', 'created_by', 'meta',
    ];

    protected $casts = [
        'amount' => 'float', 'balance_before' => 'float', 'balance_after' => 'float', 'meta' => 'array',
    ];

    public function wallet()
    {
        return $this->belongsTo(OrgWallet::class, 'org_wallet_id');
    }
}
