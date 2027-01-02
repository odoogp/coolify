<?php

use App\Livewire\Server\Billing;
use App\Livewire\Settings\GetOdooClient;
use App\Livewire\Settings\GetOdooInvoice;
use App\Livewire\Settings\GetOdooInvoices;
use App\Livewire\Settings\GetOdooJournals;
use App\Livewire\Settings\GetOdooPaymentPage;
use App\Livewire\Settings\GetOdooPayments;
use App\Livewire\Settings\GetOdooReceiptEditor;
use App\Livewire\Settings\GetOdooSequences;
use App\Models\GetOdooDocumentType;
use App\Models\GetOdooJournal;
use App\Models\GetOdooPayment;
use App\Models\GetOdooPlan;
use App\Models\GetOdooPlanOrder;
use App\Models\GetOdooSequence;
use App\Models\GetOdooServerOffer;
use App\Models\GetOdooServerOrder;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\GetOdoo\ProvisionGetOdooServer;
use App\Services\GetOdoo\SettleGetOdooPlanPayment;
use App\Support\GetOdooReceipt;
use App\Support\GetOdooReceiptTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array', 'session.driver' => 'array']);
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    $root = Team::find(0) ?? Team::factory()->create(['id' => 0, 'name' => 'Root Team', 'personal_team' => false]);
    $this->owner = User::factory()->create();
    $root->members()->attach($this->owner->id, ['role' => 'owner']);

    $this->plan = GetOdooPlan::query()->create(['name' => 'Negocio', 'price' => 50, 'currency' => 'USD', 'is_active' => true, 'charge_mode' => 'once', 'max_projects' => 1, 'max_environments' => 2, 'max_members' => 1]);
    $client = fn (string $name): Team => Team::factory()->create([
        'name' => $name, 'personal_team' => false, 'getodoo_plan_id' => $this->plan->id,
        'getodoo_plan_paid_until' => '2026-11-28', 'getodoo_plan_billing_anchor' => '2026-10-28',
    ]);
    $this->luna = $client('Florería Luna');
    $this->sol = $client('Taller Sol');
    $this->ana = User::factory()->create(['name' => 'Ana', 'email' => 'ana@luna.test']);
    $this->luna->members()->attach($this->ana->id, ['role' => 'owner']);

    $this->order = fn (Team $team, array $data = []): GetOdooPlanOrder => GetOdooPlanOrder::query()->create([
        'team_id' => $team->id, 'user_id' => $this->owner->id, 'plan_id' => $this->plan->id, 'amount' => 50,
        'status' => 'awaiting_payment', 'purpose' => 'renewal', 'payment_gateway' => 'n1co', 'wompi_link_url' => 'https://pay.test', ...$data,
    ]);
    $this->journal = fn (string $code): GetOdooJournal => GetOdooJournal::query()->where('code', $code)->firstOrFail();

    $this->actingAs($this->owner);
    session(['currentTeam' => Team::find(0)]);
});

it('closes every new screen to clients', function (string $component, array $params) {
    $this->actingAs($this->ana);
    session(['currentTeam' => $this->luna]);

    Livewire::test($component, $params === [] ? [] : ['teamId' => $this->luna->id])->assertForbidden();
})->with([
    [GetOdooPayments::class, []],
    [GetOdooReceiptEditor::class, []],
    [GetOdooSequences::class, []],
    [GetOdooJournals::class, []],
    [GetOdooClient::class, ['team']],
]);

