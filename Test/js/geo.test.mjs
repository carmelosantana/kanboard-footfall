import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const script = readFileSync(new URL('../../Assets/js/footfall-admin.js', import.meta.url), 'utf8');

function loadAdmin() {
    const sandbox = {
        document: { addEventListener() {}, querySelector() { return null; } },
        __FOOTFALL_TEST__: true,
    };
    runInNewContext(script, sandbox);
    return sandbox.__footfallAdminTest;
}

test('formats transferred bytes in MB to one decimal', () => {
    const { megabytes } = loadAdmin();
    assert.equal(megabytes(4166653), '4.0');
    assert.equal(megabytes(0), '0.0');
});

test('marks download as the current step and preflight as done', () => {
    const { stepMarks } = loadAdmin();
    assert.deepEqual({ ...stepMarks({ status: 'running', step: 'download' }) }, {
        preflight: 'done', download: 'now', decompress: 'todo', verify: 'todo', activate: 'todo',
    });
});

test('waits at least 400 ms between tick requests after the previous call returns', () => {
    const { nextDelay } = loadAdmin();
    assert.equal(nextDelay(1000, 1000), 400);
    assert.equal(nextDelay(1000, 1800), 400);
    assert.ok(nextDelay(1000, 900) >= 400);
});
