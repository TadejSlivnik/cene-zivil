// Search workspace: the store, discount and old-price filters and the sort live in the URL and apply in place, by swapping the
// server-rendered #results fragment (/rezultati, IndexController::results()).

import { closeOnBackdropClick } from './dialog.js';

let state = { q: '', sources: [], d: false, o: false, sort: null };
let controller = null;

const storeKeys = () => [...document.querySelectorAll('[data-source-tile]')].map((tile) => tile.dataset.sourceTile);

const prefersReducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

function normaliseSources(keys) {
    const all = storeKeys();
    const selected = all.filter((key) => keys.includes(key));

    return selected.length === all.length ? [] : selected;
}

function parseState() {
    const params = new URLSearchParams(location.search);

    const d = params.get('d') === '1';

    return {
        q: params.get('q') ?? '',
        sources: normaliseSources(params.getAll('sources[]')),
        d,
        o: params.get('o') === '1' && !d,
        sort: params.get('sort') || null,
    };
}

function toQuery(s) {
    const params = new URLSearchParams();
    if (s.q !== '') {
        params.set('q', s.q);
    }
    s.sources.forEach((key) => params.append('sources[]', key));
    if (s.d) {
        params.set('d', '1');
    }
    if (s.o) {
        params.set('o', '1');
    }
    if (s.sort) {
        params.set('sort', s.sort);
    }

    return params;
}

export function getState() {
    return { ...state, sources: [...state.sources] };
}

function render(s) {
    const none = s.sources.length === 0;
    const total = storeKeys().length;

    document.querySelectorAll('[data-source-tile]').forEach((el) => {
        el.setAttribute('aria-pressed', String(s.sources.includes(el.dataset.sourceTile)));
    });
    document.querySelectorAll('[data-source-tile-all]').forEach((el) => {
        el.setAttribute('aria-pressed', none ? 'true' : 'false');
    });

    // Without a search term the discount switch is disabled and stays as the server rendered it: on.
    document.querySelectorAll('[data-discount-toggle]:not([disabled])').forEach((el) => {
        el.setAttribute('aria-checked', String(s.d));
    });

    document.querySelector('[data-store-summary]').textContent = none ? 'Vse' : `${s.sources.length} / ${total}`;

    const toggle = document.querySelector('[data-discount-toggle]');
    const hasTerms = toggle ? !toggle.disabled : false;
    document.querySelectorAll('[data-old-toggle]').forEach((el) => {
        el.disabled = !hasTerms || s.d;
        el.setAttribute('aria-checked', String(s.o && !el.disabled));
    });

    const showReset = s.sources.length > 0 || (hasTerms && (s.d || s.o));
    document.querySelector('[data-filter-open]').toggleAttribute('data-active', showReset);
    document.querySelectorAll('[data-reset-filters]').forEach((el) => {
        if (!el.closest('#results')) {
            el.hidden = !showReset;
        }
    });

    document.querySelectorAll('[data-filter-input]').forEach((el) => el.remove());
    const form = document.getElementById('search-form');
    if (form) {
        const addHidden = (name, value) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            input.setAttribute('data-filter-input', '');
            form.append(input);
        };
        s.sources.forEach((key) => addHidden('sources[]', key));
        if (s.d && hasTerms) {
            addHidden('d', '1');
        }
        // No field for `o`: a new search starts without old prices.
        if (s.sort) {
            addHidden('sort', s.sort);
        }
    }
}

function applyFragment(html) {
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const fresh = doc.getElementById('results');
    const current = document.getElementById('results');
    if (!fresh || !current) {
        return false;
    }

    const hadFocus = current.contains(document.activeElement);
    current.replaceWith(document.importNode(fresh, true));

    doc.querySelectorAll('#result-counts [data-count]').forEach((count) => {
        const key = count.dataset.count;
        document.querySelectorAll(`[data-count="${CSS.escape(key)}"]`).forEach((el) => {
            el.textContent = count.textContent;
        });
        const tile = document.querySelector(`[data-source-tile="${CSS.escape(key)}"]`);
        if (tile) {
            tile.toggleAttribute('data-empty', count.dataset.value === '0');
        }
    });

    const heading = document.getElementById('results-heading');
    const status = document.getElementById('results-status');
    if (status && heading && heading.nextElementSibling) {
        // A notice (a search that is too short, or one about old prices) is read before the count.
        const notice = document.querySelector('#results [data-results-notice]');
        status.textContent = [notice?.textContent, heading.nextElementSibling.textContent]
            .filter(Boolean)
            .map((text) => text.replace(/\s+/g, ' ').trim())
            .join(' ');
    }

    if (heading) {
        if (hadFocus) {
            heading.focus({ preventScroll: true });
        }
        if (document.getElementById('results').getBoundingClientRect().top < 0) {
            heading.scrollIntoView({ behavior: prefersReducedMotion() ? 'instant' : 'smooth', block: 'start' });
        }
    }

    return true;
}

