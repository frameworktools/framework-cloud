// Illustrative normal random-effects model, in mm. Each species-year group has
// a mean drawn from N(mu, 14²); individual flipper lengths vary with SD 7.
// The prior for mu is N(184, 8.5²). These are fixed assumptions for the demo.
const prior = { mean: 184, sd: 8.5 };
const observationX = mm => (mm - 170) * 1000 / 63;
// Center a 55 mm window on the prior. Its tails meet the divider just
// beyond three standard deviations, while the other curves have room to spread.
const densitySpan = 55;
const densityMin = prior.mean - densitySpan / 2;
const densityScale = 1000 / densitySpan;

export function flipperUpdates(rows) {
    const groups = new Map();
    const priorPrecision = 1 / prior.sd ** 2;
    return rows.map(([species, length, , year]) => {
        const key = `${species}-${year}`;
        const group = groups.get(key) ?? { sum: 0, count: 0 };
        group.sum += length;
        group.count++;
        groups.set(key, group);

        // Integrate out each group mean. Its sample mean has variance
        // 14² + 7²/n, so a large group cannot dominate the other groups.
        let precision = 0, total = 0;
        for (const { sum, count } of groups.values()) {
            const weight = 1 / (14 ** 2 + 7 ** 2 / count);
            precision += weight;
            total += weight * sum / count;
        }
        const posteriorPrecision = priorPrecision + precision;
        return {
            likelihood: { mean: total / precision, sd: 1 / Math.sqrt(precision) },
            posterior: {
                mean: (total + prior.mean * priorPrecision) / posteriorPrecision,
                sd: 1 / Math.sqrt(posteriorPrecision),
            },
        };
    });
}

// Mix all three species in the opening year. Stagger subsequent groups,
// alternating longer (Gentoo) and shorter (Adelie) flippers. Each group
// arrives over two waves, so the next one starts halfway through.
export function orderObservations(data) {
    const groups = new Map();
    for (const row of data) {
        const [species, , , year] = row;
        const rank = year * 3 + [1, 2, 0][species];
        if (!groups.has(rank)) groups.set(rank, []);
        groups.get(rank).push(row);
    }
    return [...groups.keys()].sort((a, b) => a - b)
        .flatMap((key, i) => {
            const group = groups.get(key);
            const start = Math.max(0, i - 2);
            return group.map((row, j) => ({ row, time: start + 2 * j / group.length }));
        })
        .sort((a, b) => a.time - b.time)
        .map(({ row }) => row);
}

// Choose vertical jitter only. Early points favor open, visible gaps. Later
// points use the full canvas, including the masked and covered regions.
function observationHeights(rows, layer, copy, card) {
    const bounds = layer.getBoundingClientRect();
    const text = copy.getBoundingClientRect();
    const demo = card.getBoundingClientRect();
    const placed = [];
    return rows.map(([, length], i) => {
        const y = (i * 618.034 + 347) % 1000;
        if (i >= 48) return y;
        const left = bounds.left + bounds.width * observationX(length) / 1000;
        let best = y, bestScore = -Infinity;
        for (let j = 0; j < 24; j++) {
            const candidate = (y + j * 414.214) % 1000;
            const top = bounds.top + bounds.height * candidate / 1000;
            const distance = rect => Math.max(rect.left - left, left - rect.right, rect.top - top, top - rect.bottom);
            const margin = Math.min(top - Math.max(0, bounds.top), Math.min(innerHeight, bounds.bottom) - top);
            const spacing = placed.reduce((d, p) => Math.min(d, Math.hypot(left - p.left, top - p.top)), 64);
            const score = spacing + Math.min(48, distance(text)) - (distance(demo) < 10 || margin < 8 ? 200 : 0);
            if (score > bestScore) {
                bestScore = score;
                best = candidate;
            }
        }
        placed.push({ left, top: bounds.top + bounds.height * best / 1000 });
        return best;
    });
}

// Half a strip of travel covers the full range, regardless of where it starts.
export function progressAfterMove(current, deltaX, width) {
    return Math.min(1, Math.max(0, current + 2 * deltaX / width));
}

// Anchor the illustration at the full-data means. Interpolate the spread
// between the opening and final fits so a new group never jolts a peak.
export function anchoredCurve(opening, final, progress) {
    return { mean: final.mean, sd: opening.sd + progress * (final.sd - opening.sd) };
}

