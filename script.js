document.addEventListener('DOMContentLoaded', () => {
    // Cache de dados do gráfico
    const CACHE_KEY = 'consumoChartData';
    let consumoDiario = window.consumoDiario || [];
    let chartInstance = null;

    // Log para verificar se os dados estão disponíveis
    console.log('Verificando window.consumoDiario:', window.consumoDiario);

    // Garantir que consumoDiario seja um array
    if (!Array.isArray(consumoDiario)) {
        console.warn('window.consumoDiario não é um array ou não está definido. Usando array vazio.');
        consumoDiario = [];
    }

    // Função para obter dados do cache
    const getCachedData = () => {
        const cached = localStorage.getItem(CACHE_KEY);
        return cached ? JSON.parse(cached) : null;
    };

    // Função para salvar dados no cache
    const saveToCache = (data) => {
        localStorage.setItem(CACHE_KEY, JSON.stringify(data));
    };

    // Função para inicializar o gráfico
    const initChart = () => {
        const ctx = document.getElementById('consumoChart');
        if (!ctx) {
            console.error('Elemento canvas #consumoChart não encontrado.');
            return;
        }

        const chartContext = ctx.getContext('2d');

        // Log para debug
        console.log('Inicializando gráfico com dados:', consumoDiario);

        // Verificar se há dados para exibir
        if (consumoDiario.length === 0) {
            console.warn('Nenhum dado disponível para o gráfico.');
            const chartContainer = ctx.parentElement;
            chartContainer.innerHTML = `
                <div class="text-center text-muted p-4">
                    <p>Nenhum dado disponível para exibir o gráfico. Registre algumas leituras para começar.</p>
                </div>
            `;
            return;
        }

        // Verificar se há pelo menos uma entrada em consumoDiario (2 leituras)
        if (consumoDiario.length < 1) {
            console.warn('Menos de 2 leituras disponíveis para calcular o consumo.');
            const chartContainer = ctx.parentElement;
            chartContainer.innerHTML = `
                <div class="text-center text-muted p-4">
                    <p>É necessário pelo menos duas leituras para calcular o consumo e exibir o gráfico.</p>
                </div>
            `;
            return;
        }

        const cachedData = getCachedData() || {
            labels: consumoDiario.map(item => {
                if (!item.data_leitura) {
                    console.error('Data de leitura ausente no item:', item);
                    return '';
                }
                const date = new Date(item.data_leitura);
                if (isNaN(date.getTime())) {
                    console.error('Data inválida:', item.data_leitura);
                    return '';
                }
                return `${date.getDate()}/${date.getMonth() + 1}`;
            }),
            data: consumoDiario.map(item => {
                if (typeof item.consumo !== 'number') {
                    console.error('Consumo inválido no item:', item);
                    return 0;
                }
                return item.consumo;
            })
        };

        // Log para verificar dados do gráfico
        console.log('Labels do gráfico:', cachedData.labels);
        console.log('Dados do gráfico:', cachedData.data);

        // Verificar se os labels e dados estão corretamente preenchidos
        if (!cachedData.labels.length || !cachedData.data.length) {
            console.error('Labels ou dados estão vazios após o processamento.');
            const chartContainer = ctx.parentElement;
            chartContainer.innerHTML = `
                <div class="text-center text-muted p-4">
                    <p>Erro ao processar os dados do gráfico. Verifique os logs para mais detalhes.</p>
                </div>
            `;
            return;
        }

        try {
            chartInstance = new Chart(chartContext, {
                type: 'line',
                data: {
                    labels: cachedData.labels,
                    datasets: [{
                        label: 'Consumo Diário (kWh)',
                        data: cachedData.data,
                        borderColor: '#3b82f6',
                        backgroundColor: 'rgba(59, 130, 246, 0.1)',
                        fill: true,
                        tension: 0.4,
                        pointRadius: 3,
                        pointHoverRadius: 5
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'top',
                            labels: {
                                font: {
                                    size: 14
                                },
                                color: '#1a2b4b'
                            }
                        },
                        tooltip: {
                            backgroundColor: '#1a2b4b',
                            titleFont: {
                                size: 14
                            },
                            bodyFont: {
                                size: 12
                            },
                            padding: 10
                        }
                    },
                    scales: {
                        x: {
                            grid: {
                                display: false
                            },
                            ticks: {
                                font: {
                                    size: 12
                                },
                                color: '#1a2b4b'
                            }
                        },
                        y: {
                            beginAtZero: true,
                            grid: {
                                color: '#e5e7eb'
                            },
                            ticks: {
                                font: {
                                    size: 12
                                },
                                color: '#1a2b4b'
                            }
                        }
                    }
                }
            });
            console.log('Gráfico inicializado com sucesso.');
        } catch (error) {
            console.error('Erro ao inicializar o gráfico:', error);
            const chartContainer = ctx.parentElement;
            chartContainer.innerHTML = `
                <div class="text-center text-muted p-4">
                    <p>Erro ao renderizar o gráfico. Verifique o console para mais detalhes.</p>
                </div>
            `;
            return;
        }

        saveToCache(cachedData);
    };

    // Função debounce para evitar múltiplas chamadas
    const debounce = (func, wait) => {
        let timeout;
        return (...args) => {
            clearTimeout(timeout);
            timeout = setTimeout(() => func.apply(this, args), wait);
        };
    };

    // Função para atualizar o gráfico
    const updateChart = (type) => {
        if (!chartInstance) {
            console.error('Chart instance não inicializada.');
            return;
        }

        const loader = document.getElementById('chartLoader');
        loader.classList.remove('d-none');

        setTimeout(() => {
            let newLabels = consumoDiario.map(item => {
                const date = new Date(item.data_leitura);
                return `${date.getDate()}/${date.getMonth() + 1}`;
            });
            let newData = consumoDiario.map(item => item.consumo);

            if (type === 'weekly') {
                newLabels = [];
                newData = [];
                let weekSum = 0,
                    weekCount = 0,
                    lastWeek = null;

                consumoDiario.forEach((item, index) => {
                    const date = new Date(item.data_leitura);
                    const week = Math.floor(date.getDate() / 7);
                    if (lastWeek !== null && week !== lastWeek) {
                        newLabels.push(`Semana ${lastWeek + 1}`);
                        newData.push(Math.round(weekSum / (weekCount || 1)));
                        weekSum = 0;
                        weekCount = 0;
                    }
                    weekSum += item.consumo;
                    weekCount++;
                    lastWeek = week;
                });
                if (weekCount > 0) {
                    newLabels.push(`Semana ${lastWeek + 1}`);
                    newData.push(Math.round(weekSum / (weekCount || 1)));
                }
            } else if (type === 'monthly') {
                newLabels = [];
                newData = [];
                let monthSum = 0,
                    monthCount = 0,
                    lastMonth = null;

                consumoDiario.forEach((item, index) => {
                    const date = new Date(item.data_leitura);
                    const month = date.getMonth();
                    if (lastMonth !== null && month !== lastMonth) {
                        newLabels.push(`Mês ${lastMonth + 1}`);
                        newData.push(Math.round(monthSum / (monthCount || 1)));
                        monthSum = 0;
                        monthCount = 0;
                    }
                    monthSum += item.consumo;
                    monthCount++;
                    lastMonth = month;
                });
                if (monthCount > 0) {
                    newLabels.push(`Mês ${lastMonth + 1}`);
                    newData.push(Math.round(monthSum / (monthCount || 1)));
                }
            }

            console.log('Atualizando gráfico - Tipo:', type);
            console.log('Novos labels:', newLabels);
            console.log('Novos dados:', newData);

            chartInstance.data.labels = newLabels;
            chartInstance.data.datasets[0].data = newData;
            chartInstance.data.datasets[0].label = {
                daily: 'Consumo Diário (kWh)',
                weekly: 'Consumo Semanal (kWh)',
                monthly: 'Consumo Mensal (kWh)'
            } [type];
            chartInstance.update();
            saveToCache({
                labels: newLabels,
                data: newData
            });
            loader.classList.add('d-none');
        }, 300);
    };

    // Função para preencher modal de edição
    window.fillEditModal = (id, leitura_kwh, data_leitura, nota) => {
        document.getElementById('edit_id').value = id;
        document.getElementById('edit_leitura_atual').value = leitura_kwh;
        document.getElementById('edit_data_leitura').value = data_leitura;
        document.getElementById('edit_nota').value = nota;
    };

    // Validação de formulários
    const validateForm = (formId) => {
        const form = document.getElementById(formId);
        form.addEventListener('submit', (e) => {
            let valid = true;
            const inputs = form.querySelectorAll('input[required]');

            inputs.forEach(input => {
                const errorDiv = document.getElementById(`${input.id}Error`);
                if (!input.value) {
                    input.classList.add('is-invalid');
                    errorDiv.textContent = 'Este campo é obrigatório.';
                    valid = false;
                } else if (input.type === 'number') {
                    const value = parseInt(input.value);
                    if (isNaN(value) || value < 0) {
                        input.classList.add('is-invalid');
                        errorDiv.textContent = 'O valor deve ser um número inteiro maior ou igual a 0.';
                        valid = false;
                    } else if (input.value !== value.toString()) {
                        input.classList.add('is-invalid');
                        errorDiv.textContent = 'O valor deve ser um número inteiro, sem decimais.';
                        valid = false;
                    } else {
                        input.classList.remove('is-invalid');
                        errorDiv.textContent = '';
                    }
                } else {
                    input.classList.remove('is-invalid');
                    errorDiv.textContent = '';
                }
            });

            if (!valid) e.preventDefault();
        });
    };

    // Inicialização
    initChart();
    window.updateChart = debounce(updateChart, 300);
    validateForm('leituraForm');
    validateForm('configForm');
    validateForm('editForm');
});
