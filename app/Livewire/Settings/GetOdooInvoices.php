<?php

namespace App\Livewire\Settings;

use App\Support\GetOdooReceipt;
use App\Traits\RegistersGetOdooPayments;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Response;
use Livewire\Attributes\On;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Owner-only list of every client charge: search, filters, groups and receipt downloads.
 */
class GetOdooInvoices extends Component
{
    use RegistersGetOdooPayments;

    public const PER_PAGE = 25;

    /** Rows shown inside one open group; the zip and Excel files always include all of them. */
    public const GROUP_ROWS = 100;

    public const ZIP_LIMIT = 1000;

    public string $search = '';

    /** @var list<string> */
    public array $statuses = [];

    /** @var list<string> */
    public array $kinds = [];

    public string $dateFrom = '';

    public string $dateTo = '';

    /** none | client | month | status | kind */
    public string $groupBy = 'none';

    /** @var list<string> */
    public array $openGroups = [];

    /** @var list<string> */
    public array $selected = [];

    public int $page = 1;

    public function boot(): void
    {
        abort_unless(isInstanceOwner(), 403);
    }

    #[On('getodoo-invoice-created')]
    public function refreshInvoices(): void
    {
        $this->page = 1;
    }

    public function updated(string $property): void
    {
        if (str_starts_with($property, 'selected') || str_starts_with($property, 'pay')) {
            return;
        }

        if ($property === 'groupBy') {
            $this->openGroups = [];
        }

        $this->listChanged();
    }

    public function toggleStatus(string $value): void
    {
        $this->statuses = $this->toggled($this->statuses, $value, ['paid', 'pending', 'failed', 'cancelled']);
        $this->listChanged();
    }

    public function toggleKind(string $value): void
    {
        $this->kinds = $this->toggled($this->kinds, $value, ['plan', 'server']);
        $this->listChanged();
    }

    public function setPeriod(string $period): void
    {
        $today = Carbon::now(config('app.timezone'));
        [$from, $to] = match ($period) {
            'last_month' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()],
            'year' => [$today->copy()->startOfYear(), $today->copy()->endOfYear()],
            default => [$today->copy()->startOfMonth(), $today->copy()->endOfMonth()],
        };

