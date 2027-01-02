<div @if ($isUpgradeAvailable) title="{{ __('New version available') }}" @else title="{{ __('No upgrade available') }}" @endif
    x-data="upgradeModal({
        currentVersion: @js($currentVersion),
        latestVersion: @js($latestVersion),
        devMode: @js($devMode),
        showUpdateSteps: @js($showUpdateSteps)
    })">
    @if ($isUpgradeAvailable)
        <div :class="{ 'z-40': modalOpen }" class="relative w-auto h-auto">
            @if ($fullButton)
                <x-forms.button type="button" @click="modalOpen=true" x-show="!showProgress" x-cloak isHighlighted>
                    {{ __('Upgrade now') }}
                </x-forms.button>
                <x-forms.button type="button" @click="modalOpen=true" x-show="showProgress" x-cloak isHighlighted>
                    {{ __('Updating…') }}
                </x-forms.button>
            @else
            <button type="button" title="{{ __('Upgrade in progress') }}" aria-label="{{ __('Upgrade in progress') }}"
                @click="modalOpen=true" x-show="showProgress" x-cloak
                class="inline-flex h-[18px] cursor-pointer items-center rounded-full bg-coollabs/10 px-1.5 text-[9.5px] font-semibold leading-none text-coollabs ring-1 ring-inset ring-coollabs/25 transition-colors hover:bg-coollabs/15 dark:bg-warning/15 dark:text-warning dark:ring-warning/25 dark:hover:bg-warning/20">
                {{ __('Updating') }}
            </button>
            <button type="button" title="{{ __('Update available') }}" aria-label="{{ __('Update available') }}"
                @click="modalOpen=true" x-show="!showProgress" x-cloak
                class="inline-flex h-[18px] cursor-pointer items-center rounded-full bg-coollabs/10 px-1.5 text-[9.5px] font-semibold leading-none text-coollabs ring-1 ring-inset ring-coollabs/25 transition-colors hover:bg-coollabs/15 dark:bg-warning/15 dark:text-warning dark:ring-warning/25 dark:hover:bg-warning/20">
                {{ __('Update available') }}
            </button>
            @endif
            <template x-teleport="body">
                <div x-show="modalOpen"
                    class="fixed inset-0 z-99 flex min-h-full items-center justify-center overflow-y-auto p-4"
                    x-cloak>
                    <div x-show="modalOpen" x-transition:enter="ease-out duration-100"
                        x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
                        x-transition:leave="ease-in duration-100" x-transition:leave-start="opacity-100"
                        x-transition:leave-end="opacity-0"
                        class="absolute inset-0 w-full h-full bg-black/50 backdrop-blur-[2px]"></div>
                    <div x-show="modalOpen" x-trap.inert.noscroll="modalOpen"
                        x-transition:enter="ease-out duration-100"
                        x-transition:enter-start="opacity-0 -translate-y-2 sm:scale-95"
                        x-transition:enter-end="opacity-100 translate-y-0 sm:scale-100"
                        x-transition:leave="ease-in duration-100"
                        x-transition:leave-start="opacity-100 translate-y-0 sm:scale-100"
                        x-transition:leave-end="opacity-0 -translate-y-2 sm:scale-95"
                        role="dialog" aria-modal="true" aria-labelledby="update-dialog-title"
                        class="application-settings-form notice-surface relative flex max-h-[calc(100dvh-2rem)] w-full max-w-[30rem] flex-col overflow-hidden rounded-3xl">

                        <div class="flex shrink-0 items-start gap-4 px-6 pt-6">
                            <img src="{{ asset('brand/icono-app.svg') }}" alt="" class="size-12 shrink-0 rounded-[13px]">
                            <div class="min-w-0 flex-1">
                                <h3 id="update-dialog-title" class="text-[19px] font-semibold leading-6 tracking-[-0.01em] text-neutral-950 dark:text-white"
                                    x-text="upgradeError ? @js(__('Update failed.')) : (upgradeComplete ? @js(__('Your panel is up to date')) : (showProgress ? @js(__('Updating your panel')) : @js(__('New version available'))))">
                                    {{ __('New version available') }}
                                </h3>
                                <p class="mt-1 break-words text-[12px] leading-[1.125rem] text-neutral-600 dark:text-fg-dim">
                                    {{ $currentVersion }} <span class="mx-0.5" aria-hidden="true">&rarr;</span> {{ $latestVersion }}
                                </p>
                            </div>
                            <button type="button" x-show="!showProgress || upgradeError"
                                @click="upgradeError ? closeErrorModal() : modalOpen=false"
                                class="-mr-2 -mt-1 flex size-9 shrink-0 cursor-pointer items-center justify-center rounded-full text-neutral-600 transition-colors hover:bg-black/5 hover:text-black focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent dark:text-fg-dim dark:hover:bg-white/[0.08] dark:hover:text-white"
                                aria-label="{{ __('Close') }}">
                                <x-reicon name="x" class="size-4" />
                            </button>
                        </div>

                        <div class="min-h-0 flex-1 overflow-y-auto px-6 pb-6 pt-5"
                            style="-webkit-overflow-scrolling: touch;">
                            {{-- Progress View --}}
                            <div x-show="showProgress" x-cloak class="flex flex-col gap-5">
                                <div>
                                    <div class="flex items-baseline justify-between gap-4">
                                        <p role="status" class="min-w-0 break-words text-[14px] font-medium leading-5 text-neutral-900 dark:text-fg"
                                            x-text="currentStatus"></p>
                                        <span x-show="!upgradeComplete && !upgradeError"
                                            class="shrink-0 text-[13px] tabular-nums text-neutral-600 dark:text-fg-dim"
                                            title="{{ __('Elapsed time') }}" x-text="formatElapsedTime()"></span>
                                    </div>
                                    <div class="mt-3 h-2 overflow-hidden rounded-full bg-black/[0.08] dark:bg-white/[0.1]"
                                        role="progressbar" aria-valuemin="0" aria-valuemax="100"
                                        aria-label="{{ __('Update in progress...') }}" :aria-valuenow="progressPercent()">
                                        <div class="h-full rounded-full transition-[width] duration-700 ease-motion-out motion-reduce:transition-none"
                                            :class="upgradeError ? 'bg-red-600 dark:bg-red-400' : (upgradeComplete ? 'bg-emerald-600 dark:bg-emerald-400' : 'bg-coollabs dark:bg-warning')"
                                            :style="`width: ${progressPercent()}%`"></div>
                                    </div>
                                    <p x-show="!upgradeComplete && !upgradeError"
                                        class="mt-3 text-[13px] leading-5 text-neutral-600 dark:text-fg-dim">
                                        {{ __('It takes a few minutes. Keep this page open, it will reload by itself.') }}
                                    </p>
                                    <p x-show="upgradeError" class="mt-3 text-[13px] leading-5 text-neutral-600 dark:text-fg-dim">
                                        {{ __('Open the log to see what happened. You can try again afterwards.') }}
                                    </p>
                                    <p x-show="upgradeComplete" class="mt-3 text-[13px] leading-5 text-neutral-600 dark:text-fg-dim">
                                        {{ __('Reloading in') }}
                                        <span x-text="successCountdown" class="font-semibold tabular-nums"></span>
                                        {{ __('seconds') }}…
                                        {{ __('If the page does not reload automatically, reload it manually.') }}
                                    </p>
                                </div>

                                <div x-show="showUpdateSteps" x-cloak
                                    class="border-t border-black/[0.07] pt-5 dark:border-white/[0.08]">
                                    <x-upgrade-progress />
                                </div>

                                <pre x-show="showUpgradeLog" x-cloak x-ref="upgradeLogView" x-text="upgradeLogText()" tabindex="0"
                                    class="max-h-60 overflow-auto whitespace-pre-wrap break-words rounded-xl bg-[#0b1220] p-3.5 font-mono text-[12px] leading-[1.125rem] text-[#dbe5f8]"></pre>

                                <div class="flex flex-wrap items-center justify-between gap-x-5 gap-y-3 border-t border-black/[0.07] pt-4 dark:border-white/[0.08]">
                                    <div class="flex gap-5 text-[13px] font-medium text-coollabs dark:text-warning">
                                        <button type="button" @click="toggleUpdateSteps()" :aria-expanded="showUpdateSteps" class="py-1 hover:underline">
                                            <span x-text="showUpdateSteps ? @js(__('Hide steps')) : @js(__('Show steps'))"></span>
                                        </button>
                                        <button type="button" @click="toggleUpgradeLog()" :aria-expanded="showUpgradeLog" class="py-1 hover:underline">
                                            <span x-text="showUpgradeLog ? @js(__('Hide log')) : @js(__('Show log'))"></span>
                                        </button>
                                    </div>
                                    <template x-if="upgradeComplete">
                                        <x-forms.button @click="reloadNow()" type="button" isHighlighted>
                                            {{ __('Reload now') }}
                                        </x-forms.button>
                                    </template>
                                    <template x-if="upgradeError">
                                        <x-forms.button @click="closeErrorModal()" type="button">
                                            {{ __('Close') }}
                                        </x-forms.button>
                                    </template>
                                </div>
                            </div>

                            {{-- Confirmation View --}}
                            <div x-show="!showProgress" class="flex flex-col gap-6">
                                <div class="flex flex-col gap-3 text-[14px] leading-[1.35rem] text-neutral-700 dark:text-fg-dim">
                                    <p>{{ __('The panel restarts and is back in a few minutes. Your apps keep working.') }}</p>
                                    <p>{{ __('Wait for running launches to finish first: the update would stop them.') }}</p>
                                </div>
                                <div class="flex flex-wrap items-center justify-end gap-2">
                                    <template x-if="devMode">
                                        <x-forms.button @click="simulateUpgrade" type="button">
                                            {{ __('Simulate') }}
                                        </x-forms.button>
                                    </template>
                                    <x-forms.button @click="modalOpen=false" type="button">
                                        {{ __('Not now') }}
                                    </x-forms.button>
                                    <x-forms.button @click="confirmed" isHighlighted type="button">
                                        {{ __('Upgrade now') }}
                                    </x-forms.button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </template>
        </div>
    @elseif ($fullButton)
        <p class="text-sm text-neutral-600 dark:text-fg-dim">{{ __(':name is up to date.', ['name' => product_name()]) }}</p>
    @endif
