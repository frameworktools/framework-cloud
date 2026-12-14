import { initBayes } from './landing-bayes';
import { displayValue, tablePage } from './artifact-reader';
import csv from '../examples/homepage/penguins.csv?raw';
import axes from '../examples/homepage/plots/axes.json';

const names = ['Adelie', 'Chinstrap', 'Gentoo'];
const rows = csv.trim().split('\n').slice(1).map(row => row.split(','));
const data = rows.map(([species,,,, length, mass]) => {
    return [names.indexOf(species), Number(length), Number(mass)];
}).filter(([, length, mass]) => length && mass);

export function initBackground(plot) {
    initBayes(plot, data);
}

export function initResults(root, setHidden) {
    const mounted = new WeakSet();
    let showPlot, showModel;
    return (index, language) => {
        root.querySelectorAll('[data-output]').forEach(panel => {
            setHidden(panel, Number(panel.dataset.output) !== index);
        });
        if (index === 0) {
            showPlot ??= initPlot(root);
            showPlot(language);
            return;
        }
        if (index === 1) {
            showModel ??= initModel(root);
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

function initModel(root) {
    const $ = selector => root.querySelector(selector);
    const modelLink = $('[data-model-link="r"]');
    let version = '2';

    function showTable(key) {
        root.querySelectorAll('[data-model-table]').forEach(table => {
            table.hidden = table.dataset.modelTable !== key;
        });
    }

    root.querySelectorAll('[data-fit]').forEach(button => button.addEventListener('click', () => {
        version = button.dataset.fit;
        root.querySelectorAll('[data-fit]').forEach(tab => tab.setAttribute('aria-pressed', String(tab === button)));
        modelLink.href = modelLink.href.replace(/\/versions\/\d+$/, '/versions/' + version);
        showTable('r' + version);
    }));
    return language => {
        $('[data-fit-tabs]').hidden = language !== 'r';
        root.querySelectorAll('[data-model-link]').forEach(link => {
            link.hidden = link.dataset.modelLink !== language;
        });
        showTable(language === 'r' ? 'r' + version : language);
    };
}

function initPlot(root) {
    const chart = root.querySelector('[data-chart]');
    const plot = chart.querySelector('img');
    const tip = chart.querySelector('[data-tip]');
    let points;

    function inspect(event) {
        const bounds = plot.getBoundingClientRect();
        const x = event.clientX - bounds.left, y = event.clientY - bounds.top;
        let nearest = event.pointerType === 'touch' ? 12 : 4;
        let point;
        points.forEach(([px, py], i) => {
            const distance = Math.hypot(x - px * bounds.width, y - py * bounds.height);
            if (distance < nearest) {
                nearest = distance;
                point = data[i];
            }
        });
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
    return key => {
        root.querySelectorAll('[data-plot-link]').forEach(link => {
            link.hidden = link.dataset.plotLink !== key;
        });
        // Keep the exports intact. Project the same observations onto their axes for inspection.
        const { x, y } = axes[key];
        plot.src = new URL(`../examples/homepage/plots/${key}.svg`, import.meta.url).href;
        points = data.map(([, length, mass]) => [x[0] * length + x[1], y[0] * mass + y[1]]);
        tip.hidden = true;
    };
}
