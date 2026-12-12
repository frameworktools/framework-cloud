import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { observationPositions } from '../../resources/js/landing-bayes.js';

const csv = readFileSync(new URL('../../resources/examples/homepage/penguins.csv', import.meta.url), 'utf8');
const rows = csv.trim().split('\n').slice(1).map(line => {
    const [species,,,, length, mass,, year] = line.split(',');
    return [species, Number(length), Number(mass), year];
}).filter(([, length, mass]) => length && mass);

test('the hover sample reaches both margins and stays inside the grid', () => {
    const dots = observationPositions(rows);
    assert.ok(dots.every(({ x, y }) => x > 0 && x < 1000 && y > 0 && y < 1000));
    for (const side of [dots.filter(d => d.x < 50), dots.filter(d => d.x > 950)]) {
        assert.ok(side.some(d => d.y > 250 && d.y < 550));
        assert.ok(side.some(d => d.y > 600));
    }
});

test('the three fixed SVG curves represent the complete penguin fit', () => {
    assert.equal(rows.length, 342);
    // Species-year means have between-group variance 14² and sampling variance 7²/n.
    const groups = Map.groupBy(rows, ([species, , , year]) => species + year);
    let precision = 0, weightedSum = 0;
    for (const group of groups.values()) {
        const mean = group.reduce((sum, row) => sum + row[1], 0) / group.length;
        const weight = 1 / (196 + 49 / group.length);
        precision += weight;
        weightedSum += weight * mean;
    }
    const html = readFileSync(new URL('../../resources/views/components/landing-sketches.blade.php', import.meta.url), 'utf8');
    function check(name, mean, sd) {
        const transform = html.match(new RegExp('data-' + name + ' transform="([^"]+)"'))[1];
        const [x, baseline, width, height] = transform.match(/[\d.]+/g).map(Number);
        assert.equal(baseline, 100);
        assert.ok(Math.abs(x - (mean - 161) * 20) < 0.001, name);
        assert.ok(Math.abs(width - sd / 5) < 0.00001, name);
        assert.ok(Math.abs(height - 4.1 / sd) < 0.00001, name);
    }
    check('prior', 184, 8.5);
    check('likelihood', weightedSum / precision, 1 / Math.sqrt(precision));
    precision += 1 / 8.5 ** 2;
    weightedSum += 184 / 8.5 ** 2;
    check('posterior', weightedSum / precision, 1 / Math.sqrt(precision));
});
