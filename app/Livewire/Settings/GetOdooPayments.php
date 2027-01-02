<?php

namespace App\Livewire\Settings;

use App\Models\GetOdooJournal;
use App\Models\GetOdooPayment;
use App\Support\GetOdooReceipt;
use App\Traits\RegistersGetOdooPayments;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Component;

/**
 * Owner-only list of the money received, by journal.
 */
class GetOdooPayments extends Component
{
    use RegistersGetOdooPayments;

    public const PER_PAGE = 25;

    /** @var list<string> */
    public array $selected = [];

    public string $search = '';

    public string $journalFilter = '';

    public string $typeFilter = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public int $page = 1;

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
            'filterCount' => ($this->journalFilter !== '' ? 1 : 0) + ($this->typeFilter !== '' ? 1 : 0) + ($this->dateFrom !== '' || $this->dateTo !== '' ? 1 : 0),
            ...$this->paymentFormData(),
        ]);
    }

    protected function allReceipts(): Collection
    {
        return GetOdooReceipt::all();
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
