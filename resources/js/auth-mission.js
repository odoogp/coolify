/**
 * Auth mission scene: one NASA Artemis III plate, one camera shot per auth page.
 *
 * - First visit in a session: black aperture opens on the scene.
 * - Moving between auth pages: the camera glides from the previous shot.
 * - Signing in: the camera pushes to the rocket and the aperture closes;
 *   the app layout then emerges from the same star veil (bootAppEnter).
 *
 * No dependencies. Respects prefers-reduced-motion.
 */

const SHOT_KEY = 'gc-shot';
const INTRO_KEY = 'gc-intro';
const ENTER_KEY = 'gc-enter';

/** focus = point in the photo (0–1), s = zoom, mf/ms = portrait overrides, side = card side. */
const VIEWS = {
    login: { focus: [0.25, 0.52], mf: [0.26, 0.44], s: 1.1, ms: 1.05, side: 'right' },
    register: { focus: [0.69, 0.42], mf: [0.69, 0.22], s: 1.22, ms: 1.1, side: 'left' },
    forgot: { focus: [0.842, 0.406], s: 2.1, ms: 1.9, side: 'left' },
    reset: { focus: [0.69, 0.66], mf: [0.69, 0.5], s: 1.55, ms: 1.35, side: 'left' },
    twofactor: { focus: [0.245, 0.43], s: 2.3, ms: 1.9, side: 'right' },
    confirm: { focus: [0.25, 0.47], mf: [0.26, 0.4], s: 1.7, ms: 1.5, side: 'right' },
    verify: { focus: [0.5, 0.64], mf: [0.5, 0.56], s: 1.75, ms: 1.6, side: 'right' },
    invitation: { focus: [0.25, 0.52], mf: [0.26, 0.44], s: 1.1, ms: 1.05, side: 'right' },
    // Artemis I launch plate: the plan payment link and its "waiting for payment" page.
    launch: { focus: [0.61, 0.36], mf: [0.61, 0.32], s: 1.05, ms: 1.2, side: 'left' },
    payment: { focus: [0.6, 0.66], mf: [0.6, 0.58], s: 1.45, ms: 1.5, side: 'left' },
    // Plan onboarding after the payment: the landing, then one shot per step (Livewire swaps data-scene).
    'boarding-welcome': { focus: [0.69, 0.44], mf: [0.69, 0.3], s: 1.2, ms: 1.1, side: 'left' },
    'boarding-project': { focus: [0.5, 0.7], mf: [0.5, 0.62], s: 1.7, ms: 1.5, side: 'left' },
    'boarding-team': { focus: [0.845, 0.72], mf: [0.845, 0.64], s: 2.1, ms: 1.9, side: 'left' },
    'boarding-server': { focus: [0.842, 0.406], mf: [0.842, 0.36], s: 2, ms: 1.8, side: 'left' },
};

const MARGIN = 22;
const plateOf = (name) => (['launch', 'payment'].includes(name) ? 'launch' : 'artemis3');
/** Parts of each photo the stars never draw over (x0, y0, x1, y1 in photo space). */
const OCCLUDERS_BY_PLATE = {
    artemis3: [[0.63, 0.08, 0.76, 0.8], [0.1, 0.29, 0.36, 1], [0.45, 0.58, 0.56, 0.95]],
    launch: [[0.57, 0.04, 0.65, 0.82], [0.52, 0.06, 0.6, 0.88], [0.43, 0, 0.54, 1], [0.91, 0, 1, 1], [0.65, 0.42, 0.73, 0.84]],
};

const ease = {
    io: (k) => (k < 0.5 ? 4 * k * k * k : 1 - Math.pow(-2 * k + 2, 3) / 2),
    outExpo: (k) => (k === 1 ? 1 : 1 - Math.pow(2, -9 * k)),
    inCubic: (k) => k * k * k,
};

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

const store = {
    get(key) {
        try {
            return sessionStorage.getItem(key);
        } catch {
            return null;
        }
    },
    set(key, value) {
        try {
            sessionStorage.setItem(key, value);
        } catch {
            // Private mode: the scene still works, it just forgets the last shot.
        }
    },
    remove(key) {
        try {
            sessionStorage.removeItem(key);
        } catch {
            // ignore
        }
    },
};

/**
 * @param {HTMLElement} shell
 */
/**
 * Arrival celebration for the plan onboarding welcome: fireworks drawn in the
 * free sky beside the card, over the photo and under the card. ~4 s, then gone.
 */
const CELEBRATE_KEY = 'gc-celebrated';

