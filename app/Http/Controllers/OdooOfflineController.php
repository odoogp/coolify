<?php

namespace App\Http\Controllers;

use App\Support\OdooJupyter;
use Illuminate\Http\Response;

/**
 * Served through Traefik on an Odoo domain while that instance is not running.
 */
class OdooOfflineController extends Controller
{
    public function __invoke(): Response
    {
        $markup = OdooJupyter::waitingPageMarkup(
            message: 'Esta instancia no está corriendo en este momento.',
            sub: 'Si se está actualizando, volverá sola en unos segundos. Si la detuviste, iníciala desde GetCloud.',
        );

        return response($markup, 503)
            ->header('Content-Type', 'text/html; charset=utf-8')
            ->header('Retry-After', '15')
            ->header('Cache-Control', 'no-store');
    }
}
