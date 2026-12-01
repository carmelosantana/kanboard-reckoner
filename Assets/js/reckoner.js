(() => {
    'use strict';

    const TAPE_KEY = 'reckoner.tape';
    const TAPE_MAX = 50;
    const narrowScreen = '(max-width: 40rem)';

    function debounce(fn, ms) {
        let timer;
        return function (...args) {
            clearTimeout(timer);
            timer = setTimeout(() => fn.apply(this, args), ms);
        };
    }

    function tapeLoad(storage) {
        try {
            const entries = JSON.parse(storage.getItem(TAPE_KEY));
            if (Array.isArray(entries) && entries.every(entry =>
                entry && typeof entry.expression === 'string' && typeof entry.text === 'string'
            )) {
                return entries.slice(0, TAPE_MAX);
            }
        } catch {
            // Storage can be disabled or contain an invalid value.
        }
        return [];
    }

    function tapePush(storage, entry) {
        const entries = [entry, ...tapeLoad(storage)].slice(0, TAPE_MAX);
        try {
            storage.setItem(TAPE_KEY, JSON.stringify(entries));
        } catch {
            // Return the updated tape even when it cannot be persisted.
        }
        return entries;
    }

    function renderResult(el, result) {
        el.textContent = result.kind === 'error' ? result.error : result.text ?? '';
    }

    async function post(url, token, body) {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ csrf_token: token, ...body }),
        });
        const result = await response.json();
        if (!response.ok) {
            return { kind: 'error', error: result.error };
        }
        return result;
    }

    function mount(page) {
        const find = selector => page.querySelector(selector);
        const expression = find('#reckoner-expression');
        const calculation = find('[data-reckoner-calculate]');
        const result = find('[data-reckoner-result]');
        const sub = find('[data-reckoner-sub]');
        const copy = find('[data-reckoner-copy]');
        const copyStatus = find('[data-reckoner-copy-status]');
        const tapeList = find('[data-reckoner-tape]');
        const emptyTape = find('[data-reckoner-empty]');
        const saveOptions = find('[data-reckoner-save-options]');
        const saveForm = find('[data-reckoner-save-form]');
        const saveStatus = find('[data-reckoner-save-status]');
        const savedSheet = find('[data-reckoner-saved-sheet]');
        const { reckonerEvaluate, reckonerSave, reckonerCsrf, reckonerRequestError } = page.dataset;
        const storage = {
            getItem: key => globalThis.localStorage.getItem(key),
            setItem: (key, value) => globalThis.localStorage.setItem(key, value),
        };
        let tape = tapeLoad(storage);
        let requestVersion = 0;

        const tapeStorage = {
            getItem: () => JSON.stringify(tape),
            setItem: (key, value) => storage.setItem(key, value),
        };

        function drawTape() {
            emptyTape.hidden = tape.length > 0;
            saveOptions.hidden = tape.length === 0;
            tapeList.replaceChildren(...tape.map(entry => {
                const item = document.createElement('li');
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn';
                const source = document.createElement('span');
                source.textContent = entry.expression;
                const value = document.createElement('span');
                renderResult(value, entry);
                button.append(source, value);
                button.addEventListener('click', () => useExpression(entry.expression));
                item.append(button);
                return item;
            }));
        }

        function show(payload) {
            renderResult(result, payload);
            sub.textContent = payload.sub ?? '';
            copy.disabled = !payload.kind || payload.kind === 'error';
        }

        async function evaluate(version, addToTape = false) {
            const source = expression.value;
            if (version !== requestVersion || !source.trim()) {
                return;
            }

            let payload;
            try {
                payload = await post(reckonerEvaluate, reckonerCsrf, { expression: source });
            } catch {
                payload = { kind: 'error', error: reckonerRequestError };
            }
            if (version !== requestVersion) {
                return;
            }
            show(payload);
            if (addToTape && payload.kind !== 'error') {
                tape = tapePush(tapeStorage, { expression: source, text: payload.text });
                drawTape();
            }
        }

        const preview = debounce(evaluate, 200);
        function inputChanged() {
            const version = ++requestVersion;
            show({});
            copyStatus.textContent = '';
            preview(version);
        }

        function useExpression(value) {
            expression.value = value;
            expression.focus();
            inputChanged();
        }

        expression.addEventListener('input', inputChanged);
        calculation.addEventListener('submit', event => {
            event.preventDefault();
            evaluate(++requestVersion, true);
        });
        copy.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(result.textContent);
                copyStatus.textContent = page.dataset.reckonerCopied;
            } catch {
                copyStatus.textContent = page.dataset.reckonerCopyError;
            }
        });

        for (const example of page.querySelectorAll('[data-reckoner-example]')) {
            example.addEventListener('click', () => useExpression(example.dataset.reckonerExample));
        }

        const keypad = find('[data-reckoner-keypad]');
        keypad.open = globalThis.matchMedia(narrowScreen).matches;
        const operators = { '÷': '/', '×': '*', '−': '-' };
        for (const button of keypad.querySelectorAll('[data-reckoner-key]')) {
            button.addEventListener('click', () => {
                const key = button.dataset.reckonerKey;
                if (key === '=') {
                    calculation.requestSubmit();
                    return;
                }

                const start = expression.selectionStart;
                const end = expression.selectionEnd;
                if (key === '⌫') {
                    const beforeCursor = Array.from(expression.value.slice(0, start)).at(-1) ?? '';
                    expression.setRangeText('', start === end ? start - beforeCursor.length : start, end, 'end');
                } else {
                    expression.setRangeText(operators[key] ?? key, start, end, 'end');
                }
                expression.focus();
                inputChanged();
            });
        }

        saveForm.addEventListener('submit', async event => {
            event.preventDefault();
            const submit = saveForm.querySelector('button[type="submit"]');
            const form = new FormData(saveForm);
            const ownerId = Number(form.get('owner_id'));
            if (submit.disabled || !Number.isSafeInteger(ownerId) || ownerId < 1 || tape.length === 0) {
                return;
            }

            submit.disabled = true;
            savedSheet.hidden = true;
            saveStatus.textContent = '';
            try {
                const payload = await post(reckonerSave, reckonerCsrf, {
                    [form.get('owner')]: ownerId,
                    title: form.get('title'),
                    lines: Array.from(tape, entry => entry.expression).reverse(),
                });
                if (payload.kind === 'error') {
                    saveStatus.textContent = payload.error || reckonerRequestError;
                    return;
                }
                savedSheet.href = payload.url;
                savedSheet.hidden = false;
                savedSheet.focus();
            } catch {
                saveStatus.textContent = reckonerRequestError;
            } finally {
                submit.disabled = false;
            }
        });

        drawTape();
    }

    globalThis.Reckoner = { debounce, tapePush, tapeLoad, renderResult };
    if (typeof document !== 'undefined') {
        const start = () => document.querySelectorAll('[data-reckoner-evaluate]').forEach(mount);
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', start);
        } else {
            start();
        }
    }
})();