export async function load(s, { push = true } = {}) {
    if (controller) {
        controller.abort();
    }
    controller = new AbortController();
    const { signal } = controller;
    const query = toQuery(s).toString();
    const pageUrl = query ? `/?${query}` : '/';

    const results = document.getElementById('results');
    if (results) {
        results.setAttribute('aria-busy', 'true');
        results.classList.add('is-loading');
    }

    try {
        const response = await fetch(`/rezultati?${query}`, { headers: { Accept: 'text/html' }, signal });
        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }
        const html = await response.text();
        if (signal.aborted) {
            return;
        }
        if (!applyFragment(html)) {
            throw new Error('Missing results');
        }
        if (push) {
            history.pushState(null, '', pageUrl);
        }
    } catch (error) {
        if (error.name === 'AbortError') {
            return;
        }
        location.assign(pageUrl);
    }
}

function update(next, options = { push: true }) {
    state = next;
    render(state);
    return load(state, options);
}

export function setSort(sort) {
    return update({ ...state, sort: sort || null });
}

function toggleSource(key) {
    const keys = state.sources.includes(key) ? state.sources.filter((k) => k !== key) : [...state.sources, key];

    return normaliseSources(keys);
}

function initFilterDialog() {
    const dialog = document.getElementById('filter-dialog');
    const form = dialog.querySelector('form');
    const stores = [...form.querySelectorAll('[name="store"]')];
    const all = form.querySelector('[data-all-stores]');
    const discount = form.querySelector('[name="discount"]');

    const old = form.querySelector('[name="old"]');

    // "Samo znižani" leaves out old prices, so the two cannot be on together.
    function syncOld() {
        if (old) {
            old.disabled = discount.checked;
            old.checked = old.checked && !old.disabled;
        }
    }

    function selectStores(keys) {
        for (const store of stores) {
            store.checked = keys.includes(store.value);
        }
        all.setAttribute('aria-pressed', String(keys.length === 0));
    }

    document.querySelector('[data-filter-open]').addEventListener('click', () => {
        selectStores(state.sources);
        if (discount) {
            discount.checked = state.d;
        }
        if (old) {
            old.checked = state.o;
        }
        syncOld();
        dialog.showModal();
    });

    const selectedStores = () => normaliseSources(new FormData(form).getAll('store'));
    all.addEventListener('click', () => selectStores([]));
    form.addEventListener('change', () => {
        selectStores(selectedStores());
        syncOld();
    });
    form.addEventListener('reset', () => {
        selectStores([]);
        if (old) {
            old.disabled = false;
        }
    });
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        const sources = selectedStores();
        const d = discount?.checked ?? false;
        const o = old?.checked ?? false;
        dialog.close();
        if (d !== state.d || o !== state.o || sources.join() !== state.sources.join()) {
            update({ ...state, sources, d, o });
        }
    });
    dialog.querySelector('[data-filter-close]').addEventListener('click', () => dialog.close());
    closeOnBackdropClick(dialog);
    window.matchMedia('(min-width: 651px)').addEventListener('change', (event) => {
        if (event.matches) {
            dialog.close();
        }
    });
}

function initStickyShadow() {
    const sentinel = document.querySelector('[data-sticky-sentinel]');
    const tools = document.querySelector('[data-sticky-tools]');
    if (!sentinel || !tools) {
        return;
    }
    new IntersectionObserver(([entry]) => {
        tools.classList.toggle('is-stuck', !entry.isIntersecting && entry.boundingClientRect.top < 0);
    }).observe(sentinel);
    // Scrolling to a focused element or the results heading stops below the sticky tools, not under them.
    new ResizeObserver(() => {
        const offset = parseFloat(getComputedStyle(tools).top) + tools.offsetHeight + 8;
        document.documentElement.style.scrollPaddingTop = `${offset}px`;
    }).observe(tools);
}

export function initWorkspace() {
    if (!document.getElementById('results')) {
        return;
    }

    const query = document.querySelector('[data-compact-search] #q');
    query?.addEventListener('input', () => {
        // Keep the submit button visible while the input differs from the displayed results.
        query.form.toggleAttribute('data-compact-search', query.value === query.defaultValue);
    });

    state = parseState();
    render(state);
    initFilterDialog();
    initStickyShadow();

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        const discount = target.closest('[data-discount-toggle]');
        if (discount) {
            if (!discount.disabled) {
                update({ ...state, d: !state.d, o: false });
            }
            return;
        }

        const old = target.closest('[data-old-toggle]');
        if (old) {
            if (!old.disabled) {
                update({ ...state, o: !state.o });
            }
            return;
        }

        const oldSet = target.closest('[data-old-set]');
        if (oldSet) {
            update({ ...state, o: oldSet.dataset.oldSet === '1' });
            return;
        }

        if (target.closest('[data-source-tile-all]')) {
            update({ ...state, sources: [] });
            return;
        }

        const store = target.closest('[data-source-tile]');
        if (store) {
            update({ ...state, sources: toggleSource(store.dataset.sourceTile) });
            return;
        }

        if (target.closest('[data-reset-filters]')) {
            update({ ...state, sources: [], d: false, o: false });
        }
    });

    window.addEventListener('popstate', () => update(parseState(), { push: false }));
}
