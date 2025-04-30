<?php
include 'config.php';

// Filtro de ano
$year = isset($_GET['year']) ? intval($_GET['year']) : date('Y');
$activeTab = isset($_GET['tab']) ? $_GET['tab'] : 'monthly';

// Buscar leituras do ano selecionado
$stmt = $pdo->prepare("SELECT id, leitura_kwh, data_leitura FROM leituras WHERE YEAR(data_leitura) = ? ORDER BY data_leitura ASC");
$stmt->execute([$year]);
$leituras = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Agregar leituras por dia (pegar a última leitura do dia)
$dailyReadings = [];
foreach ($leituras as $leitura) {
    $date = date('Y-m-d', strtotime($leitura['data_leitura']));
    if (!isset($dailyReadings[$date]) || $leitura['data_leitura'] > $dailyReadings[$date]['data_leitura']) {
        $dailyReadings[$date] = $leitura;
    }
}
$leituras = array_values($dailyReadings);

// Processar dados mensais
$monthlyData = array_fill(0, 12, [
    'month' => 0,
    'totalConsumption' => 0,
    'averageDaily' => 0,
    'totalCost' => 0
]);

$readingsByMonth = array_fill(0, 12, []);
foreach ($leituras as $leitura) {
    $month = (int)date('n', strtotime($leitura['data_leitura'])) - 1;
    $readingsByMonth[$month][] = $leitura;
}

// Buscar tarifa para calcular custo
$stmt_config = $pdo->query("SELECT tarifa_kwh FROM configuracoes ORDER BY id DESC LIMIT 1");
$config = $stmt_config->fetch(PDO::FETCH_ASSOC);
$tarifa_kwh = $config['tarifa_kwh'] ?? 1.10;

foreach ($readingsByMonth as $month => $monthReadings) {
    $monthlyData[$month]['month'] = $month;
    if (count($monthReadings) > 1) {
        $totalConsumption = 0;
        $days = count($monthReadings);
        for ($i = 1; $i < $days; $i++) {
            $consumption = $monthReadings[$i]['leitura_kwh'] - $monthReadings[$i - 1]['leitura_kwh'];
            if ($consumption > 0) {
                $totalConsumption += $consumption;
            }
        }
        $firstDay = new DateTime($monthReadings[0]['data_leitura']);
        $lastDay = new DateTime($monthReadings[$days - 1]['data_leitura']);
        $interval = $firstDay->diff($lastDay);
        $daysInPeriod = $interval->days + 1; // +1 para incluir o último dia
        $monthlyData[$month]['totalConsumption'] = $totalConsumption;
        $monthlyData[$month]['averageDaily'] = $daysInPeriod > 0 ? $totalConsumption / $daysInPeriod : 0;
        $monthlyData[$month]['totalCost'] = $totalConsumption * $tarifa_kwh;
    }
}

// Processar dados para padrões por dia da semana
$dayOfWeekData = array_fill(0, 7, [
    'day' => 0,
    'dayName' => '',
    'consumption' => 0,
    'count' => 0
]);

$dayNames = ["Domingo", "Segunda", "Terça", "Quarta", "Quinta", "Sexta", "Sábado"];
$processedReadings = [];
for ($i = 0; $i < count($leituras); $i++) {
    if ($i > 0) {
        $consumption = $leituras[$i]['leitura_kwh'] - $leituras[$i - 1]['leitura_kwh'];
        $processedReadings[] = [
            'data_leitura' => $leituras[$i]['data_leitura'],
            'consumption' => $consumption > 0 ? $consumption : 0
        ];
    } else {
        $processedReadings[] = [
            'data_leitura' => $leituras[$i]['data_leitura'],
            'consumption' => 0
        ];
    }
}

foreach ($processedReadings as $reading) {
    if ($reading['consumption'] > 0) {
        $dayOfWeek = (int)date('w', strtotime($reading['data_leitura']));
        $dayOfWeekData[$dayOfWeek]['day'] = $dayOfWeek;
        $dayOfWeekData[$dayOfWeek]['dayName'] = $dayNames[$dayOfWeek];
        $dayOfWeekData[$dayOfWeek]['consumption'] += $reading['consumption'];
        $dayOfWeekData[$dayOfWeek]['count'] += 1;
    }
}

foreach ($dayOfWeekData as &$day) {
    if ($day['count'] > 0) {
        $day['consumption'] = $day['consumption'] / $day['count'];
    }
    $day['dayName'] = $dayNames[$day['day']];
}
unset($day);

// Processar dados para distribuição de consumo
$distributionData = [
    ['name' => '0-5 kWh', 'value' => 0, 'color' => '#4ade80'],
    ['name' => '5-10 kWh', 'value' => 0, 'color' => '#a3e635'],
    ['name' => '10-15 kWh', 'value' => 0, 'color' => '#facc15'],
    ['name' => '15-20 kWh', 'value' => 0, 'color' => '#fb923c'],
    ['name' => '20+ kWh', 'value' => 0, 'color' => '#f87171']
];