        $this->dateFrom = $from->toDateString();
        $this->dateTo = $to->toDateString();
        $this->listChanged();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'statuses', 'kinds', 'dateFrom', 'dateTo');
        $this->listChanged();
    }

    public function toggleGroup(string $key): void
    {
        $this->openGroups = in_array($key, $this->openGroups, true)
            ? array_values(array_diff($this->openGroups, [$key]))
            : [...$this->openGroups, $key];
    }

    public function toggleAll(): void
    {
        $keys = $this->filtered()->map(fn (GetOdooReceipt $receipt): string => $receipt->key())->all();
        $this->selected = count(array_intersect($keys, $this->selected)) === count($keys) ? [] : $keys;
    }

    public function previousPage(): void
    {
        $this->page = max(1, $this->page - 1);
    }

    public function nextPage(): void
    {
        $this->page++;
    }

    public function downloadReceipt(string $key): StreamedResponse
    {
        $receipt = GetOdooReceipt::all()->first(fn (GetOdooReceipt $receipt): bool => $receipt->key() === $key);
        abort_unless($receipt instanceof GetOdooReceipt, 404);

        return $this->file($receipt->pdf(), $receipt->filename(), 'application/pdf');
    }

    /**
     * The checked receipts, or everything the filters show. A group limits it to that group.
     */
    public function downloadZip(?string $group = null): ?StreamedResponse
    {
        $receipts = $this->toDownload($group);

        if ($receipts->isEmpty()) {
            $this->dispatch('error', __('There are no invoices to download.'));

            return null;
        }

        if ($receipts->count() > self::ZIP_LIMIT) {
            $this->dispatch('error', __('Too many invoices for one package. Use the filters to download up to :count.', ['count' => self::ZIP_LIMIT]));

            return null;
        }

        return $this->file(
            GetOdooReceipt::zip($receipts),
            'recibos-'.now()->format('Y-m-d').'.zip',
            'application/zip',
        );
    }

    public function exportExcel(): StreamedResponse
    {
        $receipts = $this->toDownload();

        return Response::streamDownload(function () use ($receipts): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [__('Number'), __('Date'), __('Client'), __('Principal'), __('Email'), __('Item'), __('Type'), __('Amount'), __('Status'), __('Journal'), __('Payment date'), __('Reference')], escape: '');
            foreach ($receipts as $receipt) {
                fputcsv($out, array_map($this->safeCell(...), [
                    $receipt->number(),
                    (string) $receipt->date()?->toDateString(),
                    $receipt->client(),
                    (string) $receipt->principal()?->name,
                    (string) $receipt->principal()?->email,
                    $receipt->item(),
                    $receipt->kindLabel(),
                    number_format($receipt->amount(), 2, '.', ''),
                    $receipt->statusLabel(),
                    (string) $receipt->order->activePayment()?->journal?->name,
                    (string) $receipt->order->activePayment()?->paid_at?->toDateString(),
                    (string) $receipt->order->activePayment()?->reference,
                ]), escape: '');
            }
            fclose($out);
        }, 'facturas-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function render(): View
    {
        $all = GetOdooReceipt::all();
        $receipts = $this->filtered($all);
        $lastPage = max(1, (int) ceil($receipts->count() / self::PER_PAGE));
        $this->page = min(max(1, $this->page), $lastPage);

        return view('livewire.settings.getodoo-invoices', [
            'hasInvoices' => $all->isNotEmpty(),
            'receipts' => $receipts,
            'rows' => $this->groupBy === 'none' ? $receipts->forPage($this->page, self::PER_PAGE)->values() : collect(),
            'groups' => $this->groupBy === 'none' ? collect() : $this->groups($receipts),
            'lastPage' => $lastPage,
            'filterCount' => count($this->statuses) + count($this->kinds) + ($this->dateFrom !== '' || $this->dateTo !== '' ? 1 : 0),
            'selectedCount' => $this->selectedIn($receipts)->count(),
            'paidTotal' => $this->total($receipts, 'paid'),
            'pendingTotal' => $this->total($receipts, 'pending'),
            'payableSelected' => $this->selected === [] ? 0 : $this->payableReceipts($this->selected)->count(),
            ...$this->paymentFormData(),
        ]);
    }

    /**
     * @param  Collection<int, GetOdooReceipt>  $receipts
     * @return Collection<int, array{key: string, label: string, receipts: Collection<int, GetOdooReceipt>, paid: float, pending: float}>
     */
    private function groups(Collection $receipts): Collection
    {
        $groups = $receipts
            ->groupBy(fn (GetOdooReceipt $receipt): string => $this->groupKey($receipt))
            ->map(fn (Collection $items, string|int $key): array => [
                'key' => (string) $key,
                'label' => $this->groupLabel($items->first()),
                'receipts' => $items,
                'paid' => $this->total($items, 'paid'),
                'pending' => $this->total($items, 'pending'),
            ])
            ->values();

        // Months stay newest first, like the list itself.
        return $this->groupBy === 'month' ? $groups : $groups->sortBy(fn (array $group): string => mb_strtolower($group['label']))->values();
    }

    private function groupKey(GetOdooReceipt $receipt): string
    {
        return match ($this->groupBy) {
            'client' => 'client-'.($receipt->order->team_id ?? 0),
            'month' => (string) $receipt->date()?->format('Y-m'),
            'status' => $receipt->statusGroup(),
            default => $receipt->kind(),
        };
    }

    private function groupLabel(GetOdooReceipt $receipt): string
    {
        return match ($this->groupBy) {
            'client' => $receipt->client(),
            'month' => ucfirst((string) $receipt->date()?->isoFormat('MMMM YYYY')),
            'status' => match ($receipt->statusGroup()) {
                'paid' => __('Paid'),
                'failed' => __('Failed'),
                'cancelled' => __('Cancelled'),
                default => __('Pending payment'),
            },
            default => $receipt->kindLabel(),
        };
    }

    /**
     * @param  Collection<int, GetOdooReceipt>|null  $receipts
     * @return Collection<int, GetOdooReceipt>
     */
    private function filtered(?Collection $receipts = null): Collection
    {
        $from = $this->validDate($this->dateFrom);
        $to = $this->validDate($this->dateTo);

        return ($receipts ?? GetOdooReceipt::all())
            ->filter(function (GetOdooReceipt $receipt) use ($from, $to): bool {
                $date = (string) $receipt->date()?->toDateString();

                return ($this->statuses === [] || in_array($receipt->statusGroup(), $this->statuses, true))
                    && ($this->kinds === [] || in_array($receipt->kind(), $this->kinds, true))
                    && ($from === null || $date >= $from)
                    && ($to === null || ($date !== '' && $date <= $to))
                    && $receipt->matches($this->search);
            })
            ->values();
    }

    /**
     * @return Collection<int, GetOdooReceipt>
     */
    private function toDownload(?string $group = null): Collection
    {
        $receipts = $this->filtered();

        if ($group !== null) {
            return $receipts->filter(fn (GetOdooReceipt $receipt): bool => $this->groupKey($receipt) === $group)->values();
        }

        $selected = $this->selectedIn($receipts);

        return $selected->isNotEmpty() ? $selected : $receipts;
    }

    /**
     * @param  Collection<int, GetOdooReceipt>  $receipts
     * @return Collection<int, GetOdooReceipt>
     */
    private function selectedIn(Collection $receipts): Collection
    {
        return $receipts->filter(fn (GetOdooReceipt $receipt): bool => in_array($receipt->key(), $this->selected, true))->values();
    }

    /**
     * @param  Collection<int, GetOdooReceipt>  $receipts
     */
    private function total(Collection $receipts, string $status): float
    {
        return round((float) $receipts->sum(fn (GetOdooReceipt $receipt): float => match (true) {
            $status === 'paid' => $receipt->collected(),
            $receipt->statusGroup() === $status => $receipt->residual(),
            default => 0.0,
        }), 2);
    }

    protected function allReceipts(): Collection
    {
        return GetOdooReceipt::all();
    }

    private function listChanged(): void
    {
        $this->page = 1;
        $this->selected = [];
    }

    /**
     * @param  list<string>  $current
     * @param  list<string>  $allowed
     * @return list<string>
     */
    private function toggled(array $current, string $value, array $allowed): array
    {
        if (! in_array($value, $allowed, true)) {
            return $current;
        }

        return in_array($value, $current, true) ? array_values(array_diff($current, [$value])) : [...$current, $value];
    }

    private function validDate(string $date): ?string
    {
        return preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) === 1 ? $date : null;
    }

    /** Excel runs cells that start like a formula, and client names are written by clients. */
    private function safeCell(string $value): string
    {
        return preg_match('/\A[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    private function file(string $content, string $name, string $type): StreamedResponse
    {
        return Response::streamDownload(function () use ($content): void {
            echo $content;
        }, $name, ['Content-Type' => $type]);
    }
}
