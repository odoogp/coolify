<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Numbering of invoices and payments: one sequence per kind of invoice and per journal, and the owner can change it.
 */
return new class extends Migration
{
    private const DOCUMENTS = ['get_odoo_plan_orders', 'get_odoo_server_orders', 'get_odoo_payments'];

    public function up(): void
    {
        Schema::create('get_odoo_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('prefix', 30)->unique();
            $table->unsignedTinyInteger('padding')->default(5);
            $table->unsignedBigInteger('next_number')->default(1);
            $table->boolean('resets_yearly')->default(false);
            $table->unsignedSmallInteger('last_year')->nullable();
            $table->timestamps();
        });

        Schema::create('get_odoo_document_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->foreignId('sequence_id')->constrained('get_odoo_sequences')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::table('get_odoo_journals', function (Blueprint $table) {
            $table->unsignedBigInteger('sequence_id')->nullable();
        });

        foreach (self::DOCUMENTS as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('number', 60)->nullable()->unique();
            });
        }

        $this->numberInvoices();
        $this->numberPayments();
    }

    public function down(): void
    {
        foreach (self::DOCUMENTS as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropUnique(['number']);
                $table->dropColumn('number');
            });
        }
        Schema::table('get_odoo_journals', function (Blueprint $table) {
            $table->dropColumn('sequence_id');
        });
        Schema::dropIfExists('get_odoo_document_types');
        Schema::dropIfExists('get_odoo_sequences');
    }

    /** Receipts already sent keep the number they were printed with. */
    private function numberInvoices(): void
    {
        foreach ([['get_odoo_plan_orders', 'P-'], ['get_odoo_server_orders', 'S-']] as [$table, $prefix]) {
            DB::table($table)->select('id')->orderBy('id')->chunkById(500, function ($orders) use ($table, $prefix): void {
                foreach ($orders as $order) {
                    DB::table($table)->where('id', $order->id)->update(['number' => $prefix.str_pad((string) $order->id, 5, '0', STR_PAD_LEFT)]);
                }
            });
        }

        $this->documentType('plan', $this->sequence('Planes', 'P-', (int) DB::table('get_odoo_plan_orders')->max('id') + 1));
        $this->documentType('server', $this->sequence('Servidores', 'S-', (int) DB::table('get_odoo_server_orders')->max('id') + 1));
        $this->documentType('extra', $this->sequence('Cobros extra', 'E-'));
    }

    private function numberPayments(): void
    {
        DB::table('get_odoo_journals')->where('code', 'transfer')->update(['type' => 'transfer']);
        foreach ([['bank', 'Banco', 'bank'], ['check', 'Cheque', 'check']] as [$code, $name, $type]) {
            DB::table('get_odoo_journals')->insertOrIgnore([
                'uuid' => (string) new_public_id(), 'code' => $code, 'name' => $name, 'type' => $type,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $prefixes = ['wompi' => 'WOM-', 'n1co' => 'N1CO-', 'transfer' => 'TRA-', 'cash' => 'EFE-', 'manual' => 'MAN-', 'bank' => 'BAN-', 'check' => 'CHE-'];
        foreach (DB::table('get_odoo_journals')->orderBy('id')->get() as $journal) {
            $prefix = $prefixes[$journal->code] ?? 'D'.$journal->id.'-';
            $next = 1;
            foreach (DB::table('get_odoo_payments')->where('journal_id', $journal->id)->orderBy('paid_at')->orderBy('id')->pluck('id') as $id) {
                DB::table('get_odoo_payments')->where('id', $id)->update(['number' => $prefix.str_pad((string) $next++, 5, '0', STR_PAD_LEFT)]);
            }
            DB::table('get_odoo_journals')->where('id', $journal->id)->update(['sequence_id' => $this->sequence($journal->name, $prefix, $next)]);
        }
    }

    private function sequence(string $name, string $prefix, int $next = 1): int
    {
        return DB::table('get_odoo_sequences')->insertGetId([
            'name' => $name, 'prefix' => $prefix, 'padding' => 5, 'next_number' => $next,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function documentType(string $code, int $sequenceId): void
    {
        DB::table('get_odoo_document_types')->insert(['code' => $code, 'sequence_id' => $sequenceId, 'created_at' => now(), 'updated_at' => now()]);
    }
};
