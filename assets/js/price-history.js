// Price-history dialog: stats, a stepped Chart.js chart (loaded on first open) and a data table.
const DAY = 86400000;
const money = new Intl.NumberFormat('sl-SI', { style: 'currency', currency: 'EUR' });
const plain = new Intl.NumberFormat('sl-SI', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const dateFormat = new Intl.DateTimeFormat('sl-SI', { day: 'numeric', month: 'numeric', year: 'numeric' });
const formatDate = (t) => dateFormat.format(new Date(t));
const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

let chartLibs = null;
function loadChart() {
    chartLibs ??= Promise.all([
        import('chart.js/auto'),
        import('chartjs-adapter-date-fns'),
        import('date-fns/locale/sl'),
    ]).then(([{ default: Chart }, , { sl }]) => ({ Chart, sl }));
    chartLibs.catch(() => {
        chartLibs = null;
    });
    return chartLibs;
}

function recordsLabel(n) {
    const mod = n % 100;
    const word = mod === 1 ? 'zapis' : mod === 2 ? 'zapisa' : mod === 3 || mod === 4 ? 'zapisi' : 'zapisov';
    return `${n} ${word} v obdobju`;
}

function extremes(points) {
    let low = points[0];
    let high = points[0];
    for (const p of points) {
        if (p.price <= low.price) {
            low = p;
        }
        if (p.price >= high.price) {
            high = p;
        }
    }
    return { low, high };
}

export function initPriceHistory() {
    const dialog = document.getElementById('history-dialog');
    if (!dialog) {
        return;
    }
    const $ = (id) => document.getElementById(id);
    const message = $('history-message');
    const body = $('history-body');
    const plot = $('history-plot');
    const pointText = $('history-point');
    const closeButton = dialog.querySelector('[data-history-close]');

    let opener = null;
    let controller = null;
    let data = null;
    let days = '90';
    let chart = null;
    let chartPoints = [];
    let selected = 0;
    let renderToken = 0;

    const pointLabel = (p) => `${formatDate(p.carry ? p.recorded : p.t)}: ${money.format(p.price)}`;

    function destroyChart() {
        chart?.destroy();
        chart = null;
    }

    function showMessage(text) {
        message.textContent = text;
        message.hidden = false;
        body.hidden = true;
    }

    function select(index) {
        if (!chart || chartPoints.length === 0) {
            return;
        }
        selected = Math.max(0, Math.min(chartPoints.length - 1, index));
        const meta = chart.getDatasetMeta(0).data[selected];
        const active = [{ datasetIndex: 0, index: selected }];
        chart.setActiveElements(active);
        chart.tooltip.setActiveElements(active, { x: meta.x, y: meta.y });
        chart.update();
        pointText.textContent = pointLabel(chartPoints[selected]);
    }

    async function drawChart(points, now, token) {
        let libs;
        try {
            libs = await loadChart();
        } catch {
            return;
        }
        if (token !== renderToken || !dialog.open) {
            return;
        }
        destroyChart();
        chartPoints = points;
        const last = points[points.length - 1];
        const series = [
            ...points.map((p) => ({ x: p.t, y: p.price, carry: p.carry, recorded: p.recorded })),
            { x: now, y: last.price, synthetic: true },
        ];
        const { Chart, sl } = libs;
        chart = new Chart($('history-canvas'), {
            type: 'line',
            data: {
                datasets: [{
                    data: series,
                    stepped: 'before',
                    borderColor: '#dc2626',
                    backgroundColor: '#dc2626',
                    pointBackgroundColor: '#dc2626',
                    pointRadius: series.map((p) => (p.synthetic ? 0 : 3)),
                    pointHoverRadius: series.map((p) => (p.synthetic ? 0 : 6)),
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: reducedMotion() ? false : undefined,
                interaction: { mode: 'index', intersect: false },
                scales: {
                    x: {
                        type: 'time',
                        adapters: { date: { locale: sl } },
                        time: { displayFormats: { day: 'dd.MM.', month: 'dd.MM.', year: 'dd.MM.' } },
                        ticks: { maxTicksLimit: window.matchMedia('(max-width: 650px)').matches ? 3 : 5 },
                    },
                    y: {
                        beginAtZero: false,
                        ticks: { callback: (value) => plain.format(value) },
                    },
                },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        filter: (item) => !item.raw.synthetic,
                        callbacks: {
                            title: () => '',
                            label: (item) => (item.raw.carry
                                ? `Predhodni zapis: ${formatDate(item.raw.recorded)}`
                                : `${formatDate(item.raw.x)} – ${money.format(item.raw.y)}`),
                        },
                    },
                },
                onHover: (event, elements) => {
                    const hit = elements.find((el) => chartPoints[el.index]);
                    if (hit) {
                        selected = hit.index;
                        pointText.textContent = pointLabel(chartPoints[hit.index]);
                    }
                },
            },
        });
        select(points.length - 1);
    }

    function render() {
        if (!data || data.records.length === 0) {
            return;
        }
        const now = Date.now();
        const start = days === 'all' ? data.records[0].t : now - Number(days) * DAY;
        const inRange = data.records.filter((r) => r.t >= start);
        const before = data.records.filter((r) => r.t < start);
        const carryRecord = before[before.length - 1];
        const points = [
            ...(carryRecord ? [{ t: start, price: carryRecord.price, unitPrice: carryRecord.unitPrice, recorded: carryRecord.t, carry: true }] : []),
            ...inRange,
        ];
        const { low, high } = extremes(points);
        const own = (p) => formatDate(p.carry ? p.recorded : p.t);

        $('history-low').textContent = money.format(low.price);
        $('history-low-date').textContent = own(low);
        $('history-high').textContent = money.format(high.price);
        $('history-high-date').textContent = own(high);
        $('history-period').textContent = `${formatDate(start)} – ${formatDate(now)}`;
        $('history-record-count').textContent = recordsLabel(inRange.length);
        $('history-last-record').textContent = `Zadnji zapis: ${formatDate(data.records[data.records.length - 1].t)}`;

        const rows = $('history-rows');
        rows.replaceChildren(...[...points].reverse().map((p) => {
            const tr = document.createElement('tr');
            tr.className = 'border-t border-gray-200';
            const cells = [
                p.carry ? `pred obdobjem (${formatDate(p.recorded)})` : formatDate(p.t),
                money.format(p.price),
                `${money.format(p.unitPrice)} / ${data.unit}`,
            ];
            cells.forEach((text) => {
                const td = document.createElement('td');
                td.className = 'px-3 py-2';
                td.textContent = text;
                tr.append(td);
            });
            return tr;
        }));

        pointText.textContent = '';
        renderToken += 1;
        drawChart(points, now, renderToken);
    }

    function setPressed(group, attr, value) {
        dialog.querySelectorAll(`[${attr}]`).forEach((el) => {
            el.setAttribute('aria-pressed', el.getAttribute(attr) === value ? 'true' : 'false');
        });
        return group;
    }

    function setView(view) {
        setPressed(null, 'data-view', view);
        $('history-chart-view').hidden = view !== 'chart';
        $('history-table-view').hidden = view !== 'table';
    }

    async function open(button) {
        const row = button.closest('[data-product-id]');
        opener = button;
        controller?.abort();
        controller = new AbortController();
        const { signal } = controller;
        data = null;
        days = '90';
        setPressed(null, 'data-days', days);
        setView('chart');
        destroyChart();
        $('history-product').textContent = row?.querySelector('[data-row-title]')?.textContent.trim() ?? '';
        const store = row?.querySelector('[data-row-store]')?.textContent.trim() ?? '';
        $('history-merchant').textContent = `${store} · cena pakiranja`;
        showMessage('Nalagam zgodovino cen…');
        if (!dialog.open) {
            dialog.showModal();
        }
        closeButton.focus();

        try {
            const response = await fetch(`/chart/${encodeURIComponent(button.dataset.historyId)}`, { signal });
            if (!response.ok) {
                throw new Error('http');
            }
            const json = await response.json();
            const records = (json.records ?? []).map((r) => ({ t: Date.parse(r.date), price: r.price, unitPrice: r.unitPrice }));
            if (records.length === 0 || records.some((r) => Number.isNaN(r.t))) {
                throw new Error('data');
            }
            data = { price: json.price, unitPrice: json.unitPrice, unit: json.unit, records };
        } catch {
            if (!signal.aborted) {
                showMessage('Zgodovine cen trenutno ni mogoče naložiti.');
            }
            return;
        }
        $('history-current').textContent = money.format(data.price);
        $('history-current-unit').textContent = `${money.format(data.unitPrice)} / ${data.unit}`;
        $('history-unit-col').textContent = `Cena na enoto (€/${data.unit})`;
        message.hidden = true;
        body.hidden = false;
        render();
    }

    document.addEventListener('click', (event) => {
        const button = event.target instanceof Element ? event.target.closest('[data-history-id]') : null;
        if (button) {
            open(button);
        }
    });

    dialog.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }
        if (target.closest('[data-history-close]')) {
            dialog.close();
            return;
        }
        const range = target.closest('[data-days]');
        if (range && data) {
            days = range.dataset.days;
            setPressed(null, 'data-days', days);
            render();
            return;
        }
        const view = target.closest('[data-view]');
        if (view) {
            setView(view.dataset.view);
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

    plot.addEventListener('keydown', (event) => {
        const last = chartPoints.length - 1;
        const moves = {
            ArrowLeft: selected - 1,
            ArrowRight: selected + 1,
            Home: 0,
            End: last,
        };
        if (event.key in moves && chart) {
            event.preventDefault();
            select(moves[event.key]);
        }
    });

    dialog.addEventListener('close', () => {
        controller?.abort();
        renderToken += 1;
        destroyChart();
        const target = opener?.isConnected ? opener : document.getElementById('results-heading');
        target?.focus();
        opener = null;
    });
}
