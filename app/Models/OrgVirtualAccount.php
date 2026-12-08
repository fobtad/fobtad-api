<?php
// app/Models/OrgVirtualAccount.php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrgVirtualAccount extends Model
{
    protected $fillable = [
        'org_wallet_id', 'account_number', 'account_name', 'bank_name', 'bank_code',
        'paystack_id', 'customer_code', 'status',
    ];

    protected $hidden = ['paystack_id', 'customer_code'];

    public function wallet()
    {
        return $this->belongsTo(OrgWallet::class, 'org_wallet_id');
    }
}
