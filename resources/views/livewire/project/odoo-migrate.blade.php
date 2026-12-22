<div>
    <x-slot:title>
        {{ __('Migrate') }} | {{ data_get_str($project, 'name')->limit(10) }} | {{ product_name() }}
    </x-slot>

    @if ($service)
        <livewire:project.service.heading :service="$service" :parameters="[
            'project_uuid' => $project->uuid,
            'environment_uuid' => $environment->uuid,
            'service_uuid' => $service->uuid,
        ]" :query="request()->query()" wire:key="service-heading-odoo-migrate" />
    @endif

    @php
        $box = 'rounded-xl border border-neutral-200 bg-white p-5 shadow-[0_1px_2px_rgba(15,23,42,0.04)] dark:border-white/[0.08] dark:bg-[#0f1930] dark:shadow-none';
        $muted = 'text-[13px] leading-5 text-neutral-500 dark:text-fg-dim';
        $isBusy = $migration && in_array($migration->status, ['queued', 'running'], true);
        $hasRun = $migration && in_array($migration->status, ['queued', 'running', 'complete', 'failed'], true);
        $isZip = $migration?->isOdooZip() ?? false;
        $manifest = (array) data_get($migration?->meta, 'manifest', []);
        $targetLabel = collect($environmentChoices)->firstWhere('value', (string) $environmentId)['label'] ?? $environment->name;
    @endphp

    <section class="application-settings-workspace mt-4 w-full max-w-none lg:mt-0">
        <div class="grid min-w-0 gap-8 xl:grid-cols-[210px_minmax(0,1fr)] xl:gap-8">
            @if ($service)
                <x-service.configuration-sidebar :service="$service" current-route="project.odoo.migrate" />
            @endif

            <div class="min-w-0 flex flex-col gap-5" data-odoo-migrate-wizard>
                <div class="min-w-0">
                    <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">{{ __('Migrate') }}</h1>
                    <p class="mt-1 max-w-2xl {{ $muted }}">
                        {{ __('Upload the backup zip that Odoo downloads (Database manager or Odoo.sh). It has the database and the filestore together; we split them and restore both.') }}
                    </p>
                </div>

                @if ($hasRun)
                    {{-- Progress: same idea as the update assistant, steps + bar + log. --}}
                    <div class="{{ $box }}" data-odoo-migrate-progress
                        @if ($isBusy) wire:poll.2s @endif
                        x-data="{ showLog: @js($migration->status === 'failed') }">
                        @php
                            $percent = $migration->progressPercent();
                            $tone = match ($migration->status) {
                                'complete' => 'bg-emerald-500',
                                'failed' => 'bg-red-500',
                                default => 'bg-[#2563EB]',
                            };
                        @endphp
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-[15px] font-semibold text-neutral-900 dark:text-fg">
                                    @switch($migration->status)
                                        @case('queued') {{ __('Waiting for a free worker…') }} @break
                                        @case('running') {{ __('Restoring your Odoo…') }} @break
                                        @case('complete') {{ __('Your Odoo is ready') }} @break
                                        @default {{ __('The restore stopped') }}
                                    @endswitch
                                </p>
                                <p class="mt-0.5 {{ $muted }}">
                                    {{ $migration->database_original_name }}
                                    @if ($backupSize) · {{ $backupSize }} @endif
                                    · {{ $targetLabel }}
                                </p>
                            </div>
                            <span class="text-[22px] font-semibold tabular-nums text-neutral-900 dark:text-fg">{{ $percent }}%</span>
                        </div>

                        <div class="mt-4 h-2 overflow-hidden rounded-full bg-neutral-100 dark:bg-white/[0.06]" role="progressbar"
                            aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $percent }}">
                            <div class="h-full rounded-full {{ $tone }} transition-[width] duration-700 {{ $isBusy ? 'animate-pulse' : '' }}"
                                style="width: {{ max($percent, $isBusy ? 4 : 0) }}%"></div>
                        </div>

                        <div class="mt-4 divide-y divide-neutral-100 overflow-hidden rounded-lg border border-neutral-200 dark:divide-white/[0.06] dark:border-white/[0.08]">
                            @foreach ($migration->steps() as $row)
                                <x-checkpoint-item :title="$row['title']"
                                    :description="$row['status'] === 'skipped' ? __('Skipped') : $row['description']"
                                    :status="match ($row['status']) { 'skipped' => 'idle', 'pending' => 'pending', default => $row['status'] }" />
                            @endforeach
                        </div>

                        @if ($migration->status === 'failed' && filled($migration->error))
                            <p class="mt-4 rounded-lg border border-red-500/25 bg-red-500/10 px-3 py-2 text-[13px] text-red-600 dark:text-red-400">
                                {{ $migration->error }}
                            </p>
                        @endif

                        <div class="mt-4 flex flex-wrap items-center gap-2">
                            <button type="button" class="text-[13px] font-medium text-[#2563EB] hover:underline dark:text-sky-400"
                                x-on:click="showLog = ! showLog"
                                x-text="showLog ? @js(__('Hide log')) : @js(__('Show log'))"></button>
                            <span class="flex-1"></span>
                            @if ($migration->status === 'complete')
                                <x-forms.button type="button" wire:click="newMigration">{{ __('Restore another backup') }}</x-forms.button>
                            @elseif ($migration->status === 'failed')
                                <x-forms.button type="button" wire:click="newMigration">{{ __('Start over') }}</x-forms.button>
                            @endif
                        </div>

                        <pre x-show="showLog" x-cloak data-odoo-migrate-log
                            class="mt-3 max-h-72 overflow-auto rounded-lg bg-[#0B1220] p-3 font-mono text-[12px] leading-5 text-slate-200">@forelse ($migration->logLines() as $line){{ $line }}
