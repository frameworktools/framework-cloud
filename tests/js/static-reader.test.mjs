import test from 'node:test';
import assert from 'node:assert/strict';
import { profileNotice, safeArtifactUrl } from '../../resources/js/static-artifact-reader.js';
test('reader resource links reject scripts, traversal, controls, and protocol-relative URLs', () => {
 for (const value of ['javascript:alert(1)','data:text/html,<script>','//evil.test/x','../secret','x/../secret','https://x.test/\nfoo','\\evil\\x']) assert.equal(safeArtifactUrl(value),null,value);
 for (const value of ['figure.svg','report files/index.html','./report:2026.html','https://example.org/files/report.pdf','/d/key/raw']) assert.equal(safeArtifactUrl(value),value);
});

test('a profile claims summaries only for the columns that have them', () => {
 const table = summaries => ({ columns: [{ name: 'a', type: 'number', summary: summaries[0] }, { name: 'b', type: 'string', summary: summaries[1] }], rows: [], row_count: 0, total_rows: 1000, slice: { first: 0 } });
 assert.equal(profileNotice(table([{ count: 1000 }, { count: 1000 }]), 1000), 'Rows were not published. Column summaries cover all 1,000 rows.');
 assert.equal(profileNotice(table([{ count: 1000 }, undefined]), 1000), 'Rows were not published. Summaries of 1 of 2 columns cover all 1,000 rows.');
 assert.equal(profileNotice(table([undefined, undefined]), 1000), 'Rows and column summaries were not published.');
});
