<?php
// app/Http/Controllers/Admin/AdminFinanceController.php
namespace App\Http\Controllers\Admin;

use App\Models\Earning;
use App\Models\Hospital;
use App\Models\OrgWallet;
use App\Models\OrgWalletTransaction;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Provider;
use App\Models\WalletTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Money: booking payments, wallet activity, commission and payouts. */
class AdminFinanceController extends AdminController
{
    public function summary(Request $request)
    {
        $from = $request->date('from') ?? now()->startOfMonth();
        $to   = ($request->date('to') ?? now())->endOfDay();

        $payments = Payment::where('status', 'success')->whereBetween('paid_at', [$from, $to]);
        $earnings = Earning::whereBetween('created_at', [$from, $to]);

        return response()->json([
            'success' => true,
            'data'    => [
                'from'             => $from->toDateString(),
                'to'               => $to->toDateString(),
                'collected'        => round((clone $payments)->sum('amount'), 2),
                'collected_wallet' => round((clone $payments)->where('method', 'wallet')->sum('amount'), 2),
                'collected_card'   => round((clone $payments)->where('method', 'card')->sum('amount'), 2),
                'gross_earned'     => round((clone $earnings)->sum('gross'), 2),
                'commission'       => round((clone $earnings)->sum('commission'), 2),
                'owed_to_partners' => round(Earning::whereNull('payout_id')->sum('net'), 2),
                'payouts_paid'     => round(Payout::where('status', 'paid')->whereBetween('processed_at', [$from, $to])->sum('amount'), 2),
                'wallet_topups'    => round(WalletTransaction::where('source', 'paystack_checkout')->where('status', 'success')
                    ->whereBetween('updated_at', [$from, $to])->sum('amount'), 2),
                'refunds'          => round(WalletTransaction::where('source', 'refund')->whereBetween('created_at', [$from, $to])->sum('amount'), 2),
                // Hospital prepaid wallets (partner API)
                'hospital_topups'   => round($this->hospitalTx()->whereIn('source', ['card', 'bank_transfer'])->where('org_wallet_transactions.status', 'success')
                    ->whereBetween('org_wallet_transactions.updated_at', [$from, $to])->sum('amount'), 2),
                'hospital_charges'  => round($this->hospitalTx()->where('source', 'service_charge')
                    ->whereBetween('org_wallet_transactions.created_at', [$from, $to])->sum('amount'), 2),
                'hospital_balances' => round(OrgWallet::where('owner_type', 'hospital')->where('balance', '>', 0)->sum('balance'), 2),
                'hospital_reserved' => round(OrgWallet::where('owner_type', 'hospital')->sum('held'), 2),
                'hospital_owing'    => round(-OrgWallet::where('owner_type', 'hospital')->where('balance', '<', 0)->sum('balance'), 2),
            ],
        ]);
    }

    public function payments(Request $request)
    {
        $payments = Payment::with(['booking:id,reference,type', 'patient:id,first_name,last_name,email'])
            ->when($request->status, fn($q, $s) => $q->where('status', $s))
            ->when($request->method, fn($q, $m) => $q->where('method', $m))
            ->when($request->search, fn($q, $s) => $q->where('reference', 'like', "%{$s}%"))
            ->latest()
            ->paginate($this->perPage($request));

        return response()->json(['success' => true, 'data' => $payments]);
    }

    public function walletTransactions(Request $request)
    {
        $tx = WalletTransaction::with('wallet.patient:id,first_name,last_name,email')
            ->when($request->status, fn($q, $s) => $q->where('status', $s))
            ->when($request->source, fn($q, $s) => $q->where('source', $s))
            ->when($request->search, fn($q, $s) => $q->where('reference', 'like', "%{$s}%"))
            ->latest()
            ->paginate($this->perPage($request));

        return response()->json(['success' => true, 'data' => $tx]);
    }