it('marks an invoice as paid by transfer, renews the month and keeps who did it', function () {
    $order = ($this->order)($this->luna);

    Livewire::test(GetOdooInvoices::class)
        ->call('openPaymentForm', 'plan-'.$order->id)
        ->set('payJournalId', (string) ($this->journal)('transfer')->id)
        ->set('payDate', '2026-12-01')
        ->set('payReference', 'TR-998')
        ->call('registerPayment')
        ->assertHasNoErrors()
        ->assertSet('payKeys', []);

    $payment = GetOdooPayment::query()->with('allocations')->sole();
    expect($order->fresh()->status)->toBe('paid')
        ->and($order->fresh()->wompi_link_url)->toBeNull()
        ->and($this->luna->fresh()->getodoo_plan_paid_until->toDateString())->toBe('2026-12-28')
        ->and($payment->journal->code)->toBe('transfer')
        ->and($payment->team_id)->toBe($this->luna->id)
        ->and($payment->user_id)->toBe($this->owner->id)
        ->and($payment->origin)->toBe('manual')
        ->and($payment->paid_at->toDateString())->toBe('2026-12-01')
        ->and($payment->allocations->sole()->invoice->is($order))->toBeTrue();
});

it('covers several invoices of one client with one payment and can undo it', function () {
    $first = ($this->order)($this->luna);
    $second = ($this->order)($this->luna, ['amount' => 75]);

    Livewire::test(GetOdooInvoices::class)
        ->set('selected', ['plan-'.$first->id, 'plan-'.$second->id])
        ->call('openPaymentForm')
        ->call('registerPayment')
        ->assertHasNoErrors();

    $payment = GetOdooPayment::query()->sole();
    expect((float) $payment->amount)->toBe(125.0)
        ->and($payment->allocations()->count())->toBe(2)
        ->and($this->luna->fresh()->getodoo_plan_paid_until->toDateString())->toBe('2027-01-28');

    Livewire::test(GetOdooPayments::class)->assertSee($payment->documentNumber())->call('cancelPayment', $payment->id);

    expect($payment->fresh()->status)->toBe('cancelled')
        ->and($first->fresh()->status)->toBe('awaiting_payment')
        ->and($second->fresh()->status)->toBe('awaiting_payment')
        ->and($this->luna->fresh()->getodoo_plan_paid_until->toDateString())->toBe('2026-11-28');
});

it('does not undo a payment when the client renewed again later', function () {
    $order = ($this->order)($this->luna);
    Livewire::test(GetOdooInvoices::class)->call('openPaymentForm', 'plan-'.$order->id)->call('registerPayment');
    $this->luna->forceFill(['getodoo_plan_paid_until' => '2027-03-28'])->save();

    Livewire::test(GetOdooPayments::class)->call('cancelPayment', GetOdooPayment::query()->sole()->id)->assertDispatched('error');

    expect($order->fresh()->status)->toBe('paid')
        ->and(GetOdooPayment::query()->sole()->status)->toBe('posted');
});

it('does not mix clients in one payment', function () {
    $keys = ['plan-'.($this->order)($this->luna)->id, 'plan-'.($this->order)($this->sol)->id];

    Livewire::test(GetOdooInvoices::class)->set('selected', $keys)->call('openPaymentForm')->assertSet('payKeys', [])
        ->set('payKeys', $keys)->set('payAmount', '100')->set('payJournalId', (string) ($this->journal)('cash')->id)->set('payDate', '2026-12-01')
        ->call('registerPayment')->assertHasErrors('payKeys');

    expect(GetOdooPayment::query()->count())->toBe(0);
});

it('records an extra charge without giving a free month', function () {
    $order = ($this->order)($this->luna, ['purpose' => 'extra', 'description' => 'Asesoría']);

    Livewire::test(GetOdooInvoices::class)->call('openPaymentForm', 'plan-'.$order->id)->assertSet('payRenew', false)->call('registerPayment');

    expect($order->fresh()->status)->toBe('paid')
        ->and($this->luna->fresh()->getodoo_plan_paid_until->toDateString())->toBe('2026-11-28');
});

