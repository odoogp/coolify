<?php

namespace App\Support\GitSync;

use App\Models\Service;

/**
 * What one kind of catalog service takes from its repository and how it applies it.
 * Cloning, commit tracking, GitHub statuses and notifications are shared (see SyncServiceGitJob).
 */
interface GitSyncAdapter
{
    public function key(): string;

    public function label(): string;

    /**
     * Plain-language description of what belongs in the repository.
     */
    public function repositoryLayout(): string;

    /**
     * Server commands that copy the checked-out repository (in $checkoutVolume) into the running service.
     *
     * @return list<string>
     */
    public function applyCommands(Service $service, string $checkoutVolume): array;

    /**
     * Names of the service applications to restart after applying (empty when the change is live).
     *
     * @return list<string>
     */
    public function applicationsToRestart(Service $service): array;
}
