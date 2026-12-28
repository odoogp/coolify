<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('odoo_environment_branches', function (Blueprint $table) {
            // Null: the environment uses the GitHub account of its project.
            $table->foreignId('github_app_id')->nullable()->constrained('github_apps')->nullOnDelete();
        });

        // Environments with their own repository keep the account they use today,
        // so a later change on the project cannot take it away from them.
        DB::table('odoo_environment_branches')
            ->join('environments', 'environments.id', '=', 'odoo_environment_branches.environment_id')
            ->join('odoo_profiles', 'odoo_profiles.project_id', '=', 'environments.project_id')
            ->whereNotNull('odoo_environment_branches.git_repository')
            ->where('odoo_environment_branches.git_repository', '!=', '')
            ->whereNotNull('odoo_profiles.github_app_id')
            ->select('odoo_environment_branches.id', 'odoo_profiles.github_app_id')
            ->get()
            ->each(fn (object $row) => DB::table('odoo_environment_branches')
                ->where('id', $row->id)
                ->update(['github_app_id' => $row->github_app_id]));
    }

    public function down(): void
    {
        Schema::table('odoo_environment_branches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('github_app_id');
        });
    }
};
