// Search workspace: filters apply in place by swapping the server-rendered #results fragment.

let state = { q: '', sources: [], d: false, sort: null };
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

    return {
        q: params.get('q') ?? '',
        sources: normaliseSources(params.getAll('sources[]')),
        d: params.get('d') === '1',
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

    document.querySelectorAll('[data-source-tile], [data-source-chip]').forEach((el) => {
        const key = el.dataset.sourceTile ?? el.dataset.sourceChip;
        const pressed = key === 'all' ? none : s.sources.includes(key);
        el.setAttribute('aria-pressed', pressed ? 'true' : 'false');
    });
    document.querySelectorAll('[data-source-tile-all]').forEach((el) => {
        el.setAttribute('aria-pressed', none ? 'true' : 'false');
    });

    document.querySelectorAll('[data-discount-toggle]').forEach((el) => {
        el.setAttribute(el.getAttribute('role') === 'switch' ? 'aria-checked' : 'aria-pressed', s.d ? 'true' : 'false');
    });

    let mobileSummary = String(s.sources.length);
    if (none) {
        mobileSummary = 'Vse';
    } else if (s.sources.length === 1) {
        const name = document.querySelector(`[data-source-tile="${CSS.escape(s.sources[0])}"] > span:nth-child(2)`);
        mobileSummary = name ? name.textContent.trim() : mobileSummary;
    }
    document.querySelectorAll('[data-store-summary]').forEach((el) => {
        el.textContent = el.dataset.storeSummary === 'mobile' ? mobileSummary : (none ? 'Vse' : `${s.sources.length} / ${total}`);
    });

    const toggle = document.querySelector('[data-discount-toggle]');
    const hasTerms = toggle ? !toggle.disabled : false;
    const showReset = s.sources.length > 0 || (s.d && hasTerms);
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
        status.textContent = heading.nextElementSibling.textContent.trim();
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

function initChipStrip() {
    const wrapper = document.getElementById('store-chips');
    const strip = wrapper?.querySelector('[data-chip-strip]');
    if (!wrapper || !strip) {
        return;
    }
    const next = wrapper.querySelector('[data-chip-next]');
    const sync = () => {
        const max = strip.scrollWidth - strip.clientWidth;
        const before = strip.scrollLeft > 2;
        const after = strip.scrollLeft < max - 2;
        wrapper.classList.toggle('has-before', before);
        wrapper.classList.toggle('has-after', after);
        if (next) {
            next.hidden = !after;
        }
    };
    strip.addEventListener('scroll', sync, { passive: true });
    new ResizeObserver(sync).observe(strip);
    next?.addEventListener('click', () => {
        strip.scrollBy({ left: strip.clientWidth * 0.65, behavior: prefersReducedMotion() ? 'instant' : 'smooth' });
    });
    sync();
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
    // Scrolling to a focused element or the results heading stops below the sticky logo and tools, not under them.
    new ResizeObserver(() => {
        const offset = parseFloat(getComputedStyle(tools).top) + tools.offsetHeight + 8;
        document.documentElement.style.scrollPaddingTop = `${offset}px`;
    }).observe(tools);
}

export function initWorkspace() {
    if (!document.getElementById('results')) {
        return;
    }

    state = parseState();
    render(state);
    initChipStrip();
    initStickyShadow();

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        const chipsToggle = target.closest('[data-store-chips-toggle]');
        if (chipsToggle) {
            const panel = document.getElementById('store-chips');
            if (panel) {
                panel.hidden = !panel.hidden;
                chipsToggle.setAttribute('aria-expanded', panel.hidden ? 'false' : 'true');
                if (!panel.hidden) {
                    panel.querySelector('[data-chip-strip]')?.dispatchEvent(new Event('scroll'));
                }
            }
            return;
        }

        const discount = target.closest('[data-discount-toggle]');
        if (discount) {
            if (!discount.disabled) {
                update({ ...state, d: !state.d });
            }
            return;
        }

        if (target.closest('[data-source-tile-all], [data-source-chip="all"]')) {
            update({ ...state, sources: [] });
            return;
        }

        const store = target.closest('[data-source-tile], [data-source-chip]');
        if (store) {
            update({ ...state, sources: toggleSource(store.dataset.sourceTile ?? store.dataset.sourceChip) });
            return;
        }

        if (target.closest('[data-reset-filters]')) {
            update({ ...state, sources: [], d: false });
        }
    });

    window.addEventListener('popstate', () => update(parseState(), { push: false }));
}