it('records an online payment once in the journal of its gateway', function () {
    $order = ($this->order)($this->luna);
    app(SettleGetOdooPlanPayment::class)->settle($order, 'pay-1');
    app(SettleGetOdooPlanPayment::class)->settle($order->fresh(), 'n1co-other-id');

    $payment = GetOdooPayment::query()->sole();
    expect($payment->journal->code)->toBe('n1co')
        ->and($payment->origin)->toBe('online')
        ->and($payment->reference)->toBe('pay-1')
        ->and($payment->unallocated())->toBe(0.0);

    Livewire::test(GetOdooPayments::class)->call('cancelPayment', $payment->id)->assertDispatched('error');
    expect($payment->fresh()->status)->toBe('posted');
});

it('keeps as credit an online payment of an invoice already marked as paid', function () {
    $order = ($this->order)($this->luna);
    Livewire::test(GetOdooInvoices::class)->call('openPaymentForm', 'plan-'.$order->id)->call('registerPayment');
    app(SettleGetOdooPlanPayment::class)->settle($order->fresh(), 'pay-2');
    app(SettleGetOdooPlanPayment::class)->settle($order->fresh(), 'pay-2');

    $late = GetOdooPayment::query()->where('origin', 'online')->sole();
    expect($late->unallocated())->toBe(50.0)
        ->and($this->luna->fresh()->getodoo_plan_paid_until->toDateString())->toBe('2026-12-28');
});

it('gives each monthly subscription charge its own invoice and payment', function () {
    $order = ($this->order)($this->luna, ['charge_mode' => 'subscription', 'n1co_subscription_id' => '242']);
    $settle = app(SettleGetOdooPlanPayment::class);
    $settle->settle($order, '242');
    $settle->recordRenewal($order->fresh(), reference: 'same-charge');
    expect(GetOdooPayment::query()->count())->toBe(1);

    $this->travel(30)->days();
    $settle->recordRenewal($order->fresh(), reference: 'second-month');

    expect(GetOdooPayment::query()->count())->toBe(2)
        ->and(GetOdooPlanOrder::query()->where('team_id', $this->luna->id)->where('status', 'paid')->count())->toBe(2)
        ->and(GetOdooPayment::query()->latest('id')->first()->reference)->toBe('second-month');
});

it('creates the server when the transfer of a new purchase is confirmed', function () {
    $offer = GetOdooServerOffer::query()->create(['hetzner_type_id' => 22, 'name' => 'cx22', 'description' => 'CX22', 'cores' => 2, 'memory' => 4, 'disk' => 40, 'architecture' => 'x86', 'monthly_price' => 5, 'location' => 'fsn1', 'locations' => [['location' => 'fsn1', 'monthly' => 5]], 'available_for_admins' => true, 'in_stock' => true]);
    $key = PrivateKey::factory()->create(['team_id' => $this->luna->id]);
    $order = GetOdooServerOrder::query()->create(['team_id' => $this->luna->id, 'user_id' => $this->ana->id, 'offer_id' => $offer->id, 'private_key_id' => $key->id, 'server_name' => 'tienda', 'location' => 'fsn1', 'amount' => 20, 'status' => 'awaiting_transfer', 'purpose' => 'launch', 'payment_gateway' => 'transfer', 'charge_mode' => 'once']);
    $this->mock(ProvisionGetOdooServer::class)->shouldReceive('launch')->once()->andReturnUsing(fn () => Server::factory()->create(['team_id' => $this->luna->id, 'private_key_id' => $key->id, 'getodoo_offer_id' => $offer->id]));

    Livewire::test(GetOdooInvoices::class)->call('openPaymentForm', 'server-'.$order->id)->call('registerPayment')->assertHasNoErrors();

    $payment = GetOdooPayment::query()->sole();
    expect($order->fresh()->status)->toBe('provisioned')->and((float) $payment->amount)->toBe(20.0);

    Livewire::test(GetOdooPayments::class)->call('cancelPayment', $payment->id)->assertDispatched('error');
    expect($payment->fresh()->status)->toBe('posted');
});