export function initBayes(plot, data) {
    const rows = orderObservations(data);
    const initial = Math.min(18, rows.length);
    const fits = flipperUpdates(rows);
    const opening = fits[initial - 1];
    const final = fits.at(-1);
    const hero = plot.parentElement;
    const transform = ({ mean, sd }) =>
        `translate(${(mean - densityMin) * densityScale}px, 100px) scale(${sd * densityScale / 100}, ${4.1 / sd})`;
    const likelihood = plot.querySelector('[data-likelihood]');
    const posterior = plot.querySelector('[data-posterior]');
    plot.querySelector('[data-prior]').style.transform = transform(prior);

    // Vertical position is jitter only. Every measured x contributes, even
    // where the opaque example card covers the background.
    const layer = plot.querySelector('[data-observations]');
    // Keep the copy and a margin around it clear, even when the links wrap.
    const copy = hero.querySelector('[data-hero-copy]');
    const card = hero.querySelector('[data-landing-demo]');
    const density = plot.querySelector('[data-density]');
    const layout = new ResizeObserver(() => {
        const bounds = layer.getBoundingClientRect();
        const text = copy.getBoundingClientRect();
        density.style.setProperty('--prior-width', `${card.getBoundingClientRect().left - bounds.left + 100}px`);
        const edge = (direction, from, to) =>
            `linear-gradient(to ${direction}, black ${from - 56}px, transparent ${from - 24}px, transparent ${to + 24}px, black ${to + 56}px)`;
        // Intersect the pointer's soft circle with the clear area outside the copy.
        layer.style.maskComposite = 'intersect, add, add';
        layer.style.maskImage = [
            'radial-gradient(circle at var(--lens, center), black 60px, transparent 180px)',
            edge('right', text.left - bounds.left, text.right - bounds.left),
            edge('bottom', text.top - bounds.top, text.bottom - bounds.top),
        ].join(', ');
    });
    layout.observe(copy);
    layout.observe(plot);
    layout.observe(card);

    function render(progress) {
        likelihood.style.transform = transform(anchoredCurve(opening.likelihood, final.likelihood, progress));
        posterior.style.transform = transform(anchoredCurve(opening.posterior, final.posterior, progress));
    }
    const hover = window.matchMedia('(hover: hover) and (pointer: fine)');
    // Begin with the broadest fit on desktop. Touch devices show the final fit.
    let current = hover.matches ? 0 : 1;
    render(current);

    // Build the decorative sample only on the first desktop hover. Every
    // observation still contributes to the fit, including the hidden ones.
    const dots = [];
    function prepareHover() {
        // Leave the initial fit unanimated on page load.
        for (const curve of [likelihood, posterior]) {
            curve.classList.add('motion-safe:transition-transform', 'motion-safe:duration-100');
        }
        const sample = rows.filter((_, i) => i % 2 === 0);
        const heights = observationHeights(sample, layer, copy, card);
        sample.forEach(([, length], i) => {
            const dot = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
            dot.setAttribute('cx', observationX(length));
            dot.setAttribute('cy', heights[i]);
            dot.setAttribute('r', '.1');
            dot.setAttribute('vector-effect', 'non-scaling-stroke');
            dot.setAttribute('opacity', 0);
            dots.push(dot);
        });
        layer.append(...dots);
    }

    let visible = 0;
    let previousX = null;
    function hideDots() {
        previousX = null;
        layer.style.opacity = '0';
    }

    function track(event) {
        if (!hover.matches || event.pointerType !== 'mouse') return;
        if (!dots.length) prepareHover();
        const bounds = hero.getBoundingClientRect();
        const strip = density.getBoundingClientRect();
        const { clientX: x, clientY: y } = event;
        layer.style.setProperty('--lens', `${x - bounds.left}px ${y - bounds.top}px`);
        layer.style.opacity = '1';

        // Entering the strip establishes a new origin without changing the fit.
        const inside = x >= strip.left && x <= strip.right && y >= strip.top && y <= strip.bottom;
        if (inside && previousX !== null) {
            const next = progressAfterMove(current, x - previousX, strip.width);
            if (next !== current) {
                current = next;
                render(current);
            }
        }
        previousX = inside ? x : null;

        const count = initial + Math.round(current * (rows.length - initial));
        // Away from the strip the lens can reveal any nearby observation.
        const target = inside ? Math.ceil(count / 2) : dots.length;
        while (visible < target) dots[visible++].setAttribute('opacity', 0.22);
        while (visible > target) dots[--visible].setAttribute('opacity', 0);
    }

    hero.addEventListener('pointerenter', track);
    hero.addEventListener('pointermove', track);
    hero.addEventListener('pointerleave', hideDots);
    hero.addEventListener('pointercancel', hideDots);
    hover.addEventListener('change', hideDots);
    window.addEventListener('blur', hideDots);
}
