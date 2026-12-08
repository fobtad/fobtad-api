<?php
// app/Services/OrgWalletService.php
namespace App\Services;

use App\Models\Booking;
use App\Models\Hospital;
use App\Models\OrgVirtualAccount;
use App\Models\OrgWallet;
use App\Models\OrgWalletHold;
use App\Models\OrgWalletTransaction;
use App\Models\Provider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Hospital (and later provider) prepaid wallets. Funded by Paystack card checkout or by
 * bank transfer to the organisation's own account number; debited when FOBTAD charges
 * for a service. Every balance change happens here, under a row lock, at most once per
 * reference.
 */
class OrgWalletService
{
    public const MIN_FUNDING = 1000;
    public const MAX_FUNDING = 10000000;

    public function __construct(private PaystackService $paystack)
    {
    }

    public function walletFor(Hospital|Provider $org): OrgWallet
    {
        return OrgWallet::firstOrCreate(
            ['owner_type' => $org instanceof Hospital ? 'hospital' : 'provider', 'owner_id' => $org->id],
            ['balance' => 0, 'currency' => 'NGN', 'status' => 'active'],
        );
    }

    // ── Card checkout ──

    public function startCardFunding(OrgWallet $wallet, Hospital|Provider $org, float $amount, ?string $returnUrl, string $by): array
    {
        $reference = 'OWL-' . strtoupper(Str::random(12));

        $result = $this->paystack->initializePayment($org->email, $amount, $reference, [
            'type'          => 'org_wallet_funding',
            'org_wallet_id' => $wallet->id,
            'owner_type'    => $wallet->owner_type,
            'owner_id'      => $wallet->owner_id,
        ], $returnUrl);

        if (!($result['status'] ?? false) || empty($result['data']['authorization_url'])) {
            throw new \RuntimeException($result['message'] ?? 'Could not start the payment.');
        }

        $wallet->transactions()->create([
            'type' => 'credit', 'amount' => $amount,
            'balance_before' => $wallet->balance, 'balance_after' => $wallet->balance,
            'reference' => $reference, 'description' => 'Wallet top-up by card',
            'source' => 'card', 'status' => 'pending', 'created_by' => $by,
        ]);

        return ['payment_url' => $result['data']['authorization_url'], 'reference' => $reference];
    }

    /** Confirm a card top-up with Paystack and credit it once. Returns the transaction. */
    public function completeCardFunding(string $reference): OrgWalletTransaction
    {
        $tx = $this->confirmedCharge($reference);

        return DB::transaction(function () use ($reference, $tx) {
            $pending = OrgWalletTransaction::where('reference', $reference)->lockForUpdate()->firstOrFail();
            $wallet  = OrgWallet::lockForUpdate()->find($pending->org_wallet_id);

            if ($pending->status === 'success') {
                return $pending;
            }

            if (($tx['status'] ?? null) !== 'success') {
                if (in_array($tx['status'] ?? null, ['failed', 'abandoned', 'reversed'], true)) {
                    $pending->update(['status' => 'failed']);
                }
                throw new \DomainException('This payment has not gone through.');
            }
            if (strtoupper($tx['currency'] ?? '') !== 'NGN' || (int) ($tx['amount'] ?? 0) !== (int) round($pending->amount * 100)) {
                throw new \DomainException('Paid amount does not match the top-up.');
            }

            $before = $wallet->balance;
            $after  = round($before + $pending->amount, 2);
            $wallet->update(['balance' => $after]);
            $pending->update([
                'status' => 'success', 'balance_before' => $before, 'balance_after' => $after,
                'meta' => ['channel' => $tx['channel'] ?? null, 'paystack_id' => $tx['id'] ?? null, 'domain' => $tx['domain'] ?? null],
            ]);

            return $pending->fresh();
        });
    }

    // ── Account number (Paystack Dedicated Virtual Account) ──

