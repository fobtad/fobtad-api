<?php
// app/Services/WalletService.php
namespace App\Services;

use App\Models\Patient;
use App\Models\VirtualAccount;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\Log;

class WalletService
{
    public function __construct(private PaystackService $paystack, private PaymentService $payments)
    {
    }

    // ── Create or get wallet ──
    public function getOrCreateWallet(Patient $patient): Wallet
    {
        return Wallet::firstOrCreate(
            ['patient_id' => $patient->id],
            ['balance' => 0.00, 'currency' => 'NGN', 'status' => 'active']
        );
    }

    /**
     * Give the patient their own Paystack bank account number (Dedicated Virtual Account).
     * Transfers into it credit the wallet through the charge.success webhook.
     * Only one per wallet: asking again returns the one they already have.
     */
    public function createVirtualAccount(Wallet $wallet, Patient $patient, string $preferredBank = 'wema-bank'): array
    {
        $existing = $wallet->virtualAccounts()->where('paystack_reference', 'not like', 'MOCK-%')->latest()->first();
        if ($existing) {
            $existing->update(['status' => 'active', 'is_primary' => true]);
            return $existing->fresh()->toArray();
        }

        if (!$patient->email || !$patient->phone) {
            throw new \DomainException('Add your email and phone number to your profile first.');
        }

        $customer = $this->paystack->createCustomer($patient);
        $customerCode = $customer['data']['customer_code'] ?? $this->paystack->getCustomer($patient->email)['data']['customer_code'] ?? null;
        if (!$customerCode) {
            throw new \RuntimeException('Could not set up your account number. Please try again shortly.');
        }

        // Test keys can only use Paystack's test bank.
        $bank = str_starts_with((string) config('services.paystack.secret_key'), 'sk_test_') ? 'test-bank' : $preferredBank;
        $response = $this->paystack->createDedicatedAccount($customerCode, $bank);

        if (!($response['status'] ?? false) || empty($response['data']['account_number'])) {
            Log::warning('Paystack dedicated account failed', ['patient' => $patient->id, 'message' => $response['message'] ?? null]);
            throw new \DomainException('Bank transfer funding is not available right now. Please fund your wallet by card.');
        }

        $data = $response['data'];
        $wallet->virtualAccounts()->update(['is_primary' => false]);

        return VirtualAccount::create([
            'wallet_id'          => $wallet->id,
            'account_number'     => $data['account_number'],
            'account_name'       => $data['account_name'] ?? trim("{$patient->first_name} {$patient->last_name}"),
            'bank_name'          => $data['bank']['name'] ?? $bank,
            'bank_code'          => $data['bank']['slug'] ?? $bank,
            'paystack_reference' => (string) ($data['id'] ?? ''),
            'customer_code'      => $customerCode,
            'is_primary'         => true,
            'status'             => 'active',
        ])->toArray();
    }

    public function initializeCheckout(Wallet $wallet, Patient $patient, float $amount): array
    {
        return $this->payments->startWalletFunding($wallet, $patient, $amount);
    }

    /** Verify a top-up that belongs to this patient's wallet, then credit it once. */
    public function verifyCheckout(string $reference, Wallet $wallet): array
    {
        $exists = WalletTransaction::where('reference', $reference)->where('wallet_id', $wallet->id)->exists();
        if (!$exists) {
            throw new \DomainException('Transaction not found.');
        }

        return $this->payments->completeWalletFunding($reference, $this->payments->verifyWithPaystack($reference));
    }

    public function handleWebhook(array $payload): void
    {
        $this->payments->handleWebhook($payload);
    }
}
