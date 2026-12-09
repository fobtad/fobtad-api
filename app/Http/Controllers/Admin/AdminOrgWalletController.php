<?php
// app/Http/Controllers/Admin/AdminOrgWalletController.php
namespace App\Http\Controllers\Admin;

use App\Models\Hospital;
use App\Services\OrgWalletService;
use Illuminate\Http\Request;

/** Admin: a hospital's prepaid wallet — balance, reserved money, credit limit, freeze. */
class AdminOrgWalletController extends AdminController
{
    public function __construct(private OrgWalletService $wallets)
    {
    }

    public function show(int $id)
    {
        $wallet = $this->wallets->walletFor(Hospital::withTrashed()->findOrFail($id));

        return response()->json(['success' => true, 'data' => [
            'balance' => $wallet->balance, 'reserved' => $wallet->held, 'available' => $wallet->available(),
            'credit_limit' => $wallet->credit_limit, 'status' => $wallet->status,
            'virtual_account' => $wallet->virtualAccounts()->where('status', 'active')->latest()->first(),
            'transactions' => $wallet->transactions()->where('status', 'success')->latest()->take(50)->get(),
        ]]);
    }

    /** PUT /hospitals/{id}/wallet — credit limit (emergencies only) and freeze/unfreeze. */
    public function update(Request $request, int $id)
    {
        $this->authorizeAbility($request, 'settings');
        $data = $request->validate([
            'credit_limit' => 'sometimes|numeric|min:0|max:10000000',
            'status'       => 'sometimes|in:active,frozen',
        ]);

        $wallet = $this->wallets->walletFor(Hospital::withTrashed()->findOrFail($id));
        $wallet->update($data);

        return response()->json(['success' => true, 'message' => 'Wallet updated.', 'data' => [
            'credit_limit' => $wallet->credit_limit, 'status' => $wallet->status,
        ]]);
    }
}
