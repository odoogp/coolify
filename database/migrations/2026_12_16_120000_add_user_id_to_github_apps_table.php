<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each GitHub App row belongs to the team member who connected it, so two
     * owners of the same team never end up sharing (or overwriting) one account.
     */
    public function up(): void
    {
        Schema::table('github_apps', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('team_id')->constrained('users')->nullOnDelete();
        });

        // Backfill: an app remembered by exactly one member of its team is that member's.
        $claims = DB::table('team_user')
            ->join('github_apps', function ($join) {
                $join->on('github_apps.id', '=', 'team_user.github_app_id')
                    ->on('github_apps.team_id', '=', 'team_user.team_id');
            })
            ->whereNotNull('team_user.github_app_id')
            ->select('team_user.github_app_id', 'team_user.user_id')
            ->get()
            ->groupBy('github_app_id');

        foreach ($claims as $githubAppId => $rows) {
            $userIds = $rows->pluck('user_id')->unique();
            if ($userIds->count() === 1) {
                DB::table('github_apps')->where('id', $githubAppId)->update(['user_id' => $userIds->first()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('github_apps', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