    /** Every hospital with its prepaid wallet (hospitals that never topped up show ₦0). */
    public function hospitalWallets(Request $request)
    {
        $rows = Hospital::query()
            ->leftJoin('org_wallets', fn($j) => $j->on('org_wallets.owner_id', '=', 'hospitals.id')->where('org_wallets.owner_type', 'hospital'))
            ->select([
                'hospitals.id', 'hospitals.name', 'hospitals.email', 'hospitals.status',
                DB::raw('COALESCE(org_wallets.balance, 0) as balance'), DB::raw('COALESCE(org_wallets.held, 0) as reserved'),
                DB::raw('COALESCE(org_wallets.credit_limit, 0) as credit_limit'), DB::raw("COALESCE(org_wallets.status, 'active') as wallet_status"),
                DB::raw('(SELECT MAX(t.created_at) FROM org_wallet_transactions t WHERE t.org_wallet_id = org_wallets.id AND t.status = \'success\') as last_activity_at'),
            ])
            ->when($request->search, fn($q, $s) => $q->where(fn($q) => $q->where('hospitals.name', 'like', "%{$s}%")->orWhere('hospitals.email', 'like', "%{$s}%")))
            ->when($request->filter === 'owing', fn($q) => $q->where('org_wallets.balance', '<', 0))
            ->when($request->filter === 'funded', fn($q) => $q->where('org_wallets.balance', '>', 0))
            ->when($request->filter === 'credit', fn($q) => $q->where('org_wallets.credit_limit', '>', 0))
            ->when($request->filter === 'frozen', fn($q) => $q->where('org_wallets.status', 'frozen'))
            ->orderByRaw('COALESCE(org_wallets.balance, 0) asc')
            ->orderBy('hospitals.name')
            ->paginate($this->perPage($request));

        $rows->getCollection()->transform(function ($h) {
            foreach (['balance', 'reserved', 'credit_limit'] as $k) {
                $h->{$k} = (float) $h->{$k};
            }
            $h->available = round($h->balance - $h->reserved, 2);
            return $h;
        });

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /** Hospital wallet activity: top-ups, trip charges, refunds. */
    public function hospitalWalletTransactions(Request $request)
    {
        $tx = $this->hospitalTx()
            ->select('org_wallet_transactions.*', 'hospitals.id as hospital_id', 'hospitals.name as hospital_name')
            ->when($request->status, fn($q, $s) => $q->where('org_wallet_transactions.status', $s), fn($q) => $q->where('org_wallet_transactions.status', '!=', 'pending'))
            ->when($request->source, fn($q, $s) => $q->where('source', $s))
            ->when($request->hospital_id, fn($q, $id) => $q->where('hospitals.id', $id))
            ->when($request->search, fn($q, $s) => $q->where(fn($q) => $q->where('reference', 'like', "%{$s}%")->orWhere('hospitals.name', 'like', "%{$s}%")))
            ->orderByDesc('org_wallet_transactions.created_at')->orderByDesc('org_wallet_transactions.id')
            ->paginate($this->perPage($request));

        return response()->json(['success' => true, 'data' => $tx]);
    }

    private function hospitalTx()
    {
        return OrgWalletTransaction::query()
            ->join('org_wallets', 'org_wallets.id', '=', 'org_wallet_transactions.org_wallet_id')
            ->join('hospitals', fn($j) => $j->on('hospitals.id', '=', 'org_wallets.owner_id')->where('org_wallets.owner_type', 'hospital'));
    }

    public function payouts(Request $request)
    {
        $payouts = Payout::withCount('earnings')
            ->when($request->status, fn($q, $s) => $q->where('status', $s))
            ->when($request->payee_type, fn($q, $t) => $q->where('payee_type', $t))
            ->when($request->payee_id, fn($q, $id) => $q->where('payee_id', $id))
            ->orderByRaw("case status when 'requested' then 0 else 1 end")
            ->latest()
            ->paginate($this->perPage($request));

        // Attach the payee's name for display.
        $names = [
            'hospital' => Hospital::whereIn('id', $payouts->where('payee_type', 'hospital')->pluck('payee_id'))->pluck('name', 'id'),
            'provider' => Provider::whereIn('id', $payouts->where('payee_type', 'provider')->pluck('payee_id'))->pluck('company_name', 'id'),
        ];
        $payouts->getCollection()->transform(fn($p) => [...$p->toArray(), 'payee_name' => $names[$p->payee_type][$p->payee_id] ?? null]);

        return response()->json(['success' => true, 'data' => $payouts]);
    }

    /** Mark a requested payout as paid (after the bank transfer) or reject it. */
    public function processPayout(Request $request, $id)
    {
        $this->authorizeAbility($request, 'operations');

        $data = $request->validate([
            'status'     => 'required|in:paid,rejected',
            'admin_note' => 'required_if:status,rejected|nullable|string|max:500',
        ]);

        $payout = DB::transaction(function () use ($id, $data, $request) {
            $payout = Payout::where('status', 'requested')->lockForUpdate()->findOrFail($id);

            $payout->update([
                'status'       => $data['status'],
                'admin_note'   => trim(($data['admin_note'] ?? '') . " — {$request->user()->email}", ' —'),
                'processed_at' => now(),
            ]);

            // Rejected: the earnings go back to the partner's available balance.
            if ($data['status'] === 'rejected') {
                Earning::where('payout_id', $payout->id)->update(['payout_id' => null]);
            }

            return $payout;
        });

        return response()->json(['success' => true, 'message' => $data['status'] === 'paid' ? 'Payout marked as paid.' : 'Payout rejected.', 'data' => $payout]);
    }
}
