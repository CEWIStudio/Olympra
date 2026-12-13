(() => {
    const layout = document.querySelector('.fi-simple-layout');
    if (!layout || layout.querySelector('.orbit-scene')) return;

    const scene = document.createElement('div');
    scene.className = 'orbit-scene';
    scene.innerHTML = '<video muted playsinline loop preload="none" poster="/images/orbits.webp?v=datahall1" aria-hidden="true"></video>'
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

    function playback() {
        const paused = document.hidden || motion.matches || layout.querySelector('.ambient-pause:checked');
        if (paused) {
            video.pause();
            return;
        }
        if (!video.src) video.src = '/images/orbits.mp4?v=datahall1';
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
