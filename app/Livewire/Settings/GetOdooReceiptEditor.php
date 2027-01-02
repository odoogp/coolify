<?php

namespace App\Livewire\Settings;

use App\Support\GetOdooReceiptTemplate;
use DomainException;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Throwable;

/**
 * Owner-only editor of the receipt: HTML on one side, the real PDF on the other.
 */
class GetOdooReceiptEditor extends Component
{
    public string $html = '';

    public function boot(): void
    {
        abort_unless(isInstanceOwner(), 403);
    }

    public function mount(): void
    {
        $this->html = GetOdooReceiptTemplate::saved() ?? GetOdooReceiptTemplate::original();
    }

    public function preview(): void
    {
        $this->resetErrorBag();
        $this->showPdf();
    }

    public function save(): void
    {
        $this->resetErrorBag();

        // A template that cannot become a PDF is never saved.
        if (! $this->showPdf()) {
            return;
        }

        GetOdooReceiptTemplate::save($this->html);
        $this->dispatch('success', __('Template saved. New downloads use it.'));
    }

    public function restore(): void
    {
        GetOdooReceiptTemplate::restore();
        $this->html = GetOdooReceiptTemplate::original();
        $this->resetErrorBag();
        $this->showPdf();
        $this->dispatch('success', __('The original design is back.'));
    }

    public function render(): View
    {
        return view('livewire.settings.getodoo-receipt-editor', [
            'variables' => GetOdooReceiptTemplate::VARIABLES,
            'isCustom' => GetOdooReceiptTemplate::saved() !== null,
        ]);
    }

    private function showPdf(): bool
    {
        try {
            GetOdooReceiptTemplate::check($this->html);
            $pdf = GetOdooReceiptTemplate::pdf($this->html, GetOdooReceiptTemplate::sample());
        } catch (DomainException $exception) {
            $this->addError('html', $exception->getMessage());

            return false;
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('html', __('This HTML could not become a PDF. Check that every tag is closed.'));

            return false;
        }

        $this->dispatch('receipt-preview', pdf: base64_encode($pdf));

        return true;
    }
}
