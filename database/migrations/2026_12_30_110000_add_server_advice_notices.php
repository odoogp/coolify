<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gpsh_notice_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('gpsh_notice_settings', 'advice')) {
                $table->boolean('advice')->default(true);
            }
            if (! Schema::hasColumn('gpsh_notice_settings', 'advice_every_days')) {
                $table->unsignedSmallInteger('advice_every_days')->default(14);
            }
        });

        Schema::table('teams', function (Blueprint $table) {
            if (! Schema::hasColumn('teams', 'server_advice_at')) {
                $table->timestamp('server_advice_at')->nullable();
            }
            if (! Schema::hasColumn('teams', 'server_advice_count')) {
                $table->unsignedInteger('server_advice_count')->default(0);
            }
        });
    }

    public function down(): void
    {
        Schema::table('gpsh_notice_settings', function (Blueprint $table) {
            $table->dropColumn(['advice', 'advice_every_days']);
        });

        Schema::table('teams', function (Blueprint $table) {
            $table->dropColumn(['server_advice_at', 'server_advice_count']);
        });
    }
};
