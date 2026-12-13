(() => {
    const layout = document.querySelector('.fi-simple-layout');
    if (!layout || layout.querySelector('.orbit-scene')) return;

    const scene = document.createElement('div');
    scene.className = 'orbit-scene';
    scene.innerHTML = '<video muted playsinline loop preload="none" poster="/images/orbits.webp" aria-hidden="true"></video>'
        + '<time title="Lokale tijd"><b></b><span></span></time>';
    layout.prepend(scene);
    const video = scene.querySelector('video');
    const clock = scene.querySelector('time');
    const motion = matchMedia('(prefers-reduced-motion: reduce)');
    const digits = n => String(n).padStart(2, '0');
    function tick() {
        const d = new Date();
        const hm = digits(d.getHours()) + ':' + digits(d.getMinutes());
        const seconds = digits(d.getSeconds());
        clock.dateTime = hm + ':' + seconds;
        clock.firstChild.textContent = hm;
        clock.lastChild.textContent = seconds;
        if (scene.isConnected) setTimeout(tick, 1005 - d.getMilliseconds());
    }

    // Positions in the 1280 × 720 reference frame, outside the orbit paths.
    const leds = [
        [51,170,1], [56,298,1], [96,98], [100,333], [104,385,1], [146,319,1],
        [146,340,1], [230,184], [312,133,1], [435,116,1], [591,109], [591,202,1],
        [629,128,1], [629,195], [629,394], [706,122], [706,282,1], [705,410],
        [743,296,1], [743,392], [781,310,1], [859,181], [857,383], [898,245,1],
        [896,379], [1015,162,1], [1011,395], [1054,276], [1051,374,1], [1171,311],
    ];
    leds.forEach(([x, y, warm]) => {
        const led = document.createElement('i');
        led.style.left = (x / 1280 * 100) + '%';
        led.style.top = (y / 720 * 100) + '%';
        if (warm) led.className = 'amber';
        scene.append(led);
        const duration = 3100 + Math.random() * 3500;
        led.animate([0, .04, .08, .11, .16, .62, .68, .71, .76].map((offset, i) => ({
            offset, opacity: i % 2 === 1 ? .9 : 0,
        })), { duration, delay: -Math.random() * duration, iterations: Infinity });
    });

    function playback() {
        const paused = document.hidden || motion.matches || layout.querySelector('.ambient-pause:checked');
        for (const effect of scene.getAnimations({ subtree: true })) {
            if (paused) effect.pause();
            else effect.play();
        }
        if (paused) {
            video.pause();
            return;
        }
        if (!video.src) video.src = '/images/orbits.mp4';
        video.play().catch(() => { /* Keep the poster on browsers without autoplay. */ });
    }

    layout.addEventListener('change', event => {
        if (event.target.matches('.ambient-pause')) playback();
    });
    document.addEventListener('visibilitychange', playback);
    motion.addEventListener('change', playback);
    tick();
    playback();
})();
