// Use flipper-length percentiles so the sparse tails reach both margins.
// Jitter vertically by original row index to keep the dots stable on resize.
export function observationPositions(data) {
    return data.map(([, length], i) => ({ length, i }))
        .sort((a, b) => a.length - b.length)
        .filter((_, rank) => rank % 3 === 0)
        .map(({ i }, rank, sample) => ({
            x: 1000 * (rank + 0.5) / sample.length,
            y: 20 + (i * 618.034 % 960),
        }));
}

export function initBayes(plot, data) {
    const hero = plot.parentElement;
    const layer = plot.querySelector('[data-observations]');
    const copy = hero.querySelector('[data-hero-copy]');
    const hover = window.matchMedia('(hover: hover) and (pointer: fine)');

    function prepareDots() {
        for (const { x, y } of observationPositions(data)) {
            const dot = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
            dot.setAttribute('cx', x);
            dot.setAttribute('cy', y);
            dot.setAttribute('r', '.1');
            dot.setAttribute('vector-effect', 'non-scaling-stroke');
            layer.append(dot);
        }
    }

    // Mask the copy itself, leaving the margins on both sides interactive.
    const layout = new ResizeObserver(() => {
        const bounds = layer.getBoundingClientRect();
        const text = copy.getBoundingClientRect();
        const left = text.left - bounds.left;
        const right = text.right - bounds.left;
        const bottom = text.bottom - bounds.top;
        layer.style.maskComposite = 'intersect, add, add';
        layer.style.maskImage = [
            'radial-gradient(circle at var(--lens, center), black 60px, transparent 180px)',
            `linear-gradient(to right, black ${left - 32}px, transparent ${left - 12}px, transparent ${right + 12}px, black ${right + 32}px)`,
            `linear-gradient(transparent ${bottom + 12}px, black ${bottom + 32}px)`,
        ].join(', ');
    });
    layout.observe(layer);
    layout.observe(copy);

    function hideDots() {
        layer.style.opacity = '0';
    }

    function track(event) {
        if (!hover.matches || event.pointerType !== 'mouse') return;
        const bounds = layer.getBoundingClientRect();
        if (event.clientY < bounds.top) return hideDots();
        if (!layer.childElementCount) prepareDots();
        layer.style.setProperty('--lens', `${event.clientX - bounds.left}px ${event.clientY - bounds.top}px`);
        layer.style.opacity = '1';
    }

    hero.addEventListener('pointermove', track);
    hero.addEventListener('pointerleave', hideDots);
    hero.addEventListener('pointercancel', hideDots);
    hover.addEventListener('change', hideDots);
    window.addEventListener('blur', hideDots);
}
