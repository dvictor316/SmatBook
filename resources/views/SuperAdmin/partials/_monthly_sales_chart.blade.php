<canvas id="monthlySalesChart" role="img" aria-label="Monthly sales revenue"></canvas>

<script src="{{ asset('assets/plugins/chartjs/chart.min.js') }}"></script>
<script>
    document.addEventListener("DOMContentLoaded", function() {
        const ctx = document.getElementById('monthlySalesChart').getContext('2d');

        // Data passed from DashboardController
        const salesData = @json($monthlySalesData);

        const labels = salesData.map(data => data.month);
        const totals = salesData.map(data => data.total_sales);

        const monthlyGradient = ctx.createLinearGradient(0, 0, 0, 320);
        monthlyGradient.addColorStop(0, 'rgba(29,78,216,0.18)');
        monthlyGradient.addColorStop(0.55, 'rgba(56,189,248,0.08)');
        monthlyGradient.addColorStop(1, 'rgba(14,165,233,0.01)');

        new Chart(ctx, {
            type: 'line',
            data: {
                labels: labels,
                datasets: [{
                    label: 'Revenue (₦)',
                    data: totals,
                    borderColor: '#1d4ed8',
                    backgroundColor: monthlyGradient,
                    fill: true,
                    tension: 0.4,
                    borderWidth: 3,
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    pointBorderWidth: 2,
                    pointBackgroundColor: '#ffffff',
                    pointBorderColor: '#1d4ed8'
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: 'rgba(15,23,42,0.92)',
                        titleColor: '#f8fafc',
                        bodyColor: '#e2e8f0',
                        borderColor: 'rgba(125,211,252,0.32)',
                        borderWidth: 1,
                        callbacks: {
                            label: function(context) {
                                return 'Revenue: ₦' + Number(context.parsed.y || 0).toLocaleString();
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: {
                            color: 'rgba(0,0,0,0.06)',
                            drawBorder: false
                        },
                        ticks: {
                            color: '#475569'
                        }
                    },
                    y: {
                        beginAtZero: true,
                        grid: {
                            color: 'rgba(0,0,0,0.06)',
                            drawBorder: false
                        },
                        ticks: {
                            color: '#475569',
                            callback: function(value) {
                                return '₦' + value.toLocaleString();
                            }
                        }
                    }
                }
            }
        });
    });
</script>
