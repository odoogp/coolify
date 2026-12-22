<?php

namespace App\Http\Controllers;

use App\Domain\Odoo\OdooAbilities;
use App\Models\OdooMigration;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * Receives an Odoo backup zip in ordered chunks, so files of several GB pass under PHP's upload limit.
 */
class OdooMigrationUploadController extends Controller
{
    /** Largest accepted backup: 20 GB. */
    public const MAX_BYTES = 20 * 1024 * 1024 * 1024;

    public function __invoke(Request $request, string $project_uuid, string $environment_uuid): JsonResponse
    {
        $project = Project::ownedByCurrentTeam()->where('uuid', $project_uuid)->firstOrFail();
        Gate::authorize('update', $project);
        $user = $request->user();
        abort_unless($user !== null && OdooAbilities::allows($user, (int) $project->team_id, 'odoo.project.update'), 403);
        $project->environments()->where('uuid', $environment_uuid)->firstOrFail();

        $validated = Validator::make($request->all(), [
            'upload_id' => ['required', 'uuid'],
            'index' => ['required', 'integer', 'min:0', 'max:1023'],
            'total' => ['required', 'integer', 'min:1', 'max:1024'],
            'chunk' => ['required', 'file', 'max:51200'],
        ])->validate();

        $path = self::partPath($project, (string) $validated['upload_id']);
        $disk = Storage::disk('local');
        $disk->makeDirectory(dirname($path));
        $absolute = $disk->path($path);
        $index = (int) $validated['index'];

        if ($index === 0) {
            @unlink($absolute);
        } else {
            $next = is_file($absolute) ? (int) ($disk->get($path.'.next') ?? -1) : -1;
            if ($next === $index + 1) {
                return response()->json(['received' => $next, 'total' => (int) $validated['total'], 'bytes' => filesize($absolute)]);
            }
            if ($next !== $index) {
                return response()->json(['message' => __('Upload chunks arrived out of order. Start the upload again.')], 409);
            }
        }

        $source = fopen($validated['chunk']->getRealPath(), 'rb');
        $target = fopen($absolute, 'ab');
        stream_copy_to_stream($source, $target);
        fclose($source);
        fclose($target);
        clearstatcache(true, $absolute);

        if (filesize($absolute) > self::MAX_BYTES) {
            @unlink($absolute);
            $disk->delete($path.'.next');

            return response()->json(['message' => __('The backup is larger than 20 GB.')], 413);
        }

        $disk->put($path.'.next', (string) ($index + 1));

        return response()->json([
            'received' => $index + 1,
            'total' => (int) $validated['total'],
            'bytes' => filesize($absolute),
        ]);
    }

    /** Where the chunks of one upload are joined, on the local disk. */
    public static function partPath(Project $project, string $uploadId): string
    {
        return OdooMigration::STORAGE_ROOT.'/uploads/'.$project->uuid.'/'.$uploadId.'.part';
    }
}
