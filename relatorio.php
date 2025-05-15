<?php
// Conteúdo PHP existente de relatorio.php ...
include 'config.php';

// Filtro de ano
$year = isset($_GET['year']) ? intval($_GET['year']) : date('Y');
$activeTab = isset($_GET['tab']) ? $_GET['tab'] : 'monthly';

// Buscar leituras do ano selecionado com notas (para verificar trocas de relógio)
$stmt = $pdo->prepare("SELECT l.id, l.leitura_kwh, l.data_leitura, n.nota 
FROM leituras l 
LEFT JOIN notas n ON n.leitura_id = l.id 
WHERE YEAR(l.data_leitura) = ? 
ORDER BY l.data_leitura ASC, l.id ASC");
$stmt->execute([$year]);
$leituras_db = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Agregar leituras por dia (pegar a última leitura do dia)
$dailyReadings = [];
foreach ($leituras_db as $leitura_item) {
    $date = date('Y-m-d', strtotime($leitura_item['data_leitura']));
    // Pega a última leitura do dia, ou a de maior ID se houver múltiplas no mesmo timestamp (improvável com DATE)
    if (!isset($dailyReadings[$date]) || strtotime($leitura_item['data_leitura']) >= strtotime($dailyReadings[$date]['data_leitura'])) {
         if (isset($dailyReadings[$date]) && strtotime($leitura_item['data_leitura']) == strtotime($dailyReadings[$date]['data_leitura']) && $leitura_item['id'] < $dailyReadings[$date]['id']) {
            // Mantém a leitura com ID maior se as datas forem idênticas
        } else {
            $dailyReadings[$date] = $leitura_item;
        }
    }
}
$leituras_processadas = array_values($dailyReadings); // Agora $leituras_processadas contém uma leitura por dia

// Processar dados mensais
$monthlyData = array_fill(0, 12, [
    'monthName' => '', // Adicionado para nome do mês
    'totalConsumption' => 0,
    'averageDaily' => 0,
    'totalCost' => 0,
    'daysWithReadings' => 0 // Para calcular média diária corretamente
]);
$monthNames = ['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];


// Buscar tarifa para calcular custo
$stmt_config = $pdo->query("SELECT tarifa_kwh FROM configuracoes ORDER BY id DESC LIMIT 1");
$config = $stmt_config->fetch(PDO::FETCH_ASSOC);
$tarifa_kwh = $config['tarifa_kwh'] ?? 1.10;


// Inicializar dados mensais com nomes
for ($m = 0; $m < 12; $m++) {
    $monthlyData[$m]['monthName'] = $monthNames[$m];
}

$consumo_diario_relatorio = [];
// Primeiro, calcular o consumo diário com base nas leituras diárias agregadas
for ($i = 0; $i < count($leituras_processadas); $i++) {
    if ($i > 0) {
        // Verifica se a data da leitura atual é posterior à data da leitura anterior
        // E se a leitura atual é maior que a anterior (evitando problemas com trocas de relógio não marcadas ou leituras erradas)
        if (strtotime($leituras_processadas[$i]['data_leitura']) > strtotime($leituras_processadas[$i-1]['data_leitura']) &&
            $leituras_processadas[$i]['leitura_kwh'] >= $leituras_processadas[$i-1]['leitura_kwh']) {
            
            $consumo = (int)round($leituras_processadas[$i]['leitura_kwh'] - $leituras_processadas[$i-1]['leitura_kwh']);
            $consumo_diario_relatorio[] = [
                'data_leitura' => $leituras_processadas[$i]['data_leitura'],
                'consumo' => $consumo >= 0 ? $consumo : 0 // Garante não negativo
            ];
        } else if (strpos(strtolower($leituras_processadas[$i]['nota'] ?? ''), 'troca de relógio') !== false && $i > 0) {
            // Se for troca de relógio, o consumo do dia da troca é a própria leitura (se for o início do novo relógio)
            // Esta lógica pode precisar de ajuste fino. Por ora, consideramos a leitura como consumo do dia.
             $consumo_diario_relatorio[] = [
                'data_leitura' => $leituras_processadas[$i]['data_leitura'],
                'consumo' => (int)$leituras_processadas[$i]['leitura_kwh']
            ];
        }
        // Se não, o consumo não pode ser determinado confiavelmente para este par.
    }
}


// Agora agregar o consumo diário por mês
foreach ($consumo_diario_relatorio as $consumo_dia) {
    $month_index = (int)date('n', strtotime($consumo_dia['data_leitura'])) - 1;
    if ($consumo_dia['consumo'] > 0) { // Apenas considera dias com consumo positivo
        $monthlyData[$month_index]['totalConsumption'] += $consumo_dia['consumo'];
        $monthlyData[$month_index]['daysWithReadings'] += 1;
    }
}

// Calcular média diária e custo total
foreach ($monthlyData as $m_idx => &$data) { // Usar referência para modificar o array
    if ($data['daysWithReadings'] > 0) {
        $data['averageDaily'] = $data['totalConsumption'] / $data['daysWithReadings'];
    }
    $data['totalCost'] = $data['totalConsumption'] * $tarifa_kwh;
}
unset($data); // Destruir referência


// Processar dados para padrões por dia da semana
$dayOfWeekData = array_fill(0, 7, ['dayName' => '', 'totalConsumption' => 0, 'count' => 0, 'averageConsumption' => 0]);
$dayNames = ["Domingo", "Segunda", "Terça", "Quarta", "Quinta", "Sexta", "Sábado"];

foreach ($dayNames as $idx => $name) {
    $dayOfWeekData[$idx]['dayName'] = $name;
}

foreach ($consumo_diario_relatorio as $reading) {
    if ($reading['consumo'] > 0) {
        $dayOfWeek = (int)date('w', strtotime($reading['data_leitura'])); // 0 (Dom) a 6 (Sáb)
        $dayOfWeekData[$dayOfWeek]['totalConsumption'] += $reading['consumo'];
        $dayOfWeekData[$dayOfWeek]['count']++;
    }
}

foreach ($dayOfWeekData as &$day) {
    if ($day['count'] > 0) {
        $day['averageConsumption'] = $day['totalConsumption'] / $day['count'];
    }
}
unset($day);

// Processar dados para distribuição de consumo
$distributionData = [
    ['name' => '0-5 kWh', 'value' => 0, 'color' => '#4ADE80'],    // green-400
    ['name' => '6-10 kWh', 'value' => 0, 'color' => '#A3E635'],   // lime-400
    ['name' => '11-15 kWh', 'value' => 0, 'color' => '#FACC15'],  // yellow-400
    ['name' => '16-20 kWh', 'value' => 0, 'color' => '#FB923C'],  // orange-400
    ['name' => '20+ kWh', 'value' => 0, 'color' => '#F87171']     // red-400
];

foreach ($consumo_diario_relatorio as $reading) {
    $consumption = $reading['consumo'];
    if ($consumption > 0) {
        if ($consumption <= 5) $distributionData[0]['value']++;
        elseif ($consumption <= 10) $distributionData[1]['value']++;
        elseif ($consumption <= 15) $distributionData[2]['value']++;
        elseif ($consumption <= 20) $distributionData[3]['value']++;
        else $distributionData[4]['value']++;
    }
}


// Lógica para exportar CSV
if (isset($_GET['export_csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="relatorio_consumo_anual_' . $year . '.csv"');
    $output = fopen('php://output', 'w');
    // Adicionar BOM para UTF-8 no Excel
    fwrite($output, "\xEF\xBB\xBF");

    fputcsv($output, ['Mês', 'Consumo Total (kWh)', 'Média Diária (kWh)', 'Custo Total (R$)']);
    foreach ($monthlyData as $data) {
        fputcsv($output, [
            $data['monthName'],
            number_format($data['totalConsumption'], 1, ',', '.'),
            number_format($data['averageDaily'], 1, ',', '.'),
            number_format($data['totalCost'], 2, ',', '.')
        ]);
    }
    fclose($output);
    exit;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>KMKZ Energy - Relatórios</title>
    <meta name="description" content="KMKZ Clan Energy - Relatórios de consumo de energia.">
    <meta name="theme-color" content="#2563EB"> <link rel="icon" href="/favicon.ico"> 
    <link rel="apple-touch-icon" href="/assets/icons/icon-192x192.png"> 
    <link rel="manifest" href="/manifest.json"> 

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&family=Roboto+Mono:wght@400;500&display=swap" rel="stylesheet">
    <link href="style.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
</head>
<body>
    <nav class="navbar navbar-expand-lg navbar-dark fixed-top shadow-sm" aria-label="Navegação principal">
        <div class="container-fluid">
            <a class="navbar-brand fw-bold" href="index.php"><i class="bi bi-lightning-charge-fill me-2"></i>KMKZ Energy</a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav" aria-controls="navbarNav" aria-expanded="false" aria-label="Alternar navegação">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ms-auto">
                    <li class="nav-item"><a class="nav-link" href="index.php"><i class="bi bi-grid-1x2-fill me-1"></i>Dashboard</a></li>
                    <li class="nav-item"><a class="nav-link active" href="relatorio.php" aria-current="page"><i class="bi bi-file-earmark-bar-graph-fill me-1"></i>Relatórios</a></li>
                    <li class="nav-item">
                        <div class="theme-toggle-wrapper ms-2">
                            <label class="theme-toggle" for="themeToggle">
                                <input type="checkbox" id="themeToggle">
                                <span class="theme-toggle-track">
                                    <span class="theme-toggle-icon light"><i class="bi bi-sun-fill"></i></span>
                                    <span class="theme-toggle-icon dark"><i class="bi bi-moon-fill"></i></span>
                                </span>
                            </label>
                        </div>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <div class="container mt-5 pt-4">
        <header class="mb-4 d-flex flex-column flex-md-row justify-content-between align-items-md-center">
            <div>
                <h1 class="display-5 fw-semibold text-dark">Relatórios de Consumo</h1>
                <p class="lead text-muted">Análise detalhada do seu histórico energético no ano de <?php echo $year; ?>.</p>
            </div>
            <div class="d-flex align-items-center mt-3 mt-md-0">
                <a href="relatorio.php?year=<?php echo $year - 1; ?>&tab=<?php echo $activeTab; ?>" class="btn btn-outline-primary btn-sm me-2" title="Ano Anterior"><i class="bi bi-arrow-left-circle"></i></a>
                <span class="fw-semibold fs-5 me-2"><?php echo $year; ?></span>
                <a href="relatorio.php?year=<?php echo $year + 1; ?>&tab=<?php echo $activeTab; ?>" class="btn btn-outline-primary btn-sm <?php echo $year >= date('Y') ? 'disabled' : ''; ?>" title="Próximo Ano"><i class="bi bi-arrow-right-circle"></i></a>
            </div>
        </header>

        <ul class="nav nav-tabs nav-fill mb-4" id="reportTab" role="tablist">
            <li class="nav-item" role="presentation">
                <a class="nav-link <?php echo $activeTab === 'monthly' ? 'active' : ''; ?>" id="monthly-tab" href="?year=<?php echo $year; ?>&tab=monthly" role="tab" aria-controls="monthly-content" aria-selected="<?php echo $activeTab === 'monthly' ? 'true' : 'false'; ?>"><i class="bi bi-calendar-month me-1"></i>Consumo Mensal</a>
            </li>
            <li class="nav-item" role="presentation">
                <a class="nav-link <?php echo $activeTab === 'weekly' ? 'active' : ''; ?>" id="weekly-tab" href="?year=<?php echo $year; ?>&tab=weekly" role="tab" aria-controls="weekly-content" aria-selected="<?php echo $activeTab === 'weekly' ? 'true' : 'false'; ?>"><i class="bi bi-calendar-week me-1"></i>Padrões Semanais</a>
            </li>
            <li class="nav-item" role="presentation">
                <a class="nav-link <?php echo $activeTab === 'distribution' ? 'active' : ''; ?>" id="distribution-tab" href="?year=<?php echo $year; ?>&tab=distribution" role="tab" aria-controls="distribution-content" aria-selected="<?php echo $activeTab === 'distribution' ? 'true' : 'false'; ?>"><i class="bi bi-pie-chart-fill me-1"></i>Distribuição Diária</a>
            </li>
        </ul>

        <div class="tab-content" id="reportTabContent">
            <div class="tab-pane fade <?php echo $activeTab === 'monthly' ? 'show active' : ''; ?>" id="monthly-content" role="tabpanel" aria-labelledby="monthly-tab">
                <div class="card shadow-sm border-0 mb-4">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h5 class="card-title fw-semibold"><i class="bi bi-bar-chart-line-fill me-2"></i>Visão Geral Mensal</h5>
                            <a href="relatorio.php?year=<?php echo $year; ?>&tab=monthly&export_csv=1" class="btn btn-sm btn-outline-success"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Exportar CSV</a>
                        </div>
                        <p class="text-muted mb-3">Consumo total, média diária e custo estimado para cada mês de <?php echo $year; ?>.</p>
                        <div style="height: 400px;">
                            <canvas id="monthlyConsumptionChart"></canvas>
                        </div>
                    </div>
                </div>

                <div class="row g-4">
                    <div class="col-md-6">
                        <div class="card shadow-sm border-0 h-100">
                            <div class="card-body">
                                <h5 class="card-title fw-semibold"><i class="bi bi-graph-up me-2"></i>Média Diária (kWh)</h5>
                                <div style="height: 300px;">
                                    <canvas id="averageDailyChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="card shadow-sm border-0 h-100">
                            <div class="card-body">
                                <h5 class="card-title fw-semibold"><i class="bi bi-currency-dollar me-2"></i>Custo Mensal (R$)</h5>
                                <div style="height: 300px;">
                                    <canvas id="monthlyCostChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="tab-pane fade <?php echo $activeTab === 'weekly' ? 'show active' : ''; ?>" id="weekly-content" role="tabpanel" aria-labelledby="weekly-tab">
                <div class="card shadow-sm border-0 mb-4">
                    <div class="card-body">
                        <h5 class="card-title fw-semibold"><i class="bi bi-calendar-event-fill me-2"></i>Consumo Médio por Dia da Semana</h5>
                        <p class="text-muted mb-3">Identifique os dias com maior e menor consumo médio em <?php echo $year; ?>.</p>
                        <div style="height: 400px;">
                            <canvas id="dayOfWeekChart"></canvas>
                        </div>
                    </div>
                </div>
                 <div class="card shadow-sm border-0">
                    <div class="card-body">
                        <h5 class="card-title fw-semibold"><i class="bi bi-lightbulb-fill me-2"></i>Insights e Dicas</h5>
                         <p class="text-muted">Compreender os padrões semanais pode ajudar a otimizar o uso de energia.</p>
                        <ul class="list-group list-group-flush">
                            <li class="list-group-item"><i class="bi bi-check-circle-fill text-success me-2"></i>Identifique picos de consumo e suas possíveis causas (ex: uso intensivo de certos aparelhos).</li>
                            <li class="list-group-item"><i class="bi bi-check-circle-fill text-success me-2"></i>Considere deslocar tarefas de alto consumo para dias de menor uso, se possível.</li>
                            <li class="list-group-item"><i class="bi bi-check-circle-fill text-success me-2"></i>Fins de semana costumam ter perfis diferentes; observe se o seu padrão se confirma.</li>
                        </ul>
                    </div>
                </div>
            </div>

            <div class="tab-pane fade <?php echo $activeTab === 'distribution' ? 'show active' : ''; ?>" id="distribution-content" role="tabpanel" aria-labelledby="distribution-tab">
                <div class="row g-4">
                    <div class="col-md-7">
                        <div class="card shadow-sm border-0 h-100">
                            <div class="card-body">
                                <h5 class="card-title fw-semibold"><i class="bi bi-pie-chart-fill me-2"></i>Distribuição do Consumo Diário (kWh)</h5>
                                <p class="text-muted mb-3">Frequência de dias em diferentes faixas de consumo em <?php echo $year; ?>.</p>
                                <div style="height: 350px;">
                                    <canvas id="distributionChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-5">
                        <div class="card shadow-sm border-0 h-100">
                            <div class="card-body">
                                <h5 class="card-title fw-semibold"><i class="bi bi-card-checklist me-2"></i>Legenda e Análise</h5>
                                <p class="text-muted mb-3">Entenda o que cada faixa representa:</p>
                                <ul class="list-unstyled">
                                    <?php foreach($distributionData as $item): ?>
                                    <li class="mb-2 d-flex align-items-center">
                                        <span class="d-inline-block me-2" style="width: 16px; height: 16px; border-radius: 4px; background-color: <?php echo $item['color']; ?>;"></span>
                                        <?php echo htmlspecialchars($item['name']); ?>: <strong><?php echo $item['value']; ?> dia(s)</strong>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                                <hr>
                                <p class="small text-muted">
                                    Se a maioria dos dias se concentra em faixas de consumo mais altas (ex: 15+ kWh),
                                    pode ser um indicativo para investigar aparelhos de alto consumo ou hábitos que podem ser otimizados.
                                </p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="configModalRel" tabindex="-1" aria-labelledby="configModalRelLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                 <div class="modal-header">
                    <h5 class="modal-title" id="configModalRelLabel"><i class="bi bi-sliders me-2"></i>Configurações Globais</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <div class="modal-body">
                    <p class="text-muted small">As configurações de tarifa e orçamento são globais e podem ser editadas no Dashboard.</p>
                    <form id="configFormRel" method="POST" action="index.php"> <input type="hidden" name="csrf_token" value="<?php echo function_exists('generateCsrfToken') ? generateCsrfToken() : ''; ?>">
                        <div class="mb-3">
                            <label for="tarifa_kwh_rel" class="form-label">Tarifa por kWh (R$)</label>
                            <input type="text" inputmode="decimal" class="form-control" id="tarifa_kwh_rel" name="tarifa_kwh" 
                                   value="<?php echo number_format($tarifa_kwh, 2, ',', '.'); ?>" required placeholder="Ex: 1,10">
                        </div>
                        <div class="mb-3">
                            <label for="orcamento_mensal_rel" class="form-label">Orçamento Mensal (R$)</label>
                            <input type="text" inputmode="decimal" class="form-control" id="orcamento_mensal_rel" name="orcamento_mensal" 
                                   value="<?php echo number_format($GLOBALS['orcamento_mensal'] ?? 280.00, 2, ',', '.'); ?>" required placeholder="Ex: 280,00">
                        </div>
                         <div class="mb-3">
                            <label for="meta_consumo_kwh_rel" class="form-label">Meta de Consumo Mensal (kWh) <small class="text-muted">(Opcional)</small></label>
                            <input type="number" inputmode="numeric" class="form-control" id="meta_consumo_kwh_rel" name="meta_consumo_kwh" 
                                   value="<?php echo isset($GLOBALS['meta_consumo_kwh_config']) && $GLOBALS['meta_consumo_kwh_config'] ? (int)$GLOBALS['meta_consumo_kwh_config'] : ''; ?>" placeholder="Ex: 250" min="0">
                        </div>
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check-lg me-2"></i>Salvar Configurações</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <footer class="mt-5 py-4 text-center">
        <div class="container">
            <p class="text-muted mb-0">&copy; <?php echo date('Y'); ?> KMKZ Energy. Todos os direitos reservados.</p>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Dados para os gráficos (passados do PHP)
        const monthlyChartData = <?php echo json_encode($monthlyData); ?>;
        const weeklyChartData = <?php echo json_encode($dayOfWeekData); ?>;
        const distributionChartData = <?php echo json_encode($distributionData); ?>;
        const currentYear = <?php echo $year; ?>;

        // Configurações comuns para os gráficos
        const defaultChartOptions = {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    position: 'top',
                    labels: { font: { family: 'Poppins' } }
                },
                tooltip: {
                    backgroundColor: '#1F2937', // gray-800
                    titleFont: { size: 14, family: 'Poppins' },
                    bodyFont: { size: 12, family: 'Poppins' },
                    padding: 10,
                    cornerRadius: 8
                }
            },
            scales: {
                x: {
                    grid: { display: false },
                    ticks: { font: { family: 'Poppins', size: 11 } }
                },
                y: {
                    beginAtZero: true,
                    grid: { color: '#E5E7EB' }, // gray-200
                    ticks: { font: { family: 'Poppins', size: 11 } }
                }
            }
        };
        
        document.addEventListener('DOMContentLoaded', function() {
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
            const themeToggle = document.getElementById('themeToggle');
            if (themeToggle) {
                themeToggle.addEventListener('change', function() {
                    if (this.checked) {
                        document.documentElement.setAttribute('data-theme', 'dark');
                        localStorage.setItem('theme', 'dark');
                    } else {
                        document.documentElement.setAttribute('data-theme', 'light');
                        localStorage.setItem('theme', 'light');
                    }
                });
            }
        });

        // Gráfico de Consumo Mensal (Barras)
        const monthlyCtx = document.getElementById('monthlyConsumptionChart')?.getContext('2d');
        if (monthlyCtx) {
            new Chart(monthlyCtx, {
                type: 'bar',
                data: {
                    labels: monthlyChartData.map(item => item.monthName),
                    datasets: [{
                        label: `Consumo Total (kWh) - ${currentYear}`,
                        data: monthlyChartData.map(item => item.totalConsumption),
                        backgroundColor: 'rgba(59, 130, 246, 0.7)', // primary-color with alpha
                        borderColor: 'rgba(59, 130, 246, 1)',
                        borderWidth: 1,
                        borderRadius: 4,
                        hoverBackgroundColor: 'rgba(37, 99, 235, 0.8)' // primary-dark-color
                    }]
                },
                options: defaultChartOptions
            });
        }

        // Gráfico de Média Diária por Mês (Linha)
        const avgDailyCtx = document.getElementById('averageDailyChart')?.getContext('2d');
        if (avgDailyCtx) {
            new Chart(avgDailyCtx, {
                type: 'line',
                data: {
                    labels: monthlyChartData.map(item => item.monthName),
                    datasets: [{
                        label: `Média Diária (kWh) - ${currentYear}`,
                        data: monthlyChartData.map(item => item.averageDaily.toFixed(1)),
                        borderColor: '#10B981', // secondary-color
                        backgroundColor: 'rgba(16, 185, 129, 0.1)',
                        fill: true,
                        tension: 0.3,
                        pointRadius: 4,
                        pointHoverRadius: 6
                    }]
                },
                options: defaultChartOptions
            });
        }
        
        // Gráfico de Custo Mensal (Barras)
        const costCtx = document.getElementById('monthlyCostChart')?.getContext('2d');
        if (costCtx) {
             new Chart(costCtx, {
                type: 'bar',
                data: {
                    labels: monthlyChartData.map(item => item.monthName),
                    datasets: [{
                        label: `Custo Estimado (R$) - ${currentYear}`,
                        data: monthlyChartData.map(item => item.totalCost.toFixed(2)),
                        backgroundColor: 'rgba(245, 158, 11, 0.7)', // accent-color (amber-500) with alpha
                        borderColor: 'rgba(245, 158, 11, 1)',
                        borderWidth: 1,
                        borderRadius: 4,
                        hoverBackgroundColor: 'rgba(217, 119, 6, 0.8)' // amber-600
                    }]
                },
                options: defaultChartOptions
            });
        }

        // Gráfico de Padrões por Dia da Semana (Barras)
        const dayOfWeekCtx = document.getElementById('dayOfWeekChart')?.getContext('2d');
        if (dayOfWeekCtx) {
            new Chart(dayOfWeekCtx, {
                type: 'bar',
                data: {
                    labels: weeklyChartData.map(item => item.dayName),
                    datasets: [{
                        label: `Consumo Médio (kWh) - ${currentYear}`,
                        data: weeklyChartData.map(item => item.averageConsumption.toFixed(1)),
                        backgroundColor: weeklyChartData.map((_, index) => index % 2 === 0 ? 'rgba(59, 130, 246, 0.7)' : 'rgba(96, 165, 250, 0.7)'), // Alternating blues
                        borderColor: '#2563EB',
                        borderWidth: 1,
                        borderRadius: 4
                    }]
                },
                options: defaultChartOptions
            });
        }
        
        // Gráfico de Distribuição de Consumo (Pizza/Doughnut)
        const distributionCtx = document.getElementById('distributionChart')?.getContext('2d');
        if (distributionCtx) {
            new Chart(distributionCtx, {
                type: 'doughnut', // ou 'pie'
                data: {
                    labels: distributionChartData.map(item => item.name),
                    datasets: [{
                        label: `Distribuição de Dias por Consumo - ${currentYear}`,
                        data: distributionChartData.map(item => item.value),
                        backgroundColor: distributionChartData.map(item => item.color),
                        hoverOffset: 8,
                        borderWidth: 2,
                        borderColor: '#FFFFFF' // white
                    }]
                },
                options: { // Specific options for doughnut chart
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'bottom',
                            labels: { font: { family: 'Poppins', size: 11 }, padding:15 }
                        },
                        tooltip: defaultChartOptions.plugins.tooltip
                    },
                    cutout: '50%' // For doughnut, remove or set to 0 for pie
                }
            });
        }

        // Ativar tooltips do Bootstrap (se houver elementos com data-bs-toggle="tooltip")
        var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'))
        var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
            return new bootstrap.Tooltip(tooltipTriggerEl)
        })

    </script>
</body>
</html>
