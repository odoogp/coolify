<div @if ($sync?->status === \App\Models\ServiceGitSync::STATUS_UPDATING) wire:poll.4s @endif>
    @if ($adapter || $reasonWithoutGit)
        <section class="mb-8 rounded-xl border border-neutral-200 bg-white p-4 shadow-sm dark:border-white/[0.08] dark:bg-white/[0.025]"
            data-service-git-sync>
            <div class="flex items-start gap-3">
                <div class="flex size-8 shrink-0 items-center justify-center rounded-lg border border-neutral-200 bg-neutral-50 text-neutral-600 dark:border-white/[0.08] dark:bg-white/[0.04] dark:text-fg-dim">
                    <svg class="size-4" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
                        <path d="M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.13-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.02.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27s1.36.09 2 .27c1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.01 8.01 0 0 0 16 8c0-4.42-3.58-8-8-8Z" />
                    </svg>
                </div>
                <div class="min-w-0 flex-1">
                    <h2 class="text-[15px]! font-semibold! text-black dark:text-fg">{{ __('GitHub') }}</h2>

                    @if (! $adapter)
                        <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-dim">
                            <span class="font-medium text-neutral-700 dark:text-fg">{{ __('This service does not use GitHub.') }}</span>
                            {{ $reasonWithoutGit }}
                        </p>
                    @else
                        <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-dim">{{ $adapter->repositoryLayout() }}</p>

                        @if ($sync)
                            @php
                                $tone = match ($sync->status) {
                                    \App\Models\ServiceGitSync::STATUS_UPDATING => ['pill' => 'border-sky-500/25 bg-sky-500/10 text-sky-700 dark:text-sky-300', 'dot' => 'bg-sky-400 animate-pulse', 'label' => __('Updating')],
                                    \App\Models\ServiceGitSync::STATUS_FAILED => ['pill' => 'border-red-500/25 bg-red-500/10 text-red-700 dark:text-red-400', 'dot' => 'bg-red-500', 'label' => __('Failed')],
                                    default => ['pill' => 'border-emerald-500/25 bg-emerald-500/10 text-emerald-700 dark:text-emerald-400', 'dot' => 'bg-emerald-500', 'label' => __('Ready')],
                                };
                            @endphp
                            <div class="mt-4 flex flex-wrap items-center gap-2 text-[13px]">
                                <span class="font-medium text-neutral-800 dark:text-fg">{{ $sync->repository }}</span>
                                <span class="inline-flex items-center rounded-md border border-neutral-200 bg-neutral-50 px-1.5 py-px font-mono text-[11px] text-neutral-600 dark:border-white/[0.08] dark:bg-white/[0.04] dark:text-fg-dim">{{ $sync->git_branch }}</span>
                                <span class="inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-[11px] font-medium {{ $tone['pill'] }}">
                                    <span class="size-1.5 rounded-full {{ $tone['dot'] }}"></span>{{ $tone['label'] }}
                                </span>
                            </div>

                            @if ($sync->last_commit_sha)
                                <p class="mt-2 flex min-w-0 items-center gap-2 text-[12px] text-neutral-500 dark:text-fg-dim">
                                    <a href="{{ $commitUrl }}" target="_blank" rel="noopener noreferrer"
                                        class="shrink-0 font-mono text-neutral-700 hover:underline dark:text-fg">{{ substr($sync->last_commit_sha, 0, 7) }}</a>
                                    <span class="truncate">{{ $sync->last_commit_message }}</span>
                                    @if ($sync->last_commit_author)
                                        <span class="shrink-0">· {{ $sync->last_commit_author }}</span>
                                    @endif
                                    @if ($sync->last_synced_at)
                                        <span class="shrink-0">· {{ $sync->last_synced_at->diffForHumans() }}</span>
                                    @endif
                                </p>
                            @endif

                            @if ($sync->status === \App\Models\ServiceGitSync::STATUS_FAILED && filled($sync->last_error))
                                <p class="mt-3 rounded-lg border border-red-500/25 bg-red-500/5 px-3 py-2 text-[12px] text-red-700 dark:text-red-400">
                                    {{ $sync->last_error }}
                                </p>
                            @endif

                            @if ($canUpdate)
                                <div class="compact-actions mt-4 flex flex-wrap gap-2">
                                    <button type="button" class="button" wire:click="syncNow"
                                        @disabled($sync->status === \App\Models\ServiceGitSync::STATUS_UPDATING)>
                                        {{ __('Sync now') }}
                                    </button>
                                    <button type="button" class="button" wire:click="disconnect"
                                        wire:confirm="{{ __('Stop following this repository? Files already copied stay in the service.') }}">
                                        {{ __('Disconnect') }}
                                    </button>
                                </div>
                            @endif
                        @elseif ($canUpdate)
                            <div class="mt-4 flex flex-col gap-3">
                                @if (! $githubConnected)
                                    <div>
                                        <button type="button" class="button button-highlighted" wire:click="connectGithub">
                                            {{ __('Connect GitHub') }}
                                        </button>
                                    </div>
                                @elseif ($repositories === [])
                                    <div>
                                        <button type="button" class="button button-highlighted" wire:click="loadRepositories">
                                            {{ __('Choose a repository') }}
                                        </button>
                                    </div>
                                @else
                                    <div class="grid max-w-2xl gap-3 sm:grid-cols-2">
                                        <x-forms.select id="repository" wire:model.live="repository" label="{{ __('Repository') }}">
                                            <option value="">{{ __('Choose…') }}</option>
                                            @foreach (array_keys($repositories) as $fullName)
                                                <option value="{{ $fullName }}">{{ $fullName }}</option>
                                            @endforeach
                                        </x-forms.select>
                                        <x-forms.select id="branch" wire:model="branch" label="{{ __('Branch') }}" :disabled="$branches === []">
                                            @foreach ($branches as $branchName)
                                                <option value="{{ $branchName }}">{{ $branchName }}</option>
                                            @endforeach
                                        </x-forms.select>
                                    </div>
                                    <div>
                                        <button type="button" class="button button-highlighted" wire:click="save"
                                            @disabled($repository === '' || $branch === '')>
                                            {{ __('Link and sync') }}
                                        </button>
                                    </div>
                                @endif
                                @if ($loadError)
                                    <p class="text-[12px] text-red-600 dark:text-red-400">{{ $loadError }}</p>
                                @endif
                            </div>
                        @endif
                    @endif
                </div>
            </div>
        </section>
    @endif
</div>
