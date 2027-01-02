<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Journals, payments and the link between payments and invoices (plan and server orders),
 * plus the contact details of each client.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('get_odoo_journals', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->string('code', 40)->unique();
            $table->string('name');
            $table->string('type', 16); // gateway | bank | cash | other
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('get_odoo_payments', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('journal_id')->constrained('get_odoo_journals')->restrictOnDelete();
            // The money stays on record when the client leaves.
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->string('client_name')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('amount', 10, 2);
            $table->date('paid_at')->index();
            $table->string('origin', 16); // online | manual
            $table->string('status', 16)->default('posted'); // posted | cancelled
            $table->string('reference')->nullable();
            $table->string('note', 500)->nullable();
            // One online charge is announced several times (webhook, return page); it is recorded once.
            $table->string('external_key')->nullable()->unique();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('get_odoo_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('get_odoo_payments')->cascadeOnDelete();
            $table->string('invoice_type');
            $table->unsignedBigInteger('invoice_id');
            $table->decimal('amount', 10, 2);
            // Paid-until date before and after a payment entered by hand, to be able to undo it.
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->timestamps();

            $table->index(['invoice_type', 'invoice_id']);
            $table->unique(['payment_id', 'invoice_type', 'invoice_id'], 'get_odoo_allocation_unique');
        });

        Schema::create('get_odoo_client_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('legal_name')->nullable();
            $table->string('tax_id', 60)->nullable();
            $table->string('contact_name')->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email')->nullable();
            $table->string('address', 500)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('country', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        $this->seedJournals();
        $this->recordPastPayments('get_odoo_plan_orders', 'App\\Models\\GetOdooPlanOrder', 'plan');
        $this->recordPastPayments('get_odoo_server_orders', 'App\\Models\\GetOdooServerOrder', 'server');
    }

    public function down(): void
    {
        Schema::dropIfExists('get_odoo_client_profiles');
        Schema::dropIfExists('get_odoo_payment_allocations');
        Schema::dropIfExists('get_odoo_payments');
        Schema::dropIfExists('get_odoo_journals');
    }

    private function seedJournals(): void
    {
        foreach ([
            ['wompi', 'Wompi', 'gateway'],
            ['n1co', 'n1co', 'gateway'],
            ['transfer', 'Transferencia', 'bank'],
            ['cash', 'Efectivo', 'cash'],
            ['manual', 'Manual', 'other'],
        ] as [$code, $name, $type]) {
            DB::table('get_odoo_journals')->insert([
                'uuid' => (string) new_public_id(),
                'code' => $code,
                'name' => $name,
                'type' => $type,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Invoices paid before this table existed. Their last change is the closest date to the payment.
     */
    private function recordPastPayments(string $table, string $type, string $kind): void
    {
        $journals = DB::table('get_odoo_journals')->pluck('id', 'code');
        $teams = DB::table('teams')->pluck('name', 'id');

        DB::table($table)
            ->whereIn('status', ['paid', 'provisioned'])
            ->where('amount', '>', 0)
            ->chunkById(200, function ($orders) use ($journals, $teams, $type, $kind): void {
                foreach ($orders as $order) {
                    $code = $order->payment_gateway ?: ($order->wompi_transaction_id ? 'wompi' : 'manual');
                    $paymentId = DB::table('get_odoo_payments')->insertGetId([
                        'uuid' => (string) new_public_id(),
                        'journal_id' => $journals[$code] ?? $journals['manual'],
                        'team_id' => $order->team_id,
                        'client_name' => $teams[$order->team_id] ?? null,
                        'amount' => $order->amount,
                        'paid_at' => substr((string) ($order->updated_at ?? $order->created_at ?? now()), 0, 10),
                        'origin' => 'online',
                        'status' => 'posted',
                        'reference' => $order->wompi_transaction_id,
                        'external_key' => $kind.':'.$order->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    DB::table('get_odoo_payment_allocations')->insert([
                        'payment_id' => $paymentId,
                        'invoice_type' => $type,
                        'invoice_id' => $order->id,
                        'amount' => $order->amount,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
    }
};
