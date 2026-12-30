<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            if (! Schema::hasColumn('teams', 'plan_checkin_at')) {
                $table->timestamp('plan_checkin_at')->nullable();
            }
            if (! Schema::hasColumn('teams', 'plan_prompt_closed')) {
                $table->string('plan_prompt_closed')->nullable();
            }
            if (! Schema::hasColumn('teams', 'plan_notice_sent')) {
                $table->string('plan_notice_sent')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->dropColumn(['plan_checkin_at', 'plan_prompt_closed', 'plan_notice_sent']);
        });
    }
};
