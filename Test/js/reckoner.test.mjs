import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const context = { setTimeout, clearTimeout };
runInNewContext(readFileSync(new URL('../../Assets/js/reckoner.js', import.meta.url), 'utf8'), context);
const { debounce, tapePush, tapeLoad, renderResult } = context.Reckoner;

test('tape keeps the newest 50 entries first', () => {
    const items = new Map();
    const storage = { getItem: key => items.get(key), setItem: (key, value) => items.set(key, value) };
    for (let i = 1; i <= 55; i++) {
        tapePush(storage, { expression: String(i), text: String(i) });
    }
    assert.ok(items.has('reckoner.tape'));
    assert.deepEqual(Array.from(tapeLoad(storage), entry => entry.expression),
        Array.from({ length: 50 }, (_, i) => String(55 - i)));
});

test('unavailable, missing or corrupt storage produces an empty tape', () => {
    for (const getItem of [
        () => { throw new Error('blocked'); },
        () => null,
        () => '{bad',
        () => '{}',
        () => '[null]',
    ]) {
        assert.equal(tapeLoad({ getItem }).length, 0);
    }
});

test('result and error are assigned as plain text', () => {
    const payload = '<img src=x onerror=alert(1)>';
    const element = {
        children: [],
        set innerHTML(value) { this.children.push(value); },
    };
    for (const result of [{ kind: 'number', text: payload }, { kind: 'error', error: payload }]) {
        renderResult(element, result);
        assert.equal(element.textContent, payload);
        assert.equal(element.children.length, 0);
    }
});

test('debounce calls only the last invocation and preserves its receiver', async () => {
    const calls = [];
    const target = {
        invoke: debounce(function (value) { calls.push([this, value]); }, 1),
    };
    target.invoke('old');
    target.invoke('new');
    await new Promise(resolve => setTimeout(resolve, 15));
    assert.deepEqual(calls, [[target, 'new']]);
});
