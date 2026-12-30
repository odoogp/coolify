<?php

namespace App\Http\Controllers;

use App\Models\Service;
use App\Support\ServiceOpenGate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Opens a service's public site once its certificate is valid, and shows a waiting page until then.
 */
class ServiceOpenController extends Controller
{
    public function show(Request $request, string $project_uuid, string $environment_uuid, string $service_uuid): RedirectResponse|Response
    {
        $service = $this->service($project_uuid, $environment_uuid, $service_uuid);
        $url = $this->target($request, $service);

        if (! ServiceOpenGate::mustWait($service, $url)) {
            return redirect()->away($url);
        }

        return response(ServiceOpenGate::waitingPage($service, $url))->header('Cache-Control', 'no-store');
    }

    /**
     * The waiting page keeps waiting while the answer contains its own marker.
     */
    public function status(Request $request, string $project_uuid, string $environment_uuid, string $service_uuid): Response
    {
        $service = $this->service($project_uuid, $environment_uuid, $service_uuid);
        $url = $this->target($request, $service);

        return response(ServiceOpenGate::mustWait($service, $url) ? 'data-gpsh-waiting' : 'ready')
            ->header('Content-Type', 'text/plain')
            ->header('Cache-Control', 'no-store');
    }

    private function target(Request $request, Service $service): string
    {
        $to = $request->query('to');
        $url = ServiceOpenGate::target($service, is_string($to) ? $to : null);
        abort_if($url === null, 404);

        return $url;
    }

    private function service(string $project_uuid, string $environment_uuid, string $service_uuid): Service
    {
        $service = Service::query()->where('uuid', $service_uuid)->firstOrFail();
        abort_unless(
            $service->environment?->uuid === $environment_uuid
            && $service->environment->project?->uuid === $project_uuid,
            404,
        );
        $this->authorize('view', $service);

        return $service;
    }
}
