<?php

namespace App\Support;

use App\Models\GetOdooPlanOrder;
use App\Models\GetOdooServerOrder;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * One client charge (organization plan or server) seen as a receipt: the amount
 * as it was charged, without any tax breakdown.
 */
class GetOdooReceipt
{
    public function __construct(public readonly GetOdooPlanOrder|GetOdooServerOrder $order) {}

    /**
     * Every client charge, or only those of one organization, newest first.
     *
     * @return Collection<int, self>
     */
    public static function all(?int $teamId = null): Collection
    {
        $payments = 'paymentAllocations.payment.journal';
        $ofTeam = fn ($query) => $query->where('team_id', $teamId);

        return GetOdooPlanOrder::query()->with(['team.members', 'team.clientProfile', 'plan', $payments])->when($teamId !== null, $ofTeam)->get()->toBase()
            ->merge(GetOdooServerOrder::query()->with(['team.members', 'team.clientProfile', 'server', $payments])->when($teamId !== null, $ofTeam)->get()->toBase())
            ->map(fn (GetOdooPlanOrder|GetOdooServerOrder $order): self => new self($order))
            ->sortByDesc(fn (self $receipt): array => [$receipt->order->created_at?->timestamp ?? 0, $receipt->order->id])
            ->values();
    }

    /** One invoice by its key, like plan-12 or server-7. */
    public static function find(string $key): ?self
    {
        if (preg_match('/\A(plan|server)-(\d{1,18})\z/', $key, $match) !== 1) {
            return null;
        }

        $order = $match[1] === 'plan'
            ? GetOdooPlanOrder::query()->with(['team.members', 'team.clientProfile', 'plan', 'paymentAllocations.payment.journal'])->find((int) $match[2])
            : GetOdooServerOrder::query()->with(['team.members', 'team.clientProfile', 'server', 'paymentAllocations.payment.journal'])->find((int) $match[2]);

        return $order === null ? null : new self($order);
    }

    public function key(): string
    {
        return $this->kind().'-'.$this->order->id;
    }

    public function kind(): string
    {
        return $this->order instanceof GetOdooPlanOrder ? 'plan' : 'server';
    }

    public function kindLabel(): string
    {
        return $this->kind() === 'plan' ? __('Organization plan') : __('Server');
    }

    public function number(): string
    {
        return $this->order->documentNumber();
    }

    public function date(): ?CarbonInterface
    {
        return $this->order->created_at?->copy()->timezone(config('app.timezone'));
    }

    public function dateLabel(): string
    {
        return (string) $this->date()?->isoFormat('D MMM YYYY');
    }

    public function client(): string
    {
        return trim((string) $this->order->team?->name) ?: __('Client removed');
    }

    public function principal(): ?User
    {
        return $this->order->team instanceof Team ? GetOdooBillingOccupancy::principalFor($this->order->team) : null;
    }

    public function item(): string
    {
        if ($this->order instanceof GetOdooPlanOrder) {
            return $this->order->lineLabel();
        }

        return trim((string) $this->order->description)
            ?: trim((string) ($this->order->server?->name ?: $this->order->server_name))
            ?: __('Server');
    }

    public function amount(): float
    {
        return (float) $this->order->amount;
    }

    /** What the client still owes of this invoice. */
    public function residual(): float
    {
        return in_array($this->statusGroup(), ['pending', 'failed'], true) ? $this->order->residual() : 0.0;
    }

    /** What the client already paid, also when it is only a part. */
    public function collected(): float
    {
        return match ($this->statusGroup()) {
            'paid' => $this->amount(),
            'cancelled' => 0.0,
            default => round($this->amount() - $this->residual(), 2),
        };
    }

    public function isPartial(): bool
    {
        return $this->residual() > 0 && $this->collected() > 0;
    }

    public function statusLabel(): string
    {
        return $this->isPartial() ? __('Partial payment') : $this->order->statusLabel();
    }

