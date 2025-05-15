/**
 * KMKZ Energy - script.js
 * Handles chart initialization, updates, form validations, and modal interactions.
 */
document.addEventListener('DOMContentLoaded', () => {
    // --- Variáveis Globais e Configurações ---
    const CACHE_PREFIX = 'consumoChartData_'; // Prefixo para chaves de cache
    let chartInstance = null; // Instância do gráfico Chart.js
    let activeChartType = 'daily'; // Tipo de gráfico ativo: 'daily', 'weekly', 'monthly'

    // --- Configuração do Tema (Claro/Escuro) ---
    const initTheme = () => {
        // Verificar preferência salva no localStorage
        const savedTheme = localStorage.getItem('theme');
        // Verificar preferência do sistema
        const prefersDarkScheme = window.matchMedia('(prefers-color-scheme: dark)');

        // Aplicar tema baseado na preferência salva ou do sistema
        if (savedTheme === 'dark' || (!savedTheme && prefersDarkScheme.matches)) {
            document.documentElement.setAttribute('data-theme', 'dark');
            if (document.getElementById('themeToggle')) {
                document.getElementById('themeToggle').checked = true;
            }
        } else {
            document.documentElement.setAttribute('data-theme', 'light');
            if (document.getElementById('themeToggle')) {
                document.getElementById('themeToggle').checked = false;
            }
        }
    };

    // Inicializar tema
    initTheme();

    // Adicionar listener para o toggle de tema
    const setupThemeToggle = () => {
        const themeToggle = document.getElementById('themeToggle');
        if (themeToggle) {
            themeToggle.addEventListener('change', function () {
                if (this.checked) {
                    document.documentElement.setAttribute('data-theme', 'dark');
                    localStorage.setItem('theme', 'dark');
                    // Se o gráfico existir, atualizar com cores do tema escuro
                    if (chartInstance) {
                        updateChartColors(true);
                    }
                } else {
                    document.documentElement.setAttribute('data-theme', 'light');
                    localStorage.setItem('theme', 'light');
                    // Se o gráfico existir, atualizar com cores do tema claro
                    if (chartInstance) {
                        updateChartColors(false);
                    }
                }
            });
        }
    };

    // Configurar toggle de tema após o DOM estar completamente carregado
    setupThemeToggle();

    // Dados de consumo passados pelo PHP (espera-se um array de objetos: { data_leitura: 'YYYY-MM-DD', consumo: X })
    // window.consumoDiarioGlobal já deve estar filtrado para consumo > 0 pelo PHP
    const rawDailyConsumptions = Array.isArray(window.consumoDiarioGlobal) ? window.consumoDiarioGlobal : [];

    // --- Funções de Cache ---
    const getCacheKey = (type) => `${CACHE_PREFIX}${type}`;

    const getCachedData = (type) => {
        try {
            const cached = localStorage.getItem(getCacheKey(type));
            return cached ? JSON.parse(cached) : null;
        } catch (e) {
            console.warn('Erro ao ler cache do localStorage:', e);
            return null;
        }
    };

    const saveToCache = (type, data) => {
        try {
            localStorage.setItem(getCacheKey(type), JSON.stringify(data));
        } catch (e) {
            console.warn('Erro ao salvar no localStorage (limite pode ter sido excedido):', e);
            // Tentar limpar caches antigos de outros tipos para liberar espaço
            ['daily', 'weekly', 'monthly'].forEach(t => {
                if (t !== type) localStorage.removeItem(getCacheKey(t));
            });
            // Tentar salvar novamente
            try {
                localStorage.setItem(getCacheKey(type), JSON.stringify(data));
            } catch (e2) {
                console.error('Falha ao salvar no localStorage mesmo após limpeza:', e2);
            }
        }
    };

    // Limpar todos os caches relacionados ao gráfico (útil em atualizações maiores)
    const clearAllChartCaches = () => {
        ['daily', 'weekly', 'monthly'].forEach(type => {
            localStorage.removeItem(getCacheKey(type));
        });
        console.log('Caches do gráfico limpos.');
    };
    // Descomente a linha abaixo para limpar o cache ao carregar a página, útil durante o desenvolvimento.
    // clearAllChartCaches();


    // --- Funções de Agregação de Dados para o Gráfico ---

    // Nomes dos meses para rótulos amigáveis
    const monthNames = [
        'Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun',
        'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'
    ];

    // Função para atualizar as cores do gráfico com base no tema
    const updateChartColors = (isDarkTheme) => {
        if (!chartInstance) return;

        // Definir cores baseadas no tema atual
        const chartColors = isDarkTheme ? {
            backgroundColor: 'rgba(96, 165, 250, 0.2)', // Azul mais claro e transparente para tema escuro
            borderColor: 'rgba(96, 165, 250, 0.8)', // Azul mais claro para tema escuro
            gridColor: 'rgba(156, 163, 175, 0.2)', // Cinza mais claro para tema escuro
            textColor: '#E5E7EB' // Texto claro para tema escuro
        } : {
            backgroundColor: 'rgba(59, 130, 246, 0.2)', // Azul padrão e transparente para tema claro
            borderColor: 'rgba(59, 130, 246, 0.8)', // Azul padrão para tema claro
            gridColor: 'rgba(107, 114, 128, 0.2)', // Cinza padrão para tema claro
            textColor: '#1F2937' // Texto escuro para tema claro
        };

        // Atualizar cores do dataset
        chartInstance.data.datasets.forEach(dataset => {
            dataset.backgroundColor = chartColors.backgroundColor;
            dataset.borderColor = chartColors.borderColor;
        });

        // Atualizar cores das escalas
        chartInstance.options.scales.x.grid.color = chartColors.gridColor;
        chartInstance.options.scales.x.ticks.color = chartColors.textColor;
        chartInstance.options.scales.y.grid.color = chartColors.gridColor;
        chartInstance.options.scales.y.ticks.color = chartColors.textColor;

        // Atualizar cores dos títulos
        if (chartInstance.options.plugins.title) {
            chartInstance.options.plugins.title.color = chartColors.textColor;
        }

        // Atualizar o gráfico
        chartInstance.update();
    };


    // Função para obter o número da semana no ano (ISO 8601)
    const getWeekNumber = (d) => {
        d = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
        d.setUTCDate(d.getUTCDate() + 4 - (d.getUTCDay() || 7));
        const yearStart = new Date(Date.UTC(d.getUTCFullYear(), 0, 1));
        return Math.ceil((((d - yearStart) / 86400000) + 1) / 7);
    };

    const aggregateData = (type) => {
        if (!rawDailyConsumptions || rawDailyConsumptions.length === 0) {
            return {
                labels: [],
                data: []
            };
        }

        let aggregated = {}; // { 'label': { sum: X, count: Y } }

        rawDailyConsumptions.forEach(item => {
            const date = new Date(item.data_leitura + 'T00:00:00'); // Adiciona T00:00:00 para evitar problemas de fuso horário
            const consumo = Number(item.consumo);

            if (isNaN(date.getTime()) || isNaN(consumo) || consumo < 0) {
                console.warn('Dado inválido encontrado durante agregação:', item);
                return;
            }

            let key = '';
            if (type === 'daily') {
                // Formato DD/MM
                key = `${String(date.getDate()).padStart(2, '0')}/${String(date.getMonth() + 1).padStart(2, '0')}`;
            } else if (type === 'weekly') {
                const year = date.getFullYear();
                const week = getWeekNumber(date);
                key = `Sem ${week}/${String(year).slice(-2)}`; // Ex: Sem 23/25
            } else if (type === 'monthly') {
                key = monthNames[date.getMonth()]; // Ex: Jan, Fev
            }

            if (!aggregated[key]) {
                aggregated[key] = {
                    sum: 0,
                    count: 0,
                    firstDate: date
                };
            }
            aggregated[key].sum += consumo;
            aggregated[key].count++;
        });

        // Ordenar as chaves para garantir a ordem cronológica (especialmente para semanal/mensal)
        const sortedKeys = Object.keys(aggregated).sort((a, b) => {
            if (type === 'daily' || type === 'weekly' || type === 'monthly') {
                // Para semanal e mensal, a ordenação pela primeira data do período é mais robusta
                return aggregated[a].firstDate - aggregated[b].firstDate;
            }
            return a.localeCompare(b, undefined, {
                numeric: true
            }); // Ordenação padrão
        });

        const labels = sortedKeys;
        const data = sortedKeys.map(key => {
            if (type === 'daily') {
                return aggregated[key].sum; // Para diário, a soma é o próprio valor do dia
            }
            // Para semanal e mensal, calculamos a média do período
            return aggregated[key].count > 0 ? Math.round(aggregated[key].sum / aggregated[key].count) : 0;
        });

        return {
            labels,
            data
        };
    };


    // --- Inicialização e Atualização do Gráfico ---
    const initChart = () => {
        const ctx = document.getElementById('consumoChart');
        if (!ctx) {
            console.error('Elemento canvas #consumoChart não encontrado.');
            return;
        }
        const chartContainer = ctx.parentElement;

        if (rawDailyConsumptions.length < 1 && activeChartType === 'daily') { // Menos de 1 para diário, talvez 2 para outros tipos se forem baseados em diferenças
            chartContainer.innerHTML = `
                <div class="text-center text-muted p-4 d-flex flex-column align-items-center justify-content-center h-100">
                    <i class="bi bi-bar-chart-line fs-1 mb-3"></i>
                    <p class="mb-1">Sem dados de consumo para exibir.</p>
                    <p class="small">Registre novas leituras para visualizar o gráfico.</p>
                </div>
            `;
            return;
        }

        const chartData = getCachedData(activeChartType) || aggregateData(activeChartType);
        if (!chartData.labels.length || !chartData.data.length) {
            chartContainer.innerHTML = `
                <div class="text-center text-muted p-4 d-flex flex-column align-items-center justify-content-center h-100">
                    <i class="bi bi-emoji-frown fs-1 mb-3"></i>
                    <p class="mb-1">Não há dados suficientes para o período ou tipo de gráfico selecionado.</p>
                     <p class="small">Tente um período diferente ou registre mais leituras.</p>
                </div>
            `;
            return;
        }


        const chartConfig = {
            type: 'line', // Linha para diário, barra para semanal/mensal pode ser uma opção
            data: {
                labels: chartData.labels,
                datasets: [{
                    label: `Consumo ${activeChartType === 'daily' ? 'Diário' : activeChartType === 'weekly' ? 'Médio Semanal' : 'Médio Mensal'} (kWh)`,
                    data: chartData.data,
                    borderColor: 'var(--primary-color, #3B82F6)',
                    backgroundColor: 'rgba(59, 130, 246, 0.1)', // primary-color com alpha
                    fill: true,
                    tension: 0.3, // Curva suave
                    borderWidth: 2,
                    pointRadius: 3,
                    pointHoverRadius: 6,
                    pointBackgroundColor: 'var(--primary-color, #3B82F6)',
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { // Melhora a interatividade do tooltip
                    mode: 'index',
                    intersect: false,
                },
                plugins: {
                    legend: {
                        position: 'top',
                        labels: {
                            font: {
                                family: 'Poppins',
                                size: 13
                            },
                            color: 'var(--text-secondary-color, #4B5563)',
                            padding: 15
                        }
                    },
                    tooltip: {
                        enabled: true,
                        backgroundColor: 'var(--text-primary-color, #1F2937)',
                        titleFont: {
                            size: 14,
                            family: 'Poppins',
                            weight: '600'
                        },
                        bodyFont: {
                            size: 12,
                            family: 'Poppins'
                        },
                        padding: 12,
                        cornerRadius: 8,
                        boxPadding: 4,
                        callbacks: {
                            label: (context) => {
                                let label = context.dataset.label || '';
                                if (label) {
                                    label += ': ';
                                }
                                if (context.parsed.y !== null) {
                                    label += `${context.parsed.y.toFixed(0)} kWh`;
                                }
                                return label;
                            }
                        }
                    },
                    zoom: { // Configuração do plugin de zoom
                        pan: {
                            enabled: true,
                            mode: 'x',
                            threshold: 5, // Sensibilidade do pan
                        },
                        zoom: {
                            wheel: {
                                enabled: true
                            },
                            pinch: {
                                enabled: true
                            },
                            mode: 'x',
                        }
                    }
                },
                scales: {
                    x: {
                        grid: {
                            display: false
                        },
                        ticks: {
                            font: {
                                family: 'Poppins',
                                size: 11
                            },
                            color: 'var(--text-muted-color, #6B7280)',
                            maxRotation: 45, // Rotaciona os labels se ficarem muito juntos
                            minRotation: 0
                        }
                    },
                    y: {
                        beginAtZero: true,
                        grid: {
                            color: 'var(--border-color, #E5E7EB)'
                        },
                        ticks: {
                            font: {
                                family: 'Poppins',
                                size: 11
                            },
                            color: 'var(--text-muted-color, #6B7280)',
                            callback: function (value) { // Adiciona 'kWh' ao eixo Y
                                return value + ' kWh';
                            }
                        }
                    }
                },
                animation: { // Animações mais suaves
                    duration: 800,
                    easing: 'easeInOutQuart'
                }
            }
        };

        // Mudar para gráfico de barras para visualizações agregadas (semanal/mensal)
        if (activeChartType === 'weekly' || activeChartType === 'monthly') {
            chartConfig.type = 'bar';
            chartConfig.data.datasets[0].backgroundColor = 'rgba(59, 130, 246, 0.7)'; // Cor sólida para barras
            chartConfig.data.datasets[0].borderColor = 'var(--primary-dark-color, #2563EB)';
            chartConfig.data.datasets[0].borderWidth = 1;
            chartConfig.data.datasets[0].borderRadius = 4;
            // Remover tensão para gráficos de barra
            delete chartConfig.data.datasets[0].tension;
            delete chartConfig.data.datasets[0].pointRadius;
            delete chartConfig.data.datasets[0].pointHoverRadius;
            delete chartConfig.data.datasets[0].pointBackgroundColor;
        }


        if (chartInstance) {
            chartInstance.destroy();
        }
        chartInstance = new Chart(ctx, chartConfig);
        saveToCache(activeChartType, chartData); // Salva os dados processados no cache
    };

    const debounce = (func, wait) => {
        let timeout;
        return (...args) => {
            clearTimeout(timeout);
            timeout = setTimeout(() => func.apply(this, args), wait);
        };
    };

    window.updateChart = (type) => {
        if (type === activeChartType && chartInstance) return; // Não faz nada se o tipo não mudou

        activeChartType = type;
        const loader = document.getElementById('chartLoader');
        if (loader) loader.classList.remove('d-none');

        // Simula um pequeno delay para o loader ser visível e dar feedback
        setTimeout(() => {
            try {
                const newAggregatedData = aggregateData(activeChartType);

                if (!newAggregatedData.labels.length || !newAggregatedData.data.length) {
                    const chartContainer = document.getElementById('consumoChart').parentElement;
                    chartContainer.innerHTML = `
                        <div class="text-center text-muted p-4 d-flex flex-column align-items-center justify-content-center h-100">
                             <i class="bi bi-emoji-frown fs-1 mb-3"></i>
                            <p class="mb-1">Não há dados suficientes para o período '${type}'.</p>
                             <p class="small">Tente um período diferente ou registre mais leituras.</p>
                        </div>
                    `;
                    if (loader) loader.classList.add('d-none');
                    if (chartInstance) {
                        chartInstance.destroy();
                        chartInstance = null;
                    } // Destroi instância antiga
                    return;
                }

                // Se o canvas foi substituído por mensagem, recriá-lo
                const chartContainer = document.getElementById('consumoChart')?.parentElement;
                if (chartContainer && !document.getElementById('consumoChart')) {
                    chartContainer.innerHTML = '<div id="chartLoader" class="spinner-border text-primary d-none" role="status" aria-hidden="true"><span class="visually-hidden">Carregando...</span></div><canvas id="consumoChart" style="max-height: 350px;"></canvas>';
                }


                if (chartInstance) { // Atualiza o gráfico existente
                    chartInstance.data.labels = newAggregatedData.labels;
                    chartInstance.data.datasets[0].data = newAggregatedData.data;
                    chartInstance.data.datasets[0].label = `Consumo ${type === 'daily' ? 'Diário' : type === 'weekly' ? 'Médio Semanal' : 'Médio Mensal'} (kWh)`;

                    // Mudar tipo de gráfico se necessário
                    const newChartTypeConfig = (type === 'weekly' || type === 'monthly') ? 'bar' : 'line';
                    if (chartInstance.config.type !== newChartTypeConfig) {
                        chartInstance.config.type = newChartTypeConfig;
                        if (newChartTypeConfig === 'bar') {
                            chartInstance.config.data.datasets[0].backgroundColor = 'rgba(59, 130, 246, 0.7)';
                            chartInstance.config.data.datasets[0].borderColor = 'var(--primary-dark-color, #2563EB)';
                            chartInstance.config.data.datasets[0].borderWidth = 1;
                            chartInstance.config.data.datasets[0].borderRadius = 4;
                            delete chartInstance.config.data.datasets[0].tension;
                        } else { // line
                            chartInstance.config.data.datasets[0].borderColor = 'var(--primary-color, #3B82F6)';
                            chartInstance.config.data.datasets[0].backgroundColor = 'rgba(59, 130, 246, 0.1)';
                            chartInstance.config.data.datasets[0].tension = 0.3;
                        }
                    }
                    chartInstance.update();
                } else { // Inicializa o gráfico se não existir (ex: após mensagem de "sem dados")
                    initChart();
                }
                saveToCache(activeChartType, newAggregatedData);
            } catch (e) {
                console.error('Erro ao atualizar o gráfico:', e);
                const chartContainer = document.getElementById('consumoChart')?.parentElement;
                if (chartContainer) {
                    chartContainer.innerHTML = `
                        <div class="text-center text-danger p-4">
                            <p>Erro ao atualizar o gráfico. Tente novamente.</p>
                        </div>`;
                }
            } finally {
                if (loader) loader.classList.add('d-none');
            }
        }, 250); // Pequeno delay para loader
    };
    // Expor a função globalmente para ser chamada pelos botões no HTML
    window.updateChart = debounce(window.updateChart, 300);


    // --- Validação de Formulários ---
    const validateForm = (formId) => {
        const form = document.getElementById(formId);
        if (!form) return;

        form.addEventListener('submit', (event) => {
            let isValid = true;
            const inputs = form.querySelectorAll('input[required], textarea[required]'); // Inclui textareas se necessário

            inputs.forEach(input => {
                const errorDiv = document.getElementById(`${input.id}Error`) || input.nextElementSibling; // Tenta pegar div de erro específica ou próximo irmão
                input.classList.remove('is-invalid');
                if (errorDiv && errorDiv.classList.contains('invalid-feedback')) errorDiv.textContent = '';

                if (!input.value.trim()) {
                    input.classList.add('is-invalid');
                    if (errorDiv) errorDiv.textContent = 'Este campo é obrigatório.';
                    isValid = false;
                } else if (input.type === 'number' || input.inputMode === 'numeric' || input.inputMode === 'decimal') {
                    const value = parseFloat(input.value.replace(',', '.')); // Aceita vírgula como decimal
                    if (isNaN(value)) {
                        input.classList.add('is-invalid');
                        if (errorDiv) errorDiv.textContent = 'Por favor, insira um número válido.';
                        isValid = false;
                    } else if (input.min && value < parseFloat(input.min)) {
                        input.classList.add('is-invalid');
                        if (errorDiv) errorDiv.textContent = `O valor deve ser no mínimo ${input.min}.`;
                        isValid = false;
                    } else if (input.pattern && input.id.includes('leitura_atual') && !/^\d+$/.test(input.value)) {
                        // Validação específica para leitura_atual (apenas inteiros)
                        input.classList.add('is-invalid');
                        if (errorDiv) errorDiv.textContent = 'A leitura deve ser um número inteiro positivo.';
                        isValid = false;
                    }
                }
                // Adicionar mais validações específicas se necessário (ex: formato de data)
            });

            if (!isValid) {
                event.preventDefault();
                event.stopPropagation();
            }
        });
    };

    // Validação em tempo real para o formulário de leitura
    function setupRealTimeValidation() {
        const leituraAtualInput = document.getElementById('leitura_atual');
        const dataLeituraInput = document.getElementById('data_leitura');
        const trocaRelogioCheckbox = document.getElementById('troca_relogio');
        const notaInput = document.getElementById('nota');
        const errorDiv = document.getElementById('form-error');

        if (!leituraAtualInput || !dataLeituraInput) return;

        // Validação da leitura atual
        leituraAtualInput.addEventListener('input', function () {
            const value = this.value.trim();

            if (!value) {
                this.classList.add('is-invalid');
                errorDiv.textContent = 'A leitura atual é obrigatória.';
            } else if (isNaN(value) || parseInt(value) < 0 || value !== parseInt(value).toString()) {
                this.classList.add('is-invalid');
                errorDiv.textContent = 'A leitura deve ser um número inteiro não negativo.';
            } else {
                this.classList.remove('is-invalid');
                this.classList.add('is-valid');
                errorDiv.textContent = '';
            }
        });

        // Validação da data
        dataLeituraInput.addEventListener('input', function () {
            const value = this.value.trim();

            if (!value) {
                this.classList.add('is-invalid');
                errorDiv.textContent = 'A data da leitura é obrigatória.';
            } else {
                this.classList.remove('is-invalid');
                this.classList.add('is-valid');
                errorDiv.textContent = '';
            }
        });

        // Pré-preenchimento da nota quando marcar troca de relógio
        if (trocaRelogioCheckbox && notaInput) {
            trocaRelogioCheckbox.addEventListener('change', function () {
                if (this.checked) {
                    // Se a nota estiver vazia ou não contiver já a indicação de troca
                    if (!notaInput.value.trim() || notaInput.value.indexOf('[TROCA DE RELÓGIO]') === -1) {
                        notaInput.value = '[TROCA DE RELÓGIO] ' + notaInput.value.trim();
                    }
                    // Adicionar classe visual para indicar que a leitura pode ser menor
                    leituraAtualInput.classList.add('troca-relogio');
                } else {
                    // Remover a indicação de troca se existir
                    notaInput.value = notaInput.value.replace('[TROCA DE RELÓGIO] ', '');
                    // Remover classe visual
                    leituraAtualInput.classList.remove('troca-relogio');
                }
            });
        }
    }

    // Inicializar validação em tempo real
    setupRealTimeValidation();

    // --- Inicializações ---
    // Tenta carregar o gráfico com o tipo 'daily' por padrão ou o tipo ativo nos botões (se houver)
    const initialChartPeriodEl = document.querySelector('input[name="chartPeriodToggle"]:checked');
    activeChartType = initialChartPeriodEl ? initialChartPeriodEl.value : 'daily';

    initChart(); // Inicializa o gráfico com os dados e tipo padrão/ativo

    // Adiciona listeners de validação aos formulários
    validateForm('leituraForm');
    validateForm('configForm');
    validateForm('editForm');
    // Se houver um formulário de config no relatorio.php, adicione aqui também
    if (document.getElementById('configFormRel')) {
        validateForm('configFormRel');
    }

    // Lógica para manter o estado ativo dos botões de período do gráfico após o reload da página (se necessário)
    // O PHP já está fazendo isso com o 'checked' nos inputs, então pode não ser necessário aqui.
    // Mas se o JS mudar o período, e a página recarregar por outro motivo, o PHP pode não saber.
    // Para garantir:
    const chartPeriodButtons = document.querySelectorAll('input[name="chartPeriodToggle"]');
    chartPeriodButtons.forEach(button => {
        if (button.value === activeChartType) {
            button.checked = true;
        }
        // O onchange já está no HTML, chamando window.updateChart()
    });

});

// A função fillEditModal já está no escopo global via index.php, o que é bom.
// Se precisar movê-la para cá, lembre-se de exportá-la para o window object se chamada do HTML.
// window.fillEditModal = (id, leitura_kwh, data_leitura, nota) => { ... };
