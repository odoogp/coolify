<?php

use App\Livewire\Settings\GetOdooInvoices;
use App\Livewire\Settings\GetOdooPurchases;
use App\Models\GetOdooPlan;
use App\Models\GetOdooPlanOrder;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\User;
use App\Support\GetOdooReceipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array', 'session.driver' => 'array']);
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    $root = Team::find(0) ?? Team::factory()->create(['id' => 0, 'name' => 'Root Team', 'personal_team' => false]);
    $this->owner = User::factory()->create();
    $root->members()->attach($this->owner->id, ['role' => 'owner']);

    $this->plan = GetOdooPlan::query()->create(['name' => 'Negocio', 'price' => 50, 'currency' => 'USD', 'is_active' => true, 'charge_mode' => 'once', 'max_projects' => 1, 'max_environments' => 2, 'max_members' => 1]);
    $this->luna = Team::factory()->create(['name' => 'Florería Luna', 'personal_team' => false]);
    $this->sol = Team::factory()->create(['name' => 'Taller Sol', 'personal_team' => false]);
    $ana = User::factory()->create(['name' => 'Ana Martínez', 'email' => 'ana@luna.test']);
    $this->luna->members()->attach($ana->id, ['role' => 'owner']);

    $this->order = function (Team $team, string $date, string $status = 'paid', float $amount = 50, string $description = 'Plan mensual'): GetOdooPlanOrder {
        $order = GetOdooPlanOrder::query()->create([
            'team_id' => $team->id, 'user_id' => $this->owner->id, 'plan_id' => $this->plan->id, 'amount' => $amount,
            'description' => $description, 'status' => $status, 'purpose' => 'renewal',
        ]);
        $order->forceFill(['created_at' => $date.' 12:00:00'])->save();

        return $order;
    };
    $this->first = ($this->order)($this->luna, '2026-10-05');
    $this->second = ($this->order)($this->luna, '2026-11-05', 'awaiting_payment', 75);
    $this->third = ($this->order)($this->sol, '2026-11-20', 'paid', 120, 'Asesoría');
});

function asInstanceOwner(User $user): void
{
    test()->actingAs($user);
    session(['currentTeam' => Team::find(0)]);
}

function downloadedContent($component): string
{
    return base64_decode((string) data_get($component->effects, 'download.content'));
}

it('is closed to anyone who is not the instance owner', function () {
    $this->actingAs($this->luna->members()->first());
    session(['currentTeam' => $this->luna]);

    Livewire::test(GetOdooInvoices::class)->assertForbidden();
});

it('shows the invoices inside the billing center', function () {
    asInstanceOwner($this->owner);

    Livewire::test(GetOdooPurchases::class)->call('setTab', 'invoices')->assertSee('Asesoría')->assertSee('Florería Luna');
});

it('searches without accents and filters by status and date', function () {
    asInstanceOwner($this->owner);
    $numbers = fn ($component) => $component->viewData('receipts')->map(fn ($receipt) => $receipt->order->id)->all();

    $component = Livewire::test(GetOdooInvoices::class)->set('search', 'floreria');
    expect($numbers($component))->toBe([$this->second->id, $this->first->id]);

    $component->call('toggleStatus', 'pending');
    expect($numbers($component))->toBe([$this->second->id]);

    $component->call('clearFilters')->set('dateFrom', '2026-11-01')->set('dateTo', '2026-11-10');
    expect($numbers($component))->toBe([$this->second->id]);
});

it('groups by client with what was paid and what is pending', function () {
    asInstanceOwner($this->owner);

    $component = Livewire::test(GetOdooInvoices::class)->set('groupBy', 'client');
    $groups = $component->viewData('groups');

    expect($groups->pluck('label')->all())->toBe(['Florería Luna', 'Taller Sol'])
        ->and($groups[0]['paid'])->toBe(50.0)
        ->and($groups[0]['pending'])->toBe(75.0);

    $component->assertDontSee('Asesoría')->call('toggleGroup', 'client-'.$this->sol->id)->assertSee('Asesoría');
});

it('downloads one receipt as a pdf without taxes', function () {
    asInstanceOwner($this->owner);
    app()->setLocale('es');

    $component = Livewire::test(GetOdooInvoices::class)->call('downloadReceipt', 'plan-'.$this->first->id);
    $pdf = downloadedContent($component);

    expect($pdf)->toStartWith('%PDF-1.4')->toEndWith("%%EOF\n")
        ->toContain('$50.00')
        ->toContain(mb_convert_encoding('Florería Luna', 'Windows-1252', 'UTF-8'))
        ->toContain('Recibo sin impuestos');

    preg_match('/startxref\n(\d+)/', $pdf, $match);
    expect(substr($pdf, (int) $match[1], 4))->toBe('xref');
});

it('packs the filtered or the selected receipts in one zip with a folder per client', function () {
    asInstanceOwner($this->owner);
    $names = function ($component): array {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($path, downloadedContent($component));
        $zip = new ZipArchive;
        $zip->open($path);
        $names = array_map(fn (int $index): string => $zip->getNameIndex($index), range(0, $zip->numFiles - 1));
        unlink($path);

        return $names;
    };

    $all = $names(Livewire::test(GetOdooInvoices::class)->call('downloadZip'));
    expect($all)->toHaveCount(3)
        ->and($all[0])->toStartWith('Taller Sol ('.$this->sol->id.')/2026-11-20');

    expect($names(Livewire::test(GetOdooInvoices::class)->set('selected', ['plan-'.$this->first->id])->call('downloadZip')))->toHaveCount(1);
    expect($names(Livewire::test(GetOdooInvoices::class)->set('groupBy', 'client')->call('downloadZip', 'client-'.$this->luna->id)))->toHaveCount(2);
});

it('keeps client text from running as a formula in Excel', function () {
    asInstanceOwner($this->owner);
    ($this->order)($this->sol, '2026-12-01', 'paid', 10, '=HYPERLINK("http://x")');

    expect(downloadedContent(Livewire::test(GetOdooInvoices::class)->call('exportExcel')))->toContain("'=HYPERLINK");
});

it('keeps folder names inside the zip free of path characters', function () {
    $this->sol->update(['name' => '../../otro/lado']);

    expect(GetOdooReceipt::all()->first()->filename())->not->toContain('/')->not->toContain('..');
});