function launchFireworks(shell, card) {
    const host = shell.querySelector('[data-auth-mission]');
    if (! host) {
        return;
    }
    const canvas = document.createElement('canvas');
    canvas.className = 'auth-mission-fireworks';
    host.appendChild(canvas);
    const ctx = canvas.getContext('2d');
    const dpr = Math.min(window.devicePixelRatio || 1, 2);
    const vw = window.innerWidth;
    const vh = window.innerHeight;
    canvas.width = Math.round(vw * dpr);
    canvas.height = Math.round(vh * dpr);
    ctx.scale(dpr, dpr);

    const rect = card.getBoundingClientRect();
    const side = shell.dataset.side;
    const area = side === 'left'
        ? { x0: Math.min(rect.right + 70, vw * 0.62), x1: vw - 70, y0: vh * 0.12, y1: vh * 0.46 }
        : side === 'right'
            ? { x0: 70, x1: Math.max(rect.left - 70, vw * 0.38), y0: vh * 0.12, y1: vh * 0.46 }
            : { x0: 30, x1: vw - 30, y0: vh * 0.06, y1: vh * 0.22 };
    const rand = (a, b) => a + Math.random() * (b - a);
    const palette = ['#38bdf8', '#60a5fa', '#f8fafc', '#ffd166', '#ff7ab8', '#8affc1'];
    const rockets = [];
    const sparks = [];
    const flashes = [];
    const bursts = [0, 380, 820, 1180, 1640, 2050, 2500, 2950];

    bursts.forEach((delay) => {
        setTimeout(() => {
            const tx = rand(area.x0, area.x1);
            rockets.push({
                x0: tx + rand(-40, 40), y0: vh + 10, tx, ty: rand(area.y0, area.y1),
                t: 0, dur: rand(620, 820), color: palette[Math.floor(Math.random() * palette.length)],
            });
        }, delay);
    });

    function burst(x, y, color) {
        const count = Math.round(rand(80, 110));
        const power = rand(4.2, 6);
        for (let i = 0; i < count; i++) {
            const angle = (Math.PI * 2 * i) / count + rand(-0.06, 0.06);
            const speed = power * rand(0.55, 1);
            sparks.push({
                x, y, px: x, py: y,
                vx: Math.cos(angle) * speed, vy: Math.sin(angle) * speed,
                life: 1, decay: rand(0.008, 0.013),
                color: Math.random() < 0.2 ? '#ffffff' : color,
            });
        }
        flashes.push({ x, y, life: 1, color });
    }

    let last = performance.now();
    const ends = performance.now() + bursts[bursts.length - 1] + 3200;

    function tick(now) {
        const dt = Math.min(48, now - last) / 16.7;
        last = now;
        ctx.clearRect(0, 0, vw, vh);
        ctx.globalCompositeOperation = 'lighter';

        for (let i = rockets.length - 1; i >= 0; i--) {
            const r = rockets[i];
            r.t += dt * 16.7;
            const k = Math.min(1, r.t / r.dur);
            const e = 1 - Math.pow(1 - k, 3);
            const x = r.x0 + (r.tx - r.x0) * e;
            const y = r.y0 + (r.ty - r.y0) * e;
            const trail = ctx.createLinearGradient(x, y, x, y + 46);
            trail.addColorStop(0, 'rgba(255,240,210,0.9)');
            trail.addColorStop(1, 'rgba(255,240,210,0)');
            ctx.strokeStyle = trail;
            ctx.lineWidth = 3;
            ctx.beginPath();
            ctx.moveTo(x, y);
            ctx.lineTo(x - (r.tx - r.x0) * 0.04, y + 46);
            ctx.stroke();
            if (k >= 1) {
                burst(r.tx, r.ty, r.color);
                rockets.splice(i, 1);
            }
        }

        for (let i = flashes.length - 1; i >= 0; i--) {
            const f = flashes[i];
            const glow = ctx.createRadialGradient(f.x, f.y, 0, f.x, f.y, 180);
            glow.addColorStop(0, `rgba(255,255,255,${0.5 * f.life})`);
            glow.addColorStop(1, 'rgba(255,255,255,0)');
            ctx.fillStyle = glow;
            ctx.fillRect(f.x - 180, f.y - 180, 360, 360);
            f.life -= 0.045 * dt;
            if (f.life <= 0) {
                flashes.splice(i, 1);
            }
        }

        ctx.lineCap = 'round';
        for (let i = sparks.length - 1; i >= 0; i--) {
            const p = sparks[i];
            p.px = p.x;
            p.py = p.y;
            p.vx *= Math.pow(0.975, dt);
            p.vy = p.vy * Math.pow(0.975, dt) + 0.045 * dt;
            p.x += p.vx * dt;
            p.y += p.vy * dt;
            p.life -= p.decay * dt;
            if (p.life <= 0) {
                sparks.splice(i, 1);
                continue;
            }
            ctx.globalAlpha = Math.min(1, p.life * 1.4);
            ctx.strokeStyle = p.color;
            ctx.lineWidth = 1.6 + p.life * 2;
            ctx.beginPath();
            ctx.moveTo(p.px - p.vx * 3, p.py - p.vy * 3);
            ctx.lineTo(p.x, p.y);
            ctx.stroke();
            ctx.fillStyle = '#ffffff';
            ctx.beginPath();
            ctx.arc(p.x, p.y, 0.8 + p.life * 1.2, 0, Math.PI * 2);
            ctx.fill();
        }
        ctx.globalAlpha = 1;

        if (now < ends || rockets.length || sparks.length) {
            requestAnimationFrame(tick);
        } else {
            canvas.remove();
        }
    }
    requestAnimationFrame(tick);
}