foreach ($processedReadings as $reading) {
    $consumption = $reading['consumption'];
    if ($consumption > 0) {
        if ($consumption <= 5) {
            $distributionData[0]['value'] += 1;
        } elseif ($consumption <= 10) {
            $distributionData[1]['value'] += 1;
        } elseif ($consumption <= 15) {
            $distributionData[2]['value'] += 1;
        } elseif ($consumption <= 20) {
            $distributionData[3]['value'] += 1;
        } else {
            $distributionData[4]['value'] += 1;
        }
    }
}

// Lógica para exportar CSV
if (isset($_GET['export_csv'])) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="relatorio_anual_' . $year . '.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Mês', 'Consumo Total (kWh)', 'Média Diária (kWh)', 'Custo Total (R$)']);
    $monthNames = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];
    foreach ($monthlyData as $index => $data) {
        fputcsv($output, [
            $monthNames[$index],
            number_format($data['totalConsumption'], 1),
            number_format($data['averageDaily'], 1),
            number_format($data['totalCost'], 2)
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
    <title>Relatórios de Consumo Energético</title>
    <meta name="description" content="KMKZ Clan Energy - Site Oficial">
    <meta name="theme-color" content="#1a2b4b">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black">
    <link rel="manifest" href="/manifest.json">
    <link rel="icon" href="/favicon.ico">
    <link rel="apple-touch-icon" href="/assets/icons/icon-192x192.png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="style.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
</head>
<body>
    <nav class="navbar navbar-expand-lg navbar-dark fixed-top shadow-sm">
        <div class="container-fluid">
            <a class="navbar-brand fw-bold" href="#">KMKZ Energy</a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav" aria-controls="navbarNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ms-auto">
                    <li class="nav-item"><a class="nav-link" href="index.php">Dashboard</a></li>
                    <li class="nav-item"><a class="nav-link active" href="relatorio.php">Relatórios</a></li>
                    <li class="nav-item">
                        <a class="nav-link" href="#" data-bs-toggle="modal" data-bs-target="#configModal">Configurações</a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <div class="container mt-5 pt-4">
        <header class="mb-4">
            <h1 class="display-5 fw-semibold text-dark">Relatórios de Consumo Energético</h1>

            <div class="d-flex justify-content-between align-items-center mb-4">
                <h2>Relatórios de Consumo</h2>
                <div class="d-flex align-items-center">
                    <a href="relatorio.php?year=<?php echo $year - 1; ?>&tab=<?php echo $activeTab; ?>" class="btn btn-outline-primary me-2">Ano Anterior</a>
                    <span class="me-2"><?php echo $year; ?></span>
                    <a href="relatorio.php?year=<?php echo $year + 1; ?>&tab=<?php echo $activeTab; ?>" class="btn btn-outline-primary <?php echo $year >= date('Y') ? 'disabled' : ''; ?>">Próximo Ano</a>
                </div>
            </div>

            <ul class="nav nav-tabs mb-4" id="myTab" role="tablist">
                <li class="nav-item" role="presentation">
                    <a class="nav-link <?php echo $activeTab === 'monthly' ? 'active' : ''; ?>" id="monthly-tab" href="?year=<?php echo $year; ?>&tab=monthly" role="tab" aria-controls="monthly" aria-selected="<?php echo $activeTab === 'monthly' ? 'true' : 'false'; ?>">Consumo Mensal</a>
                </li>
                <li class="nav-item" role="presentation">
                    <a class="nav-link <?php echo $activeTab === 'weekly' ? 'active' : ''; ?>" id="weekly-tab" href="?year=<?php echo $year; ?>&tab=weekly" role="tab" aria-controls="weekly" aria-selected="<?php echo $activeTab === 'weekly' ? 'true' : 'false'; ?>">Padrões por Dia</a>
                </li>
                <li class="nav-item" role="presentation">
                    <a class="nav-link <?php echo $activeTab === 'distribution' ? 'active' : ''; ?>" id="distribution-tab" href="?year=<?php echo $year; ?>&tab=distribution" role="tab" aria-controls="distribution" aria-selected="<?php echo $activeTab === 'distribution' ? 'true' : 'false'; ?>">Distribuição</a>
                </li>
            </ul>

            <div class="tab-content" id="myTabContent">
                <!-- Aba Consumo Mensal -->
                <div class="tab-pane fade <?php echo $activeTab === 'monthly' ? 'show active' : ''; ?>" id="monthly" role="tabpanel" aria-labelledby="monthly-tab">
                    <div class="card shadow-sm border-0 mb-5">
                        <div class="card-body">
                            <h5 class="card-title fw-semibold">Consumo Mensal</h5>
                            <p class="text-muted mb-3">Visualização do consumo de energia ao longo dos meses do ano <?php echo $year; ?></p>
                            <a href="relatorio.php?year=<?php echo $year; ?>&export_csv=1" class="btn btn-outline-primary">Exportar CSV</a>
                            <div class="mt-4">
                                <canvas id="monthlyConsumptionChart" style="max-height: 400px;"></canvas>
                            </div>
                        </div>
                    </div>

                    <div class="row g-4 mb-5">
                        <div class="col-md-6">
                            <div class="card shadow-sm border-0">
                                <div class="card-body">
                                    <h5 class="card-title fw-semibold">Média Diária por Mês</h5>
                                    <p class="text-muted mb-3">Consumo médio diário em cada mês</p>
                                    <canvas id="averageDailyChart" style="max-height: 300px;"></canvas>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="card shadow-sm border-0">
                                <div class="card-body">
                                    <h5 class="card-title fw-semibold">Custo Mensal</h5>
                                    <p class="text-muted mb-3">Custo estimado de energia por mês</p>
                                    <canvas id="monthlyCostChart" style="max-height: 300px;"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Aba Padrões por Dia da Semana -->
                <div class="tab-pane fade <?php echo $activeTab === 'weekly' ? 'show active' : ''; ?>" id="weekly" role="tabpanel" aria-labelledby="weekly-tab">
                    <div class="card shadow-sm border-0 mb-5">
                        <div class="card-body">
                            <h5 class="card-title fw-semibold">Padrões de Consumo por Dia da Semana</h5>
                            <p class="text-muted mb-3">Análise do consumo médio por dia da semana</p>
                            <canvas id="dayOfWeekChart" style="max-height: 400px;"></canvas>
                        </div>
                    </div>

                    <div class="card shadow-sm border-0">
                        <div class="card-body">
                            <h5 class="card-title fw-semibold">Insights sobre Padrões</h5>
                            <p class="text-muted mb-3">Análise de padrões de consumo baseados nos dias da semana</p>
                            <p class="mb-4">
                                A análise dos padrões de consumo por dia da semana pode ajudar a identificar quando
                                o uso de energia é mais elevado, permitindo otimizar comportamentos e reduzir custos.
                            </p>

                            <div class="alert alert-info" role="alert">
                                <h6 class="alert-heading">Dicas para Reduzir o Consumo:</h6>
                                <ul class="mb-0">
                                    <li>Identifique os dias com maior consumo e tente encontrar causas específicas</li>
                                    <li>Programe o uso de aparelhos de alta potência para dias/horários com tarifas reduzidas</li>
                                    <li>Avalie a possibilidade de adotar tarifa branca se seus padrões concentram uso nos fins de semana</li>
                                    <li>Verifique se o alto consumo em determinados dias coincide com atividades específicas</li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Aba Distribuição de Consumo -->
                <div class="tab-pane fade <?php echo $activeTab === 'distribution' ? 'show active' : ''; ?>" id="distribution" role="tabpanel" aria-labelledby="distribution-tab">
                    <div class="row g-4">
                        <div class="col-md-6">
                            <div class="card shadow-sm border-0">
                                <div class="card-body">
                                    <h5 class="card-title fw-semibold">Distribuição de Consumo</h5>
                                    <p class="text-muted mb-3">Classificação por faixas de consumo diário</p>
                                    <canvas id="distributionChart" style="max-height: 300px;"></canvas>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="card shadow-sm border-0">
                                <div class="card-body">
                                    <h5 class="card-title fw-semibold">Análise de Distribuição</h5>
                                    <p class="text-muted mb-3">Interpretação das faixas de consumo</p>
                                    <p class="mb-4">
                                        A distribuição do consumo diário nos mostra como está a variação do seu uso de energia:
                                    </p>

                                    <ul class="list-unstyled mb-4">
                                        <li class="mb-2">
                                            <span class="d-inline-block me-2" style="width: 12px; height: 12px; border-radius: 50%; background-color: #4ade80;"></span>
                                            0-5 kWh: Consumo muito baixo (eficiente/ausência)
                                        </li>
                                        <li class="mb-2">
                                            <span class="d-inline-block me-2" style="width: 12px; height: 12px; border-radius: 50%; background-color: #a3e635;"></span>
                                            5-10 kWh: Consumo baixo a moderado
                                        </li>
                                        <li class="mb-2">
                                            <span class="d-inline-block me-2" style="width: 12px; height: 12px; border-radius: 50%; background-color: #facc15;"></span>
                                            10-15 kWh: Consumo médio
                                        </li>
                                        <li class="mb-2">
                                            <span class="d-inline-block me-2" style="width: 12px; height: 12px; border-radius: 50%; background-color: #fb923c;"></span>
                                            15-20 kWh: Consumo alto
                                        </li>
                                        <li class="mb-2">
                                            <span class="d-inline-block me-2" style="width: 12px; height: 12px; border-radius: 50%; background-color: #f87171;"></span>
                                            20+ kWh: Consumo muito alto (investigar causas)
                                        </li>
                                    </ul>

                                    <div class="alert alert-warning" role="alert">
                                        <h6 class="alert-heading">Dica de Economia:</h6>
                                        <p class="mb-0">
                                            Se sua distribuição mostra muitos dias com consumo acima de 15 kWh,
                                            considere uma avaliação dos aparelhos de maior potência ou possíveis
                                            perdas de energia na instalação.
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal de Configurações -->
        <div class="modal fade" id="configModal" tabindex="-1" aria-labelledby="configModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title fw-semibold" id="configModalLabel">Configurações</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <form id="configForm" method="POST" action="index.php" novalidate>
                            <div class="mb-3">
                                <label for="tarifa_kwh" class="form-label">Tarifa por kWh (R$)</label>
                                <input type="number" step="0.01" class="form-control" id="tarifa_kwh" name="tarifa_kwh" 
                                       value="<?php echo $tarifa_kwh; ?>" required aria-describedby="tarifaError">
                                <div id="tarifaError" class="invalid-feedback"></div>
                            </div>
                            <div class="mb-3">
                                <label for="orcamento_mensal" class="form-label">Orçamento Mensal (R$)</label>
                                <input type="number" step="0.01" class="form-control" id="orcamento_mensal" name="orcamento_mensal" 
                                       value="<?php echo isset($orcamento_mensal) ? $orcamento_mensal : 280.00; ?>" required aria-describedby="orcamentoError">
                                <div id="orcamentoError" class="invalid-feedback"></div>
                            </div>
                            <button type="submit" class="btn btn-primary w-100">Salvar Configurações</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <footer class="bg-primary text-white py-4 mt-5">
        <div class="container text-center">
            <p>© <?php echo date('Y'); ?> Monitor de Consumo Energético. Todos os direitos reservados.</p>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
    <script>
        // Dados para os gráficos
        const monthlyData = <?php echo json_encode($monthlyData); ?>;
        const dayOfWeekData = <?php echo json_encode($dayOfWeekData); ?>;
        const distributionData = <?php echo json_encode($distributionData); ?>;

        // Gráfico de Consumo Mensal
        const monthlyConsumptionChart = new Chart(document.getElementById('monthlyConsumptionChart'), {
            type: 'bar',
            data: {
                labels: ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'],
                datasets: [{
                    label: 'Consumo Total (kWh)',
                    data: monthlyData.map(item => item.totalConsumption),
                    backgroundColor: '#3b82f6'
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: {
                        beginAtZero: true,
                        title: {
                            display: true,
                            text: 'kWh'
                        }
                    }
                }
            }
        });

        // Gráfico de Média Diária por Mês
        const averageDailyChart = new Chart(document.getElementById('averageDailyChart'), {
            type: 'line',
            data: {
                labels: ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'],
                datasets: [{
                    label: 'Média Diária (kWh)',
                    data: monthlyData.map(item => item.averageDaily),
                    borderColor: '#3b82f6',
                    fill: false
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: {
                        beginAtZero: true
                    }
                }
            }
        });

        // Gráfico de Custo Mensal
        const monthlyCostChart = new Chart(document.getElementById('monthlyCostChart'), {
            type: 'bar',
            data: {
                labels: ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'],
                datasets: [{
                    label: 'Custo (R$)',
                    data: monthlyData.map(item => item.totalCost),
                    backgroundColor: '#3b82f6'
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: {
                        beginAtZero: true
                    }
                }
            }
        });

        // Gráfico de Padrões por Dia da Semana
        const dayOfWeekChart = new Chart(document.getElementById('dayOfWeekChart'), {
            type: 'bar',
            data: {
                labels: dayOfWeekData.map(item => item.dayName),
                datasets: [{
                    label: 'Consumo Médio (kWh)',
                    data: dayOfWeekData.map(item => item.consumption),
                    backgroundColor: '#3b82f6'
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: {
                        beginAtZero: true,
                        title: {
                            display: true,
                            text: 'kWh'
                        }
                    }
                }
            }
        });

        // Gráfico de Distribuição de Consumo
        const distributionChart = new Chart(document.getElementById('distributionChart'), {
            type: 'pie',
            data: {
                labels: distributionData.map(item => item.name),
                datasets: [{
                    label: 'Distribuição',
                    data: distributionData.map(item => item.value),
                    backgroundColor: distributionData.map(item => item.color)
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'bottom'
                    }
                }
            }
        });
    </script>
</body>
</html>
