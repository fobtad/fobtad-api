<?php
// app/Http/Controllers/OrgWalletController.php
namespace App\Http\Controllers;

use App\Models\HospitalUser;
use App\Models\OrgWalletTransaction;
use App\Services\OrgWalletService;
use Illuminate\Http\Request;

/**
 * The signed-in organisation's prepaid wallet: balance, history, card top-up and
 * bank-transfer account number. Everyone on the team can see it; admins and
 * managers can top up.
 */
class OrgWalletController extends Controller
{
    public function __construct(private OrgWalletService $wallets)
    {
    }

    public function show(Request $request)
    {
        $wallet = $this->wallets->walletFor($this->org($request));

        return response()->json([
            'success' => true,
            'data' => [
                'balance'         => $wallet->balance,
                'reserved'        => $wallet->held,
                'available'       => $wallet->available(),
                'credit_limit'    => $wallet->credit_limit,
                'currency'        => $wallet->currency,
                'status'          => $wallet->status,
                'virtual_account' => $wallet->virtualAccounts()->where('status', 'active')->latest()->first(),
                'min_funding'     => OrgWalletService::MIN_FUNDING,
                'can_fund'        => $this->canFund($request),
                'transactions'    => $wallet->transactions()->where('status', 'success')->latest()->take(50)
                    ->get(['id', 'type', 'amount', 'balance_after', 'reference', 'description', 'source', 'created_by', 'created_at']),
            ],
        ]);
    }

    /** POST /wallet/fund — start a Paystack card checkout. */
    public function fund(Request $request)
    {
        $this->ensureCanFund($request);
        $data = $request->validate([
            'amount'     => 'required|numeric|min:' . OrgWalletService::MIN_FUNDING . '|max:' . OrgWalletService::MAX_FUNDING,
            'return_url' => 'nullable|url|max:300',
        ]);

        $org = $this->org($request);
        $wallet = $this->wallets->walletFor($org);
        $user = $request->user();

        try {
            $result = $this->wallets->startCardFunding(
                $wallet, $org, round((float) $data['amount'], 2), $this->safeReturnUrl($data['return_url'] ?? null),
                trim("{$user->first_name} {$user->last_name}") ?: $user->email,
            );
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'data' => $result]);
    }

    /** GET /wallet/verify/{reference} — after returning from Paystack. */
    public function verify(Request $request, string $reference)
    {
        $wallet = $this->wallets->walletFor($this->org($request));
        if (!OrgWalletTransaction::where('reference', $reference)->where('org_wallet_id', $wallet->id)->exists()) {
            return response()->json(['success' => false, 'message' => 'Payment not found.'], 404);
        }

        try {
            $tx = $this->wallets->completeCardFunding($reference);
        } catch (\DomainException|\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Wallet topped up.', 'data' => [
            'amount' => $tx->amount, 'balance' => $wallet->fresh()->balance,
        ]]);
    }

    /** POST /wallet/virtual-account — the organisation's own account number for bank transfers. */
    public function virtualAccount(Request $request)
    {
        $this->ensureCanFund($request);
        $org = $this->org($request);

        try {
            $account = $this->wallets->createVirtualAccount($this->wallets->walletFor($org), $org);
        } catch (\DomainException|\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Your account number is ready.', 'data' => $account], 201);
    }

    private function org(Request $request)
    {
        $user = $request->user();

        return $user instanceof HospitalUser ? $user->hospital : $user->provider;
    }

    private function canFund(Request $request): bool
    {
        return in_array($request->user()->role, ['admin', 'manager'], true);
    }

    private function ensureCanFund(Request $request): void
    {
        if (!$this->canFund($request)) {
            abort(response()->json(['success' => false, 'message' => 'Only administrators and managers can top up the wallet.'], 403));
        }
    }

    /** Only send people back to our own sites (or a local dev portal). */
    private function safeReturnUrl(?string $url): ?string
    {
        if (!$url) {
            return null;
        }
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $ours = ($parts['scheme'] ?? '') === 'https' && ($host === 'fobtad.com' || str_ends_with($host, '.fobtad.com'));
        $local = in_array($host, ['localhost', '127.0.0.1'], true);

        return $ours || $local ? $url : null;
    }
}
