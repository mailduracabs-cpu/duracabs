/* DuraCabs admin mobile v1: decorate existing cells; never clone/move form controls. */
(() => {
    'use strict';
    if (window.DuraAdminMobile) { window.DuraAdminMobile.refresh(); return; }
    const media = window.matchMedia('(max-width: 1023px)');
    let frame = 0;
    let observer;
    let tableNumber = 0;
    document.documentElement.classList.add('dc-mobile-admin');

    function set(node, name, value) {
        if (node.getAttribute(name) !== value) node.setAttribute(name, value);
    }
    function explicitHidden(cell) {
        return cell.hidden || /display\s*:\s*none/i.test(cell.getAttribute('style') || '');
    }
    function labelFor(header, index, count) {
        const labelNode = header.querySelector('.fi-ta-header-cell-label');
        const text = (labelNode ? labelNode.textContent : header.textContent || '').replace(/\s+/g, ' ').trim();
        if (header.querySelector('input[type="checkbox"]')) return 'Select';
        if (text) return text;
        return index === count - 1 ? 'Actions' : `Details ${index + 1}`;
    }
    function scrollFallback(table) {
        if (table.classList.contains('dc-mobile-cards')) table.classList.remove('dc-mobile-cards');
        const parent = table.parentElement;
        if (parent && !parent.matches('form, body') && !parent.classList.contains('dc-mobile-table-scroll')) parent.classList.add('dc-mobile-table-scroll');
    }
    function decorate(table) {
        if (!media.matches) { if (table.classList.contains('dc-mobile-cards')) table.classList.remove('dc-mobile-cards'); return; }
        if (table.matches('[role="presentation"], [data-dc-mobile="native"]')) { scrollFallback(table); return; }
        const heads = table.tHead ? [...table.tHead.rows] : [];
        const rows = [...table.tBodies].flatMap(body => [...body.rows]);
        if (heads.length !== 1 || !heads[0].cells.length ||
            [...heads[0].cells].some(cell => cell.colSpan !== 1 || cell.rowSpan !== 1) ||
            (table.tFoot && table.tFoot.rows.length)) { scrollFallback(table); return; }
        const headers = [...heads[0].cells];
        const emptyRow = row => row.cells.length === 1 && row.cells[0].colSpan > 1 &&
            (row.querySelector('.fi-ta-empty-state') || rows.length === 1);
        if (rows.some(row => !emptyRow(row) && (row.cells.length !== headers.length ||
            [...row.cells].some(cell => cell.colSpan !== 1 || cell.rowSpan !== 1)))) {
            scrollFallback(table); return;
        }
        if (!table.dataset.dcMobileId) set(table, 'data-dc-mobile-id', String(++tableNumber));
        const labels = headers.map((header, index) => {
            if (!header.id) header.id = `dc-mobile-th-${table.dataset.dcMobileId}-${index}`;
            if (!header.hasAttribute('role')) set(header, 'role', 'columnheader');
            if (!header.hasAttribute('scope')) set(header, 'scope', 'col');
            return labelFor(header, index, headers.length);
        });
        if (!table.hasAttribute('role')) set(table, 'role', 'table');
        for (const row of rows) {
            if (!row.hasAttribute('role')) set(row, 'role', 'row');
            if (emptyRow(row)) {
                set(row.cells[0], 'data-dc-mobile-kind', 'empty');
                continue;
            }
            [...row.cells].forEach((cell, index) => {
                set(cell, 'data-dc-mobile-label', labels[index]);
                set(cell, 'headers', headers[index].id);
                if (!cell.hasAttribute('role')) set(cell, 'role', 'cell');
                const kind = cell.querySelector('.fi-ta-actions') || labels[index] === 'Actions' ? 'actions'
                    : cell.querySelector('input[type="checkbox"]') && index === 0 ? 'select' : 'value';
                set(cell, 'data-dc-mobile-kind', kind);
                const text = (cell.textContent || '').replace(/\s+/g, ' ').trim();
                const name = labels[index].toLowerCase();
                const layout = kind === 'select' ? 'select'
                    : cell.querySelector('.dc-payment-summary') ? 'payment'
                    : /^(vehicle|car details|car)$/.test(name) ? 'vehicle'
                    : /address|notes?|remarks?|description|reason|message/.test(name)
                        || text.length > 150 || cell.querySelector('textarea, pre, table, img, video, iframe') ? 'wide'
                    : 'short';
                set(cell, 'data-dc-mobile-compact', layout);
                // Respect explicit Alpine/user visibility; CSS reveals only responsive column hiding.
                set(cell, 'data-dc-mobile-explicit-hidden', explicitHidden(cell) ? 'true' : 'false');
            });
        }
        if (!table.classList.contains('dc-mobile-cards')) table.classList.add('dc-mobile-cards');
    }
    function containDropdowns() {
        if (!media.matches) return;
        document.querySelectorAll('.fi-dropdown-panel').forEach(panel => {
            if (!(panel instanceof HTMLElement) || panel.hidden || panel.getClientRects().length === 0) return;
            // Filament/Floating UI positions panels with transform. The independent CSS
            // translate property safely nudges an open panel without replacing that transform.
            const edge = 8;
            const rect = panel.getBoundingClientRect();
            const currentShift = Number.parseFloat(panel.style.translate) || 0;
            const originalLeft = rect.left - currentShift;
            const originalRight = rect.right - currentShift;
            let shift = 0;
            if (rect.width <= window.innerWidth - edge * 2) {
                if (originalLeft < edge) shift = edge - originalLeft;
                else if (originalRight > window.innerWidth - edge) shift = window.innerWidth - edge - originalRight;
            }
            const value = `${Math.round(shift)}px 0px`;
            if (panel.style.translate !== value) panel.style.translate = value;
        });
    }
    function refresh() {
        frame = 0;
        document.documentElement.classList.add('dc-mobile-admin');
        document.querySelectorAll('.fi-ta-table, .fi-main table, .fi-modal table, .pm-table').forEach(decorate);
        containDropdowns();
    }
    function schedule() {
        if (!frame) frame = window.requestAnimationFrame(refresh);
    }
    function observe() {
        observer?.disconnect();
        if (!document.body) return;
        observer = new MutationObserver(records => {
            // Table morphs need labels; newly opened/repositioned dropdowns need viewport containment.
            const relevant = records.some(record => {
                const target = record.target instanceof Element ? record.target : record.target.parentElement;
                if (target?.closest('table')) return true;
                if (target?.matches('.fi-dropdown-panel') || target?.closest('.fi-dropdown-panel')) return true;
                return record.type === 'childList' && [...record.addedNodes].some(node =>
                    node instanceof Element && (node.matches('table, .fi-dropdown-panel') || node.querySelector('table, .fi-dropdown-panel')));
            });
            if (relevant) schedule();
        });
        observer.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['style', 'hidden', 'class'] });
        schedule();
    }
    window.DuraAdminMobile = { refresh: schedule, version: '1.2.0' };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', observe, { once: true });
    else observe();
    document.addEventListener('livewire:navigated', observe);
    document.addEventListener('livewire:initialized', schedule);
    media.addEventListener('change', schedule);
    window.addEventListener('pageshow', schedule);
})();