    public function createVirtualAccount(OrgWallet $wallet, Hospital|Provider $org): OrgVirtualAccount
    {
        if ($existing = $wallet->virtualAccounts()->latest()->first()) {
            $existing->update(['status' => 'active']);
            return $existing;
        }

        $name = trim($org instanceof Hospital ? $org->name : $org->company_name);
        if (!$org->email || !$org->phone || !$name) {
            throw new \DomainException('Add your organisation\'s name, email and phone number in Settings first.');
        }

        // Paystack names the account "FOBTAD/<first> <last>": split the organisation name across both.
        $parts = preg_split('/\s+/', $name, 2);
        $customer = $this->paystack->createOrgCustomer($org->email, $parts[0], $parts[1] ?? $parts[0], $org->phone);
        $customerCode = $customer['data']['customer_code'] ?? $this->paystack->getCustomer($org->email)['data']['customer_code'] ?? null;
        if (!$customerCode) {
            throw new \RuntimeException('Could not set up your account number. Please try again shortly.');
        }

        $bank = str_starts_with((string) config('services.paystack.secret_key'), 'sk_test_')
            ? 'test-bank' : config('services.paystack.dva_bank', 'wema-bank');
        $response = $this->paystack->createDedicatedAccount($customerCode, $bank);

        if (!($response['status'] ?? false) || empty($response['data']['account_number'])) {
            Log::warning('Paystack dedicated account failed', ['org' => "{$wallet->owner_type}:{$wallet->owner_id}", 'message' => $response['message'] ?? null]);
            throw new \DomainException('Bank transfer funding is not available right now. Please top up by card.');
        }

        $data = $response['data'];

        return $wallet->virtualAccounts()->create([
            'account_number' => $data['account_number'],
            'account_name'   => $data['account_name'] ?? $name,
            'bank_name'      => $data['bank']['name'] ?? $bank,
            'bank_code'      => $data['bank']['slug'] ?? $bank,
            'paystack_id'    => (string) ($data['id'] ?? ''),
            'customer_code'  => $customerCode,
            'status'         => 'active',
        ]);
    }

    /**
     * A confirmed Paystack transfer ($tx from verify) into an organisation's account number.
     * Returns false when the receiving account isn't an organisation's.
     */
    public function creditBankTransfer(string $reference, array $tx): bool
    {
        $accountNumber = $tx['authorization']['receiver_bank_account_number'] ?? null;
        $account = ($accountNumber ? OrgVirtualAccount::where('account_number', $accountNumber)->first() : null)
            ?? OrgVirtualAccount::where('customer_code', $tx['customer']['customer_code'] ?? '-')->latest()->first();
        if (!$account) {
            return false;
        }

        $amount = round(((int) ($tx['amount'] ?? 0)) / 100, 2);
        if ($amount <= 0) {
            return true;
        }

        DB::transaction(function () use ($account, $reference, $amount, $tx) {
            $wallet = OrgWallet::lockForUpdate()->find($account->org_wallet_id);
            if (!$wallet || OrgWalletTransaction::where('reference', $reference)->exists()) {
                return;
            }

            $before = $wallet->balance;
            $after  = round($before + $amount, 2);
            $wallet->update(['balance' => $after]);
            $wallet->transactions()->create([
                'type' => 'credit', 'amount' => $amount, 'balance_before' => $before, 'balance_after' => $after,
                'reference' => $reference, 'description' => 'Bank transfer to ' . $account->account_number,
                'source' => 'bank_transfer', 'status' => 'success',
                'meta' => [
                    'channel' => 'dedicated_nuban', 'paystack_id' => $tx['id'] ?? null, 'domain' => $tx['domain'] ?? null,
                    'sender_name' => $tx['authorization']['sender_name'] ?? null, 'sender_bank' => $tx['authorization']['sender_bank'] ?? null,
                ],
            ]);
        });

        return true;
    }

    // ── Spending ──