it('filters payments by journal and lets the owner add journals', function () {
    $order = ($this->order)($this->luna);
    Livewire::test(GetOdooInvoices::class)->call('openPaymentForm', 'plan-'.$order->id)->call('registerPayment');

    Livewire::test(GetOdooPayments::class)
        ->set('search', 'luna')->assertViewHas('total', 1)
        ->set('journalFilter', (string) ($this->journal)('wompi')->id)->assertViewHas('total', 0);

    Livewire::test(GetOdooJournals::class)
        ->set('journalName', 'Banco Uno')->call('addJournal')->assertHasNoErrors()
        ->set('journalName', 'Banco Uno')->call('addJournal')->assertHasErrors('journalName')
        ->call('toggleJournal', ($this->journal)('wompi')->id);

    expect(GetOdooJournal::query()->where('name', 'Banco Uno')->sole()->type)->toBe('bank')
        ->and(($this->journal)('wompi')->is_active)->toBeTrue();
});

it('shows one client with only their records and saves their details', function () {
    ($this->order)($this->luna, ['description' => 'Cobro de Luna']);
    $other = ($this->order)($this->sol, ['description' => 'Cobro de Sol']);

    Livewire::test(GetOdooClient::class, ['teamId' => $this->luna->id])
        ->assertSee('Florería Luna')->assertSee('ana@luna.test')->assertSee('Cobro de Luna')->assertDontSee('Cobro de Sol')
        ->set('profile.address', 'Calle 12')->set('profile.email', 'mal')->call('saveProfile')->assertHasErrors('profile.email')
        ->set('profile.email', 'pagos@luna.test')->call('saveProfile')->assertHasNoErrors()
        ->call('openPaymentForm', 'plan-'.$other->id)->assertSet('payKeys', []);

    expect($this->luna->fresh()->clientProfile->address)->toBe('Calle 12');
    $this->get(route('billing.client', $this->luna->id))->assertOk();
});

it('records the invoices that were paid before payments existed', function () {
    ($this->order)($this->luna, ['status' => 'paid', 'payment_gateway' => null, 'wompi_transaction_id' => 'old-1']);
    ($this->order)($this->luna);
    $migration = require database_path('migrations/2027_01_02_100000_create_getodoo_payments_tables.php');
    $sequences = require database_path('migrations/2027_01_02_120000_create_getodoo_sequences_tables.php');
    $sequences->down();
    $migration->down();
    expect(Schema::hasTable('get_odoo_payments'))->toBeFalse();
    $migration->up();
    $sequences->up();

    $payment = GetOdooPayment::query()->with('allocations')->sole();
    expect($payment->journal->code)->toBe('wompi')
        ->and($payment->reference)->toBe('old-1')
        ->and($payment->number)->toBe('WOM-00001')
        ->and($payment->unallocated())->toBe(0.0);
});

it('uses the saved template, never runs code in it, and escapes client text', function () {
    ($this->order)($this->luna, ['description' => '<b>{{ number }}</b>']);
    $values = GetOdooReceipt::all($this->luna->id)->first()->templateValues();

    expect(GetOdooReceiptTemplate::html('{{ item }}{{#if paid}}PAGADO{{/if}}<?php echo 1; ?>@php echo 2; @endphp', $values))
        ->toBe('&lt;b&gt;{{ number }}&lt;/b&gt;<?php echo 1; ?>@php echo 2; @endphp');

    Livewire::test(GetOdooReceiptEditor::class)
        ->assertSet('html', GetOdooReceiptTemplate::original())
        ->set('html', '<p>{{ secret }}</p>')->call('save')->assertHasErrors('html')
        ->set('html', '<p>{{#if paid}}x</p>')->call('save')->assertHasErrors('html')
        ->set('html', '<p>Mi recibo {{ number }}</p>')->call('save')->assertHasNoErrors()->assertDispatched('receipt-preview');

    expect(GetOdooReceiptTemplate::saved())->toContain('Mi recibo')
        ->and(GetOdooReceipt::all($this->luna->id)->first()->pdf())->toStartWith('%PDF-1.7');

    Livewire::test(GetOdooReceiptEditor::class)->call('restore')->assertSet('html', GetOdooReceiptTemplate::original());
    expect(GetOdooReceiptTemplate::saved())->toBeNull();
    $this->get(route('billing.receipt-template'))->assertOk();
});