@empty{{ __('No log yet.') }}@endforelse</pre>
                    </div>
                @endif

                @unless ($hasRun)
                    {{-- 1. Destination --}}
                    <div class="{{ $box }}">
                        <div class="flex items-start gap-3">
                            <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-[#2563EB]/10 text-[13px] font-semibold text-[#2563EB] dark:bg-sky-400/10 dark:text-sky-400">1</span>
                            <div class="min-w-0 flex-1">
                                <h2 class="text-[15px] font-semibold text-neutral-900 dark:text-fg">{{ __('Where to restore') }}</h2>
                                <p class="mt-0.5 mb-3 {{ $muted }}">{{ __('The backup goes into the environment you are in. Its database and filestore are replaced.') }}</p>
                                <div class="flex items-center gap-2.5 rounded-lg border border-neutral-200 bg-neutral-50 px-3.5 py-2.5 dark:border-white/[0.08] dark:bg-white/[0.03]" data-odoo-migrate-target>
                                    <x-reicon name="layers" class="size-4 text-neutral-500 dark:text-fg-dim" />
                                    <span class="text-[14px] font-medium text-neutral-900 dark:text-fg">{{ $targetLabel }}</span>
                                    <span class="text-[12px] text-neutral-500 dark:text-fg-dim">· {{ __('this environment') }}</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- 2. Backup zip --}}
                    <div class="{{ $box }}" data-odoo-backup-zip
                        x-data="{
                            state: 'idle', progress: 0, name: '', loaded: 0, size: 0, error: '', controller: null, dragging: false,
                            human(bytes) { const units = ['B', 'KB', 'MB', 'GB']; let i = 0; while (bytes >= 1024 && i < units.length - 1) { bytes /= 1024; i++; } return bytes.toFixed(i ? 1 : 0) + ' ' + units[i]; },
                            pick(files) {
                                const file = files?.[0];
                                if (! file) { return; }
                                if (! file.name.toLowerCase().endsWith('.zip')) { this.error = @js(__('Choose the .zip that Odoo downloads (dump.sql + filestore).')); return; }
                                this.send(file);
                            },
                            async send(file) {
                                const chunkSize = 20 * 1024 * 1024;
                                const total = Math.max(1, Math.ceil(file.size / chunkSize));
                                const id = crypto.randomUUID();
                                this.error = ''; this.state = 'uploading'; this.name = file.name; this.size = file.size; this.loaded = 0; this.progress = 0;
                                this.controller = new AbortController();
                                try {
                                    for (let index = 0; index < total; index++) {
                                        let attempt = 0;
                                        while (true) {
                                            const body = new FormData();
                                            body.append('upload_id', id); body.append('index', index); body.append('total', total);
                                            body.append('chunk', file.slice(index * chunkSize, Math.min(file.size, (index + 1) * chunkSize)), 'chunk.bin');
                                            try {
                                                const response = await fetch(@js($chunkUrl), {
                                                    method: 'POST', body, credentials: 'same-origin', signal: this.controller.signal,
                                                    headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '', 'Accept': 'application/json' },
                                                });
                                                if (! response.ok) {
                                                    const data = await response.json().catch(() => ({}));
                                                    const failure = new Error(data.message || response.statusText);
                                                    failure.fatal = response.status < 500;
                                                    throw failure;
                                                }
                                                break;
                                            } catch (failure) {
                                                if (failure.name === 'AbortError' || failure.fatal || ++attempt >= 4) { throw failure; }
                                                await new Promise((resolve) => setTimeout(resolve, 1500 * attempt));
                                            }
                                        }
                                        this.loaded = Math.min(file.size, (index + 1) * chunkSize);
                                        this.progress = Math.round((this.loaded / file.size) * 100);
                                    }
                                    this.state = 'checking';
                                    await this.$wire.attachBackupZip(id, file.name);
                                } catch (failure) {
                                    if (failure.name !== 'AbortError') { this.error = failure.message; }
                                }
                                this.state = 'idle';
                                this.controller = null;
                            },
                            cancel() { this.controller?.abort(); },
                        }">
                        <div class="flex items-start gap-3">
                            <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-[#2563EB]/10 text-[13px] font-semibold text-[#2563EB] dark:bg-sky-400/10 dark:text-sky-400">2</span>
                            <div class="min-w-0 flex-1">
                                <h2 class="text-[15px] font-semibold text-neutral-900 dark:text-fg">{{ __('Odoo backup zip') }}</h2>
                                <p class="mt-0.5 mb-3 {{ $muted }}">{{ __('One .zip with dump.sql, filestore/ and manifest.json, as Odoo downloads it. Up to 20 GB.') }}</p>

                                @if ($isZip && $migration?->hasFiles())
                                    <div class="flex flex-wrap items-center gap-4 rounded-lg border border-emerald-500/25 bg-emerald-500/[0.06] px-4 py-3" data-odoo-backup-summary>
                                        <x-reicon name="check-circle" class="size-5 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                        <div class="min-w-0 flex-1">
                                            <p class="truncate text-[14px] font-medium text-neutral-900 dark:text-fg">{{ $migration->database_original_name }}</p>
                                            <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
                                                {{ $backupSize }}
                                                @if (filled($manifest['version'] ?? null)) · Odoo {{ $manifest['version'] }} @endif
                                                @if (filled($manifest['db_name'] ?? null)) · {{ __('Database :name', ['name' => $manifest['db_name']]) }} @endif
                                                · {{ trans_choice(':count filestore file|:count filestore files', (int) ($manifest['filestore_files'] ?? 0), ['count' => number_format((int) ($manifest['filestore_files'] ?? 0))]) }}
                                            </p>
                                        </div>
                                        <button type="button" class="text-[13px] font-medium text-neutral-600 hover:text-neutral-900 dark:text-fg-dim dark:hover:text-fg"
                                            wire:click="removeBackupZip">{{ __('Change file') }}</button>
                                    </div>
                                @else
                                    <label x-show="state === 'idle'"
                                        x-on:dragover.prevent="dragging = true" x-on:dragleave.prevent="dragging = false"
                                        x-on:drop.prevent="dragging = false; pick($event.dataTransfer.files)"
                                        :class="dragging ? 'border-[#2563EB] bg-[#2563EB]/[0.05]' : 'border-neutral-300 dark:border-white/[0.14]'"
                                        class="flex cursor-pointer flex-col items-center justify-center gap-2 rounded-lg border-2 border-dashed px-6 py-10 text-center transition-colors hover:border-[#2563EB]/60">
                                        <x-reicon name="upload" class="size-6 text-[#2563EB] dark:text-sky-400" />
                                        <span class="text-[14px] font-medium text-neutral-900 dark:text-fg">{{ __('Drop the zip here or choose it') }}</span>
                                        <span class="text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('We send it in parts; keep this page open until it finishes.') }}</span>
                                        <input type="file" accept=".zip,application/zip" class="sr-only" x-on:change="pick($event.target.files); $event.target.value = ''">
                                    </label>

                                    <div x-show="state !== 'idle'" x-cloak class="rounded-lg border border-neutral-200 px-4 py-3 dark:border-white/[0.08]">
                                        <div class="flex items-center justify-between gap-3 text-[13px]">
                                            <span class="truncate font-medium text-neutral-900 dark:text-fg" x-text="name"></span>
                                            <span class="shrink-0 tabular-nums text-neutral-500 dark:text-fg-dim"
                                                x-text="state === 'checking' ? @js(__('Checking the zip…')) : human(loaded) + ' / ' + human(size) + ' · ' + progress + '%'"></span>
                                        </div>
                                        <div class="mt-2 h-2 overflow-hidden rounded-full bg-neutral-100 dark:bg-white/[0.06]">
                                            <div class="h-full rounded-full bg-[#2563EB] transition-[width] duration-300" :style="`width: ${state === 'checking' ? 100 : progress}%`"></div>
                                        </div>
                                        <button type="button" x-show="state === 'uploading'" class="mt-2 text-[12px] font-medium text-neutral-500 hover:text-neutral-900 dark:text-fg-dim"
                                            x-on:click="cancel()">{{ __('Cancel') }}</button>
                                    </div>
                                @endif

                                <p x-show="error" x-cloak x-text="error" class="mt-2 text-[13px] text-red-500"></p>
                                @error('backupZip')
                                    <p class="mt-2 text-[13px] text-red-500">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>
                    </div>

                    {{-- 3. Custom modules --}}
                    <div class="{{ $box }}">
                        <div class="flex items-start gap-3">
                            <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-[#2563EB]/10 text-[13px] font-semibold text-[#2563EB] dark:bg-sky-400/10 dark:text-sky-400">3</span>
                            <div class="min-w-0 flex-1">
                                <h2 class="text-[15px] font-semibold text-neutral-900 dark:text-fg">{{ __('Custom modules') }}</h2>
                                <p class="mt-0.5 mb-3 {{ $muted }}">{{ __('Choose whether this migration installs your own modules. You can skip it and link GitHub later.') }}</p>

                                @php
                                    $sources = [
                                        'none' => [__('No custom modules'), __('Only the standard Odoo apps.')],
                                        'github' => ['GitHub', __('Clone a repository with the modules.')],
                                        'zip' => [__('Modules zip'), __('Upload a zip with the modules.')],
                                    ];
                                @endphp
                                <div class="grid gap-2 sm:grid-cols-3" role="radiogroup" data-odoo-modules-source>
                                    @foreach ($sources as $value => [$label, $hint])
                                        <label @class([
                                            'flex cursor-pointer items-start gap-2.5 rounded-lg border px-3.5 py-3 transition-colors',
                                            'border-[#2563EB] bg-[#2563EB]/[0.06] dark:border-sky-400 dark:bg-sky-400/[0.06]' => $modulesSource === $value,
                                            'border-neutral-200 hover:border-neutral-300 dark:border-white/[0.08] dark:hover:border-white/[0.16]' => $modulesSource !== $value,
                                        ])>
                                            <input type="radio" value="{{ $value }}" wire:model.live="modulesSource" class="mt-0.5 size-4 accent-[#2563EB]">
                                            <span class="min-w-0">
                                                <span class="block text-[13px] font-semibold text-neutral-900 dark:text-fg">{{ $label }}</span>
                                                <span class="block text-[12px] text-neutral-500 dark:text-fg-dim">{{ $hint }}</span>
                                            </span>
                                        </label>
                                    @endforeach
                                </div>

                                @if ($modulesSource === 'none' && $followedBranch)
                                    <p class="mt-3 rounded-lg border border-amber-300/60 bg-amber-50 px-3.5 py-2.5 text-[12px] text-amber-800 dark:border-amber-400/20 dark:bg-amber-400/[0.06] dark:text-amber-300" data-odoo-modules-branch-notice>
                                        {{ __('This environment follows the branch :branch on GitHub. Its modules are cloned again when Odoo restarts, even with this option.', ['branch' => $followedBranch]) }}
                                    </p>
                                @endif

                                @if ($modulesSource === 'github')
                                    <div class="mt-3 rounded-lg border border-neutral-200 p-4 dark:border-white/[0.08]">
                                        @if ($githubReady)
                                            <x-forms.input id="gitRepository" placeholder="owner/odoo-addons" label="{{ __('Repository') }}" />
                                        @else
                                            <p class="mb-3 text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('Connect the account that holds the modules.') }}</p>
                                            <x-forms.button type="button" wire:click="connectGithub">{{ __('Connect GitHub') }}</x-forms.button>
                                        @endif
                                        @error('gitRepository')
                                            <p class="mt-1 text-[12px] text-red-500">{{ $message }}</p>
                                        @enderror
                                    </div>
                                @elseif ($modulesSource === 'zip')
                                    <div class="mt-3 rounded-lg border border-neutral-200 p-4 dark:border-white/[0.08]">
                                        @if ($migration?->addons_original_name)
                                            <div class="flex items-center justify-between gap-2 text-[13px]">
                                                <span class="truncate text-neutral-800 dark:text-fg">{{ $migration->addons_original_name }}</span>
                                                <button type="button" class="shrink-0 text-[12px] font-medium text-neutral-500 hover:text-neutral-900 dark:text-fg-dim" wire:click="removeAddons">{{ __('Remove') }}</button>
                                            </div>
                                        @else
                                            <form class="flex flex-col gap-2" wire:submit="uploadAddons">
                                                <input id="addonsZip" type="file" class="input w-full text-[13px]" wire:model="addonsZip" accept=".zip,.tar,.gz,.tgz">
                                                <div wire:loading wire:target="addonsZip" class="text-[12px] text-neutral-500">{{ __('Uploading…') }}</div>
                                                <x-forms.button type="submit" wire:loading.attr="disabled" wire:target="addonsZip,uploadAddons">{{ __('Upload modules') }}</x-forms.button>
                                            </form>
                                        @endif
                                        @error('addonsZip')
                                            <p class="mt-1 text-[12px] text-red-500">{{ $message }}</p>
                                        @enderror
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>

                    {{-- 4. Restore --}}
                    <div class="{{ $box }} flex flex-wrap items-center gap-4">
                        <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-[#2563EB]/10 text-[13px] font-semibold text-[#2563EB] dark:bg-sky-400/10 dark:text-sky-400">4</span>
                        <div class="min-w-0 flex-1">
                            <h2 class="text-[15px] font-semibold text-neutral-900 dark:text-fg">{{ __('Restore') }}</h2>
                            <p class="mt-0.5 {{ $muted }}">
                                @if ($migration?->hasFiles())
                                    {{ __(':file will replace the database and filestore of :environment.', ['file' => $migration->database_original_name, 'environment' => $targetLabel]) }}
                                @else
                                    {{ __('Upload the backup zip to continue.') }}
                                @endif
                            </p>
                        </div>
                        <x-forms.button type="button" wire:click="start" isHighlighted :disabled="! $migration?->hasFiles()"
                            wire:confirm="{{ __('Start migration onto the selected environment? Existing database and filestore data there will be overwritten.') }}">
                            {{ __('Start restore') }}
                        </x-forms.button>
                    </div>
                @endunless
            </div>
        </div>
    </section>
</div>
