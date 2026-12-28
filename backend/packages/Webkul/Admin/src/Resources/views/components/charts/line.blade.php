<v-charts-line {{ $attributes }}></v-charts-line>

@pushOnce('scripts')
    <!-- SEO Vue Component Template -->
    <script
        type="text/x-template"
        id="v-charts-line-template"
    >
        <div
            ref="chartContainer"
            class="relative w-full min-w-0"
            :style="'aspect-ratio:' + aspectRatio + '/1'"
        >
            <canvas
                :id="$.uid + '_chart'"
                class="block h-full w-full"
            ></canvas>
        </div>
    </script>

    <script type="module">
        app.component('v-charts-line', {
            template: '#v-charts-line-template',

            props: {
                labels: {
                    type: Array, 
                    default: () => [],
                },

                datasets: {
                    type: Array, 
                    default: () => [],
                },

                aspectRatio: {
                    type: Number, 
                    default: 3.23,
                },
            },

            data() {
                return {
                    chart: undefined,
                    resizeObserver: undefined,
                }
            },

            mounted() {
                this.$nextTick(() => {
                    this.prepare();

                    if (typeof ResizeObserver !== 'undefined' && this.$refs.chartContainer) {
                        this.resizeObserver = new ResizeObserver(() => {
                            if (this.chart) {
                                this.chart.resize();
                            }
                        });
                        this.resizeObserver.observe(this.$refs.chartContainer);
                    }
                });
            },

            beforeUnmount() {
                if (this.resizeObserver) {
                    this.resizeObserver.disconnect();
                }

                if (this.chart) {
                    this.chart.destroy();
                }
            },

            methods: {
                prepare() {
                    if (this.chart) {
                        this.chart.destroy();
                    }

                    const canvas = document.getElementById(this.$.uid + '_chart');
                    if (! canvas || typeof Chart === 'undefined') {
                        return;
                    }

                    this.chart = new Chart(canvas, {
                        type: 'line',
                        
                        data: {
                            labels: this.labels,

                            datasets: this.datasets,
                        },
                
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            animation: {
                                duration: 250,
                            },
                            
                            plugins: {
                                legend: {
                                    display: false
                                },
                            },
                            
                            scales: {
                                x: {
                                    beginAtZero: true,

                                    border: {
                                        dash: [8, 4],
                                    }
                                },

                                y: {
                                    beginAtZero: true,
                                    border: {
                                        dash: [8, 4],
                                    }
                                }
                            }
                        }
                    });
                }
            }
        });
    </script>
@endPushOnce