it('numbers each kind of invoice and each journal with its own sequence', function () {
    $plan = ($this->order)($this->luna);
    $extra = ($this->order)($this->luna, ['purpose' => 'extra']);
    $second = ($this->order)($this->sol, ['purpose' => 'extra']);

    expect($plan->number)->toBe('P-00001')->and($extra->number)->toBe('E-00001')->and($second->number)->toBe('E-00002');

    foreach (['check' => 'CHE-00001', 'cash' => 'EFE-00001'] as $code => $number) {
        $order = ($this->order)($this->luna);
        Livewire::test(GetOdooInvoices::class)->call('openPaymentForm', 'plan-'.$order->id)
            ->set('payJournalId', (string) ($this->journal)($code)->id)->call('registerPayment')->assertHasNoErrors();
        expect(GetOdooPayment::query()->latest('id')->first()->number)->toBe($number);
    }

    Livewire::test(GetOdooPayments::class)->set('typeFilter', 'check')->assertViewHas('total', 1)->assertSee('CHE-00001');
});

it('lets the owner create a sequence, assign it and keep issued numbers', function () {
    $this->travelTo('2027-06-01 12:00:00');
    $old = ($this->order)($this->luna);

    Livewire::test(GetOdooSequences::class)
        ->call('create')->set('name', 'Facturas')->set('prefix', 'P-')->call('save')->assertHasErrors('prefix')
        ->set('prefix', 'FAC <b>')->call('save')->assertHasErrors('prefix')
        ->set('prefix', 'FAC-')->set('resetsYearly', true)->call('save')->assertHasErrors('prefix')
        ->set('prefix', 'FAC-{year}-')->set('padding', '4')->set('nextNumber', '100')->call('save')->assertHasNoErrors();

    $sequence = GetOdooSequence::query()->where('prefix', 'FAC-{year}-')->sole();
    $type = GetOdooDocumentType::query()->where('code', 'plan')->sole();
    Livewire::test(GetOdooSequences::class)->set('documentSequences.'.$type->id, (string) $sequence->id);

    expect(($this->order)($this->luna)->number)->toBe('FAC-2027-0100')
        ->and($old->fresh()->number)->toBe('P-00001');

    $this->travelTo('2028-01-02 12:00:00');
    expect(($this->order)($this->luna)->number)->toBe('FAC-2028-0001');
});

it('never repeats a number when the counter goes back', function () {
    ($this->order)($this->luna);
    ($this->order)($this->luna);
    GetOdooSequence::query()->where('prefix', 'P-')->update(['next_number' => 1]);

    expect(($this->order)($this->luna)->number)->toBe('P-00003');
});

it('gives a new journal its own sequence', function () {
    Livewire::test(GetOdooJournals::class)->set('journalName', 'Agrícola')->set('journalType', 'bank')->call('addJournal')->assertHasNoErrors()
        ->set('journalName', 'Agri dos')->set('journalType', 'check')->call('addJournal')->assertHasNoErrors();

    $prefixes = GetOdooJournal::query()->whereIn('name', ['Agrícola', 'Agri dos'])->get()
        ->map(fn (GetOdooJournal $journal) => GetOdooSequence::query()->find($journal->sequence_id)->prefix);
    expect($prefixes[0])->toBe('AGRI-')->and($prefixes->unique())->toHaveCount(2);
});

