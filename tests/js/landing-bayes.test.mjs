import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { anchoredCurve, flipperUpdates, orderObservations, progressAfterMove } from '../../resources/js/landing-bayes.js';

test('relative motion adjusts the last fit and reverses immediately at either limit', () => {
    assert.equal(progressAfterMove(0.5, 0, 800), 0.5);
    assert.equal(progressAfterMove(0.5, 100, 800), 0.75);
    assert.equal(progressAfterMove(0.5, -100, 800), 0.25);
    assert.equal(progressAfterMove(0.75, 200, 800), 1);
    assert.equal(progressAfterMove(1, -20, 800), 0.95);
    assert.equal(progressAfterMove(0.25, -200, 800), 0);
    assert.equal(progressAfterMove(0, 20, 800), 0.05);
});

test('measurements within a species-year share the group variance', () => {
    const updates = flipperUpdates([[0, 180, 3000, 2007], [0, 190, 3500, 2007]]);
    assert.equal(updates[1].likelihood.mean, 185);
    assert.ok(Math.abs(updates[1].likelihood.sd ** 2 - (196 + 49 / 2)) < 1e-10);
    assert.ok(updates[1].posterior.sd < updates[0].posterior.sd);
});

test('all 342 measurements give the same fit as the full covariance calculation, regardless of replay order', () => {
    const csv = readFileSync(new URL('../../resources/examples/homepage/penguins.csv', import.meta.url), 'utf8');
    const rows = csv.trim().split('\n').slice(1).map(line => {
        const [species,,,, length, mass,, year] = line.split(',');
        return [['Adelie', 'Chinstrap', 'Gentoo'].indexOf(species), Number(length), Number(mass), Number(year)];
    }).filter(([, length, mass]) => length && mass);
    assert.equal(rows.length, 342);
    const replay = orderObservations(rows);
    assert.equal(replay.length, rows.length);
    assert.deepEqual(new Set(replay), new Set(rows));
    assert.equal(new Set(replay.slice(0, 18).map(row => row[0])).size, 3);
    const fits = flipperUpdates(replay);
    for (const key of ['likelihood', 'posterior']) {
        const opening = fits[17][key], final = fits.at(-1)[key];
        const curve = progress => anchoredCurve(opening, final, progress);
        assert.equal(curve(0).sd, opening.sd);
        assert.deepEqual(curve(1), final);
        for (let i = 1; i <= 100; i++) {
            assert.equal(curve(i / 100).mean, final.mean);
            assert.ok(curve(i / 100).sd < curve((i - 1) / 100).sd);
        }
    }
    // Reference fit with covariance 49 I + 196 Z Z', Z indicating species-year.
    for (const sequence of [rows, [...rows].reverse(), replay]) {
        const { likelihood, posterior } = flipperUpdates(sequence).at(-1);
        assert.ok(Math.abs(likelihood.mean - 201.00757008) < 1e-7);
        assert.ok(Math.abs(likelihood.sd - 4.68409601) < 1e-7);
        assert.ok(Math.abs(posterior.mean - 197.04583377) < 1e-7);
        assert.ok(Math.abs(posterior.sd - 4.10242428) < 1e-7);
    }
});
