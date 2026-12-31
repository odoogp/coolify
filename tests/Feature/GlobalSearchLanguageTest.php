<?php

use App\Livewire\GlobalSearch;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array', 'session.driver' => 'array']);
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    $team = Team::factory()->create();
    $owner = User::factory()->create();
    $team->members()->attach($owner->id, ['role' => 'owner']);
    $this->actingAs($owner);
    session(['currentTeam' => $team]);
});

it('lists what can be created in the language of the person', function () {
    app()->setLocale('es');

    $items = collect(Livewire::test(GlobalSearch::class)->call('openSearchModal')->get('creatableItems'));
    $project = $items->firstWhere('type', 'project');

    expect($project)
        ->name->toBe('Proyecto')
        ->category_label->toBe('Acciones rápidas')
        ->category->toBe('Quick Actions')
        ->search_text->toContain('project')
        ->and($items->firstWhere('type', 'one-click-service-odoo')['description'] ?? null)
        ->not->toContain('open-source');
});

it('does not leave one language in the list the team shares', function () {
    app()->setLocale('es');
    $spanish = collect(Livewire::test(GlobalSearch::class)->call('openSearchModal')->get('allSearchableItems'));

    app()->setLocale('en');
    $english = collect(Livewire::test(GlobalSearch::class)->call('openSearchModal')->get('allSearchableItems'));

    expect($spanish->firstWhere('link', route('server.index'))['name'])->toBe('Servidores')
        ->and($english->firstWhere('link', route('server.index'))['name'])->toBe('Servers');
});

it('has a Spanish text for every creatable item and app of the catalog', function () {
    $texts = json_decode(file_get_contents(lang_path('es.json')), true);
    preg_match_all("/'(?:name|description|category)' => '([^']+)'/", file_get_contents(app_path('Livewire/GlobalSearch.php')), $found);
    $slogans = collect(json_decode(file_get_contents(base_path('templates/service-templates-latest.json')), true))->pluck('slogan')->filter();

    expect(collect($found[1])->merge($slogans)->unique()->reject(fn (string $text) => isset($texts[$text]))->values()->all())->toBe([]);
});
