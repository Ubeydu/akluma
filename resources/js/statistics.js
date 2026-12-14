// Statistics page (#657): one bar chart per currency card, and the page-wide figure chips.
// Each card carries its bars as JSON, built by StatisticsService and checked bar by bar by
// dev-notes/statistics-verification. This file only draws and hides; it computes no figure.
import { BarController, BarElement, CategoryScale, Chart, LinearScale, LineController, LineElement, PointElement, Tooltip } from 'chart.js';

Chart.register(BarController, BarElement, CategoryScale, LinearScale, LineController, LineElement, PointElement, Tooltip);

const BARS = ['in', 'out', 'closed'];
const COLORS = { in: '#4f46e5', out: '#ea580c', closed: '#9ca3af', net: '#065f46' };

// Below Tailwind's sm breakpoint the bars turn sideways: one row per period, each a full
// finger tall, instead of twelve columns too narrow to tap. The rows run newest first, from
// the current period down, and leave out periods that have not started yet.
const PHONE = window.matchMedia('(max-width: 639px)');
const ROW_HEIGHT = 44;

const locale = document.documentElement.lang || 'en';
const axisFormat = new Intl.NumberFormat(locale, { notation: 'compact', maximumFractionDigits: 1 });
const chips = [...document.querySelectorAll('[data-series-chip]')];
const visible = () => chips.filter((chip) => chip.getAttribute('aria-pressed') === 'true').map((chip) => chip.dataset.seriesChip);

const cards = [...document.querySelectorAll('[data-statistics-currency]')]
    .map((card) => ({
        canvas: card.querySelector('canvas[data-statistics-chart]'),
        buckets: JSON.parse(card.querySelector('script[data-statistics-buckets]')?.textContent ?? 'null'),
        chart: null,
    }))
    .filter((card) => card.canvas && card.buckets);

function draw(card) {
    const { canvas } = card;
    const phone = PHONE.matches;
    const buckets = phone ? card.buckets.filter((bucket) => !bucket.future).reverse() : card.buckets;
    const valueAxis = { ticks: { color: '#6b7280', callback: (value) => axisFormat.format(value) }, grid: { color: '#e5e7eb' } };
    // On wide screens the rest of the current year keeps its slots, so the frame stays the
    // same all year, with its labels greyed out; phones leave those periods out instead.
    const periodAxis = {
        grid: { display: false },
        ticks: { color: (context) => (buckets[context.index]?.future ? '#d1d5db' : '#6b7280'), maxRotation: 0, autoSkip: !phone },
    };
    const shown = visible();

    card.chart?.destroy();
    canvas.parentElement.style.height = phone ? `${buckets.length * ROW_HEIGHT + 40}px` : '';

    card.chart = new Chart(canvas, {
        type: 'bar',
        data: {
            labels: buckets.map((bucket) => bucket.label),
            datasets: [
                ...BARS.map((key) => ({
                    key,
                    order: 2,
                    label: canvas.dataset[`label${key[0].toUpperCase()}${key.slice(1)}`],
                    data: buckets.map((bucket) => bucket[key]),
                    backgroundColor: COLORS[key],
                    hidden: !shown.includes(key),
                })),
                // The net line, drawn twice: a wide white stroke underneath keeps the green
                // line readable where it crosses the bars. No point for a future period.
                ...[true, false].map((halo) => ({
                    type: 'line',
                    key: 'net',
                    halo,
                    order: halo ? 1 : 0,
                    label: canvas.dataset.labelNet,
                    data: buckets.map((bucket) => (bucket.future ? null : bucket.net)),
                    borderColor: halo ? '#ffffff' : COLORS.net,
                    borderWidth: halo ? 6 : 2.5,
                    pointRadius: halo ? 0 : 4,
                    pointHoverRadius: halo ? 0 : 5,
                    pointBackgroundColor: '#ffffff',
                    pointBorderColor: COLORS.net,
                    pointBorderWidth: 2.5,
                    spanGaps: false,
                    hidden: !shown.includes('net'),
                })),
            ],
        },
        options: {
            indexAxis: phone ? 'y' : 'x',
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            // A tap or hover anywhere in a period's column (or row, on a phone) selects it.
            interaction: { mode: 'index', axis: phone ? 'y' : 'x', intersect: false },
            datasets: { bar: { borderRadius: 2, categoryPercentage: 0.7, barPercentage: 0.9 } },
            // No forced minimum on the value axis: one period's "put in" can be negative (an
            // untick of a saving ticked before #467), and it has to show below zero.
            scales: phone ? { x: valueAxis, y: periodAxis } : { x: periodAxis, y: valueAxis },
            plugins: {
                tooltip: {
                    filter: (item) => item.chart.isDatasetVisible(item.datasetIndex) && !item.dataset.halo,
                    callbacks: {
                        title: (items) => buckets[items[0].dataIndex].title,
                        label: (item) => {
                            const bucket = buckets[item.dataIndex];
                            const key = item.dataset.key;

                            return key === 'closed'
                                ? `${item.dataset.label}: ${bucket.formatted.closed} (${bucket.closed_count})`
                                : `${item.dataset.label}: ${bucket.formatted[key]}`;
                        },
                    },
                },
            },
        },
    });
}

// The figure tables above the charts: a switched-off figure hides its whole column.
function applyToTables(shown) {
    document.querySelectorAll('[data-series]').forEach((cell) => {
        cell.hidden = !shown.includes(cell.dataset.series);
    });
}

chips.forEach((chip) => {
    chip.addEventListener('click', () => {
        const on = chip.getAttribute('aria-pressed') === 'true';
        if (on && visible().length === 1) {
            return;
        }
        chip.setAttribute('aria-pressed', on ? 'false' : 'true');

        const shown = visible();
        cards.forEach(({ chart }) => {
            chart.data.datasets.forEach((dataset, index) => chart.setDatasetVisibility(index, shown.includes(dataset.key)));
            chart.update();
        });
        applyToTables(shown);

        // Guests have nowhere to save the choice; it lasts until they leave the page.
        const holder = chip.closest('[data-statistics-series]');
        if (!holder.dataset.saveUrl) {
            return;
        }
        fetch(holder.dataset.saveUrl, {
            method: 'PATCH',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
            },
            body: JSON.stringify({ visible: shown }),
        }).catch(() => {});
    });
});

cards.forEach(draw);
PHONE.addEventListener('change', () => cards.forEach(draw));
