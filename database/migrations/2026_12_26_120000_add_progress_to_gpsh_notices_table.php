<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('gpsh_notices', 'progress')) {
            return;
        }

        Schema::table('gpsh_notices', function (Blueprint $table) {
            // What the notice is waiting for; null once there is nothing left to confirm.
            $table->string('progress')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('gpsh_notices', function (Blueprint $table) {
            $table->dropColumn('progress');
        });
    }
};
