import { initBayes } from './landing-bayes';
import { displayValue, tablePage } from './artifact-reader';
import csv from '../examples/homepage/penguins.csv?raw';
import pooled from '../examples/homepage/penguin-model-v1.json';
import adjusted from '../examples/homepage/penguin-model-v2.json';

const names = ['Adelie', 'Chinstrap', 'Gentoo'];
const palette = ['#2395df', '#ed932a', '#0bb49c'];
const rows = csv.trim().split('\n').slice(1).map(row => row.split(','));
const data = rows.map(([species,,,, length, mass,, year]) => {
    return [names.indexOf(species), Number(length), Number(mass), Number(year)];
}).filter(([, length, mass]) => length && mass);

export function initBackground(plot) {
    initBayes(plot, data);
}

export function initResults(root, setHidden) {
    const mounted = new WeakSet();
    let showModel;
    return (index, language) => {
        root.querySelectorAll('[data-output]').forEach(panel => {
            setHidden(panel, Number(panel.dataset.output) !== index);
        });
        if (index === 0) {
            showModel ??= initModel(root, data, names, palette);
            showModel(language);
            return;
        }
        const panel = root.querySelector(`[data-output="${index}"]`);
        if (!mounted.has(panel) && panel.querySelector('[data-table-values]')) {
            mountPreview(panel);
            mounted.add(panel);
        }
    };
}

function mountPreview(panel) {
    const table = JSON.parse(panel.querySelector('[data-table-values]').textContent);
    const search = panel.querySelector('[data-table-search]');
    const body = panel.querySelector('tbody');
    const scroller = body.closest('table').parentElement;
    function render() {
        const { rows } = tablePage(table, { query: search.value, pageSize: table.rows.length });
        body.replaceChildren();
        for (const row of rows) {
            const tr = body.insertRow();
            tr.className = 'h-9';
            row.forEach((value, index) => {
                const cell = tr.insertCell();
                cell.className = 'px-2 sm:px-4';
                if (table.columns[index].type === 'number') cell.classList.add('text-right', 'font-mono');
                cell.textContent = displayValue(value, 'full');
            });
        }
        if (!rows.length) {
            const empty = body.insertRow().insertCell();
            empty.colSpan = table.columns.length;
            empty.className = 'text-center text-slate-500';
            empty.textContent = 'No matching rows.';
        }
        scroller.scrollTop = 0;
    }
    search.addEventListener('input', render);
    render();
}

function initModel(root, data, names, palette) {
    const $ = selector => root.querySelector(selector);
    const chart = $('[data-chart]');
    const plot = chart.querySelector('svg');
    const tip = $('[data-tip]');
    const x = v => 34 + (v - 170) * 4.2;
    const y = v => 136 - (v - 2500) * .03;
    const modelLink = $('[data-model-link="r"]');
    let version = '2';

    function draw(fit) {
        const model = fit === '1' ? pooled : adjusted;
        root.querySelectorAll('[data-fit]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.fit === fit)));
        modelLink.href = modelLink.href.replace(/\/versions\/\d+$/, '/versions/' + fit);
        const coef = model.tables[0].rows.map(row => row[1]);
        let svg = '<g font-size="8" fill="currentColor">';
        for (let v = 3000; v <= 6000; v += 1000) {
            svg += `<path d="M34 ${y(v)}H290" stroke="currentColor" opacity=".18" stroke-dasharray="3 3"/><text x="27" y="${y(v)+3}" text-anchor="end">${v/1000} kg</text>`;
        }
        for (let v = 170; v <= 230; v += 10) svg += `<text x="${x(v)}" y="148" text-anchor="middle">${v}</text>`;
        svg += '<text x="160" y="164" text-anchor="middle">Flipper length (mm)</text></g>';
        data.forEach(([i,l,m],n) => {
            svg += `<circle data-n="${n}" cx="${x(l)}" cy="${y(m)}" r="2.15" opacity=".72" fill="${palette[i]}"/>`;
        });
        for (let i = 0; i < (model === pooled ? 1 : 3); i++) {
            const values = data.filter(r => model === pooled || r[0] === i).map(r => r[1]);
            const a = Math.min(...values), b = Math.max(...values);
            const predict = l => y(coef[0] + coef[1]*l + (i ? coef[i+1] : 0));
            svg += `<line pointer-events="none" x1="${x(a)}" x2="${x(b)}" y1="${predict(a)}" y2="${predict(b)}" stroke="${model === pooled ? 'currentColor' : palette[i]}" stroke-width="2" stroke-linecap="round"/>`;
        }
        plot.innerHTML = svg;
        tip.hidden = true;
    }

    root.querySelectorAll('[data-fit]').forEach(button => button.addEventListener('click', () => {
        version = button.dataset.fit;
        draw(version);
    }));
    function inspect(event) {
        const point = data[event.target.dataset.n];
        tip.hidden = !point;
        if (!point) return;
        const box = chart.getBoundingClientRect();
        tip.textContent = `${names[point[0]]} · ${point[1]} mm · ${point[2]} g`;
        tip.style.left = Math.max(0, Math.min(box.width-tip.offsetWidth, event.clientX-box.left-54)) + 'px';
        tip.style.top = (event.clientY-box.top-34) + 'px';
    }
    plot.addEventListener('pointermove', inspect);
    plot.addEventListener('pointerdown', inspect);
    plot.addEventListener('pointerleave', () => tip.hidden = true);
    return language => {
        $('[data-fit-tabs]').hidden = language !== 'r';
        root.querySelectorAll('[data-model-link]').forEach(link => {
            link.hidden = link.dataset.modelLink !== language;
        });
        draw(language === 'r' ? version : '2');
    };
}