function mountMission(shell) {
    if (shell.dataset.missionBound === '1') {
        return;
    }
    shell.dataset.missionBound = '1';

    let scene = VIEWS[shell.dataset.scene] ? shell.dataset.scene : 'login';
    const photo = shell.querySelector('[data-auth-mission]')?.dataset.plate || 'artemis3';
    const occluders = OCCLUDERS_BY_PLATE[photo] || OCCLUDERS_BY_PLATE.artemis3;
    const camera = shell.querySelector('[data-mission-camera]');
    const plate = shell.querySelector('[data-mission-plate]');
    const canvas = shell.querySelector('[data-mission-sky]');
    const card = shell.querySelector('[data-mission-card]');
    const aperture = shell.querySelector('[data-mission-aperture]');
    const mark = shell.querySelector('[data-mission-mark]');
    const message = shell.querySelector('[data-mission-message]');

    if (! camera || ! plate || ! canvas || ! card) {
        return;
    }

    const ctx = canvas.getContext('2d');
    const reduced = reducedMotion();

    // Signed-in flag only matters after a successful POST; landing here means it did not.
    store.remove(ENTER_KEY);

    let vw = 0;
    let vh = 0;
    let W = 0;
    let H = 0;
    let dpr = 1;
    let mobile = false;
    const cam = { tx: 0, ty: 0, s: 1.2 };
    let view = { tx: 0, ty: 0, s: 1.2 };
    let tween = null;
    const ptr = { x: 0, y: 0, tx: 0, ty: 0 };
    let alive = true;

    const sideFor = () => (mobile ? 'bottom' : VIEWS[scene].side);

    function layout() {
        vw = window.innerWidth;
        vh = window.innerHeight;
        mobile = vw < 760;
        W = plate.offsetWidth || Math.max(vw, (vh * 16) / 9);
        H = plate.offsetHeight || (W * 9) / 16;
        dpr = Math.min(window.devicePixelRatio || 1, 2);
        canvas.width = Math.round(vw * dpr);
        canvas.height = Math.round(vh * dpr);
        shell.dataset.side = sideFor();
    }

    function clampCam(c) {
        const minS = Math.max((vw + 2 * MARGIN) / W, (vh + 2 * MARGIN) / H);
        const s = Math.max(c.s, minS);

        return {
            s,
            tx: Math.min(-MARGIN, Math.max(vw - s * W + MARGIN, c.tx)),
            ty: Math.min(-MARGIN, Math.max(vh - s * H + MARGIN, c.ty)),
        };
    }

    function targetFor(name, override = {}) {
        const v = VIEWS[name] || VIEWS.login;
        const f = override.focus || (mobile && v.mf) || v.focus;
        const side = mobile ? 'bottom' : v.side;
        let s = override.s ?? (mobile ? v.ms : v.s);
        let ax = side === 'right' ? 0.32 : side === 'left' ? 0.68 : 0.5;
        // A wide card (plan payment link) leaves less sky: aim at the middle of what is left.
        if ((side === 'left' || side === 'right') && card.offsetWidth > vw * 0.4) {
            const free = side === 'left'
                ? (card.offsetLeft + card.offsetWidth + vw) / 2
                : card.offsetLeft / 2;
            ax = Math.min(0.9, Math.max(0.1, free / vw));
            // Zoom in until the photo can slide that far without showing its edge.
            s = Math.max(s, (ax * vw) / (f[0] * W), ((1 - ax) * vw) / ((1 - f[0]) * W));
        }
        const ay = side === 'bottom' ? 0.2 : 0.5;
        if (side === 'bottom') {
            // Portrait: zoom just enough that the subject can rise above the sheet.
            s = Math.max(s, (vh * (1 - ay) + MARGIN) / (H * (1 - f[1])));
        }

        return clampCam({ tx: ax * vw - s * f[0] * W, ty: ay * vh - s * f[1] * H, s });
    }

    function zoomAbout(c, factor) {
        const cx = vw / 2;
        const cy = vh / 2;

        return { s: c.s * factor, tx: cx - (cx - c.tx) * factor, ty: cy - (cy - c.ty) * factor };
    }

    function moveTo(to, duration, easing = ease.io) {
        tween?.resolve();
        if (! duration || reduced) {
            Object.assign(cam, to);
            tween = null;

            return Promise.resolve();
        }

        return new Promise((resolve) => {
            tween = { from: { ...cam }, to, t0: performance.now(), duration, easing, resolve };
        });
    }

    /* Sky: stars, meteors and lunar dust, in photo space, drawn in screen space. */
    const rand = (a, b) => a + Math.random() * (b - a);
    const stars = [];
    while (stars.length < 340) {
        const x = Math.random();
        const y = 0.72 * Math.pow(Math.random(), 1.25);
        if (occluders.some((o) => x > o[0] && x < o[2] && y > o[1] && y < o[3])) {
            continue;
        }
        const depth = Math.random();
        stars.push({ x, y, depth, r: 0.35 + depth * 1.05, a: 0.25 + depth * 0.65, ph: Math.random() * 6.28, sp: rand(0.4, 1.6), blink: Math.random() });
    }
    const dust = Array.from({ length: 90 }, () => ({ x: Math.random(), y: rand(0.8, 1), r: rand(0.5, 1.6), a: rand(0.08, 0.3), sp: rand(0.002, 0.007), ph: Math.random() * 6.28 }));
    const meteors = [];
    let nextMeteor = performance.now() + 2600;

    const project = (x, y, depth = 0) => [
        view.tx + view.s * x * W - ptr.x * depth * 10,
        view.ty + view.s * y * H - ptr.y * depth * 6,
    ];

    function drawSky(now) {
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        ctx.clearRect(0, 0, vw, vh);
        const t = now / 1000;
        const zoom = Math.sqrt(view.s);

        for (const star of stars) {
            const [x, y] = project(star.x, star.y, star.depth);
            if (x < -4 || y < -4 || x > vw + 4 || y > vh + 4) {
                continue;
            }
            let a = reduced ? star.a : star.a * (0.55 + 0.45 * Math.sin(t * star.sp + star.ph));
            let r = star.r * zoom;
            if (! reduced && ((t * 0.09 + star.blink) % 1) < 0.004) {
                a = 1;
                r *= 1.8;
            }
            if (star.depth > 0.85) {
                ctx.fillStyle = `rgba(190,210,255,${a * 0.14})`;
                ctx.beginPath();
                ctx.arc(x, y, r * 3.2, 0, 6.283);
                ctx.fill();
            }
            ctx.fillStyle = `rgba(255,255,255,${a})`;
            ctx.beginPath();
            ctx.arc(x, y, r, 0, 6.283);
            ctx.fill();
        }

        if (reduced) {
            return;
        }

        for (const d of dust) {
            d.x += d.sp / 60;
            if (d.x > 1.02) {
                d.x = -0.02;
            }
            const [x, y] = project(d.x, d.y + Math.sin(t * 0.6 + d.ph) * 0.004, 0.6);
            if (x < -4 || y < -4 || x > vw + 4 || y > vh + 4) {
                continue;
            }
            ctx.fillStyle = `rgba(230,236,255,${d.a})`;
            ctx.beginPath();
            ctx.arc(x, y, d.r * zoom, 0, 6.283);
            ctx.fill();
        }

        if (now > nextMeteor) {
            meteors.push({ x: rand(0.15, 0.95), y: rand(0.02, 0.3), t0: now, life: rand(700, 1100), len: rand(0.06, 0.11) });
            nextMeteor = now + rand(5000, 11000);
        }
        for (let i = meteors.length - 1; i >= 0; i--) {
            const m = meteors[i];
            const k = (now - m.t0) / m.life;
            if (k >= 1) {
                meteors.splice(i, 1);
                continue;
            }
            const hx = m.x - k * m.len * 1.4;
            const hy = m.y + k * m.len * 0.55;
            const [x1, y1] = project(hx, hy, 0.4);
            const [x0, y0] = project(hx + m.len * 0.9, hy - m.len * 0.35, 0.4);
            const gradient = ctx.createLinearGradient(x0, y0, x1, y1);
            gradient.addColorStop(0, 'rgba(255,255,255,0)');
            gradient.addColorStop(1, `rgba(255,255,255,${0.85 * Math.sin(k * Math.PI)})`);
            ctx.strokeStyle = gradient;
            ctx.lineWidth = 1.3;
            ctx.lineCap = 'round';
            ctx.beginPath();
            ctx.moveTo(x0, y0);
            ctx.lineTo(x1, y1);
            ctx.stroke();
        }
    }

    function frame(now) {
        if (! alive || ! shell.isConnected) {
            alive = false;

            return;
        }
        if (tween) {
            const k = Math.min(1, (now - tween.t0) / tween.duration);
            const e = tween.easing(k);
            cam.tx = tween.from.tx + (tween.to.tx - tween.from.tx) * e;
            cam.ty = tween.from.ty + (tween.to.ty - tween.from.ty) * e;
            cam.s = tween.from.s + (tween.to.s - tween.from.s) * e;
            if (k >= 1) {
                const done = tween.resolve;
                tween = null;
                done();
            }
        }
        let c = { ...cam };
        if (! reduced) {
            ptr.x += (ptr.tx - ptr.x) * 0.045;
            ptr.y += (ptr.ty - ptr.y) * 0.045;
            c = zoomAbout(c, 1 + 0.009 * (0.5 + 0.5 * Math.sin((now / 1000) * ((2 * Math.PI) / 16))));
            c.tx += -ptr.x * 16 + Math.sin(now / 9000) * 6;
            c.ty += -ptr.y * 10 + Math.cos(now / 11000) * 4;
        }
        view = clampCam(c);
        camera.style.transform = `translate3d(${view.tx}px, ${view.ty}px, 0) scale(${view.s})`;
        if (! document.hidden) {
            drawSky(now);
        }
        requestAnimationFrame(frame);
    }

    /* Card choreography */
    const staggered = [
        ...card.querySelectorAll('.auth-card-heading > *'),
        ...card.querySelectorAll('.auth-card-body > *:not(form), .auth-card-body form > *'),
        ...card.querySelectorAll('.auth-card-footer'),
    ];
    staggered.forEach((el, i) => {
        el.setAttribute('data-mission-st', '');
        el.style.setProperty('--i', String(Math.min(i, 14)));
    });

    function showCard() {
        card.classList.remove('is-hidden', 'is-out', 'is-in');
        void card.offsetWidth;
        card.classList.add('is-in');
        if (shell.dataset.authState === 'error') {
            setTimeout(shake, reduced ? 0 : 700);
        }
    }

    function shake() {
        if (reduced) {
            return;
        }
        card.animate([
            { transform: 'translateX(0)' }, { transform: 'translateX(-10px)' }, { transform: 'translateX(8px)' },
            { transform: 'translateX(-5px)' }, { transform: 'translateX(3px)' }, { transform: 'translateX(0)' },
        ], { duration: 460, easing: 'cubic-bezier(.36,.07,.19,.97)' });
    }

    function rememberShot() {
        store.set(SHOT_KEY, JSON.stringify({ scene, t: Date.now() }));
    }

    async function intro(target) {
        // The inline boot script may already have painted the aperture and the mark.
        const booted = aperture.hasAttribute('data-boot');
        aperture.style.animation = 'none';
        aperture.hidden = false;
        aperture.style.setProperty('--mission-r', '0%');
        if (! booted) {
            mark.animate([
                { opacity: 0, transform: 'scale(.9)', filter: 'blur(8px)' },
                { opacity: 1, transform: 'none', filter: 'blur(0)' },
            ], { duration: 800, easing: 'cubic-bezier(.22,1,.36,1)', fill: 'forwards' });
        }
        await sleep(booted ? Math.max(0, 1000 - performance.now()) : 1000);
        Object.assign(cam, zoomAbout(target, 1.32));
        moveTo(target, 2800, ease.outExpo);
        mark.animate([{ opacity: 1 }, { opacity: 0, transform: 'scale(1.08)', filter: 'blur(6px)' }], { duration: 450, easing: 'ease-in', fill: 'forwards' });
        const open = aperture.animate([{ '--mission-r': '0%' }, { '--mission-r': '160%' }], { duration: 1700, easing: 'cubic-bezier(.65,0,.35,1)', fill: 'forwards' });
        setTimeout(showCard, 1150);
        await open.finished.catch(() => {});
        aperture.hidden = true;
        delete aperture.dataset.boot;
        aperture.style.animation = '';
        open.cancel();
    }

    async function start() {
        layout();
        card.classList.add('is-hidden');
        const target = targetFor(scene);
        const photoImg = shell.querySelector('.auth-mission-plate img');
        try {
            // Wait for the photo, but never keep the aperture closed for more than a few seconds:
            // after that the blurred preview shows and the photo fades in when it arrives.
            await Promise.race([photoImg?.decode(), sleep(aperture?.hasAttribute('data-boot') ? 3500 : 2000)]);
        } catch {
            // Show the scene anyway; the image paints when it arrives.
        }
        if (photoImg?.complete && photoImg.naturalWidth) {
            photoImg.closest('[data-mission-plate]')?.classList.add('is-loaded');
        }
        layout();
        const fresh = targetFor(scene);
        Object.assign(target, fresh);

        if (reduced) {
            Object.assign(cam, target);
            showCard();

            return;
        }

        let previous = null;
        try {
            previous = JSON.parse(store.get(SHOT_KEY) || 'null');
        } catch {
            previous = null;
        }

        if (! aperture?.hasAttribute('data-boot') && previous && previous.scene !== scene && plateOf(previous.scene) === photo && Date.now() - previous.t < 15000 && VIEWS[previous.scene]) {
            Object.assign(cam, targetFor(previous.scene));
            moveTo(target, 1500, ease.io);
            setTimeout(showCard, 640);
        } else if (aperture?.hasAttribute('data-boot') || ! store.get(INTRO_KEY)) {
            store.set(INTRO_KEY, '1');
            await intro(target);
        } else {
            Object.assign(cam, zoomAbout(target, 1.08));
            moveTo(target, 1800, ease.outExpo);
            setTimeout(showCard, 180);
        }
        store.remove(SHOT_KEY);

        // Plan onboarding welcome: once per session, the arrival is celebrated.
        if (scene === 'boarding-welcome' && shell.querySelector('[data-mission-celebrate]') && ! store.get(CELEBRATE_KEY)) {
            store.set(CELEBRATE_KEY, '1');
            setTimeout(() => launchFireworks(shell, card), 700);
        }
    }

    /* Leaving: links glide out, forms remember the shot. */
    card.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        if (! link || link.target === '_blank' || event.metaKey || event.ctrlKey || event.shiftKey) {
            return;
        }
        const url = new URL(link.href, window.location.href);
        if (url.origin !== window.location.origin || url.href === window.location.href || link.getAttribute('href').startsWith('#')) {
            return;
        }
        event.preventDefault();
        rememberShot();
        card.classList.remove('is-in');
        card.classList.add('is-out');
        setTimeout(() => {
            window.location.href = url.href;
        }, reduced ? 0 : 280);
    });

    shell.addEventListener('submit', (event) => {
        const form = event.target;
        if (form.closest('.auth-locale')) {
            rememberShot();

            return;
        }
        rememberShot();
        if (['login', 'twofactor', 'confirm', 'register', 'invitation'].includes(scene)) {
            store.set(ENTER_KEY, '1');
            shell.dataset.focus = '';
            if (! reduced) {
                // One gesture: a gentle push on the current shot while the iris closes.
                moveTo(clampCam(zoomAbout({ ...cam }, 1.12)), 700, ease.io);
                closeIris();
            }
        }
    }, true);

    /*
     * Sign-in exit: the iris closes on black in ~0.6 s, so it finishes before the
     * server answers. The next page (app layout) starts on that same black with the
     * same mark (html.gc-enter) and bootAppEnter opens the dashboard in one beat.
     * If the server answers with an error, the login reloads and the card shakes.
     */
    function closeIris() {
        if (! aperture || ! mark) {
            return;
        }
        card.classList.remove('is-in');
        card.classList.add('is-out');
        aperture.hidden = false;
        aperture.getAnimations().forEach((animation) => animation.cancel());
        mark.getAnimations().forEach((animation) => animation.cancel());
        if (message) {
            message.textContent = aperture.dataset.entering || '';
        }
        store.set(ENTER_KEY + '-mark', JSON.stringify({ src: mark.querySelector('img')?.src || '', text: message?.textContent || '' }));
        // 100% is the farthest corner: start there so the closing is visible from the first frame.
        aperture.animate([{ '--mission-r': '100%' }, { '--mission-r': '0%' }], { duration: 600, easing: 'cubic-bezier(.65,0,.35,1)', fill: 'forwards' });
        mark.animate([
            { opacity: 0, transform: 'scale(.94)' },
            { opacity: 1, transform: 'none' },
        ], { duration: 380, delay: 420, easing: 'cubic-bezier(.22,1,.36,1)', fill: 'forwards' });
    }

    /* Focus reactions */
    shell.addEventListener('focusin', (event) => {
        const name = event.target.getAttribute?.('name') || '';
        if (name === 'code') {
            shell.dataset.focus = 'code';
        } else if (name === 'email' || name === 'name') {
            shell.dataset.focus = 'email';
        } else if (name.startsWith('password') || name === 'recovery_code') {
            shell.dataset.focus = 'password';
        } else {
            shell.dataset.focus = '';
        }
    });
    shell.addEventListener('focusout', () => {
        requestAnimationFrame(() => {
            if (! shell.contains(document.activeElement)) {
                shell.dataset.focus = '';
            }
        });
    });

    window.addEventListener('pointermove', (event) => {
        ptr.tx = (event.clientX / vw) * 2 - 1;
        ptr.ty = (event.clientY / vh) * 2 - 1;
        if (card.contains(event.target)) {
            const rect = card.getBoundingClientRect();
            card.style.setProperty('--mx', `${event.clientX - rect.left}px`);
            card.style.setProperty('--my', `${event.clientY - rect.top}px`);
        }
    }, { passive: true });

    window.addEventListener('resize', () => {
        layout();
        if (! tween) {
            Object.assign(cam, targetFor(scene));
        }
    });

    // Back/forward cache: the page comes back mid-exit; show the card again.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            aperture?.getAnimations().forEach((animation) => animation.cancel());
            mark?.getAnimations().forEach((animation) => animation.cancel());
            if (aperture) {
                aperture.hidden = true;
            }
            showCard();
            store.remove(ENTER_KEY);
        }
    });

    /*
     * Livewire pages (plan signup, onboarding) morph the shell on every request:
     * put back what the scene owns, and glide to the new shot when the step changes.
     */
    new MutationObserver(() => {
        if (shell.dataset.missionBound !== '1') {
            shell.dataset.missionBound = '1';
        }
        if (! shell.dataset.side) {
            shell.dataset.side = sideFor();
        }
        const next = shell.dataset.scene;
        if (next && next !== scene && VIEWS[next]) {
            scene = next;
            layout();
            moveTo(targetFor(scene), reduced ? 0 : 1600, ease.io);
            if (! reduced) {
                card.querySelector('.auth-card-body')?.animate([
                    { opacity: 0, transform: 'translateY(10px)' },
                    { opacity: 1, transform: 'none' },
                ], { duration: 420, easing: 'cubic-bezier(.22,1,.36,1)' });
            }
        }
    }).observe(shell, { attributes: true, attributeFilter: ['data-scene', 'data-side', 'data-mission-bound'] });

    layout();
    Object.assign(cam, targetFor(scene));
    requestAnimationFrame(frame);
    start();

    if (message) {
        message.textContent = '';
    }
}

