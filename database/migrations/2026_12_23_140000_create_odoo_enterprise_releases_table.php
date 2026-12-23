<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each row is one immutable commit of the private Odoo Enterprise repository.
     * An environment without a release runs Odoo Community.
     */
    public function up(): void
    {
        Schema::create('odoo_enterprise_releases', function (Blueprint $table) {
            $table->id();
            $table->string('repository');
            $table->string('version', 10);
            $table->string('commit_sha', 40);
            $table->string('commit_message')->nullable();
            $table->timestamp('committed_at')->nullable();
            $table->timestamps();

            $table->unique(['repository', 'version', 'commit_sha']);
        });

        Schema::table('instance_settings', function (Blueprint $table) {
            $table->string('odoo_enterprise_repository')->nullable();
        });

        Schema::table('odoo_environment_branches', function (Blueprint $table) {
            $table->foreignId('odoo_enterprise_release_id')
                ->nullable()
                ->constrained('odoo_enterprise_releases')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('odoo_environment_branches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('odoo_enterprise_release_id');
        });

        Schema::table('instance_settings', function (Blueprint $table) {
            $table->dropColumn('odoo_enterprise_repository');
        });

        Schema::dropIfExists('odoo_enterprise_releases');
    }
};
