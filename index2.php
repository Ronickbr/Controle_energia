<?php
include 'config.php';

// Filtro de período
$periodo = $_GET['periodo'] ?? 'todos';
$where = '';
if ($periodo === 'ultimos_7_dias') {
    $where = "WHERE data_leitura >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)";
} elseif ($periodo === 'ultimo_mes') {
    $where = "WHERE data_leitura >= DATE_SUB(CURDATE(), INTERVAL 1 MONTH)";
}

// Buscar leituras do medidor
$stmt = $pdo->query("SELECT id, leitura_kwh, data_leitura FROM leituras $where ORDER BY data_leitura ASC");
$leituras = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Calcular consumo diário (diferença entre leituras consecutivas, ordenadas por data)
$consumo_diario = [];
for ($i = 1; $i < count($leituras); $i++) {
    $consumo = $leituras[$i]['leitura_kwh'] - $leituras[$i - 1]['leitura_kwh'];
    $dias = (strtotime($leituras[$i]['data_leitura']) - strtotime($leituras[$i - 1]['data_leitura'])) / (60 * 60 * 24);
    $consumo_por_dia = $dias > 0 ? $consumo / $dias : $consumo;
    $consumo_diario[] = [
        'data_leitura' => $leituras[$i]['data_leitura'],
        'consumo' => $consumo_por_dia >= 0 ? $consumo_por_dia : 0,
        'dias' => $dias,
        'consumo_total' => $consumo >= 0 ? $consumo : 0
    ];
}

// Calcular consumo total e média diária
$consumo_total = array_sum(array_column($consumo_diario, 'consumo_total'));
$media_diaria = count($consumo_diario) > 0 ? $consumo_total / count($consumo_diario) : 0;

// Buscar configurações (tarifa e orçamento)
$stmt_config = $pdo->query("SELECT tarifa_kwh, orcamento_mensal FROM configuracoes ORDER BY id DESC LIMIT 1");
$config = $stmt_config->fetch(PDO::FETCH_ASSOC);
$tarifa_kwh = $config['tarifa_kwh'] ?? 1.10;
$orcamento_mensal = $config['orcamento_mensal'] ?? 280.00;

// Calcular custo estimado
$custo_estimado = $consumo_total * $tarifa_kwh;
// Contar leituras do mês atual
$stmt_count = $pdo->query("SELECT COUNT(*) as total FROM leituras 
                          WHERE MONTH(data_leitura) = MONTH(CURRENT_DATE()) 
                          AND YEAR(data_leitura) = YEAR(CURRENT_DATE())");
$leituras_mes = $stmt_count->fetch(PDO::FETCH_ASSOC)['total'];


// Lógica para salvar configurações (se o formulário do modal for enviado)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tarifa_kwh']) && isset($_POST['orcamento_mensal'])) {
    $tarifa_kwh = floatval($_POST['tarifa_kwh']);
    $orcamento_mensal = floatval($_POST['orcamento_mensal']);
    $stmt = $pdo->prepare("INSERT INTO configuracoes (tarifa_kwh, orcamento_mensal) VALUES (?, ?)");
    $stmt->execute([$tarifa_kwh, $orcamento_mensal]);
    header("Location: index.php");
    exit;
}

// Lógica para exportar CSV
if (isset($_GET['export_csv'])) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="historico_leituras.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Data', 'Leitura (kWh)', 'Consumo (kWh)', 'Nota']);
    foreach ($leituras as $i => $leitura) {
        $consumo = $i > 0 ? $leitura['leitura_kwh'] - $leituras[$i - 1]['leitura_kwh'] : 0;
        $nota = array_filter($notas, fn($n) => $n['leitura_id'] == $leitura['id']);
        $nota = !empty($nota) ? reset($nota)['nota'] : '-';
        fputcsv($output, [$leitura['data_leitura'], $leitura['leitura_kwh'], $consumo >= 0 ? $consumo : 0, $nota]);
    }
    fclose($output);
    exit;
}