export function bootAuthMission() {
    document.querySelectorAll('.auth-shell-mission').forEach((shell) => mountMission(shell));
}

/**
 * After a successful sign-in the app layout starts on black (html.gc-enter, set in
 * layouts/base) showing the same mark the login iris closed on, then the stars
 * bloom and the dashboard assembles out of them.
 */
export async function bootAppEnter() {
    const html = document.documentElement;
    if (! html.classList.contains('gc-enter')) {
        return;
    }
    store.remove(ENTER_KEY);
    let handoff = { src: '', text: '' };
    try {
        handoff = { ...handoff, ...JSON.parse(store.get(ENTER_KEY + '-mark') || '{}') };
    } catch {
        // No handoff: the veil simply starts with the stars.
    }
    store.remove(ENTER_KEY + '-mark');

    if (document.querySelector('.auth-shell-mission') || reducedMotion()) {
        html.classList.remove('gc-enter');

        return;
    }

    const veil = document.createElement('div');
    veil.className = 'gc-enter-veil';
    veil.setAttribute('aria-hidden', 'true');
    const canvas = document.createElement('canvas');
    veil.appendChild(canvas);
    const markBox = document.createElement('div');
    markBox.className = 'gc-enter-mark';
    if (handoff.src) {
        const img = document.createElement('img');
        img.src = handoff.src;
        img.alt = '';
        markBox.appendChild(img);
    }
    if (handoff.text) {
        const text = document.createElement('span');
        text.textContent = handoff.text;
        markBox.appendChild(text);
    }
    veil.appendChild(markBox);
    document.body.appendChild(veil);

    const ctx = canvas.getContext('2d');
    const dpr = Math.min(window.devicePixelRatio || 1, 2);
    canvas.width = window.innerWidth * dpr;
    canvas.height = window.innerHeight * dpr;
    const stars = Array.from({ length: 260 }, () => ({ x: Math.random(), y: Math.random(), r: Math.random() * 1.2 + 0.3, a: Math.random() * 0.7 + 0.2 }));
    let running = true;
    let t0 = 0;
    const draw = (now) => {
        if (! running) {
            return;
        }
        t0 = t0 || now;
        const k = Math.min(1, (now - t0) / 700);
        const zoom = 1 + k * k * 0.6;
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        ctx.clearRect(0, 0, window.innerWidth, window.innerHeight);
        for (const s of stars) {
            ctx.fillStyle = `rgba(255,255,255,${s.a})`;
            ctx.beginPath();
            ctx.arc(window.innerWidth / 2 + (s.x - 0.5) * window.innerWidth * zoom, window.innerHeight / 2 + (s.y - 0.5) * window.innerHeight * zoom, s.r * (1 + k), 0, 6.283);
            ctx.fill();
        }
        requestAnimationFrame(draw);
    };

    const easing = 'cubic-bezier(.22,1,.36,1)';
    // One beat, everything together: the mark leaves, a brief star burst flies
    // past and the dashboard fades in underneath. No sequential pauses.
    const layers = [...document.body.children].filter((el) => el !== veil && ! ['SCRIPT', 'STYLE', 'TEMPLATE'].includes(el.tagName));
    html.classList.remove('gc-enter');
    requestAnimationFrame(draw);
    markBox.animate([{ opacity: 1, transform: 'none' }, { opacity: 0, transform: 'scale(1.08)' }], { duration: 360, easing: 'ease-in', fill: 'forwards' });
    canvas.animate([{ opacity: 0 }, { opacity: 0.9, offset: 0.35 }, { opacity: 0 }], { duration: 700, easing: 'ease-out', fill: 'forwards' });
    veil.animate([{ opacity: 1 }, { opacity: 0 }], { duration: 600, delay: 120, easing: 'cubic-bezier(.4,0,.2,1)', fill: 'forwards' });
    // Opacity only: a transform/filter on these wrappers would re-anchor the fixed top bar and sidebar.
    layers.forEach((el) => {
        el.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 500, easing, delay: 120, fill: 'backwards' });
    });
    const main = document.querySelector('main');
    if (main) {
        [...main.querySelectorAll(':scope > * > *')].slice(0, 10).forEach((el, i) => {
            el.animate([{ opacity: 0, transform: 'translateY(8px)' }, { opacity: 1, transform: 'none' }], { duration: 460, easing, delay: 160 + i * 40, fill: 'backwards' });
        });
    }
    await sleep(800);
    running = false;
    veil.remove();
}

