<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the last deploy applied (domains, images, storages, env keys with hashed values),
     * so "Changes pending" can say what changed instead of only that something did.
     */
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->json('config_snapshot')->nullable()->after('config_hash');
        });
    }

    public function down(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->dropColumn('config_snapshot');
        });
    }
};
