// Sort menu: an anchored menu on wide screens, a bottom sheet on narrow ones.
import { getState, setSort } from './workspace.js';

const WIDE = '(min-width: 651px)';
const GAP = 8;
const MARGIN = 12;

export function initSortMenu() {
    const dialog = document.getElementById('sort-dialog');
    if (!dialog) {
        return;
    }

    const options = () => [...dialog.querySelectorAll('[data-sort-key]')];
    const trigger = () => document.querySelector('[data-sort-trigger]');

    function place() {
        const anchor = trigger();
        if (!window.matchMedia(WIDE).matches || !anchor) {
            dialog.style.top = '';
            dialog.style.left = '';
            return;
        }
        const rect = anchor.getBoundingClientRect();
        const { width, height } = dialog.getBoundingClientRect();
        const maxLeft = window.innerWidth - width - MARGIN;
        const left = Math.max(MARGIN, Math.min(rect.right - width, maxLeft));
        let top = rect.bottom + GAP;
        if (top + height > window.innerHeight - MARGIN) {
            top = Math.max(MARGIN, rect.top - GAP - height);
        }
        dialog.style.left = `${left}px`;
        dialog.style.top = `${top}px`;
    }

    function open() {
        const activeKey = getState().sort ?? document.getElementById('results')?.dataset.sortActive;
        options().forEach((el) => el.setAttribute('aria-checked', el.dataset.sortKey === activeKey ? 'true' : 'false'));
        dialog.showModal();
        place();
        (options().find((el) => el.getAttribute('aria-checked') === 'true') ?? options()[0])?.focus();
    }

    document.addEventListener('click', (event) => {
        if (event.target instanceof Element && event.target.closest('[data-sort-trigger]')) {
            open();
        }
    });

    window.addEventListener('resize', () => {
        if (dialog.open) {
            place();
        }
    });

    dialog.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }
        if (target.closest('[data-sort-close]')) {
            dialog.close();
            return;
        }
        const option = target.closest('[data-sort-key]');
        if (option) {
            const loaded = setSort(option.dataset.sortKey);
            dialog.close();
            loaded.then(() => trigger()?.focus());
        }
    });

    let pressedOutside = false;
    const outside = (event) => {
        const rect = dialog.getBoundingClientRect();
        return event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom;
    };
    dialog.addEventListener('pointerdown', (event) => {
        pressedOutside = outside(event);
    });
    dialog.addEventListener('pointerup', (event) => {
        if (pressedOutside && outside(event)) {
            dialog.close();
        }
        pressedOutside = false;
    });

    dialog.addEventListener('keydown', (event) => {
        const list = options();
        const index = list.indexOf(document.activeElement);
        let next = null;
        if (event.key === 'ArrowDown') {
            next = list[(index + 1) % list.length];
        } else if (event.key === 'ArrowUp') {
            next = list[(index - 1 + list.length) % list.length];
        } else if (event.key === 'Home') {
            next = list[0];
        } else if (event.key === 'End') {
            next = list[list.length - 1];
        }
        if (next) {
            event.preventDefault();
            next.focus();
        }
    });

    dialog.addEventListener('close', () => trigger()?.focus());
}
