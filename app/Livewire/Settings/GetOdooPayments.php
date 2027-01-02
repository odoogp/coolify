<?php

namespace App\Livewire\Settings;

use App\Models\GetOdooJournal;
use App\Models\GetOdooPayment;
use App\Models\GetOdooSequence;
use App\Services\GetOdoo\RegisterGetOdooPayment;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * Owner-only list of the money received, by journal, and the journals themselves.
 */
class GetOdooPayments extends Component
{
    public const PER_PAGE = 25;

    public string $search = '';

    public string $journalFilter = '';

    public string $typeFilter = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public int $page = 1;

    public string $journalName = '';

    public string $journalType = 'bank';

    public function boot(): void
    {
        abort_unless(isInstanceOwner(), 403);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'journalFilter', 'typeFilter', 'dateFrom', 'dateTo'], true)) {
            $this->page = 1;
        }
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'journalFilter', 'typeFilter', 'dateFrom', 'dateTo', 'page');
    }

    public function previousPage(): void
    {
        $this->page = max(1, $this->page - 1);
    }

    public function nextPage(): void
    {
        $this->page++;
    }

    public function cancelPayment(int $paymentId, RegisterGetOdooPayment $register): void
    {
        try {
            $register->cancel(GetOdooPayment::query()->findOrFail($paymentId));
            $this->dispatch('success', __('The payment was cancelled and its invoices are pending again.'));
        } catch (DomainException $exception) {
            $this->dispatch('error', $exception->getMessage());
        }
    }

    public function addJournal(): void
    {
        $this->journalName = trim($this->journalName);
        $this->validate([
            'journalName' => ['required', 'string', 'max:80', Rule::unique('get_odoo_journals', 'name')],
            'journalType' => ['required', Rule::in(array_diff(GetOdooJournal::TYPES, ['gateway']))],
        ], [], ['journalName' => __('Name'), 'journalType' => __('Type')]);

        DB::transaction(function (): void {
            $journal = GetOdooJournal::query()->create([
                'code' => Str::limit(Str::slug($this->journalName), 30, '').'-'.Str::lower(Str::random(5)),
                'name' => $this->journalName,
                'type' => $this->journalType,
            ]);

            // Its own numbering from the first payment; the owner can change it in Sequences.
            $prefix = Str::upper(Str::limit(Str::slug($this->journalName, ''), 4, '')) ?: 'D';
            $prefix .= GetOdooSequence::query()->where('prefix', $prefix.'-')->exists() ? $journal->id.'-' : '-';
            $journal->update(['sequence_id' => GetOdooSequence::query()->create(['name' => $journal->name, 'prefix' => $prefix])->id]);
        });

        $this->reset('journalName', 'journalType');
        $this->dispatch('success', __('Journal created.'));
    }

    public function toggleJournal(int $journalId): void
    {
        $journal = GetOdooJournal::query()->findOrFail($journalId);

        if (! $journal->isGateway()) {
            $journal->update(['is_active' => ! $journal->is_active]);
        }
    }

    public function render(): View
    {
        $query = $this->filtered();
        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / self::PER_PAGE));
        $this->page = min(max(1, $this->page), $lastPage);

        return view('livewire.settings.getodoo-payments', [
            'hasPayments' => GetOdooPayment::query()->exists(),
            'payments' => (clone $query)
                ->with(['journal', 'team', 'user', 'allocations.invoice'])
                ->orderByDesc('paid_at')
                ->orderByDesc('id')
                ->forPage($this->page, self::PER_PAGE)
                ->get(),
            'total' => $total,
            'lastPage' => $lastPage,
            'received' => (float) (clone $query)->posted()->sum('amount'),
            'journals' => GetOdooJournal::query()->orderBy('id')->get(),
            'journalTotals' => (clone $query)->posted()->selectRaw('journal_id, sum(amount) as total')->groupBy('journal_id')->pluck('total', 'journal_id'),
            'filterCount' => ($this->journalFilter !== '' ? 1 : 0) + ($this->typeFilter !== '' ? 1 : 0) + ($this->dateFrom !== '' || $this->dateTo !== '' ? 1 : 0),
        ]);
    }

    /**
     * @return Builder<GetOdooPayment>
     */
    private function filtered(): Builder
    {
        $isDate = fn (string $date): bool => preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) === 1;
        $term = '%'.addcslashes(mb_strtolower(trim($this->search)), '%_\\').'%';

        return GetOdooPayment::query()
            ->when(trim($this->search) !== '', fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->whereRaw('lower(client_name) like ?', [$term])
                ->orWhereRaw('lower(number) like ?', [$term])
                ->orWhereRaw('lower(reference) like ?', [$term])
                ->orWhereRaw('lower(note) like ?', [$term])
                ->orWhereHas('team', fn (Builder $team) => $team->whereRaw('lower(name) like ?', [$term]))))
            ->when(ctype_digit($this->journalFilter), fn (Builder $query) => $query->where('journal_id', (int) $this->journalFilter))
            ->when($this->typeFilter !== '', fn (Builder $query) => $query->whereRelation('journal', 'type', $this->typeFilter))
            ->when($isDate($this->dateFrom), fn (Builder $query) => $query->where('paid_at', '>=', $this->dateFrom))
            ->when($isDate($this->dateTo), fn (Builder $query) => $query->where('paid_at', '<=', $this->dateTo));
    }
}
