<?php

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\Service;
use App\Support\OdooMonitor;
use App\Support\RemoteCommandRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The Resources page of a service, at GetCloud's own address. The browser only talks to
 * GetCloud; GetCloud reads the private monitor container over SSH.
 */
class ServiceResourcesController extends Controller
{
    public function show(string $project_uuid, string $environment_uuid, string $service_uuid): Response
    {
        $service = $this->service($project_uuid, $environment_uuid, $service_uuid);
        abort_if(OdooMonitor::urlFor($service) === null, 404);

        $parameters = [
            'project_uuid' => $project_uuid,
            'environment_uuid' => $environment_uuid,
            'service_uuid' => $service_uuid,
        ];
        $title = trim($service->environment->project->name.' · '.$service->environment->name, ' ·');

        $page = OdooMonitor::page(
            $title,
            route('project.service.resources.data', $parameters),
            route('project.service.configuration', $parameters),
        );
        abort_if($page === null, 503, __('Resources are not available in this GetCloud version yet.'));

        return response($page)->header('Cache-Control', 'no-store')
            ->header('X-Frame-Options', 'SAMEORIGIN')
            ->header('Referrer-Policy', 'same-origin');
    }

    public function data(Request $request, string $project_uuid, string $environment_uuid, string $service_uuid): JsonResponse
    {
        $service = $this->service($project_uuid, $environment_uuid, $service_uuid);
        $range = (string) $request->query('range', '24h');
        $command = OdooMonitor::reportCommand($service, $range);
        $server = $service->server;
        if ($command === null || ! $server instanceof Server) {
            return response()->json(['error' => 'unavailable'], 404);
        }

        try {
            // Several open tabs share one SSH round trip per range every 10 seconds.
            $report = Cache::remember('service-resources:'.$service->id.':'.$range, 10, function () use ($command, $server): array {
                $output = trim(app(RemoteCommandRunner::class)->run([$command], $server));
                $decoded = json_decode($output, true);
                if (! is_array($decoded) || ! isset($decoded['containers'], $decoded['times'])) {
                    throw new \RuntimeException('The monitor did not answer.');
                }

                return $decoded;
            });
        } catch (Throwable) {
            return response()->json(['error' => 'starting'], 503)->header('Retry-After', '15');
        }

        return response()->json($report)->header('Cache-Control', 'no-store');
    }

    private function service(string $project_uuid, string $environment_uuid, string $service_uuid): Service
    {
        $service = Service::query()->where('uuid', $service_uuid)->firstOrFail();
        $environment = $service->environment;
        abort_unless(
            $environment !== null
            && $environment->uuid === $environment_uuid
            && $environment->project?->uuid === $project_uuid,
            404,
        );
        $this->authorize('view', $service);

        return $service;
    }
}
