<?php

namespace App\Livewire\Settings;

use App\Models\GetOdooPayment;
use App\Models\GetOdooPaymentAllocation;
use App\Services\GetOdoo\RegisterGetOdooPayment;
use App\Support\GetOdooReceipt;
use App\Traits\ReconcilesGetOdooPayments;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Owner-only page of one payment: the invoices it covers and the pending ones it can still cover.
 */
class GetOdooPaymentPage extends Component
{
    use ReconcilesGetOdooPayments;

    #[Locked]
    public int $paymentId;

    /** @var list<string> */
    public array $selected = [];

    public function boot(): void
    {
        abort_unless(isInstanceOwner(), 403);
    }

    public function mount(int $paymentId): void
    {
        $this->paymentId = GetOdooPayment::query()->findOrFail($paymentId)->id;
    }

    public function applySelected(): void
    {
        $receipts = $this->pending($this->payment())
            ->filter(fn (GetOdooReceipt $receipt): bool => in_array($receipt->key(), $this->selected, true));

        $this->applyCredit($this->payment(), $receipts);
        $this->selected = [];
    }

    public function cancelPayment(RegisterGetOdooPayment $register): void
    {
        try {
            $register->cancel($this->payment());
            $this->dispatch('success', __('The payment was cancelled and its invoices are pending again.'));
        } catch (DomainException $exception) {
            $this->dispatch('error', $exception->getMessage());
        }
    }

    public function render(): View
    {
        $payment = $this->payment();
        $pending = $payment->unallocated() > 0 ? $this->pending($payment) : collect();
        $chosen = $pending->filter(fn (GetOdooReceipt $receipt): bool => in_array($receipt->key(), $this->selected, true));

        return view('livewire.settings.getodoo-payment-page', [
            'payment' => $payment,
            'pending' => $pending,
            'chosenTotal' => $chosen->sum(fn (GetOdooReceipt $receipt): float => $receipt->residual()),
            'chosenCreatesServer' => $chosen->contains(fn (GetOdooReceipt $receipt): bool => $receipt->createsServer()),
        ]);
    }

    protected function ownsAllocation(GetOdooPaymentAllocation $allocation): bool
    {
        return (int) $allocation->payment_id === $this->paymentId;
    }

    private function payment(): GetOdooPayment
    {
        return GetOdooPayment::query()->with(['journal', 'team', 'user', 'allocations.invoice'])->findOrFail($this->paymentId);
    }

    /**
     * @return Collection<int, GetOdooReceipt>
     */
    private function pending(GetOdooPayment $payment): Collection
    {
        if ($payment->team_id === null) {
            return collect();
        }

        return GetOdooReceipt::all((int) $payment->team_id)
            ->filter(fn (GetOdooReceipt $receipt): bool => $receipt->order->acceptsManualPayment() && $receipt->residual() > 0)
            ->reverse()
            ->values();
    }
}