// Lógica para registrar nova leitura e nota
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['leitura_atual']) && isset($_POST['data_leitura']) && !isset($_POST['edit_id'])) {
    $leitura_atual = floatval($_POST['leitura_atual']);
    $data_leitura = $_POST['data_leitura'];
    $nota = $_POST['nota'] ?? '';

    $stmt = $pdo->query("SELECT leitura_kwh, data_leitura FROM leituras ORDER BY data_leitura DESC LIMIT 1");
    $ultima_leitura = $stmt->fetch(PDO::FETCH_ASSOC);

    $pode_registrar = true;
    if ($ultima_leitura) {
        $data_ultima_leitura = $ultima_leitura['data_leitura'];
        $valor_ultima_leitura = $ultima_leitura['leitura_kwh'];

        if (strtotime($data_leitura) >= strtotime($data_ultima_leitura)) {
            if ($leitura_atual <= $valor_ultima_leitura) {
                $pode_registrar = false;
                $erro = "A leitura para uma data igual ou posterior à última ($data_ultima_leitura) deve ser maior que $valor_ultima_leitura kWh.";
            }
        }
    }

    if ($pode_registrar) {
        $stmt = $pdo->prepare("INSERT INTO leituras (leitura_kwh, data_leitura) VALUES (?, ?)");
        try {
            $stmt->execute([$leitura_atual, $data_leitura]);
            $leitura_id = $pdo->lastInsertId();
            if (!empty($nota)) {
                $stmt = $pdo->prepare("INSERT INTO notas (leitura_id, nota) VALUES (?, ?)");
                $stmt->execute([$leitura_id, $nota]);
            }
            header("Location: index.php");
            exit;
        } catch (PDOException $e) {
            $erro = "Erro ao registrar leitura: " . $e->getMessage();
        }
    }
}

// Lógica para editar leitura
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_id'])) {
    $edit_id = intval($_POST['edit_id']);
    $leitura_atual = floatval($_POST['leitura_atual']);
    $data_leitura = $_POST['data_leitura'];
    $nota = $_POST['nota'] ?? '';

    // Buscar a leitura mais recente que não seja a atual (para validação)
    $stmt = $pdo->prepare("SELECT leitura_kwh, data_leitura FROM leituras WHERE id != ? ORDER BY data_leitura DESC LIMIT 1");
    $stmt->execute([$edit_id]);
    $ultima_leitura = $stmt->fetch(PDO::FETCH_ASSOC);

    $pode_editar = true;
    if ($ultima_leitura) {
        $data_ultima_leitura = $ultima_leitura['data_leitura'];
        $valor_ultima_leitura = $ultima_leitura['leitura_kwh'];

        if (strtotime($data_leitura) >= strtotime($data_ultima_leitura)) {
            if ($leitura_atual <= $valor_ultima_leitura) {
                $pode_editar = false;
                $erro = "A leitura para uma data igual ou posterior à última ($data_ultima_leitura) deve ser maior que $valor_ultima_leitura kWh.";
            }
        }
    }

    if ($pode_editar) {
        // Atualizar a leitura
        $stmt = $pdo->prepare("UPDATE leituras SET leitura_kwh = ?, data_leitura = ? WHERE id = ?");
        try {
            $stmt->execute([$leitura_atual, $data_leitura, $edit_id]);

            // Atualizar ou adicionar nota
            $stmt = $pdo->prepare("SELECT id FROM notas WHERE leitura_id = ?");
            $stmt->execute([$edit_id]);
            $nota_existente = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($nota_existente) {
                if (!empty($nota)) {
                    $stmt = $pdo->prepare("UPDATE notas SET nota = ? WHERE leitura_id = ?");
                    $stmt->execute([$nota, $edit_id]);
                } else {
                    $stmt = $pdo->prepare("DELETE FROM notas WHERE leitura_id = ?");
                    $stmt->execute([$edit_id]);
                }
            } else {
                if (!empty($nota)) {
                    $stmt = $pdo->prepare("INSERT INTO notas (leitura_id, nota) VALUES (?, ?)");
                    $stmt->execute([$edit_id, $nota]);
                }
            }
            header("Location: index.php");
            exit;
        } catch (PDOException $e) {
            $erro = "Erro ao editar leitura: " . $e->getMessage();
        }
    }
}

// Lógica para excluir leitura
if (isset($_GET['delete_id'])) {
    $delete_id = intval($_GET['delete_id']);
    $stmt = $pdo->prepare("DELETE FROM leituras WHERE id = ?");
    try {
        $stmt->execute([$delete_id]);
        // A nota associada será excluída automaticamente devido à restrição FOREIGN KEY com ON DELETE CASCADE
        header("Location: index.php");
        exit;
    } catch (PDOException $e) {
        $erro = "Erro ao excluir leitura: " . $e->getMessage();
    }
}

