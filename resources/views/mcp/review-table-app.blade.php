{{-- Rendered inside an AI assistant's sandboxed frame. Expense text comes from outside, so rows are built with textContent only. --}}
<x-mcp::app :title="$title">
    <x-slot:head>
        <style>
            :root { color-scheme: light dark; }
            body {
                margin: 0; padding: 12px; font-size: 13px; line-height: 1.4;
                font-family: var(--font-sans, system-ui, sans-serif);
                color: var(--color-text-primary, CanvasText);
                background: var(--color-background-primary, transparent);
            }
            .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 8px; }
            .grow { flex: 1; }
            .muted { color: var(--color-text-secondary, GrayText); }
            h1 { font-size: 15px; margin: 0; }
            button, select {
                font: inherit; color: inherit; padding: 5px 10px; border-radius: 6px;
                border: 1px solid var(--color-border-primary, #8886); background: transparent;
            }
            button:not(:disabled) { cursor: pointer; }
            button:disabled { opacity: .5; }
            .scroll { overflow-x: auto; }
            table { width: 100%; border-collapse: collapse; }
            th, td { text-align: left; padding: 6px 8px; border-bottom: 1px solid var(--color-border-secondary, #8883); vertical-align: top; }
            th { font-weight: 600; white-space: nowrap; }
            .amount { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
            .nowrap { white-space: nowrap; }
            .description { min-width: 180px; overflow-wrap: anywhere; }
            [hidden] { display: none !important; }
        </style>
        <script type="module">
            createMcpApp(async (app) => {
                const el = (id) => document.getElementById(id);
                let filters = {};
                let data = null;
                let busy = false;
                let canMark = false;
                const selected = new Set();

                const say = (text) => { el('message').textContent = text; };

                const cell = (row, text, className) => {
                    const td = row.insertCell();
                    td.textContent = text ?? '';
                    if (className) td.className = className;
                    return td;
                };

                const updateControls = () => {
                    const none = busy || selected.size === 0;
                    el('mark').disabled = none;
                    el('unmark').disabled = none;
                    el('prev').disabled = busy || !data || data.page <= 1;
                    el('next').disabled = busy || !data || data.page >= data.pages;
                    el('reviewed').disabled = busy || !data;
                    el('all').disabled = busy;
                    el('all').checked = !!data && data.lines.length > 0 && selected.size === data.lines.length;
                };

                const render = () => {
                    selected.clear();
                    el('title').textContent = data.organisation.name;
                    const totals = Object.entries(data.matching_totals_by_currency).map(([c, t]) => `${c} ${t}`).join(', ');
                    el('summary').textContent = `${data.date_from} to ${data.date_to}: ${data.matching_lines} lines${totals ? `, ${totals}` : ''}`;
                    el('pages').textContent = `Page ${data.page} of ${data.pages}`;
                    el('actions').hidden = !canMark;
                    el('all-cell').hidden = !canMark;
                    el('reviewed').value = filters.reviewed ?? 'all';

                    const body = el('rows');
                    body.replaceChildren();
                    for (const line of data.lines) {
                        const row = body.insertRow();
                        if (canMark) {
                            const box = document.createElement('input');
                            box.type = 'checkbox';
                            box.setAttribute('aria-label', `Select ${line.description ?? 'line'}`);
                            box.addEventListener('change', () => {
                                box.checked ? selected.add(line.line_id) : selected.delete(line.line_id);
                                updateControls();
                            });
                            row.insertCell().append(box);
                        }
                        cell(row, line.date, 'nowrap');
                        cell(row, line.supplier);
                        cell(row, line.description, 'description');
                        cell(row, line.account);
                        cell(row, `${line.currency} ${line.amount}`, 'amount');
                        cell(row, line.invoiced_in_xero ? 'Invoiced' : line.needs_invoicing ? (line.invoice_to?.name ?? 'No customer yet') : '');
                        cell(row, line.reviewed ? 'Yes' : 'No');
                    }
                    el('empty').hidden = data.lines.length > 0;
                    updateControls();
                };

                const call = async (name, args) => {
                    const result = await app.callServerTool(name, args);
                    if (result.isError) throw new Error(result.content?.[0]?.text ?? 'Something went wrong.');
                    return result.structuredContent ?? JSON.parse(result.content[0].text);
                };

                const run = async (work) => {
                    if (busy) return;
                    busy = true;
                    updateControls();
                    try {
                        await work();
                    } catch (error) {
                        say(error.message);
                        el('reviewed').value = filters.reviewed ?? 'all';
                    } finally {
                        busy = false;
                        updateControls();
                    }
                };

                const load = async (changes) => {
                    const next = { ...filters, ...changes };
                    let loaded = await call('search_expense_lines', next);
                    // Marking the last lines on the last page can leave it empty.
                    if (loaded.lines.length === 0 && loaded.page > loaded.pages) {
                        next.page = loaded.pages;
                        loaded = await call('search_expense_lines', next);
                    }
                    filters = next;
                    data = loaded;
                    say('');
                    render();
                };

                const mark = (reviewed) => run(async () => {
                    const ids = [...selected];
                    await call('mark_lines_reviewed', { organisation: data.organisation.id, line_ids: ids, reviewed });
                    await load({});
                    say(`${ids.length} marked as ${reviewed ? 'reviewed' : 'not reviewed'}.`);
                });

                el('mark').addEventListener('click', () => mark(true));
                el('unmark').addEventListener('click', () => mark(false));
                el('prev').addEventListener('click', () => run(() => load({ page: data.page - 1 })));
                el('next').addEventListener('click', () => run(() => load({ page: data.page + 1 })));
                el('reviewed').addEventListener('change', (event) => run(() => load({ reviewed: event.target.value, page: 1 })));
                el('all').addEventListener('change', (event) => {
                    selected.clear();
                    for (const box of el('rows').querySelectorAll('input')) box.checked = event.target.checked;
                    if (event.target.checked) data.lines.forEach((line) => selected.add(line.line_id));
                    updateControls();
                });

                app.onToolInput((params) => { filters = { ...(params.arguments ?? {}) }; });
                app.onToolResult((result) => {
                    if (result.isError) {
                        say(result.content?.[0]?.text ?? 'Something went wrong.');
                        return;
                    }
                    data = result.structuredContent ?? JSON.parse(result.content[0].text);
                    canMark = data.can_mark_reviewed === true;
                    // Presets are relative to today; pin the dates that were actually shown.
                    filters = { ...filters, organisation: data.organisation.id, date_from: data.date_from, date_to: data.date_to };
                    say('');
                    render();
                });

                app.autoResize();
            });
        </script>
    </x-slot:head>

    <div class="bar">
        <div class="grow">
            <h1 id="title">{{ $title }}</h1>
            <div id="summary" class="muted"></div>
        </div>
        <label>{{ __('Reviewed') }}
            <select id="reviewed" disabled>
                <option value="all">{{ __('All') }}</option>
                <option value="no">{{ __('No') }}</option>
                <option value="yes">{{ __('Yes') }}</option>
            </select>
        </label>
    </div>

    <div class="scroll">
        <table>
            <thead>
                <tr>
                    <th id="all-cell" hidden><input type="checkbox" id="all" aria-label="{{ __('Select all on this page') }}"></th>
                    <th>{{ __('Date') }}</th>
                    <th>{{ __('Supplier') }}</th>
                    <th>{{ __('Description') }}</th>
                    <th>{{ __('Account') }}</th>
                    <th class="amount">{{ __('Amount') }}</th>
                    <th>{{ __('Invoice to') }}</th>
                    <th>{{ __('Reviewed?') }}</th>
                </tr>
            </thead>
            <tbody id="rows"></tbody>
        </table>
        <p id="empty" class="muted" hidden>{{ __('No lines match.') }}</p>
    </div>

    <div class="bar" style="margin: 8px 0 0">
        <span id="actions" hidden>
            <button type="button" id="mark" disabled>{{ __('Mark reviewed') }}</button>
            <button type="button" id="unmark" disabled>{{ __('Mark not reviewed') }}</button>
        </span>
        <span id="message" class="muted grow" role="status">{{ __('Loading…') }}</span>
        <span id="pages" class="muted"></span>
        <button type="button" id="prev" disabled>{{ __('Previous') }}</button>
        <button type="button" id="next" disabled>{{ __('Next') }}</button>
    </div>
</x-mcp::app>
