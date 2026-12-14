<?php

use App\Jobs\AssociateOdooGithubRepositoryJob;
use App\Models\InstanceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
});

it('keeps a failed association visible for days and logs why, instead of losing it after 30 minutes', function () {
    Log::spy();

    (new AssociateOdooGithubRepositoryJob(
        serviceId: 999999,
        cacheKey: 'associate-odoo-missing',
        userId: 0,
        githubAppId: 999999,
        existingFullName: 'odoogp/demogp',
        existingRepositoryId: 1,
        existingBranch: 'main',
    ))->handle();

    $this->travel(3)->hours();

    expect(Cache::get('associate-odoo-missing')['error'] ?? null)->toBe('The GitHub repository could not be associated.');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Odoo GitHub association failed'
        && $context['repository'] === 'odoogp/demogp'
        && $context['branch'] === 'main');
});
