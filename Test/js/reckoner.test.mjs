import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const context = { setTimeout, clearTimeout };
const script = readFileSync(new URL('../../Assets/js/reckoner.js', import.meta.url), 'utf8');
runInNewContext(script, context);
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

test('enhancing an empty sheet creates one focused input without saving', async () => {
    let focused;
    let requests = 0;
    const element = tag => ({
        tag,
        dataset: {},
        children: [],
        append(...children) { this.children.push(...children); },
        replaceChildren(...children) { this.children = children; },
        addEventListener() {},
        setAttribute() {},
        setSelectionRange() {},
        focus() { focused = this; },
    });
    const body = {
        rows: [],
        insertRow(index) {
            const row = {
                cells: [],
                append(cell) { this.cells.push(cell); },
                insertCell() {
                    const cell = element('td');
                    this.append(cell);
                    return cell;
                },
                querySelector(selector) {
                    return this.cells[2].children[selector === 'output' ? 0 : 1];
                },
            };
            this.rows.splice(index, 0, row);
            return row;
        },
    };
    const formParts = new Map([
        ['[data-reckoner-line-table] tbody', body],
        ['[data-reckoner-add-line]', element('button')],
        ['[data-reckoner-sheet-status]', element('span')],
        ['[data-reckoner-textarea]', element('div')],
    ]);
    const form = {
        ...element('form'),
        dataset: { reckonerMaxLines: '200' },
        elements: { revision: { value: '1' } },
        querySelector: selector => formParts.get(selector),
    };
    const editor = {
        querySelector: selector => selector === '[data-reckoner-sheet-form]' ? form : element('span'),
    };
    runInNewContext(script, {
        document: {
            createElement: element,
            querySelectorAll: selector => selector === '[data-reckoner-editor]' ? [editor] : [],
            addEventListener() {},
        },
        MutationObserver: class { observe() {} },
        fetch: async () => { requests++; },
        setTimeout: (callback, delay) => setTimeout(callback, Math.min(delay, 1)),
        clearTimeout,
    });

    const inputs = body.rows.flatMap(row => row.cells[1].children);
    assert.equal(inputs.length, 1);
    assert.equal(inputs[0].tag, 'input');
    assert.equal(inputs[0].value, '');
    assert.equal(focused, inputs[0]);
    await new Promise(resolve => setTimeout(resolve, 15));
    assert.equal(requests, 0);
});
