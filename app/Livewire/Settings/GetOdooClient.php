<?php

namespace App\Livewire\Settings;

use App\Models\GetOdooClientProfile;
use App\Models\GetOdooPayment;
use App\Models\Team;
use App\Support\GetOdooBillingOccupancy;
use App\Support\GetOdooPlanBilling;
use App\Support\GetOdooReceipt;
use App\Traits\RegistersGetOdooPayments;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Response;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Owner-only page of one client: who they are, their servers, invoices and payments.
 */
class GetOdooClient extends Component
{
    use RegistersGetOdooPayments;

    #[Locked]
    public int $teamId;

    /** @var array<string, string> */
    public array $profile = [];

    /** @var list<string> */
    public array $selected = [];

    public function boot(): void
    {
        abort_unless(isInstanceOwner(), 403);
    }

    public function mount(int $teamId): void
    {
        abort_if($teamId === 0, 404);
        $team = Team::query()->with('clientProfile')->findOrFail($teamId);

        $this->teamId = $team->id;
        GetOdooPlanBilling::ensureSignupOrderRecorded($team);

        foreach (GetOdooClientProfile::FIELDS as $field) {
            $this->profile[$field] = (string) $team->clientProfile?->{$field};
        }
    }

    public function saveProfile(): void
    {
        $this->profile = array_map(fn ($value): string => trim((string) $value), $this->profile);
        $validated = $this->validate([
            'profile.legal_name' => ['nullable', 'string', 'max:255'],
            'profile.tax_id' => ['nullable', 'string', 'max:60'],
            'profile.contact_name' => ['nullable', 'string', 'max:255'],
            'profile.phone' => ['nullable', 'string', 'max:40'],
            'profile.email' => ['nullable', 'email', 'max:255'],
            'profile.address' => ['nullable', 'string', 'max:500'],
            'profile.city' => ['nullable', 'string', 'max:120'],
            'profile.country' => ['nullable', 'string', 'max:120'],
            'profile.notes' => ['nullable', 'string', 'max:5000'],
        ], [], ['profile.email' => __('Email')])['profile'];

        GetOdooClientProfile::query()->updateOrCreate(
            ['team_id' => $this->teamId],
            array_map(fn (?string $value): ?string => $value === '' ? null : $value, $validated),
        );
        $this->dispatch('success', __('Client details saved.'));
    }

    public function downloadReceipt(string $key): StreamedResponse
    {
        $receipt = $this->allReceipts()->first(fn (GetOdooReceipt $receipt): bool => $receipt->key() === $key);
        abort_unless($receipt instanceof GetOdooReceipt, 404);
        $pdf = $receipt->pdf();

        return Response::streamDownload(function () use ($pdf): void {
            echo $pdf;
        }, $receipt->filename(), ['Content-Type' => 'application/pdf']);
    }

    public function render(): View
    {
        $team = Team::query()->with(['getodooPlan', 'members'])->findOrFail($this->teamId);
        $receipts = $this->allReceipts();
        $sum = fn (string $status): float => round((float) $receipts
            ->filter(fn (GetOdooReceipt $receipt): bool => $receipt->statusGroup() === $status)
            ->sum(fn (GetOdooReceipt $receipt): float => $receipt->amount()), 2);

        return view('livewire.settings.getodoo-client', [
            'team' => $team,
            'principal' => GetOdooBillingOccupancy::principalFor($team),
            'servers' => $team->servers()->where('id', '!=', 0)->orderBy('name')->get(),
            'nextBilling' => $team->isGetOdooPlanTeam() ? GetOdooPlanBilling::nextPlanBillingDate($team) : null,
            'receipts' => $receipts,
            'pendingTotal' => $sum('pending') + $sum('failed'),
            'received' => (float) GetOdooPayment::query()->where('team_id', $team->id)->posted()->sum('amount'),
            'payments' => GetOdooPayment::query()
                ->with(['journal', 'team', 'user', 'allocations.invoice'])
                ->where('team_id', $team->id)
                ->orderByDesc('paid_at')
                ->orderByDesc('id')
                ->get(),
            'payableSelected' => $this->selected === [] ? 0 : $this->payableReceipts($this->selected)->count(),
            ...$this->paymentFormData(),
        ]);
    }

    protected function allReceipts(): Collection
    {
        return GetOdooReceipt::all($this->teamId);
    }
}
