<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One GitHub link per catalog service (WordPress, n8n…). Odoo keeps odoo_environment_branches.
        Schema::create('service_git_syncs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('github_app_id')->nullable()->constrained()->nullOnDelete();
            $table->string('repository');
            $table->unsignedBigInteger('repository_id')->nullable()->index();
            $table->string('git_branch');
            $table->string('status')->default('idle');
            $table->string('last_commit_sha', 64)->nullable();
            $table->text('last_commit_message')->nullable();
            $table->string('last_commit_author')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::table('odoo_environment_branches', function (Blueprint $table) {
            $table->string('last_commit_sha', 64)->nullable();
            $table->text('last_commit_message')->nullable();
            $table->string('last_commit_author')->nullable();
            $table->timestamp('last_synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('odoo_environment_branches', function (Blueprint $table) {
            $table->dropColumn(['last_commit_sha', 'last_commit_message', 'last_commit_author', 'last_synced_at']);
        });

        Schema::dropIfExists('service_git_syncs');
    }
};