    public function statusType(): string
    {
        return $this->isPartial() ? 'warning' : $this->order->statusType();
    }

    /** Settling this invoice creates a server, which costs money. */
    public function createsServer(): bool
    {
        return $this->kind() === 'server' && $this->order->purpose !== 'renewal';
    }

    /** paid | pending | failed | cancelled */
    public function statusGroup(): string
    {
        return match ($this->order->status) {
            'paid', 'provisioned' => 'paid',
            'failed' => 'failed',
            'cancelled' => 'cancelled',
            default => 'pending',
        };
    }

    public function matches(string $search): bool
    {
        $haystack = Str::lower(Str::ascii(implode(' ', [
            $this->number(),
            $this->client(),
            $this->principal()?->name,
            $this->principal()?->email,
            $this->item(),
            $this->kindLabel(),
            number_format($this->amount(), 2, '.', ''),
        ])));

        foreach (preg_split('/\s+/', Str::lower(Str::ascii(trim($search)))) ?: [] as $word) {
            if ($word !== '' && ! str_contains($haystack, $word)) {
                return false;
            }
        }

        return true;
    }

    public function title(): string
    {
        return match ($this->statusGroup()) {
            'paid' => __('Payment receipt'),
            'pending' => __('Pending charge'),
            'failed' => __('Failed charge'),
            default => __('Cancelled charge'),
        };
    }

    public function filename(): string
    {
        return $this->safeName(($this->date()?->format('Y-m-d') ?? 'sin-fecha').' '.$this->number().' '.$this->client()).'.pdf';
    }

