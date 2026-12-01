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

    async function post(url, token, body, signal) {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ csrf_token: token, ...body }),
            signal,
        });
        const result = await response.json();
        if (!response.ok) {
            return { kind: 'error', error: result.error, status: response.status };
        }
        return result;
    }

    function mount(page) {
        const lifetime = new AbortController();
        const { signal } = lifetime;
        const find = selector => page.querySelector(selector);
        const listen = (element, type, callback) => element.addEventListener(type, callback, { signal });
        const calculation = find('[data-reckoner-calculate]');
        const expression = calculation.querySelector('input');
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
            tapeList.replaceChildren(...tape.map((entry, index) => {
                const item = document.createElement('li');
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn';
                button.dataset.reckonerTapeIndex = index;
                const source = document.createElement('span');
                source.textContent = entry.expression;
                const value = document.createElement('span');
                renderResult(value, entry);
                button.append(source, value);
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
            if (signal.aborted || version !== requestVersion || !source.trim()) {
                return;
            }

            let payload;
            try {
                payload = await post(reckonerEvaluate, reckonerCsrf, { expression: source }, signal);
            } catch {
                payload = { kind: 'error', error: reckonerRequestError };
            }
            if (signal.aborted || version !== requestVersion) {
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

        listen(tapeList, 'click', event => {
            const button = event.target.closest('[data-reckoner-tape-index]');
            if (button) {
                useExpression(tape[button.dataset.reckonerTapeIndex].expression);
            }
        });
        listen(expression, 'input', inputChanged);
        listen(calculation, 'submit', event => {
            event.preventDefault();
            evaluate(++requestVersion, true);
        });
        listen(copy, 'click', async () => {
            try {
                await navigator.clipboard.writeText(result.textContent);
                copyStatus.textContent = page.dataset.reckonerCopied;
            } catch {
                copyStatus.textContent = page.dataset.reckonerCopyError;
            }
        });

        for (const example of page.querySelectorAll('[data-reckoner-example]')) {
            listen(example, 'click', () => useExpression(example.dataset.reckonerExample));
        }

        const keypad = find('[data-reckoner-keypad]');
        keypad.open = globalThis.matchMedia(narrowScreen).matches;
        const operators = { '÷': '/', '×': '*', '−': '-' };
        for (const button of keypad.querySelectorAll('[data-reckoner-key]')) {
            listen(button, 'click', () => {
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

        listen(saveForm, 'submit', async event => {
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
                }, signal);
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
        return () => lifetime.abort();
    }

    function enhanceSheet(form) {
        const { reckonerId, reckonerCsrf, reckonerMaxLines, reckonerLineLabel, reckonerRequestError, reckonerSaved } = form.dataset;
        const revision = form.elements.revision;
        const body = form.querySelector('[data-reckoner-line-table] tbody');
        const add = form.querySelector('[data-reckoner-add-line]');
        const status = form.querySelector('[data-reckoner-sheet-status]');
        const maxLines = Number(reckonerMaxLines);
        const rows = [];
        let version = 0;
        let savedVersion = 0;
        let pending;
        let stale = false;

        function save() {
            if (pending || stale || version === savedVersion) {
                return pending;
            }
            const sentVersion = version;
            const lines = rows.map(row => row.source);
            pending = post(form.action, reckonerCsrf, {
                sheet_id: Number(reckonerId),
                revision: Number(revision.value),
                lines,
            }).then(payload => {
                if (payload.kind === 'error') {
                    stale = payload.status === 409;
                    status.textContent = payload.error || reckonerRequestError;
                    return;
                }
                revision.value = payload.revision;
                savedVersion = sentVersion;
                if (version === sentVersion) {
                    for (const [index, line] of payload.lines.entries()) {
                        renderResult(rows[index].result, line);
                        rows[index].sub.textContent = line.sub;
                    }
                    status.textContent = reckonerSaved;
                }
            }).catch(() => {
                status.textContent = reckonerRequestError;
            }).finally(() => {
                pending = undefined;
                if (!stale && version !== sentVersion) {
                    scheduleSave();
                }
            });
            return pending;
        }

        const scheduleSave = debounce(save, 200);
        function changed() {
            ++version;
            if (!stale) {
                status.textContent = '';
                scheduleSave();
            }
        }

        function renumber() {
            rows.forEach((row, index) => {
                const number = index + 1;
                row.element.cells[0].textContent = number;
                row.input.setAttribute('aria-label', `${reckonerLineLabel} ${number}`);
            });
            add.disabled = rows.length >= maxLines;
        }

        function focus(index) {
            const input = rows[index].input;
            input.focus();
            input.setSelectionRange(input.value.length, input.value.length);
        }

        function insert(index, { initial = false } = {}) {
            if (rows.length >= maxLines) {
                return;
            }
            const element = body.insertRow(index);
            const number = document.createElement('th');
            number.scope = 'row';
            element.append(number);
            const source = element.insertCell();
            source.dataset.reckonerSource = '""';
            const result = element.insertCell();
            const sub = document.createElement('div');
            sub.className = 'reckoner-sub';
            result.append(document.createElement('output'), sub);
            rows.splice(index, 0, editRow(element));
            renumber();
            focus(index);
            if (!initial) {
                changed();
            }
        }

        function editRow(element) {
            const cell = element.cells[1];
            const input = document.createElement('input');
            input.type = 'text';
            input.autocomplete = 'off';
            input.spellcheck = false;
            const row = {
                element,
                input,
                source: JSON.parse(cell.dataset.reckonerSource),
                result: element.querySelector('output'),
                sub: element.querySelector('.reckoner-sub'),
            };
            input.value = row.source;
            cell.replaceChildren(input);
            input.addEventListener('input', () => {
                row.source = input.value;
                changed();
            });
            input.addEventListener('keydown', event => {
                if (event.isComposing) {
                    return;
                }
                const index = rows.indexOf(row);
                if (event.key === 'Enter') {
                    event.preventDefault();
                    insert(index + 1);
                } else if (event.key === 'ArrowDown' && index < rows.length - 1) {
                    event.preventDefault();
                    focus(index + 1);
                } else if (event.key === 'ArrowUp' && index > 0) {
                    event.preventDefault();
                    focus(index - 1);
                } else if (event.key === 'Backspace' && input.value === '' && rows.length > 1) {
                    event.preventDefault();
                    rows.splice(index, 1);
                    element.remove();
                    renumber();
                    focus(Math.max(0, index - 1));
                    changed();
                }
            });
            return row;
        }

        for (const element of body.rows) {
            rows.push(editRow(element));
        }
        form.querySelector('[data-reckoner-textarea]').hidden = true;
        if (rows.length === 0) {
            insert(0, { initial: true });
        } else {
            renumber();
        }
        add.hidden = false;
        add.addEventListener('click', () => insert(rows.length));
        form.addEventListener('submit', event => {
            event.preventDefault();
            save();
        });

        return async function flush() {
            if (pending) {
                await pending;
            }
            await save();
            return savedVersion === version;
        };
    }

    function mountEditor(editor) {
        const form = editor.querySelector('[data-reckoner-sheet-form]');
        const flush = form && enhanceSheet(form);
        const link = editor.querySelector('[data-reckoner-copy-markdown]');
        const status = editor.querySelector('[data-reckoner-markdown-status]');
        link.addEventListener('click', async event => {
            if (!navigator.clipboard?.writeText || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
                return;
            }
            event.preventDefault();
            try {
                if (flush && !await flush()) {
                    status.textContent = editor.dataset.reckonerCopyError;
                    return;
                }
                const response = await fetch(link.href, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (!response.ok) {
                    throw new Error('Markdown request failed');
                }
                await navigator.clipboard.writeText(await response.text());
                status.textContent = editor.dataset.reckonerCopied;
            } catch {
                status.textContent = editor.dataset.reckonerCopyError;
            }
        });
    }

    globalThis.Reckoner = { debounce, tapePush, tapeLoad, renderResult };
    if (typeof document !== 'undefined') {
        const start = () => {
            document.querySelectorAll('[data-reckoner-evaluate]:not([data-reckoner-dock])').forEach(mount);
            let unmountDock;
            document.addEventListener('harbor:dock:panel-open', event => {
                if (event.detail?.id === 'reckoner.open') {
                    const panel = document.querySelector('[data-reckoner-dock]');
                    unmountDock?.();
                    unmountDock = panel ? mount(panel) : undefined;
                }
            });
            document.addEventListener('harbor:dock:panel-close', event => {
                if (event.detail?.id === 'reckoner.open') {
                    unmountDock?.();
                    unmountDock = undefined;
                }
            });
            const mounted = new WeakSet();
            const selector = '[data-reckoner-editor]';
            function mountOnce(editor) {
                if (!mounted.has(editor)) {
                    mounted.add(editor);
                    mountEditor(editor);
                }
            }
            document.querySelectorAll(selector).forEach(mountOnce);
            new MutationObserver(records => {
                for (const { addedNodes } of records) {
                    for (const node of addedNodes) {
                        if (node.nodeType !== Node.ELEMENT_NODE) {
                            continue;
                        }
                        if (node.matches(selector)) {
                            mountOnce(node);
                        }
                        node.querySelectorAll(selector).forEach(mountOnce);
                    }
                }
            }).observe(document.body, { childList: true, subtree: true });
        };
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', start);
        } else {
            start();
        }
    }
})();