</div>

<script>
    (() => {
        const registerUpgradeModal = () => {
            Alpine.data('upgradeModal', (config) => ({
            modalOpen: false,
            showProgress: false,
            currentStatus: '',
            checkHealthInterval: null,
            checkUpgradeStatusInterval: null,
            elapsedInterval: null,
            healthCheckAttempts: 0,
            livewireFailures: 0,
            startTime: null,
            elapsedTime: 0,
            currentStep: 0,
            upgradeComplete: false,
            upgradeError: false,
            successCountdown: 3,
            currentVersion: config.currentVersion || '',
            latestVersion: config.latestVersion || '',
            serviceDown: false,
            instanceWentDown: false,
            devMode: config.devMode || false,
            showUpdateSteps: config.showUpdateSteps || false,
            showUpgradeLog: false,
            upgradeLog: '',
            backendStep: 0,
            simulationInterval: null,
            upgradeTickRunning: false,

            progressPercent() {
                // The first stage already shows some bar, so it never looks stopped.
                return this.upgradeComplete ? 100 : Math.max(6, Math.round(((this.stagePosition() - 1) / 6) * 100));
            },

            toggleUpdateSteps() {
                this.showUpdateSteps = !this.showUpdateSteps;
                this.$wire.toggleUpdateSteps();
            },

            toggleUpgradeLog() {
                this.showUpgradeLog = !this.showUpgradeLog;
                if (this.showUpgradeLog) {
                    this.refreshUpgradeLog();
                }
            },

            upgradeLogText() {
                return this.upgradeLog !== '' ? this.upgradeLog : @js(__('Waiting for the upgrade log…'));
            },

            async refreshUpgradeLog() {
                try {
                    const data = await this.upgradeFetch(@js(route('upgrade.log')));
                    const next = data && data.text ? data.text : '';
                    if (next === this.upgradeLog) {
                        return;
                    }
                    this.upgradeLog = next;
                    this.$nextTick(() => {
                        const view = this.$refs.upgradeLogView;
                        if (view) {
                            view.scrollTop = view.scrollHeight;
                        }
                    });
                } catch (e) {
                }
            },

            stagePosition() {
                if (this.upgradeComplete) {
                    return 7;
                }

                const step = Number(this.backendStep) || 0;
                if (step >= 6) {
                    return 7;
                }
                if (step === 5) {
                    return 6;
                }
                if (step === 4) {
                    return 5;
                }
                if (step === 3) {
                    return 4;
                }
                if (step === 2) {
                    return 3;
                }
                if (step === 1) {
                    return 2;
                }

                return 1;
            },

            simulateUpgrade() {
                if (!this.devMode) return;

                this.showProgress = true;
                this.currentStep = 1;
                this.currentStatus = '[DEV] Starting simulated upgrade...';
                this.startTimer();
                this.upgradeComplete = false;
                this.upgradeError = false;

                const steps = [
                    { step: 1, status: '[DEV] Preparing upgrade environment...' },
                    { step: 2, status: '[DEV] Pulling helper image...' },
                    { step: 3, status: '[DEV] Pulling image...' },
                    { step: 4, status: '[DEV] Restarting services...' },
                ];

                let stepIndex = 0;
                this.simulationInterval = setInterval(() => {
                    if (stepIndex < steps.length) {
                        this.currentStep = steps[stepIndex].step;
                        this.backendStep = steps[stepIndex].step;
                        this.currentStatus = steps[stepIndex].status;
                        stepIndex++;
                    } else {
                        clearInterval(this.simulationInterval);
                        this.simulationInterval = null;
                        this.showSuccess();
                    }
                }, 2000);
            },

            async confirmed() {
                this.showProgress = true;
                this.showUpgradeLog = true;
                this.currentStep = 1;
                this.backendStep = 0;
                this.currentStatus = @js(__('Preparing update'));
                this.startTimer();
                document.documentElement.dataset.upgrading = '1';
                try {
                    await this.$wire.upgrade();
                } catch (error) {
                    this.serviceDown = true;
                }
                this.upgrade();
                this.refreshUpgradeLog();
                // Prevent accidental navigation during upgrade
                this.beforeUnloadHandler = (event) => {
                    event.preventDefault();
                    event.returnValue = '';
                };
                window.addEventListener('beforeunload', this.beforeUnloadHandler);
            },

            startTimer() {
                this.startTime = Date.now();
                this.elapsedInterval = setInterval(() => {
                    this.elapsedTime = Math.floor((Date.now() - this.startTime) / 1000);
                }, 1000);
            },

            formatElapsedTime() {
                const minutes = Math.floor(this.elapsedTime / 60);
                const seconds = this.elapsedTime % 60;
                return `${minutes}:${seconds.toString().padStart(2, '0')}`;
            },

            mapStepToUI(apiStep) {
                // Map backend steps (1-6) to UI steps (1-4)
                // Backend: 1=config, 2=env, 3=pull, 4=stop, 5=start, 6=complete
                // UI: 1=prepare, 2=pull images, 3=pull coolify, 4=restart
                if (apiStep <= 2) return 1;
                if (apiStep === 3) return 2;
                if (apiStep <= 5) return 3;
                return 4;
            },

            startHealthWatch() {
                if (this.checkHealthInterval) {
                    return;
                }
                this.checkHealthInterval = setInterval(() => {
                    this.probeHealth();
                }, 2000);
            },

            async probeHealth() {
                this.healthCheckAttempts++;
                const elapsedMinutes = Math.floor((Date.now() - this.startTime) / 60000);

                try {
                    const response = await fetch('/api/health');
                    if (!response.ok) {
                        this.instanceWentDown = true;
                        this.currentStep = 4;
                        this.backendStep = 5;
                        this.currentStatus = this.getReviveStatusMessage(elapsedMinutes, this.healthCheckAttempts);
                        return;
                    }
                    if (!this.instanceWentDown && this.currentStep < 4) {
                        return;
                    }

                    let data;
                    try {
                        data = await this.upgradeFetch(@js(route('upgrade.status')));
                    } catch (error) {
                        if (this.instanceWentDown) {
                            this.showSuccess();
                            return;
                        }
                        throw error;
                    }
                    if (!data) {
                        if (this.instanceWentDown) {
                            // The upgraded instance can no longer return data for the old Livewire component.
                            // A healthy response after observed downtime confirms that the restart completed.
                            this.showSuccess();
                        } else {
                            this.currentStatus = this.getReviveStatusMessage(elapsedMinutes, this.healthCheckAttempts);
                        }
                        return;
                    }
                    if (data.status === 'complete') {
                        this.showSuccess();
                    } else if (data.status === 'error') {
                        this.announceUpgradeFailure(data);
                        this.showError(data.message);
                    } else if (data.status === 'none' && this.instanceWentDown) {
                        // Older target releases cannot report the new upgrade status.
                        // A failed health probe followed by a healthy response proves the restart completed.
                        this.showSuccess();
                    } else {
                        this.currentStatus = this.stepMessage(data.step);
                    }
                } catch (error) {
                    console.error('Health check failed:', error);
                    this.instanceWentDown = true;
                    this.currentStep = 4;
                    this.backendStep = 5;
                    this.currentStatus = this.getReviveStatusMessage(elapsedMinutes, this.healthCheckAttempts);
                }
            },

            getReviveStatusMessage(elapsedMinutes, attempts) {
                if (elapsedMinutes < 2) {
                    return @js(__('Waiting for the new version to start...'));
                }
                if (elapsedMinutes < 10) {
                    return @js(__('Update in progress, this may take several minutes...'));
                }

                return @js(__('It is taking longer than usual. Check the log.'));
            },

            stepMessage(step) {
                return [
                    @js(__('Preparing update')),
                    @js(__('Fetching repository')),
                    @js(__('Pulling changes')),
                    @js(__('Building image')),
                    @js(__('Starting the new version')),
                    @js(__('Health check')),
                    @js(__('Health check')),
                ][Number(step) || 0] ?? @js(__('Update in progress...'));
            },

            revive() {
                this.currentStep = 4;
                this.backendStep = 5;
                console.log('Checking server\'s health...');
                this.startHealthWatch();
            },

            showSuccess() {
                if (this.checkHealthInterval) {
                    clearInterval(this.checkHealthInterval);
                    this.checkHealthInterval = null;
                }
                if (this.checkUpgradeStatusInterval) {
                    clearInterval(this.checkUpgradeStatusInterval);
                    this.checkUpgradeStatusInterval = null;
                }
                if (this.elapsedInterval) {
                    clearInterval(this.elapsedInterval);
                    this.elapsedInterval = null;
                }
                // Remove beforeunload handler now that upgrade is complete
                if (this.beforeUnloadHandler) {
                    window.removeEventListener('beforeunload', this.beforeUnloadHandler);
                    this.beforeUnloadHandler = null;
                }

                delete document.documentElement.dataset.upgrading;
                this.upgradeComplete = true;
                this.currentStep = 5;
                this.backendStep = 6;
                this.currentStatus = @js(__('Update completed successfully.'));
                this.successCountdown = 3;

                const countdownInterval = setInterval(() => {
                    this.successCountdown--;
                    if (this.successCountdown <= 0) {
                        clearInterval(countdownInterval);
                        window.location.reload();
                    }
                }, 1000);
            },

            reloadNow() {
                window.location.reload();
            },

            showError(message) {
                // Stop all intervals
                if (this.checkHealthInterval) {
                    clearInterval(this.checkHealthInterval);
                    this.checkHealthInterval = null;
                }
                if (this.checkUpgradeStatusInterval) {
                    clearInterval(this.checkUpgradeStatusInterval);
                    this.checkUpgradeStatusInterval = null;
                }
                if (this.elapsedInterval) {
                    clearInterval(this.elapsedInterval);
                    this.elapsedInterval = null;
                }
                // Remove beforeunload handler so user can close modal
                if (this.beforeUnloadHandler) {
                    window.removeEventListener('beforeunload', this.beforeUnloadHandler);
                    this.beforeUnloadHandler = null;
                }

                // Always clear the upgrading flag on failure. Leaving it set makes
                // layouts/base swallow every Livewire failure (blank SPA pages).
                delete document.documentElement.dataset.upgrading;

                this.upgradeError = true;
                this.currentStatus = message;
            },

            closeErrorModal() {
                delete document.documentElement.dataset.upgrading;
                this.modalOpen = false;
                this.showProgress = false;
                this.upgradeError = false;
                this.currentStatus = '';
                this.currentStep = 0;
                this.backendStep = 0;
            },

            announceUpgradeFailure(data) {
                if (!data || !data.notice) {
                    return;
                }

                window.dispatchEvent(new CustomEvent('gpsh-toast', {
                    detail: {
                        title: data.notice.title,
                        body: data.notice.body,
                        seconds: 8,
                        tone: 'error',
                    },
                }));
            },

            async upgradeFetch(url) {
                const response = await fetch(url, {
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                });

                if (!response.ok) {
                    throw new Error('Upgrade request failed');
                }

                return response.json();
            },

            async readUpgradeTick() {
                try {
                    const data = await this.upgradeFetch(@js(route('upgrade.status')));
                    this.announceUpgradeFailure(data);
                    this.livewireFailures = 0;
                    if (data.status === 'in_progress') {
                        this.currentStep = this.mapStepToUI(data.step);
                        this.backendStep = Number(data.step) || 0;
                        this.currentStatus = this.stepMessage(data.step);
                    } else if (data.status === 'complete') {
                        this.showSuccess();
                    } else if (data.status === 'error') {
                        this.showError(data.message);
                    } else if (data.status === 'none' && this.instanceWentDown) {
                        this.revive();
                        await this.probeHealth();
                    }
                } catch (error) {
                    this.livewireFailures++;
                    if (this.livewireFailures < 3) {
                        this.currentStatus = @js(__('Reconnecting. This is expected during an upgrade...'));
                    } else if (!this.serviceDown) {
                        console.log('Livewire unavailable, switching to health check mode');
                        this.serviceDown = true;
                        this.instanceWentDown = true;
                        this.currentStep = 4;
                        this.backendStep = 5;
                        this.currentStatus = @js(__('Starting the new version'));
                        if (this.checkUpgradeStatusInterval) {
                            clearInterval(this.checkUpgradeStatusInterval);
                            this.checkUpgradeStatusInterval = null;
                        }
                        this.revive();
                    }
                }
                if (this.showUpgradeLog) {
                    await this.refreshUpgradeLog();
                }
            },

            upgrade() {
                if (this.checkUpgradeStatusInterval) return true;
                this.currentStep = 1;
                this.backendStep = 0;
                this.currentStatus = @js(__('Preparing update'));
                this.serviceDown = false;
                this.instanceWentDown = false;
                this.livewireFailures = 0;
                this.startHealthWatch();

                // Poll upgrade status via Livewire. One tick at a time: a slow
                // status read must not stack requests and starve the log.
                this.checkUpgradeStatusInterval = setInterval(() => {
                    if (this.upgradeTickRunning) {
                        return;
                    }
                    this.upgradeTickRunning = true;
                    this.readUpgradeTick().finally(() => {
                        this.upgradeTickRunning = false;
                    });
                }, 2000);
            }
        }));
        };

        if (window.Alpine) {
            registerUpgradeModal();
        } else {
            document.addEventListener('alpine:init', registerUpgradeModal);
        }
    })();
</script>
