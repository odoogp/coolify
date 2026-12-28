<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ambientes que puede ver el miembro. NULL es todos; una lista vacía es ninguno, así que borrar
     * el único ambiente permitido no le abre los demás.
     */
    public function up(): void
    {
        if (Schema::hasColumn('team_user', 'environment_ids')) {
            return;
        }

        Schema::table('team_user', function (Blueprint $table) {
            $table->json('environment_ids')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('team_user', 'environment_ids')) {
            return;
        }

        Schema::table('team_user', function (Blueprint $table) {
            $table->dropColumn('environment_ids');
        });
    }
};