    /**
     * Take money for a FOBTAD service. Throws if the balance is short or the wallet is frozen.
     * Calling again with the same reference does nothing and returns the original transaction.
     */
    public function debit(OrgWallet $wallet, float $amount, string $reference, string $description, array $meta = []): OrgWalletTransaction
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Amount must be positive.');
        }

        return DB::transaction(function () use ($wallet, $amount, $reference, $description, $meta) {
            $wallet = OrgWallet::lockForUpdate()->findOrFail($wallet->id);
            if ($done = OrgWalletTransaction::where('reference', $reference)->first()) {
                return $done;
            }
            if ($wallet->status !== 'active') {
                throw new \DomainException('This wallet is frozen.');
            }
            if ($wallet->balance < $amount) {
                throw new \DomainException('Insufficient wallet balance.');
            }

            $before = $wallet->balance;
            $after  = round($before - $amount, 2);
            $wallet->update(['balance' => $after]);

            return $wallet->transactions()->create([
                'type' => 'debit', 'amount' => $amount, 'balance_before' => $before, 'balance_after' => $after,
                'reference' => $reference, 'description' => $description, 'source' => 'service_charge',
                'status' => 'success', 'meta' => $meta ?: null,
            ]);
        });
    }

    // ── Partner API bookings: reserve, charge, release ──

    /**
     * Reserve the fare for a hospital's request. Emergencies may use the hospital's credit limit;
     * anything else needs the money available now. Throws DomainException when it can't be covered.
     */
    public function hold(OrgWallet $wallet, Booking $booking, float $amount, bool $emergency): OrgWalletHold
    {
        return DB::transaction(function () use ($wallet, $booking, $amount, $emergency) {
            $wallet = OrgWallet::lockForUpdate()->findOrFail($wallet->id);
            $existing = OrgWalletHold::where('booking_id', $booking->id)->lockForUpdate()->first();
            if ($existing && $existing->status !== 'released') {
                return $existing;
            }
            if ($wallet->status !== 'active') {
                throw new \DomainException('Your FOBTAD wallet is frozen. Contact FOBTAD.');
            }

            $room = $wallet->available() + ($emergency ? $wallet->credit_limit : 0);
            if ($room < $amount) {
                throw new \DomainException($emergency
                    ? 'Your wallet balance and credit limit don\'t cover this request. Top up your FOBTAD wallet, or call FOBTAD.'
                    : 'Insufficient wallet balance. Top up your FOBTAD wallet and try again.');
            }

            $wallet->update(['held' => round($wallet->held + $amount, 2)]);

            if ($existing) { // a cancelled booking reopened by FOBTAD: reserve again
                $existing->update(['amount' => $amount, 'status' => 'held', 'captured_amount' => null]);
                return $existing;
            }

            return OrgWalletHold::create(['org_wallet_id' => $wallet->id, 'booking_id' => $booking->id, 'amount' => $amount, 'status' => 'held']);
        });
    }

    /** Take $charge (the final fare, or a cancellation fee) and release the rest of the hold. Once only. */
    public function capture(Booking $booking, float $charge, string $description): ?OrgWalletTransaction
    {
        return DB::transaction(function () use ($booking, $charge, $description) {
            $hold = OrgWalletHold::where('booking_id', $booking->id)->lockForUpdate()->first();
            if (!$hold || $hold->status !== 'held') {
                return null;
            }
            $wallet = OrgWallet::lockForUpdate()->findOrFail($hold->org_wallet_id);

            $charge = round(max(0, $charge), 2);
            $wallet->held = max(0, round($wallet->held - $hold->amount, 2));
            $hold->update(['status' => $charge > 0 ? 'captured' : 'released', 'captured_amount' => $charge]);

            if ($charge <= 0) {
                $wallet->save();
                return null;
            }

            // May go below zero for emergencies covered by the credit limit.
            $before = $wallet->balance;
            $wallet->balance = round($before - $charge, 2);
            $wallet->save();

            return $wallet->transactions()->create([
                'type' => 'debit', 'amount' => $charge, 'balance_before' => $before, 'balance_after' => $wallet->balance,
                'reference' => 'BKG-' . $booking->reference, 'description' => $description, 'source' => 'service_charge',
                'status' => 'success', 'meta' => ['booking_id' => $booking->id],
            ]);
        });
    }

    /** Give money back to the hospital that paid for a partner-API booking. */
    public function refund(Booking $booking, float $amount, string $description, string $by): OrgWalletTransaction
    {
        return DB::transaction(function () use ($booking, $amount, $description, $by) {
            $wallet = OrgWallet::lockForUpdate()->findOrFail($this->walletFor($booking->requesterHospital)->id);
            $before = $wallet->balance;
            $wallet->update(['balance' => round($before + $amount, 2)]);

            return $wallet->transactions()->create([
                'type' => 'credit', 'amount' => $amount, 'balance_before' => $before, 'balance_after' => $wallet->balance,
                'reference' => 'RFD-' . strtoupper(Str::random(12)), 'description' => $description, 'source' => 'refund',
                'status' => 'success', 'created_by' => $by, 'meta' => ['booking_id' => $booking->id],
            ]);
        });
    }

    public function release(Booking $booking): void
    {
        $this->capture($booking, 0, '');
    }

    private function confirmedCharge(string $reference): array
    {
        $response = $this->paystack->verifyPayment($reference);
        if (!($response['status'] ?? false) || !isset($response['data'])) {
            throw new \RuntimeException('Could not confirm this payment yet. Please try again shortly.');
        }

        return $response['data'];
    }
}
