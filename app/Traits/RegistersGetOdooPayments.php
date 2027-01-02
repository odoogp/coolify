<?php

namespace App\Traits;

use App\Models\GetOdooJournal;
use App\Models\GetOdooPayment;
use App\Services\GetOdoo\RegisterGetOdooPayment;
use App\Support\GetOdooReceipt;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * The "record payment" form, shared by the invoice list and the client page. Owner only.
 */
trait RegistersGetOdooPayments
{
    /** @var list<string> */
    public array $payKeys = [];

    public string $payJournalId = '';

    public string $payDate = '';

    public string $payReference = '';

    public string $payNote = '';

    public bool $payRenew = true;

    public function openPaymentForm(?string $key = null): void
    {
        abort_unless(isInstanceOwner(), 403);

        $receipts = $this->payableReceipts($key !== null ? [$key] : $this->selected);

        if ($receipts->isEmpty()) {
            $this->dispatch('error', __('Choose at least one pending invoice.'));

            return;
        }

        if ($receipts->map(fn (GetOdooReceipt $receipt): int => (int) $receipt->order->team_id)->unique()->count() > 1) {
            $this->dispatch('error', __('One payment can only cover invoices of the same client.'));

            return;
        }

        $this->resetErrorBag();
        $this->payKeys = $receipts->map(fn (GetOdooReceipt $receipt): string => $receipt->key())->all();
        $this->payJournalId = (string) GetOdooJournal::query()->active()->orderByRaw("case when code = 'transfer' then 0 else 1 end")->orderBy('id')->value('id');
        $this->payDate = now(config('app.timezone'))->toDateString();
        $this->payReference = '';
        $this->payNote = '';
        // An extra charge is not a month of the plan; the owner decides the rest.
        $this->payRenew = $receipts->contains(fn (GetOdooReceipt $receipt): bool => $receipt->order->purpose !== 'extra');
    }

    public function closePaymentForm(): void
    {
        $this->payKeys = [];
        $this->resetErrorBag();
    }

    public function registerPayment(RegisterGetOdooPayment $register): void
    {
        abort_unless(isInstanceOwner(), 403);

        $this->validate([
            'payJournalId' => ['required', Rule::exists('get_odoo_journals', 'id')->where('is_active', true)],
            'payDate' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(config('app.timezone'))->toDateString()],
            'payReference' => ['nullable', 'string', 'max:255'],
            'payNote' => ['nullable', 'string', 'max:500'],
        ], [], [
            'payJournalId' => __('Journal'),
            'payDate' => __('Payment date'),
            'payReference' => __('Reference'),
            'payNote' => __('Note'),
        ]);

        try {
            $result = $register->register(
                $this->payableReceipts($this->payKeys)->map(fn (GetOdooReceipt $receipt) => $receipt->order)->values(),
                GetOdooJournal::query()->findOrFail((int) $this->payJournalId),
                Carbon::parse($this->payDate),
                trim($this->payReference) ?: null,
                trim($this->payNote) ?: null,
                $this->payRenew,
                auth()->user(),
            );
        } catch (DomainException $exception) {
            $this->addError('payKeys', $exception->getMessage());

            return;
        }

        $this->closePaymentForm();
        $this->selected = [];

        if ($result['failed'] > 0) {
            $this->dispatch('warning', __('Payment :number recorded, but :count invoices could not be settled and are still pending.', [
                'number' => $result['payment']->documentNumber(),
                'count' => $result['failed'],
            ]));

            return;
        }

        $this->dispatch('success', __('Payment :number recorded.', ['number' => $result['payment']->documentNumber()]));
    }

    public function cancelPayment(int $paymentId, RegisterGetOdooPayment $register): void
    {
        abort_unless(isInstanceOwner(), 403);

        try {
            $register->cancel(GetOdooPayment::query()->findOrFail($paymentId));
            $this->dispatch('success', __('The payment was cancelled and its invoices are pending again.'));
        } catch (DomainException $exception) {
            $this->dispatch('error', $exception->getMessage());
        }
    }

    /**
     * @return array{payReceipts: Collection<int, GetOdooReceipt>, payJournals: Collection<int, GetOdooJournal>}
     */
    protected function paymentFormData(): array
    {
        return [
            'payReceipts' => $this->payKeys === [] ? collect() : $this->payableReceipts($this->payKeys),
            'payJournals' => $this->payKeys === [] ? collect() : GetOdooJournal::query()->active()->orderBy('name')->get(),
        ];
    }

    /**
     * @param  list<string>  $keys
     * @return Collection<int, GetOdooReceipt>
     */
    private function payableReceipts(array $keys): Collection
    {
        return $this->allReceipts()
            ->filter(fn (GetOdooReceipt $receipt): bool => in_array($receipt->key(), $keys, true) && $receipt->order->acceptsManualPayment())
            ->values();
    }

    /**
     * Every invoice this screen may touch.
     *
     * @return Collection<int, GetOdooReceipt>
     */
    abstract protected function allReceipts(): Collection;
}