// Buscar notas para o histórico
$stmt_notas = $pdo->query("SELECT n.leitura_id, n.nota, l.data_leitura FROM notas n JOIN leituras l ON n.leitura_id = l.id");
$notas = $stmt_notas->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Monitor de Consumo Energético</title>
    <meta name="description" content="KMKZ Clan Energy - Site Oficial">
    <meta name="theme-color" content="#000000">
    <!-- Meta tags específicas para iOS -->
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black">
    <!-- Link para o manifesto -->
    <link rel="manifest" href="/manifest.json">
    <!-- Favicon e ícones do app -->
    <link rel="icon" href="/favicon.ico">
    <link rel="apple-touch-icon" href="/icons/icon-192x192.png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="style.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>
<body>
    <nav class="navbar navbar-expand-lg navbar-dark bg-primary">
        <div class="container-fluid">
            <a class="navbar-brand" href="#">Monitor de Consumo Energético</a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav" aria-controls="navbarNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ms-auto">
                    <li class="nav-item"><a class="nav-link" href="index.php">Dashboard</a></li>
                    <li class="nav-item"><a class="nav-link" href="relatorio.php">Relatórios</a></li>
                    <li class="nav-item">
                        <a class="nav-link" href="#" data-bs-toggle="modal" data-bs-target="#configModal">Configurações</a>
                    </li>
                    <li class="nav-item"><a class="nav-link" href="#">Ações</a></li>
                </ul>
            </div>
        </div>
    </nav>

    <div class="container mt-4">
        <h2 class="text-center text-md-start">Controle de Consumo Energético</h2>
        <p class="text-center text-md-start">Acompanhe e gerencie seu consumo de energia diário.</p>

        <?php if (isset($erro)): ?>
            <div class="alert alert-danger" role="alert">
                <?php echo $erro; ?>
            </div>
        <?php endif; ?>

        <div class="row row-cols-1 row-cols-md-2 row-cols-lg-4 g-3">
            <div class="col">
                <div class="card h-100">
                    <div class="card-body">
                        <h5 class="card-title">Consumo Total do Mês</h5>
                        <p class="card-text"><?php echo number_format($consumo_total, 1); ?> kWh</p>
                        <span class="badge bg-success">0% comparado ao mês anterior</span>
                    </div>
                </div>
            </div>
            <div class="col">
                <div class="card h-100">
                    <div class="card-body">
                        <h5 class="card-title">Média Diária</h5>
                        <p class="card-text"><?php echo number_format($media_diaria, 1); ?> kWh</p>
                        <span class="badge bg-success">0% comparado ao mês anterior</span>
                    </div>
                </div>
            </div>
            <div class="col">
                <div class="card h-100">
                    <div class="card-body">
                        <h5 class="card-title">Custo Estimado</h5>
                        <p class="card-text">R$ <?php echo number_format($custo_estimado, 2); ?></p>
                        <span class="badge bg-success">comparado ao mês anterior</span>
                    </div>
                </div>
            </div>
            <div class="col">
                <div class="card h-100">
                    <div class="card-body">
                        <h5 class="card-title">Leituras do Mês</h5>
                        <p class="card-text"><?php echo $leituras_mes; ?></p>
                        <span class="badge bg-success">0%</span>
                    </div>
                </div>
            </div>
        </div>

        <div class="progress mt-3">
            <div class="progress-bar" role="progressbar" style="width: <?php echo ($custo_estimado / $orcamento_mensal) * 100; ?>%" aria-valuenow="<?php echo $custo_estimado; ?>" aria-valuemin="0" aria-valuemax="<?php echo $orcamento_mensal; ?>">
                R$ <?php echo number_format($custo_estimado, 2); ?> / R$ <?php echo number_format($orcamento_mensal, 2); ?>
            </div>
        </div>
        <p class="mt-2">Orçamento mensal: R$ <?php echo number_format($orcamento_mensal, 2); ?></p>

        <div class="row mt-4">
            <div class="col-12 col-md-6 mb-3 mb-md-0">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title">Nova Leitura do Medidor</h5>
                        <form method="POST" action="index.php">
                            <div class="mb-3">
                                <label for="leitura_atual" class="form-label">Leitura atual (kWh)</label>
                                <input type="number" step="0.1" class="form-control" id="leitura_atual" name="leitura_atual" value="<?php echo end($leituras)['leitura_kwh'] ?? 0; ?>" required>
                                <small class="form-text text-muted">Sua última leitura (<?php echo end($leituras)['data_leitura'] ?? 'N/A'; ?>) foi de <?php echo end($leituras)['leitura_kwh'] ?? 0; ?> kWh.</small>
                            </div>
                            <div class="mb-3">
                                <label for="data_leitura" class="form-label">Data da leitura</label>
                                <input type="date" class="form-control" id="data_leitura" name="data_leitura" value="<?php echo date('Y-m-d'); ?>" required>
                                <small class="form-text text-muted">Escolha a data correspondente à leitura. Leituras anteriores à última data podem ter qualquer valor.</small>
                            </div>
                            <div class="mb-3">
                                <label for="nota" class="form-label">Nota (opcional)</label>
                                <textarea class="form-control" id="nota" name="nota" rows="3" placeholder="Adicione uma observação, se necessário."></textarea>
                            </div>
                            <button type="submit" class="btn btn-primary w-100">Registrar Leitura</button>
                        </form>
                    </div>
                </div>
            </div>
            <div class="col-12 col-md-6">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title">Consumo Diário (kWh)</h5>
                        <canvas id="consumoChart" style="max-height: 300px;"></canvas>
                        <div class="d-flex justify-content-end mt-3 flex-wrap gap-2">
                            <button class="btn btn-outline-primary btn-sm" onclick="updateChart('daily')">Diário</button>
                            <button class="btn btn-outline-primary btn-sm" onclick="updateChart('weekly')">Semanal</button>
                            <button class="btn btn-outline-primary btn-sm" onclick="updateChart('monthly')">Mensal</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card mt-4">
            <div class="card-body">
                <h5 class="card-title">Histórico de Leituras</h5>
                <form method="GET" class="mb-3">
                    <label for="periodo" class="form-label">Filtrar por período:</label>
                    <select name="periodo" id="periodo" class="form-select w-auto d-inline-block" onchange="this.form.submit()">
                        <option value="todos" <?php echo $periodo === 'todos' ? 'selected' : ''; ?>>Todos</option>
                        <option value="ultimos_7_dias" <?php echo $periodo === 'ultimos_7_dias' ? 'selected' : ''; ?>>Últimos 7 dias</option>
                        <option value="ultimo_mes" <?php echo $periodo === 'ultimo_mes' ? 'selected' : ''; ?>>Último mês</option>
                    </select>
                    <a href="index.php?export_csv=1" class="btn btn-secondary ms-2">Exportar CSV</a>
                </form>
                <div class="table-responsive">
                    <table class="table table-striped">
                        <thead>
                            <tr>
                                <th>Data</th>
                                <th>Leitura (kWh)</th>
                                <th>Consumo Total (kWh)</th>
                                <th>Dias</th>
                                <th>Consumo Diário (kWh)</th>
                                <th>Nota</th>
                                <th>Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php for ($i = 0; $i < count($leituras); $i++): ?>
                                <tr>
                                    <td><?php echo $leituras[$i]['data_leitura']; ?></td>
                                    <td><?php echo number_format($leituras[$i]['leitura_kwh'], 1); ?></td>
                                    <td>
                                        <?php
                                        if ($i > 0) {
                                            $consumo = $leituras[$i]['leitura_kwh'] - $leituras[$i - 1]['leitura_kwh'];
                                            echo number_format($consumo >= 0 ? $consumo : 0, 1);
                                        } else {
                                            echo '-';
                                        }
                                        ?>
                                    </td>
                                    <td>
                                        <?php
                                        if ($i > 0) {
                                            $dias = (strtotime($leituras[$i]['data_leitura']) - strtotime($leituras[$i - 1]['data_leitura'])) / (60 * 60 * 24);
                                            echo number_format($dias, 0);
                                        } else {
                                            echo '-';
                                        }
                                        ?>
                                    </td>
                                    <td>
                                        <?php
                                        if ($i > 0) {
                                            $consumo = $leituras[$i]['leitura_kwh'] - $leituras[$i - 1]['leitura_kwh'];
                                            $dias = (strtotime($leituras[$i]['data_leitura']) - strtotime($leituras[$i - 1]['data_leitura'])) / (60 * 60 * 24);
                                            $consumo_por_dia = $dias > 0 ? $consumo / $dias : $consumo;
                                            echo number_format($consumo_por_dia >= 0 ? $consumo_por_dia : 0, 1);
                                        } else {
                                            echo '-';
                                        }
                                        ?>
                                    </td>
                                    <td>
                                        <?php
                                        $nota = array_filter($notas, fn($n) => $n['leitura_id'] == $leituras[$i]['id']);
                                        echo !empty($nota) ? htmlspecialchars(reset($nota)['nota']) : '-';
                                        ?>
                                    </td>
                                    <td>
                                        <button class="btn btn-sm btn-warning me-1" data-bs-toggle="modal" data-bs-target="#editModal" 
                                                onclick="fillEditModal(<?php echo $leituras[$i]['id']; ?>, '<?php echo $leituras[$i]['leitura_kwh']; ?>', '<?php echo $leituras[$i]['data_leitura']; ?>', '<?php echo htmlspecialchars(!empty($nota) ? reset($nota)['nota'] : ''); ?>')">
                                            Editar
                                        </button>
                                        <a href="index.php?delete_id=<?php echo $leituras[$i]['id']; ?>" class="btn btn-sm btn-danger" onclick="return confirm('Tem certeza que deseja excluir esta leitura?');">
                                            Excluir
                                        </a>
                                    </td>
                                </tr>
                            <?php endfor; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal de Configurações -->
    <div class="modal fade" id="configModal" tabindex="-1" aria-labelledby="configModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="configModalLabel">Configurações de Tarifa e Orçamento</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <form method="POST" action="index.php">
                        <div class="mb-3">
                            <label for="tarifa_kwh" class="form-label">Tarifa por kWh (R$)</label>
                            <input type="number" step="0.01" class="form-control" id="tarifa_kwh" name="tarifa_kwh" value="<?php echo $tarifa_kwh; ?>" required>
                        </div>
                        <div class="mb-3">
                            <label for="orcamento_mensal" class="form-label">Orçamento Mensal (R$)</label>
                            <input type="number" step="0.01" class="form-control" id="orcamento_mensal" name="orcamento_mensal" value="<?php echo $orcamento_mensal; ?>" required>
                        </div>
                        <button type="submit" class="btn btn-primary w-100">Salvar Configurações</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal de Edição de Leitura -->
    <div class="modal fade" id="editModal" tabindex="-1" aria-labelledby="editModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="editModalLabel">Editar Leitura</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <form method="POST" action="index.php">
                        <input type="hidden" id="edit_id" name="edit_id">
                        <div class="mb-3">
                            <label for="edit_leitura_atual" class="form-label">Leitura (kWh)</label>
                            <input type="number" step="0.1" class="form-control" id="edit_leitura_atual" name="leitura_atual" required>
                        </div>
                        <div class="mb-3">
                            <label for="edit_data_leitura" class="form-label">Data da leitura</label>
                            <input type="date" class="form-control" id="edit_data_leitura" name="data_leitura" required>
                        </div>
                        <div class="mb-3">
                            <label for="edit_nota" class="form-label">Nota (opcional)</label>
                            <textarea class="form-control" id="edit_nota" name="nota" rows="3"></textarea>
                        </div>
                        <button type="submit" class="btn btn-primary w-100">Salvar Alterações</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="script.js"></script>
    <script>
        const consumoDiario = <?php echo json_encode($consumo_diario); ?>;
        const labels = consumoDiario.map(item => item.data_leitura);
        const data = consumoDiario.map(item => item.consumo);

        const ctx = document.getElementById('consumoChart').getContext('2d');
        const consumoChart = new Chart(ctx, {
            type: 'line',
            data: {
                labels: labels,
                datasets: [{
                    label: 'Consumo Diário Médio (kWh)',
                    data: data,
                    borderColor: '#007bff',
                    fill: false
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
                            text: 'kWh por dia'
                        }
                    },
                    x: {
                        title: {
                            display: true,
                            text: 'Data da Leitura'
                        }
                    }
                },
                plugins: {
                    tooltip: {
                        callbacks: {
                            label: function(context) {
                                const item = consumoDiario[context.dataIndex];
                                return [
                                    `Consumo diário médio: ${item.consumo.toFixed(1)} kWh`,
                                    `Período: ${item.dias.toFixed(0)} dias`,
                                    `Consumo total: ${item.consumo_total.toFixed(1)} kWh`
                                ];
                            }
                        }
                    }
                }
            }
        });

        function updateChart(type) {
            console.log('Atualizar gráfico para:', type);
        }

        // Função para preencher o modal de edição
        function fillEditModal(id, leitura_kwh, data_leitura, nota) {
            document.getElementById('edit_id').value = id;
            document.getElementById('edit_leitura_atual').value = leitura_kwh;
            document.getElementById('edit_data_leitura').value = data_leitura;
            document.getElementById('edit_nota').value = nota;
        }

    </script>
</body>
</html>