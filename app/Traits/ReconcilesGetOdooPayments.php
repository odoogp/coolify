<?php

namespace App\Traits;

use App\Models\GetOdooPayment;
use App\Models\GetOdooPaymentAllocation;
use App\Services\GetOdoo\RegisterGetOdooPayment;
use App\Support\GetOdooReceipt;
use DomainException;
use Illuminate\Support\Collection;

/**
 * Joins and separates payments and invoices, shared by the page of an invoice and the page of a payment. Owner only.
 */
trait ReconcilesGetOdooPayments
{
    /** Renew one month when the credit settles a plan or a renewal. */
    public bool $applyRenew = true;

    public function unapply(int $allocationId, RegisterGetOdooPayment $register): void
    {
        abort_unless(isInstanceOwner(), 403);
        $allocation = GetOdooPaymentAllocation::query()->findOrFail($allocationId);
        abort_unless($this->ownsAllocation($allocation), 404);

        try {
            $register->unapply($allocation);
            $this->dispatch('success', __('Separated. The money is a credit of the client again.'));
        } catch (DomainException $exception) {
            $this->dispatch('error', $exception->getMessage());
        }
    }

    abstract protected function ownsAllocation(GetOdooPaymentAllocation $allocation): bool;

    /**
     * @param  Collection<int, GetOdooReceipt>  $receipts
     */
    private function applyCredit(GetOdooPayment $payment, Collection $receipts): bool
    {
        abort_unless(isInstanceOwner(), 403);

        if ($receipts->isEmpty()) {
            $this->dispatch('error', __('Choose at least one pending invoice.'));

            return false;
        }

        try {
            $failed = app(RegisterGetOdooPayment::class)->apply(
                $payment,
                $receipts->map(fn (GetOdooReceipt $receipt) => $receipt->order)->values(),
                $this->applyRenew,
                auth()->user(),
            );
        } catch (DomainException $exception) {
            $this->dispatch('error', $exception->getMessage());

            return false;
        }

        $failed > 0
            ? $this->dispatch('warning', __(':count invoices could not be settled and are still pending.', ['count' => $failed]))
            : $this->dispatch('success', __('Payment :number applied.', ['number' => $payment->documentNumber()]));

        return $failed === 0;
    }
}
