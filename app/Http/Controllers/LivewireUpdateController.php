<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportScriptsAndAssets\SupportScriptsAndAssets;
use Livewire\Mechanisms\HandleComponents\CorruptComponentPayloadException;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Throwable;
use TypeError;

use function Livewire\trigger;

/**
 * Livewire's /livewire/update (same steps as HandleRequests::handleUpdate in 3.8), with one
 * addition: with debug off Livewire answers "This page has expired" (419) for a TypeError,
 * a tampered snapshot or a locked property and reports nothing. Log the real cause first.
 */
class LivewireUpdateController extends HandleRequests
{
    public function handleUpdate()
    {
        $requestPayload = request('components');

        if (! is_array($requestPayload) || empty($requestPayload)) {
            abort(404);
        }

        foreach ($requestPayload as $component) {
            if (! is_array($component)
                || ! is_string($component['snapshot'] ?? null)
                || ! is_array($component['updates'] ?? null)
                || ! is_array($component['calls'] ?? null)
            ) {
                abort(404);
            }
        }

        $finish = trigger('request', $requestPayload);
        $requestPayload = $finish($requestPayload);

        $componentResponses = [];

        foreach ($requestPayload as $componentPayload) {
            $snapshot = json_decode($componentPayload['snapshot'], associative: true);

            try {
                [$snapshot, $effects] = app('livewire')->update($snapshot, $componentPayload['updates'], $componentPayload['calls']);
            } catch (TypeError $error) {
                $this->logRejected($componentPayload, $error);
                if (config('app.debug')) {
                    throw $error;
                }

                abort(419);
            } catch (CorruptComponentPayloadException|CannotUpdateLockedPropertyException $exception) {
                $this->logRejected($componentPayload, $exception);

                throw $exception;
            }

            $componentResponses[] = [
                'snapshot' => json_encode($snapshot),
                'effects' => $effects,
            ];
        }

        $responsePayload = [
            'components' => $componentResponses,
            'assets' => SupportScriptsAndAssets::getAssets(),
        ];

        $finish = trigger('response', $responsePayload);

        return $finish($responsePayload);
    }

    /**
     * Names only: update values and call params can hold secrets.
     *
     * @param  array{snapshot: string, updates: array<string, mixed>, calls: list<array<string, mixed>>}  $componentPayload
     */
    private function logRejected(array $componentPayload, Throwable $exception): void
    {
        $snapshot = json_decode($componentPayload['snapshot'], true);

        Log::warning('Livewire update answered 419', [
            'component' => is_array($snapshot) ? ($snapshot['memo']['name'] ?? null) : null,
            'path' => is_array($snapshot) ? ($snapshot['memo']['path'] ?? null) : null,
            'calls' => collect($componentPayload['calls'])->pluck('method')->filter()->values()->all(),
            'updates' => array_keys($componentPayload['updates']),
            'user_id' => auth()->id(),
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
            'file' => $exception->getFile().':'.$exception->getLine(),
        ]);
    }
}