/**
 * Sign-out: the inverse of bootAppEnter. The dashboard dims into the stars and an
 * iris closes on the GetCloud mark while /logout is posted with the current CSRF
 * token (the form's own token can be stale after wire:navigate or a rotated
 * session). Whatever the server answers, the person ends on /login, which opens
 * with its own iris.
 */
let exiting = false;

export function bootAppExit() {
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (! (form instanceof HTMLFormElement) || ! form.hasAttribute('data-logout')) {
            return;
        }
        event.preventDefault();
        if (exiting) {
            return;
        }
        exiting = true;
        signOut(form);
    }, true);
}

async function signOut(form) {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
        || form.querySelector('input[name="_token"]')?.value
        || '';
    const body = new FormData();
    body.set('_token', token);

    const request = fetch(form.action, {
        method: 'POST',
        body,
        credentials: 'same-origin',
        redirect: 'manual',
        headers: { 'X-CSRF-TOKEN': token, Accept: 'text/html' },
    }).catch(() => null);
    const timeout = new Promise((resolve) => setTimeout(resolve, 4000));

    const animation = reducedMotion() ? Promise.resolve() : playExit(form.dataset.exitLabel || '');
    await Promise.all([animation, Promise.race([request, timeout])]);

    window.location.assign('/login');
}

