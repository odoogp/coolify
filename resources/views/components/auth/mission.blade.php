{{--
    Auth scene: a NASA plate with a different camera shot per page.
    Sign-in pages use the Artemis III plate; the plan payment link uses the Artemis I launch.
    resources/js/auth-mission.js moves the camera, draws the sky and reacts to the form.
--}}
@props([
    'scene' => 'login',
])

@php
    $plate = in_array($scene, ['launch', 'payment'], true) ? 'launch' : 'artemis3';
    $plateFile = $plate === 'launch' ? 'launch-hero' : 'mission-hero';
    $plateUrl = fn (string $suffix, string $ext) => asset('brand/illustrations/space/'.$plateFile.$suffix.'.'.$ext);
    $blurPath = public_path('brand/illustrations/space/'.$plateFile.'-blur.jpg');
    $plateBlur = is_file($blurPath) ? 'data:image/jpeg;base64,'.base64_encode(file_get_contents($blurPath)) : null;
    $mission = $plate === 'launch' ? 'Artemis I · NASA/Bill Ingalls' : 'Artemis III · NASA';
    $captions = [
        'login' => __('Lunar surface'),
        'register' => 'Starship HLS',
        'forgot' => __('Earth from the Moon'),
        'reset' => __('Landing pad'),
        'twofactor' => __('EVA visor'),
        'confirm' => __('EVA visor'),
        'verify' => __('Signal beacon'),
        'invitation' => __('Lunar surface'),
        'launch' => __('Liftoff'),
        'payment' => __('Ignition'),
        'boarding-welcome' => __('Touchdown'),
        'boarding-project' => __('Base camp'),
        'boarding-team' => __('Crew'),
        'boarding-server' => __('Link to Earth'),
    ];
@endphp

<div class="auth-mission" data-auth-mission data-scene="{{ $scene }}" data-plate="{{ $plate }}" aria-hidden="true">
    {{-- wire:ignore: on Livewire pages the camera, photo state and sky canvas belong to the script. --}}
    <div class="auth-mission-camera" data-mission-camera wire:ignore>
        <div class="auth-mission-plate" data-mission-plate @if ($plateBlur) style="--mission-plate-blur: url('{{ $plateBlur }}')" @endif>
            {{-- AVIF is ~70% lighter; the JPEG is the fallback. The photo fades in once complete, over a blurred preview, instead of painting in strips. --}}
            <picture>
                <source type="image/avif" srcset="{{ $plateUrl('-1920', 'avif') }} 1920w, {{ $plateUrl('', 'avif') }} 3840w" sizes="max(100vw, 177.8vh)">
                <img src="{{ $plateUrl('', 'jpg') }}"
                    srcset="{{ $plateUrl('-1920', 'jpg') }} 1920w, {{ $plateUrl('', 'jpg') }} 3840w"
                    sizes="max(100vw, 177.8vh)"
                    width="3840" height="2160" alt="" decoding="async" fetchpriority="high" draggable="false"
                    onload="this.closest('[data-mission-plate]').classList.add('is-loaded')">
            </picture>
            @if ($plate === 'launch')
                <span class="auth-mission-fx auth-mission-ignition"></span>
                <span class="auth-mission-fx auth-mission-plume"></span>
            @else
                <span class="auth-mission-fx auth-mission-rocket-glass"></span>
                <span class="auth-mission-fx auth-mission-dome"></span>
                <span class="auth-mission-fx auth-mission-beacon"></span>
                <span class="auth-mission-fx auth-mission-earth"></span>
                <span class="auth-mission-fx auth-mission-visor"></span>
            @endif
        </div>
    </div>
    <canvas class="auth-mission-sky" data-mission-sky wire:ignore></canvas>
    <span class="auth-mission-grade auth-mission-grade-right"></span>
    <span class="auth-mission-grade auth-mission-grade-left"></span>
    <span class="auth-mission-grade auth-mission-grade-bottom"></span>
    <span class="auth-mission-vignette"></span>
    <span class="auth-mission-dim"></span>
    <p class="auth-mission-caption"><i></i><span><b>{{ $captions[$scene] ?? $captions['login'] }}</b> · {{ $mission }}</span></p>
</div>

<div class="auth-mission-aperture" data-mission-aperture wire:ignore data-entering="{{ __('Entering your dashboard…') }}" hidden aria-hidden="true">
    <div class="auth-mission-aperture-mark" data-mission-mark>
        <img src="{{ product_mark_url() }}" alt="" width="64" height="64" fetchpriority="high">
        <span data-mission-message></span>
    </div>
</div>
{{-- First visit in the session: the black aperture and the mark are the first paint, before the scripts arrive. --}}
<script>
    (() => {
        try {
            const aperture = document.currentScript.previousElementSibling;
            if (! sessionStorage.getItem('gc-intro') && ! matchMedia('(prefers-reduced-motion: reduce)').matches) {
                aperture.hidden = false;
                aperture.dataset.boot = '';
            }
        } catch {}
    })();
</script>
