<?php

namespace App\Support;

/**
 * La terminal de Odoo: `odoo shell` que además entiende `pip install …`.
 *
 * Las librerías van a LIBRARIES, dentro del volumen de datos, y siguen ahí al recrear el contenedor.
 */
class OdooShell
{
    /**
     * PYTHONUSERBASE del contenedor de Odoo. Hace falta declararlo: el contenedor arranca como root y baja
     * a odoo con setpriv, que deja HOME en /root, y Python buscaría las librerías ahí.
     */
    public const LIBRARIES = '/var/lib/odoo/.local';

    public static function script(): string
    {
        $messages = json_encode([
            'hint' => __('To add a Python library type: pip install name'),
            'restart' => __('Done. Restart Odoo so the app uses the change.'),
            'failed' => __('pip could not finish. The reason is above.'),
        ]);
        $python = str_replace('__MESSAGES__', base64_encode((string) $messages), self::PYTHON);

        // 8069 is the waiting proxy, so a plain `odoo shell` dies with "Address already in use".
        // Without the db flags it also dials 127.0.0.1:5432. --no-http skips that bind.
        return str_replace(['__PYTHON__', '__LIBRARIES__'], [base64_encode($python), self::LIBRARIES], <<<'BASH'
addons=$(cat /tmp/gpsh-addons-path 2>/dev/null || printf '%s' '/mnt/extra-addons,/usr/lib/python3/dist-packages/odoo/addons')
export PYTHONUSERBASE=__LIBRARIES__ PIP_BREAK_SYSTEM_PACKAGES=1 PIP_NO_CACHE_DIR=1 PIP_DISABLE_PIP_VERSION_CHECK=1
exec python3 -c "$(printf %s '__PYTHON__' | base64 -d)" shell --no-http --max-cron-threads=0 --no-database-list \
  --db_host="${HOST:-postgresql}" --db_port="${PORT:-5432}" --db_user="$USER" --db_password="$PASSWORD" \
  -d "$ODOO_DATABASE" --addons-path="$addons"
BASH);
    }

    /** Arranca el mismo ejecutable `odoo` con una consola que manda las líneas de pip a pip. */
    private const PYTHON = <<<'PY'
import base64, code, importlib, json, os, re, runpy, shlex, shutil, site, subprocess, sys

messages = json.loads(base64.b64decode("__MESSAGES__"))
pip_line = re.compile(r"\s*[!%]?\s*(?:python3?\s+-m\s+)?pip3?\s+(.+)", re.S)
original_push = code.InteractiveConsole.push
original_interact = code.InteractiveConsole.interact


def run_pip(arguments):
    try:
        arguments = shlex.split(arguments)
    except ValueError as error:
        print(error)
        return
    finished = subprocess.run([sys.executable, "-m", "pip", *arguments]).returncode == 0
    if not arguments or arguments[0] not in ("install", "uninstall"):
        return
    if not finished:
        print(messages["failed"])
        return
    folder = site.getusersitepackages()
    if os.path.isdir(folder) and folder not in sys.path:
        site.addsitedir(folder)
    importlib.invalidate_caches()
    print(messages["restart"])


def push(console, line, *args, **kwargs):
    match = None if console.buffer else pip_line.fullmatch(line)
    # `pip = 1` sigue siendo Python.
    if match is None or match.group(1).startswith(("=", ".", "(", "[", ",", ":")):
        return original_push(console, line, *args, **kwargs)
    run_pip(match.group(1))
    return False


def interact(console, *args, **kwargs):
    print(messages["hint"])
    return original_interact(console, *args, **kwargs)


code.InteractiveConsole.push = push
code.InteractiveConsole.interact = interact
program = shutil.which("odoo") or "/usr/bin/odoo"
sys.argv[0] = program
sys.path[0] = os.path.dirname(program)
runpy.run_path(program, run_name="__main__")
PY;
}
