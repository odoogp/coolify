<?php

use App\Models\InstanceSettings;
use App\Support\OdooGit;
use App\Support\OdooJupyter;
use App\Support\OdooShell;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

/**
 * Corre la consola real con un `odoo` y un `pip` de mentira.
 *
 * @param  list<string>  $lines
 */
function runOdooShell(array $lines): string
{
    requirePython();
    $folder = sys_get_temp_dir().'/odoo-shell-'.bin2hex(random_bytes(6));
    mkdir($folder.'/modules/pip', recursive: true);
    file_put_contents($folder.'/odoo', "#!/usr/bin/env python3\nimport code, sys\nprint('ARGS', sys.argv[1:])\ncode.InteractiveConsole().interact()\n");
    chmod($folder.'/odoo', 0755);
    file_put_contents($folder.'/modules/pip/__init__.py', '');
    file_put_contents($folder.'/modules/pip/__main__.py', "import sys\nprint('PIP', sys.argv[1:], flush=True)\nsys.exit(1 if 'roto' in sys.argv else 0)\n");

    $process = new Process(['sh', '-c', OdooShell::script()], env: [
        'PATH' => $folder.':'.getenv('PATH'),
        'PYTHONPATH' => $folder.'/modules',
        'ODOO_DATABASE' => 'contagp',
        'USER' => 'odoo',
        'PASSWORD' => 'x',
    ], input: implode("\n", $lines)."\n");
    $process->run();

    return $process->getOutput().$process->getErrorOutput();
}

function requirePython(): void
{
    if ((new Process(['python3', '--version']))->run() !== 0) {
        test()->markTestSkipped('python3 no está instalado.');
    }
}

it('opens the odoo shell on the environment database', function () {
    expect(runOdooShell([]))->toContain("ARGS ['shell', '--no-http'")->toContain("'-d', 'contagp'");
});

it('hands pip lines to pip and keeps the rest as python', function () {
    $output = runOdooShell(['pip install "xmltodict>=0.13" qrcode', 'pip = 41', 'print(pip + 1)']);

    expect($output)->toContain("PIP ['install', 'xmltodict>=0.13', 'qrcode']")
        ->toContain(__('Done. Restart Odoo so the app uses the change.'))
        ->toContain('42')
        ->not->toContain('SyntaxError');
});

it('says when pip fails', function () {
    expect(runOdooShell(['pip install roto']))
        ->toContain(__('pip could not finish. The reason is above.'))
        ->not->toContain(__('Done. Restart Odoo so the app uses the change.'));
});

it('does not run what follows a library name as a command', function () {
    expect(runOdooShell(['pip install qrcode; echo hackeado']))->toContain("PIP ['install', 'qrcode;', 'echo', 'hackeado']");
});

it('opens the odoo shell and the other containers keep theirs', function () {
    $shell = OdooGit::terminalShell('odoo-abc123');

    expect($shell)->toContain('base64 -d)" shell --no-http')
        ->and($shell)->toContain('--no-http')
        ->and($shell)->toContain('--db_host="${HOST:-postgresql}"')
        ->and($shell)->toContain('--addons-path="$addons"')
        ->and($shell)->not->toContain('exec bash')
        ->and(file_get_contents(base_path().'/app/Livewire/Project/Shared/Terminal.php'))->toContain('--rcfile /tmp/gpsh-shell.sh')
        ->and(OdooGit::loginOpenCommand('odoo.example.test'))->toContain('/web/login')
        ->and(file_get_contents(base_path().'/app/Jobs/CloneOdooStagingJob.php'))->toContain('loginAnswers')
        ->and(OdooGit::terminalShell('jupyter-abc123'))->toBeNull()
        ->and(OdooGit::terminalShell('postgresql-abc123'))->toBeNull()
        ->and(file_get_contents(base_path().'/app/Support/OdooJupyter.php'))->toContain('8079')
        ->and(file_get_contents(base_path().'/app/Support/OdooJupyter.php'))->toContain('terminado_settings');

    expect(OdooGit::loginOpenCommand('odoo.example.test'))->not->toContain('letsencrypt')
        ->and(OdooGit::loginOpenCommand('odoo.example.test'))->toContain('se actualiza sola')
        ->and(file_get_contents(base_path().'/app/Support/OdooJupyter.php'))->toContain('--http-port=8071')
        ->and(file_get_contents(base_path().'/app/Support/OdooJupyter.php'))->toContain('HTTPConnection("127.0.0.1", 8071, timeout=60)')
        ->and(file_get_contents(base_path().'/app/Support/OdooJupyter.php'))->toContain('== "websocket"');
});

it('tells the odoo container where the libraries are', function (array $environment) {
    InstanceSettings::query()->forceCreate(['id' => 0]);
    seedOdooComposeVersions();
    $services = OdooJupyter::alignParsedServices(['odoo' => ['image' => 'odoo:18.0', 'environment' => $environment]], 'contagp');

    expect(collect($services['odoo']['environment'])->map(fn ($value, $key) => is_int($key) ? $value : $key.'='.$value))
        ->toContain('PYTHONUSERBASE=/var/lib/odoo/.local');
})->with(['lista' => [['HOST=postgresql']], 'mapa' => [['HOST' => 'postgresql']]]);
