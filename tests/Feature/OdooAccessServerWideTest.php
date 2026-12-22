<?php

use App\Models\InstanceSettings;
use App\Support\OdooJupyter;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
});

it('loads the access module server-wide so it answers even when the database cannot load', function () {
    $command = OdooJupyter::launchCommand('mi_empresa_production', 'https://odoo.test', 'token', 'secret');

    expect($command)->toContain('Path("/tmp/gpsh-server-wide").write_text(",".join(modules))')
        ->and($command)->toContain('modules.append("gpsh_autoconnect")')
        ->and($command)->toContain('load+=(--load="$$server_wide")');
});

it('shows an error page with the technical detail when the database cannot be opened on connect', function () {
    $command = OdooJupyter::launchCommand('mi_empresa_production', 'https://odoo.test', 'token', 'secret');

    expect($command)->toContain('Ha ocurrido un error')
        ->and($command)->toContain('Ver detalle t\u00e9cnico')
        ->and($command)->toContain('return self._failed()')
        ->and($command)->toContain('traceback.format_exc()');
});