async function playExit(label) {
    const veil = document.createElement('div');
    veil.className = 'gc-exit-veil';
    veil.setAttribute('aria-hidden', 'true');
    const markBox = document.createElement('div');
    markBox.className = 'gc-enter-mark gc-exit-mark';
    const logo = document.querySelector('header a img');
    if (logo?.src) {
        const img = document.createElement('img');
        img.src = logo.src;
        img.alt = '';
        markBox.appendChild(img);
    }
    if (label) {
        const text = document.createElement('span');
        text.textContent = label;
        markBox.appendChild(text);
    }
    veil.appendChild(markBox);
    document.body.appendChild(veil);

    const main = document.querySelector('main');
    if (main) {
        // Opacity and blur on main only: the fixed top bar and sidebar stay anchored.
        main.animate([{ opacity: 1, filter: 'blur(0)' }, { opacity: 0, filter: 'blur(6px)' }], { duration: 380, easing: 'cubic-bezier(.4,0,1,1)', fill: 'forwards' });
    }
    veil.animate([{ '--mission-r': '100%' }, { '--mission-r': '0%' }], { duration: 620, delay: 120, easing: 'cubic-bezier(.65,0,.35,1)', fill: 'forwards' });
    markBox.animate([{ opacity: 0, transform: 'scale(.94)' }, { opacity: 1, transform: 'none' }], { duration: 380, delay: 520, easing: 'cubic-bezier(.22,1,.36,1)', fill: 'forwards' });
    await sleep(900);
}
