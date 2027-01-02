<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('get_odoo_payment_allocations', function (Blueprint $table) {
            // Who applied the payment to the invoice. Empty when the system did it.
            $table->unsignedBigInteger('user_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('get_odoo_payment_allocations', function (Blueprint $table) {
            $table->dropColumn('user_id');
        });
    }
};
