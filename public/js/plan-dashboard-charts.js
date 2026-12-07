(() => {
    const palette = ['#19558d', '#c78e26', '#c44653', '#5487bc', '#886a35', '#86475a'];
    const charts = new Map();

    function renderCharts() {
        if (!window.Chart) {
            return;
        }

        for (const canvas of document.querySelectorAll('canvas[data-dashboard-chart]')) {
            if (charts.has(canvas)) {
                continue;
            }

            const type = canvas.dataset.dashboardChart;
            const radial = type === 'pie' || type === 'doughnut';
            const money = canvas.hasAttribute('data-currency');
            const amount = new Intl.NumberFormat('en-NG', money
                ? { style: 'currency', currency: 'NGN', maximumFractionDigits: 2 }
                : { maximumFractionDigits: 1 });
            const compact = new Intl.NumberFormat('en-NG', {
                notation: 'compact', maximumFractionDigits: 1,
                ...(money ? { style: 'currency', currency: 'NGN' } : {}),
            });
            const dataset = {
                label: canvas.getAttribute('aria-label'),
                data: JSON.parse(canvas.dataset.values),
            };

            if (radial) {
                Object.assign(dataset, { backgroundColor: palette, borderColor: '#fff', borderWidth: 2 });
            } else if (type === 'line') {
                Object.assign(dataset, {
                    borderColor: palette[0], backgroundColor: '#19558d24', fill: true,
                    tension: .38, borderWidth: 2, pointRadius: 2,
                });
            } else {
                Object.assign(dataset, { backgroundColor: palette[0], borderRadius: 5, maxBarThickness: 36 });
            }

            charts.set(canvas, new Chart(canvas, {
                type,
                data: { labels: JSON.parse(canvas.dataset.labels), datasets: [dataset] },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    ...(type === 'doughnut' ? { cutout: '66%' } : {}),
                    ...(radial ? {} : {
                        scales: {
                            x: { grid: { display: false }, ticks: { maxTicksLimit: 8 } },
                            y: {
                                beginAtZero: true,
                                grid: { color: '#e8eef5' },
                                ticks: { maxTicksLimit: 6, precision: money ? undefined : 0, callback: value => compact.format(value) },
                            },
                        },
                    }),
                    plugins: {
                        legend: { display: radial, position: 'bottom', labels: { usePointStyle: true, boxWidth: 8 } },
                        tooltip: { callbacks: {
                            label: item => radial
                                ? item.label + ': ' + amount.format(item.parsed)
                                : amount.format(item.parsed.y),
                        } },
                    },
                },
            }));
        }
    }

    document.addEventListener('livewire:navigated', renderCharts);
    document.addEventListener('livewire:navigating', () => {
        for (const chart of charts.values()) {
            chart.destroy();
        }
        charts.clear();
    });
    renderCharts();
})();