it('closes the invoice and payment pages to clients', function () {
    $order = ($this->order)($this->luna);
    $payment = GetOdooPayment::query()->create(['journal_id' => ($this->journal)('cash')->id, 'team_id' => $this->luna->id, 'amount' => 10, 'paid_at' => '2026-12-01', 'origin' => 'manual']);
    $this->get(route('billing.invoice', 'plan-'.$order->id))->assertOk()->assertSee('P-00001');
    $this->get(route('billing.payment', $payment->id))->assertOk()->assertSee('EFE-00001');
    $this->get(route('billing.invoice', 'plan-999'))->assertNotFound();

    $this->actingAs($this->ana);
    session(['currentTeam' => $this->luna]);
    Livewire::test(GetOdooInvoice::class, ['key' => 'plan-'.$order->id])->assertForbidden();
    Livewire::test(GetOdooPaymentPage::class, ['paymentId' => $payment->id])->assertForbidden();
});

it('keeps an invoice pending with a partial payment and renews only when it is complete', function () {
    $order = ($this->order)($this->luna);
    $page = Livewire::test(GetOdooInvoice::class, ['key' => 'plan-'.$order->id]);
    $page->call('openPaymentForm', 'plan-'.$order->id)->assertSet('payAmount', '50.00')->set('payAmount', '20,50')->call('registerPayment')->assertHasNoErrors();

    expect($order->fresh()->status)->toBe('awaiting_payment')
        ->and($order->fresh()->residual())->toBe(29.5)
        ->and($this->luna->fresh()->getodoo_plan_paid_until->toDateString())->toBe('2026-11-28');

    $page->call('openPaymentForm', 'plan-'.$order->id)->assertSet('payAmount', '29.50')->set('payAmount', '40')->call('registerPayment')->assertHasNoErrors();
    $last = GetOdooPayment::query()->latest('id')->first();
    expect($order->fresh()->status)->toBe('paid')
        ->and($last->unallocated())->toBe(10.5)
        ->and($this->luna->fresh()->getodoo_plan_paid_until->toDateString())->toBe('2026-12-28');

    // Separating the first part reopens the invoice and takes back the month the last part gave.
    $page->call('unapply', $order->fresh()->paymentAllocations()->orderBy('id')->value('id'));
    expect($order->fresh()->status)->toBe('awaiting_payment')
        ->and($order->fresh()->residual())->toBe(20.5)
        ->and($this->luna->fresh()->getodoo_plan_paid_until->toDateString())->toBe('2026-11-28')
        ->and(GetOdooPayment::creditsOf($this->luna->id))->toHaveCount(2);
});

it('uses one payment without invoice to cover two invoices of its client', function () {
    Livewire::test(GetOdooPayments::class)->call('openCreditForm')->set('payAmount', '110')->call('registerPayment')->assertHasErrors('payTeamId')
        ->set('payTeamId', (string) $this->luna->id)->call('registerPayment')->assertHasNoErrors();
    $payment = GetOdooPayment::query()->sole();
    expect($payment->unallocated())->toBe(110.0);

    $first = ($this->order)($this->luna);
    $second = ($this->order)($this->luna, ['purpose' => 'extra']);
    $other = ($this->order)($this->sol);

    Livewire::test(GetOdooPaymentPage::class, ['paymentId' => $payment->id])
        ->assertSee($first->number)->assertDontSee('Taller Sol')
        ->set('selected', ['plan-'.$first->id, 'plan-'.$second->id, 'plan-'.$other->id])
        ->call('applySelected')->assertDispatched('success');

    expect($first->fresh()->status)->toBe('paid')->and($second->fresh()->status)->toBe('paid')
        ->and($other->fresh()->status)->toBe('awaiting_payment')
        ->and($payment->fresh()->unallocated())->toBe(10.0)
        ->and($this->luna->fresh()->getodoo_plan_paid_until->toDateString())->toBe('2026-12-28');

    // The credit of one client never pays the invoice of another.
    Livewire::test(GetOdooInvoice::class, ['key' => 'plan-'.$other->id])->call('applyPayment', $payment->id)->assertDispatched('error');
    expect($other->fresh()->residual())->toBe(50.0);
});

