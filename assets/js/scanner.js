// Barcode scanner dialog: camera (html5-qrcode, loaded on first open) and manual EAN entry.
import { validateEan } from './ean.js';

const ERRORS = {
    empty: 'Vnesite črtno kodo.',
    format: 'Vnesite 8 ali 13 številk.',
    checksum: 'Koda ni veljavna. Preverite številke.',
};

let qrLib = null;
function loadQrLib() {
    qrLib ??= import('html5-qrcode');
    qrLib.catch(() => {
        qrLib = null;
    });
    return qrLib;
}

export function initScanner() {
    const dialog = document.getElementById('scanner-dialog');
    if (!dialog) {
        return;
    }
    const $ = (id) => document.getElementById(id);
    const tabs = [...dialog.querySelectorAll('[data-scan-tab]')];
    const tabList = $('scanner-tabs');
    const panels = { camera: $('scan-panel-camera'), manual: $('scan-panel-manual') };
    const cameraView = $('scan-camera-view');
    const denied = $('scan-denied');
    const status = $('scanner-status');
    const input = $('scan-code');
    const errorText = $('scan-code-error');
    const submit = $('scan-submit');
    const success = $('scan-success');
    const notFound = $('scan-notfound');
    const live = $('scan-live');
    const closeButton = dialog.querySelector('[data-scanner-close]');

    let opener = null;
    let mode = 'camera';
    let scanner = null;
    let cameraToken = 0;
    let lookupController = null;
    let currentCode = '';

    function setMode(next) {
        mode = next;
        tabs.forEach((tab) => {
            const active = tab.dataset.scanTab === next;
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
            tab.tabIndex = active ? 0 : -1;
        });
        panels.camera.hidden = next !== 'camera';
        panels.manual.hidden = next !== 'manual';
    }

    function showResult(state, heading, message) {
        tabList.hidden = true;
        panels.camera.hidden = true;
        panels.manual.hidden = true;
        success.hidden = state !== success;
        notFound.hidden = state !== notFound;
        live.textContent = message;
        heading.focus();
    }

    function resetView() {
        tabList.hidden = false;
        success.hidden = true;
        notFound.hidden = true;
        denied.hidden = true;
        cameraView.hidden = false;
        status.textContent = 'Zaganjam kamero…';
        errorText.hidden = true;
        errorText.textContent = '';
        input.removeAttribute('aria-invalid');
        submit.disabled = false;
        submit.textContent = 'Preveri kodo';
        live.textContent = '';
    }

    async function stopCamera() {
        cameraToken += 1;
        const current = scanner;
        scanner = null;
        if (!current) {
            return;
        }
        try {
            if (current.isScanning) {
                await current.stop();
            }
            current.clear();
        } catch {
            // The camera is already gone.
        }
    }

    function showDenied() {
        cameraView.hidden = true;
        denied.hidden = false;
        live.textContent = 'Kamera ni na voljo.';
    }

    async function startCamera() {
        await stopCamera();
        const token = cameraToken;
        denied.hidden = true;
        cameraView.hidden = false;
        status.textContent = 'Zaganjam kamero…';
        if (!navigator.mediaDevices?.getUserMedia) {
            showDenied();
            return;
        }
        let instance;
        try {
            const { Html5Qrcode, Html5QrcodeSupportedFormats } = await loadQrLib();
            if (token !== cameraToken) {
                return;
            }
            instance = new Html5Qrcode('scanner-camera', {
                formatsToSupport: [Html5QrcodeSupportedFormats.EAN_13, Html5QrcodeSupportedFormats.EAN_8],
                verbose: false,
            });
            scanner = instance;
            await instance.start(
                { facingMode: 'environment' },
                { fps: 10, qrbox: (w, h) => ({ width: Math.floor(w * 0.8), height: Math.floor(h * 0.4) }) },
                onDecode,
                () => {},
            );
        } catch {
            if (token === cameraToken) {
                scanner = null;
                showDenied();
            }
            return;
        }
        if (token !== cameraToken) {
            // Closed or switched while the camera was starting.
            try {
                await instance.stop();
                instance.clear();
            } catch {
                // Already stopped.
            }
            return;
        }
        status.textContent = 'Kamera je pripravljena.';
    }

    async function onDecode(text) {
        const { code, error } = validateEan(text);
        if (error !== null || !scanner) {
            return;
        }
        await stopCamera();
        lookup(code);
    }

    async function lookup(code) {
        currentCode = code;
        lookupController?.abort();
        lookupController = new AbortController();
        const { signal } = lookupController;
        submit.disabled = true;
        submit.textContent = 'Preverjam…';
        let rows;
        try {
            const response = await fetch(`/rezultati?q=${encodeURIComponent(code)}`, { signal });
            if (!response.ok) {
                throw new Error('http');
            }
            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
            rows = doc.querySelectorAll('#results [data-product-id]');
        } catch {
            if (!signal.aborted) {
                location.assign(`/?q=${encodeURIComponent(code)}`);
            }
            return;
        }
        submit.disabled = false;
        submit.textContent = 'Preveri kodo';
        if (rows.length === 0) {
            $('scan-notfound-code').textContent = code;
            showResult(notFound, $('scan-notfound-title'), 'Za to kodo ni zadetkov.');
            return;
        }
        const first = rows[0];
        const prices = first.querySelectorAll('[data-row-price] strong');
        $('scan-success-code').textContent = code;
        $('scan-card-title').textContent = first.querySelector('[data-row-title]')?.textContent.trim() ?? '';
        $('scan-card-store').textContent = first.querySelector('[data-row-store]')?.textContent.trim() ?? '';
        $('scan-card-price').textContent = prices[prices.length - 1]?.textContent.trim() ?? '';
        const count = $('scan-match-count');
        count.hidden = rows.length < 2;
        count.textContent = rows.length > 1 ? `Zadetkov: ${rows.length}` : '';
        $('scan-show').textContent = rows.length === 1 ? 'Prikaži izdelek' : 'Prikaži izdelke';
        showResult(success, $('scan-success-title'), `Koda prepoznana. ${rows.length === 1 ? 'Najden je 1 izdelek.' : `Zadetkov: ${rows.length}.`}`);
    }

    function switchMode(next, focusInput = true) {
        setMode(next);
        if (next === 'manual') {
            stopCamera();
            if (focusInput) {
                input.focus();
            }
        } else {
            startCamera();
        }
    }

    function open(button) {
        opener = button;
        resetView();
        input.value = '';
        setMode('camera');
        if (!dialog.open) {
            dialog.showModal();
        }
        closeButton.focus();
        startCamera();
    }

    document.addEventListener('click', (event) => {
        const button = event.target instanceof Element ? event.target.closest('[data-scanner-open]') : null;
        if (button) {
            open(button);
        }
    });

    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => {
            if (tab.dataset.scanTab !== mode) {
                switchMode(tab.dataset.scanTab);
            }
        });
        tab.addEventListener('keydown', (event) => {
            const targets = {
                ArrowLeft: (index + tabs.length - 1) % tabs.length,
                ArrowRight: (index + 1) % tabs.length,
                Home: 0,
                End: tabs.length - 1,
            };
            if (!(event.key in targets)) {
                return;
            }
            event.preventDefault();
            const next = tabs[targets[event.key]];
            next.focus();
            if (next.dataset.scanTab !== mode) {
                switchMode(next.dataset.scanTab, false);
            }
        });
    });

    $('scan-manual-switch').addEventListener('click', () => switchMode('manual'));
    $('scan-camera-retry').addEventListener('click', startCamera);

    $('scan-form').addEventListener('submit', (event) => {
        event.preventDefault();
        const { code, error } = validateEan(input.value);
        if (error !== null) {
            errorText.textContent = ERRORS[error];
            errorText.hidden = false;
            input.setAttribute('aria-invalid', 'true');
            input.focus();
            return;
        }
        errorText.hidden = true;
        errorText.textContent = '';
        input.removeAttribute('aria-invalid');
        lookup(code);
    });

    $('scan-show').addEventListener('click', () => {
        location.assign(`/?q=${encodeURIComponent(currentCode)}`);
    });

    dialog.querySelectorAll('[data-scan-again]').forEach((button) => {
        button.addEventListener('click', () => {
            const previous = mode;
            resetView();
            setMode(previous);
            if (previous === 'camera') {
                startCamera();
            } else {
                input.value = '';
                input.focus();
            }
        });
    });

    $('scan-search-name').addEventListener('click', () => {
        const query = $('q');
        opener = null;
        dialog.close();
        if (query) {
            query.value = '';
            query.focus();
        }
    });

    dialog.addEventListener('click', (event) => {
        if (event.target instanceof Element && event.target.closest('[data-scanner-close]')) {
            dialog.close();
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

    dialog.addEventListener('close', () => {
        lookupController?.abort();
        stopCamera();
        const target = opener?.isConnected ? opener : null;
        target?.focus();
        opener = null;
    });
}
