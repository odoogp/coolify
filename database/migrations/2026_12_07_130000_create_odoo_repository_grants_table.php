<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Push access GetCloud gave a team member on an Odoo repository, so it can be taken back
     * when they leave the team or lose the right to deploy code.
     */
    public function up(): void
    {
        Schema::create('odoo_repository_grants', function (Blueprint $table) {
            $table->id();
            // No foreign keys: the grant must outlive a deleted user or team until GitHub is cleaned.
            $table->unsignedBigInteger('team_id')->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('github_app_id')->nullable();
            $table->string('repository');
            $table->string('github_login');
            $table->timestamps();

            $table->unique(['team_id', 'user_id', 'repository']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odoo_repository_grants');
    }
};
