<?php

namespace App\Livewire\Settings;

use App\Models\GetOdooPayment;
use App\Models\GetOdooPaymentAllocation;
use App\Support\GetOdooReceipt;
use App\Traits\ReconcilesGetOdooPayments;
use App\Traits\RegistersGetOdooPayments;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Response;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Owner-only page of one invoice: its client, the payments that cover it and the credits it can use.
 */
class GetOdooInvoice extends Component
{
    use ReconcilesGetOdooPayments;
    use RegistersGetOdooPayments;

    #[Locked]
    public string $key;

    /** @var list<string> */
    public array $selected = [];

    public function boot(): void
    {
        abort_unless(isInstanceOwner(), 403);
    }

    public function mount(string $key): void
    {
        $this->key = $key;
        $this->applyRenew = $this->receipt()->order->purpose !== 'extra';
    }

    public function applyPayment(int $paymentId): void
    {
        $this->applyCredit(GetOdooPayment::query()->findOrFail($paymentId), collect([$this->receipt()]));
    }

    public function downloadReceipt(): StreamedResponse
    {
        $receipt = $this->receipt();
        $pdf = $receipt->pdf();

        return Response::streamDownload(function () use ($pdf): void {
            echo $pdf;
        }, $receipt->filename(), ['Content-Type' => 'application/pdf']);
    }

    public function render(): View
    {
        $receipt = $this->receipt();
        $teamId = $receipt->order->team_id;
        $payable = $receipt->order->acceptsManualPayment() && $receipt->residual() > 0;

        return view('livewire.settings.getodoo-invoice', [
            'receipt' => $receipt,
            'order' => $receipt->order,
            'payable' => $payable,
            'allocations' => $receipt->order->activeAllocations(),
            'credits' => $payable && $teamId !== null ? GetOdooPayment::creditsOf((int) $teamId) : collect(),
            'createsServer' => $receipt->createsServer(),
            ...$this->paymentFormData(),
        ]);
    }

    protected function allReceipts(): Collection
    {
        return collect([$this->receipt()]);
    }

    protected function ownsAllocation(GetOdooPaymentAllocation $allocation): bool
    {
        return $this->receipt()->order->paymentAllocations->contains('id', $allocation->id);
    }

    private function receipt(): GetOdooReceipt
    {
        return GetOdooReceipt::find($this->key) ?? abort(404);
    }
}