it('keeps the surplus as credit when an invoice with a partial payment is paid online', function () {
    $order = ($this->order)($this->luna);
    Livewire::test(GetOdooInvoice::class, ['key' => 'plan-'.$order->id])->call('openPaymentForm', 'plan-'.$order->id)->set('payAmount', '20')->call('registerPayment');
    app(SettleGetOdooPlanPayment::class)->settle($order->fresh(), 'pay-9');
    app(SettleGetOdooPlanPayment::class)->settle($order->fresh(), 'pay-9');

    $online = GetOdooPayment::query()->where('origin', 'online')->sole();
    expect($order->fresh()->status)->toBe('paid')->and($online->unallocated())->toBe(20.0);

    $manual = $order->fresh()->paymentAllocations()->orderBy('id')->first();
    Livewire::test(GetOdooInvoice::class, ['key' => 'plan-'.$order->id])->call('unapply', $manual->id)->assertDispatched('error');
    expect($order->fresh()->status)->toBe('paid');
});

it('gives the credit back when the invoice cannot be settled', function () {
    $order = ($this->order)($this->luna);
    $payment = GetOdooPayment::query()->create(['journal_id' => ($this->journal)('cash')->id, 'team_id' => $this->luna->id, 'amount' => 50, 'paid_at' => '2026-12-01', 'origin' => 'manual']);
    $this->mock(SettleGetOdooPlanPayment::class)->shouldReceive('settleByHand')->andThrow(new RuntimeException('no'));

    Livewire::test(GetOdooInvoice::class, ['key' => 'plan-'.$order->id])->call('applyPayment', $payment->id)->assertDispatched('warning');
    expect($payment->fresh()->unallocated())->toBe(50.0)->and($order->fresh()->status)->toBe('awaiting_payment');
});

it('draws the hover ring without touching the layer that blurs the glass', function () {
    expect(file_get_contents(resource_path('css/theme-accent.css')))->not->toContain(':hover::before');
});

it('shows clients only whether the invoice is paid and with what method', function () {
    ($this->journal)('transfer')->update(['name' => 'Cuenta 4455 Banco Uno']);
    $order = ($this->order)($this->luna);
    ($this->order)($this->luna, ['purpose' => 'extra']);
    Livewire::test(GetOdooInvoice::class, ['key' => 'plan-'.$order->id])->call('openPaymentForm', 'plan-'.$order->id)
        ->set('payReference', 'REF-SECRETA')->set('payNote', 'Nota interna')->call('registerPayment')->assertHasNoErrors();

    $this->actingAs($this->ana);
    session(['currentTeam' => $this->luna]);
    Livewire::test(Billing::class)
        ->assertSee(__('Paid'))->assertSee(__('Paid with :method', ['method' => __('Wire transfer')]))->assertSee(__('Pending payment'))
        ->assertDontSee('TRA-00001')->assertDontSee('REF-SECRETA')->assertDontSee('Nota interna')->assertDontSee('4455');

    foreach (['billing.index', 'billing.receipt-template'] as $route) {
        expect($this->get(route($route))->status())->not->toBe(200);
    }
});

it('keeps billing out of the instance settings and sends old links to the new place', function () {
    $this->get(route('billing.index', ['tab' => 'sequences']))->assertOk()->assertSee(route('billing.receipt-template'));
    $this->get(route('settings.getodoo-plans'))->assertOk()->assertDontSee(route('billing.receipt-template'));
    $this->get('/settings/getodoo-purchases')->assertRedirect('/billing');
    $this->get('/settings/getodoo-clients/'.$this->luna->id)->assertRedirect('/billing/clients/'.$this->luna->id);
});