    /**
     * With the owner's own template when there is one. A template that fails never blocks the download.
     */
    public function pdf(?string $template = null): string
    {
        $template ??= GetOdooReceiptTemplate::saved();

        if ($template !== null) {
            try {
                return GetOdooReceiptTemplate::pdf($template, $this->templateValues());
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $this->originalPdf();
    }

    /**
     * @return array<string, string>
     */
    public function templateValues(): array
    {
        $principal = $this->principal();
        $profile = $this->order->team?->clientProfile;
        $paid = $this->statusGroup() === 'paid';
        $payment = $paid ? $this->order->activePayment() : null;

        return [
            'logo' => GetOdooReceiptTemplate::logo(),
            'title' => $this->title(),
            'number' => $this->number(),
            'date' => $this->dateLabel(),
            'status' => $this->statusLabel(),
            'paid' => $paid ? '1' : '',
            'item' => $this->item(),
            'type' => $this->kindLabel(),
            'amount' => '$'.number_format($this->amount(), 2),
            'total_label' => $paid ? __('Total paid') : __('Total'),
            'client.name' => $this->client(),
            'client.contact' => (string) ($profile?->contact_name ?: $principal?->name),
            'client.email' => (string) ($profile?->email ?: $principal?->email),
            'client.phone' => (string) $profile?->phone,
            'client.legal_name' => (string) $profile?->legal_name,
            'client.tax_id' => (string) $profile?->tax_id,
            'client.address' => (string) $profile?->address,
            'client.city' => (string) $profile?->city,
            'client.country' => (string) $profile?->country,
            'payment.number' => (string) $payment?->documentNumber(),
            'payment.date' => (string) ($payment?->paid_at->isoFormat('D MMM YYYY') ?? ($paid ? $this->dateLabel() : '')),
            'payment.method' => (string) $payment?->journal->name,
            'payment.type' => (string) $payment?->journal->typeLabel(),
            'payment.reference' => $paid ? $this->paymentReference() : '',
        ];
    }

    private function paymentReference(): string
    {
        $payment = $this->order->activePayment();

        return trim((string) ($payment ? $payment->reference : $this->order->wompi_transaction_id));
    }

    private function originalPdf(): string
    {
        $left = 56.0;
        $right = SimplePdf::WIDTH - 56;
        $soft = '#4b566e';
        $principal = $this->principal();
        $amount = '$'.number_format($this->amount(), 2);
        $pdf = new SimplePdf($this->title().' '.$this->number());

        $pdf->logo((string) @file_get_contents(public_path('brand/icono-app.svg')), $left, 52, 30)
            ->text($left + 40, 73, 'GetCloud', 18, true)
            ->text($right, 64, $this->title(), 15, true, align: 'right')
            ->text($right, 82, __('No. :number', ['number' => $this->number()]), 10, color: $soft, align: 'right')
            ->line($left, 108, $right, 108);

        $pdf->text($left, 136, __('Client'), 9, color: $soft);
        $y = $pdf->paragraph($left, 153, 270, $this->client(), 12, true, maxLines: 3);
        foreach (array_filter([$principal?->name, $principal?->email]) as $detail) {
            $y = $pdf->paragraph($left, $y, 270, $detail, 10, color: $soft, maxLines: 2);
        }

        $pdf->text(360, 136, __('Date'), 9, color: $soft)
            ->text(360, 153, $this->dateLabel(), 11)
            ->text(360, 176, __('Status'), 9, color: $soft)
            ->text(360, 193, $this->statusLabel(), 11, true, $this->statusGroup() === 'paid' ? '#1F7A4D' : '#0b1326');

        $y = max($y, 210) + 26;
        $pdf->text($left, $y, __('Item'), 9, color: $soft)
            ->text($right, $y, __('Amount'), 9, color: $soft, align: 'right')
            ->line($left, $y + 9, $right, $y + 9);
        $pdf->text($right, $y + 29, $amount, 11, align: 'right');
        $y = $pdf->paragraph($left, $y + 29, 360, $this->item(), 11, maxLines: 8);
        $y = $pdf->paragraph($left, $y, 360, $this->kindLabel(), 9, color: $soft);

        $pdf->line($left, $y + 4, $right, $y + 4)
            ->text(360, $y + 30, $this->statusGroup() === 'paid' ? __('Total paid') : __('Total'), 11, true)
            ->text($right, $y + 30, $amount.' USD', 14, true, align: 'right');
        $y += 66;

        $payment = $this->statusGroup() === 'paid' ? $this->order->activePayment() : null;
        if ($payment !== null) {
            $y = $pdf->paragraph($left, $y, $right - $left, __('Paid on :date by :method', ['date' => $payment->paid_at->isoFormat('D MMM YYYY'), 'method' => $payment->journal->name]), 9, color: $soft);
        }

        $reference = $this->paymentReference();
        if ($this->statusGroup() === 'paid' && $reference !== '') {
            $y = $pdf->paragraph($left, $y, $right - $left, __('Payment reference: :reference', ['reference' => $reference]), 9, color: $soft);
        }

        $pdf->paragraph($left, $y + 6, $right - $left, __('Receipt without taxes. It is not a tax document.'), 9, color: $soft);
        $pdf->line($left, 780, $right, 780)->text($left, 797, 'GetCloud · getcloud.sh', 9, color: $soft);

        return $pdf->output();
    }

    /**
     * One zip with a folder per client and a PDF per receipt.
     *
     * @param  Collection<int, self>  $receipts
     */
    public static function zip(Collection $receipts): string
    {
        $path = tempnam(sys_get_temp_dir(), 'getcloud-receipts-');
        $zip = new ZipArchive;
        if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The receipts package could not be created.');
        }

        $template = GetOdooReceiptTemplate::saved();

        try {
            foreach ($receipts as $receipt) {
                $folder = $receipt->safeName($receipt->client()).' ('.($receipt->order->team_id ?? 0).')';
                $zip->addFromString($folder.'/'.$receipt->filename(), $receipt->pdf($template));
            }
            $zip->close();

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    private function safeName(string $name): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9 _-]+/', '', Str::ascii($name)));

        return Str::limit($name, 90, '') ?: 'cliente';
    }
}
