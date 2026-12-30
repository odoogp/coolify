<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('get_odoo_plans', 'max_servers')) {
            return;
        }

        Schema::table('get_odoo_plans', function (Blueprint $table) {
            $table->unsignedInteger('max_servers')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('get_odoo_plans', 'max_servers')) {
            return;
        }

        Schema::table('get_odoo_plans', function (Blueprint $table) {
            $table->dropColumn('max_servers');
        });
    }
};
