<?php

namespace App\Http\Controllers;

use App\Models\Service;
use App\Support\OdooMonitor;
use Illuminate\Http\RedirectResponse;

/**
 * Opens a service's Resources dashboard with a two-minute ticket, so the link in the
 * GetCloud panel never goes stale and nobody reaches the dashboard without GetCloud.
 */
class ServiceResourcesController extends Controller
{
    public function __invoke(string $project_uuid, string $environment_uuid, string $service_uuid): RedirectResponse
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

        $url = OdooMonitor::openUrl($service);
        if ($url === null) {
            return redirect()
                ->route('project.service.configuration', [
                    'project_uuid' => $project_uuid,
                    'environment_uuid' => $environment_uuid,
                    'service_uuid' => $service_uuid,
                ])
                ->with('error', __('Resources are not ready yet. Start the service from GetCloud and try again.'));
        }

        return redirect()->away($url);
    }
}
