<?php
include 'config.php';

// Função para calcular consumo diário (declarada apenas uma vez)
function calcularConsumoDiario($pdo, $periodo) {
    $where = '';
    if ($periodo === 'ultimos_7_dias') {
        $where = "WHERE l.data_leitura >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)";
    } elseif ($periodo === 'ultimo_mes') {
        $where = "WHERE l.data_leitura >= DATE_SUB(CURDATE(), INTERVAL 1 MONTH)";
    }

    $query = "
        SELECT 
            l1.id, 
            l1.leitura_kwh, 
            l1.data_leitura,
            n.nota,
            (SELECT l2.leitura_kwh 
             FROM leituras l2 
             WHERE l2.data_leitura < l1.data_leitura 
             ORDER BY l2.data_leitura DESC 
             LIMIT 1) as leitura_anterior
        FROM leituras l1
        LEFT JOIN notas n ON n.leitura_id = l1.id
        $where
        ORDER BY l1.data_leitura ASC
    ";

    $stmt = $pdo->query($query);
    $leituras = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $consumo_diario = [];
    foreach ($leituras as $i => $leitura) {
        if ($leitura['leitura_anterior'] !== null) {
            $consumo = $leitura['leitura_kwh'] - $leitura['leitura_anterior'];
            // Arredondar para número inteiro
            $consumo = (int) round($consumo);
            $consumo_diario[] = [
                'data_leitura' => $leitura['data_leitura'],
                'consumo' => $consumo >= 0 ? $consumo : 0
            ];
        }
    }

    // Log para debug
    error_log("Leituras: " . print_r($leituras, true));
    error_log("Consumo Diário: " . print_r($consumo_diario, true));

    return ['leituras' => $leituras, 'consumo_diario' => $consumo_diario];
}

// Filtro de período
$periodo = $_GET['periodo'] ?? 'todos';
$Dados = calcularConsumoDiario($pdo, $periodo);
$leituras = $Dados['leituras'];
$consumo_diario = $Dados['consumo_diario'];

// Calcular métricas
$consumo_total = array_sum(array_column($consumo_diario, 'consumo'));
$media_diaria = count($consumo_diario) > 0 ? $consumo_total / count($consumo_diario) : 0;

// Buscar configurações
$stmt_config = $pdo->query("SELECT tarifa_kwh, orcamento_mensal FROM configuracoes ORDER BY id DESC LIMIT 1");
$config = $stmt_config->fetch(PDO::FETCH_ASSOC);
$tarifa_kwh = $config['tarifa_kwh'] ?? 1.10;
$orcamento_mensal = $config['orcamento_mensal'] ?? 280.00;
$custo_estimado = $consumo_total * $tarifa_kwh;

// Contar leituras do mês atual
$stmt_count = $pdo->query("SELECT COUNT(*) as total FROM leituras 
                          WHERE MONTH(data_leitura) = MONTH(CURRENT_DATE()) 
                          AND YEAR(data_leitura) = YEAR(CURRENT_DATE())");
$leituras_mes = $stmt_count->fetch(PDO::FETCH_ASSOC)['total'];

// Lógica para salvar configurações
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tarifa_kwh'], $_POST['orcamento_mensal'])) {
    try {
        $tarifa_kwh = floatval($_POST['tarifa_kwh']);
        $orcamento_mensal = floatval($_POST['orcamento_mensal']);
        $stmt = $pdo->prepare("INSERT INTO configuracoes (tarifa_kwh, orcamento_mensal) VALUES (?, ?)");
        $stmt->execute([$tarifa_kwh, $orcamento_mensal]);
        header("Location: index.php");
        exit;
    } catch (PDOException $e) {
        $erro = "Erro ao salvar configurações: " . $e->getMessage();
    }
}

// Lógica para exportar CSV
if (isset($_GET['export_csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="historico_leituras.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Data', 'Leitura (kWh)', 'Consumo (kWh)', 'Nota']);
    foreach ($leituras as $i => $leitura) {
        $consumo = $leitura['leitura_anterior'] !== null ? $leitura['leitura_kwh'] - $leitura['leitura_anterior'] : 0;
        fputcsv($output, [
            $leitura['data_leitura'], 
            $leitura['leitura_kwh'], 
            $consumo >= 0 ? $consumo : 0, 
            $leitura['nota'] ?? '-'
        ]);
    }
    fclose($output);
    exit;
}

// Lógica para registrar nova leitura
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['leitura_atual'], $_POST['data_leitura']) && !isset($_POST['edit_id'])) {
    try {
        $leitura_atual = intval($_POST['leitura_atual']); // Converter para inteiro
        $data_leitura = $_POST['data_leitura'];
        $nota = $_POST['nota'] ?? '';
        $troca_relogio = isset($_POST['troca_relogio']) ? 1 : 0;

        // Validação adicional para garantir que é um número inteiro
        if (!is_numeric($_POST['leitura_atual']) || $leitura_atual != $_POST['leitura_atual']) {
            throw new Exception("A leitura deve ser um número inteiro.");
        }

        $stmt = $pdo->query("SELECT leitura_kwh, data_leitura FROM leituras ORDER BY data_leitura DESC LIMIT 1");
        $ultima_leitura = $stmt->fetch(PDO::FETCH_ASSOC);

        $pode_registrar = true;
        if ($ultima_leitura && !$troca_relogio) {
            if (strtotime($data_leitura) >= strtotime($ultima_leitura['data_leitura']) && $leitura_atual <= $ultima_leitura['leitura_kwh']) {
                $pode_registrar = false;
                $erro = "A leitura para uma data igual ou posterior à última ({$ultima_leitura['data_leitura']}) deve ser maior que {$ultima_leitura['leitura_kwh']} kWh.";
            }
        }

        if ($pode_registrar) {
            if ($troca_relogio) {
                $nota = "[TROCA DE RELÓGIO] " . $nota;
            }
            
            $stmt = $pdo->prepare("INSERT INTO leituras (leitura_kwh, data_leitura) VALUES (?, ?)");
            $stmt->execute([$leitura_atual, $data_leitura]);
            $leitura_id = $pdo->lastInsertId();
            
            if (!empty($nota)) {
                $stmt = $pdo->prepare("INSERT INTO notas (leitura_id, nota) VALUES (?, ?)");
                $stmt->execute([$leitura_id, $nota]);
            }
            header("Location: index.php");
            exit;
        }
    } catch (Exception $e) {
        $erro = $e->getMessage();
    } catch (PDOException $e) {
        $erro = "Erro ao registrar leitura: " . $e->getMessage();
    }
}

// Lógica para editar leitura
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_id'])) {
    try {
        $edit_id = intval($_POST['edit_id']);
        $leitura_atual = intval($_POST['leitura_atual']); // Converter para inteiro
        $data_leitura = $_POST['data_leitura'];
        $nota = $_POST['nota'] ?? '';

        // Validação adicional para garantir que é um número inteiro
        if (!is_numeric($_POST['leitura_atual']) || $leitura_atual != $_POST['leitura_atual']) {
            throw new Exception("A leitura deve ser um número inteiro.");
        }

        $stmt = $pdo->prepare("SELECT leitura_kwh, data_leitura FROM leituras WHERE id != ? ORDER BY data_leitura DESC LIMIT 1");
        $stmt->execute([$edit_id]);
        $ultima_leitura = $stmt->fetch(PDO::FETCH_ASSOC);

        $pode_editar = true;
        if ($ultima_leitura && strtotime($data_leitura) >= strtotime($ultima_leitura['data_leitura']) && $leitura_atual <= $ultima_leitura['leitura_kwh']) {
            $pode_editar = false;
            $erro = "A leitura para uma data igual ou posterior à última ({$ultima_leitura['data_leitura']}) deve ser maior que {$ultima_leitura['leitura_kwh']} kWh.";
        }

        if ($pode_editar) {
            $stmt = $pdo->prepare("UPDATE leituras SET leitura_kwh = ?, data_leitura = ? WHERE id = ?");
            $stmt->execute([$leitura_atual, $data_leitura, $edit_id]);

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
        }
    } catch (Exception $e) {
        $erro = $e->getMessage();
    } catch (PDOException $e) {
        $erro = "Erro ao editar leitura: " . $e->getMessage();
    }
}

// Lógica para excluir leitura
if (isset($_GET['delete_id'])) {
    try {
        $delete_id = intval($_GET['delete_id']);
        $stmt = $pdo->prepare("DELETE FROM leituras WHERE id = ?");
        $stmt->execute([$delete_id]);
        header("Location: index.php");
        exit;
    } catch (PDOException $e) {
        $erro = "Erro ao excluir leitura: " . $e->getMessage();
    }
}
?>

<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Monitor de Consumo Energético</title>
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
                    <li class="nav-item"><a class="nav-link active" href="index.php">Dashboard</a></li>
                    <li class="nav-item"><a class="nav-link" href="relatorio.php">Relatórios</a></li>
                    <li class="nav-item">
                        <a class="nav-link" href="#" data-bs-toggle="modal" data-bs-target="#configModal">Configurações</a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <div class="container mt-5 pt-4">
        <header class="mb-4">
            <h1 class="display-5 fw-semibold text-dark">Controle de Consumo Energético</h1>
            <p class="lead text-muted">Acompanhe e gerencie seu consumo de energia em tempo real.</p>
        </header>

        <?php if (isset($erro)): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <?php echo htmlspecialchars($erro); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <section class="row g-4 mb-5">
            <div class="col-md-6 col-lg-3">
                <div class="card h-100 shadow-sm border-0 hover-scale">
                    <div class="card-body">
                        <h6 class="card-title text-muted">Consumo Total do Mês</h6>
                        <p class="card-text display-6 fw-bold"><?php echo number_format($consumo_total, 0); ?> <small>kWh</small></p>
                        <span class="badge bg-success-subtle text-success">0% vs. último mês</span>
                    </div>
                </div>
            </div>
            <div class="col-md-6 col-lg-3">
                <div class="card h-100 shadow-sm border-0 hover-scale">
                    <div class="card-body">
                        <h6 class="card-title text-muted">Média Diária</h6>
                        <p class="card-text display-6 fw-bold"><?php echo number_format($media_diaria, 0); ?> <small>kWh</small></p>
                        <span class="badge bg-success-subtle text-success">0% vs. último mês</span>
                    </div>
                </div>
            </div>
            <div class="col-md-6 col-lg-3">
                <div class="card h-100 shadow-sm border-0 hover-scale">
                    <div class="card-body">
                        <h6 class="card-title text-muted">Custo Estimado</h6>
                        <p class="card-text display-6 fw-bold">R$ <?php echo number_format($custo_estimado, 2); ?></p>
                        <span class="badge bg-success-subtle text-success">0% vs. último mês</span>
                    </div>
                </div>
            </div>
            <div class="col-md-6 col-lg-3">
                <div class="card h-100 shadow-sm border-0 hover-scale">
                    <div class="card-body">
                        <h6 class="card-title text-muted">Leituras do Mês</h6>
                        <p class="card-text display-6 fw-bold"><?php echo $leituras_mes; ?></p>
                        <span class="badge bg-success-subtle text-success">0% vs. último mês</span>
                    </div>
                </div>
            </div>
        </section>

        <section class="mb-5">
            <div class="progress rounded-pill overflow-hidden" style="height: 30px;">
                <div class="progress-bar progress-bar-striped bg-gradient" role="progressbar" 
                     style="width: <?php echo min(($custo_estimado / $orcamento_mensal) * 100, 100); ?>%; background: linear-gradient(45deg, #3b82f6, #60a5fa);"
                     aria-valuenow="<?php echo $custo_estimado; ?>" aria-valuemin="0" aria-valuemax="<?php echo $orcamento_mensal; ?>">
                    R$ <?php echo number_format($custo_estimado, 2); ?> / R$ <?php echo number_format($orcamento_mensal, 2); ?>
                </div>
            </div>
            <p class="mt-2 text-muted">Orçamento mensal: R$ <?php echo number_format($orcamento_mensal, 2); ?></p>
        </section>

        <section class="row g-4 mb-5">
            <div class="col-md-6">
                <div class="card shadow-sm border-0">
                    <div class="card-body">
                        <h5 class="card-title fw-semibold">Registrar Nova Leitura</h5>
                        <form id="leituraForm" method="POST" action="index.php" novalidate>
                            <div class="mb-3">
                                <label for="leitura_atual" class="form-label">Leitura atual (kWh)</label>
                                <input type="number" class="form-control" id="leitura_atual" name="leitura_atual" 
                                       value="<?php echo isset($leituras) && !empty($leituras) ? (int) end($leituras)['leitura_kwh'] : 0; ?>" 
                                       required aria-describedby="leituraHelp leituraError" min="0" pattern="\d+">
                                <div id="leituraHelp" class="form-text">
                                    Última leitura (<?php echo isset($leituras) && !empty($leituras) ? end($leituras)['data_leitura'] : 'N/A'; ?>): 
                                    <?php echo isset($leituras) && !empty($leituras) ? (int) end($leituras)['leitura_kwh'] : 0; ?> kWh.
                                </div>
                                <div id="leituraError" class="invalid-feedback"></div>
                            </div>
                            <div class="mb-3">
                                <label for="data_leitura" class="form-label">Data da leitura</label>
                                <input type="date" class="form-control" id="data_leitura" name="data_leitura" 
                                       value="<?php echo date('Y-m-d'); ?>" required aria-describedby="dataHelp dataError">
                                <div id="dataHelp" class="form-text">Escolha a data da leitura.</div>
                                <div id="dataError" class="invalid-feedback"></div>
                            </div>
                            <div class="mb-3">
                                <label for="nota" class="form-label">Nota (opcional)</label>
                                <textarea class="form-control" id="nota" name="nota" rows="3" placeholder="Adicione uma observação..."></textarea>
                            </div>
                            <div class="mb-3 form-check">
                                <input type="checkbox" class="form-check-input" id="troca_relogio" name="troca_relogio">
                                <label class="form-check-label" for="troca_relogio">Houve troca de relógio (zerar contador)</label>
                            </div>
                            <button type="submit" class="btn btn-primary w-100">Registrar Leitura</button>
                        </form>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card shadow-sm border-0">
                    <div class="card-body">
                        <h5 class="card-title fw-semibold">Consumo Diário (kWh)</h5>
                        <div id="chartLoader" class="text-center d-none">
                            <div class="spinner-border text-primary" role="status">
                                <span class="visually-hidden">Carregando...</span>
                            </div>
                        </div>
                        <canvas id="consumoChart" style="max-height: 300px;"></canvas>
                        <div class="d-flex justify-content-end mt-3 gap-2">
                            <button class="btn btn-outline-primary btn-sm" onclick="updateChart('daily')">Diário</button>
                            <button class="btn btn-outline-primary btn-sm" onclick="updateChart('weekly')">Semanal</button>
                            <button class="btn btn-outline-primary btn-sm" onclick="updateChart('monthly')">Mensal</button>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="card shadow-sm border-0">
            <div class="card-body">
                <h5 class="card-title fw-semibold">Histórico de Leituras</h5>
                <form method="GET" class="mb-3 d-flex align-items-center gap-3 flex-wrap">
                    <label for="periodo" class="form-label mb-0">Filtrar por período:</label>
                    <select name="periodo" id="periodo" class="form-select w-auto" onchange="this.form.submit()">
                        <option value="todos" <?php echo $periodo === 'todos' ? 'selected' : ''; ?>>Todos</option>
                        <option value="ultimos_7_dias" <?php echo $periodo === 'ultimos_7_dias' ? 'selected' : ''; ?>>Últimos 7 dias</option>
                        <option value="ultimo_mes" <?php echo $periodo === 'ultimo_mes' ? 'selected' : ''; ?>>Último mês</option>
                    </select>
                    <a href="index.php?export_csv=1" class="btn btn-outline-secondary">Exportar CSV</a>
                </form>
                <div class="table-responsive">
                    <table class="table table-hover align-middle">
                        <thead>
                            <tr>
                                <th scope="col">Data</th>
                                <th scope="col">Leitura (kWh)</th>
                                <th scope="col">Consumo (kWh)</th>
                                <th scope="col">Nota</th>
                                <th scope="col">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($leituras as $i => $leitura): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($leitura['data_leitura']); ?></td>
                                    <td><?php echo number_format($leitura['leitura_kwh'], 0); ?></td>
                                    <td>
                                        <?php echo $leitura['leitura_anterior'] !== null ? 
                                            number_format($leitura['leitura_kwh'] - $leitura['leitura_anterior'], 0) : '-'; ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($leitura['nota'] ?? '-'); ?></td>
                                    <td>
                                        <button class="btn btn-icon btn-outline-warning me-1" data-bs-toggle="modal" data-bs-target="#editModal" 
                                                onclick="fillEditModal(<?php echo $leitura['id']; ?>, '<?php echo (int) $leitura['leitura_kwh']; ?>', '<?php echo $leitura['data_leitura']; ?>', '<?php echo htmlspecialchars($leitura['nota'] ?? ''); ?>')"
                                                aria-label="Editar leitura">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <a href="index.php?delete_id=<?php echo $leitura['id']; ?>" class="btn btn-icon btn-outline-danger" 
                                           onclick="return confirm('Tem certeza que deseja excluir esta leitura?');" aria-label="Excluir leitura">
                                            <i class="bi bi-trash"></i>
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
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
                                   value="<?php echo $orcamento_mensal; ?>" required aria-describedby="orcamentoError">
                            <div id="orcamentoError" class="invalid-feedback"></div>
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
                    <h5 class="modal-title fw-semibold" id="editModalLabel">Editar Leitura</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <form id="editForm" method="POST" action="index.php" novalidate>
                        <input type="hidden" id="edit_id" name="edit_id">
                        <div class="mb-3">
                            <label for="edit_leitura_atual" class="form-label">Leitura (kWh)</label>
                            <input type="number" class="form-control" id="edit_leitura_atual" name="leitura_atual" 
                                   required aria-describedby="editLeituraError" min="0" pattern="\d+">
                            <div id="editLeituraError" class="invalid-feedback"></div>
                        </div>
                        <div class="mb-3">
                            <label for="edit_data_leitura" class="form-label">Data da leitura</label>
                            <input type="date" class="form-control" id="edit_data_leitura" name="data_leitura" 
                                   required aria-describedby="editDataError">
                            <div id="editDataError" class="invalid-feedback"></div>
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

    <script>
        // Definir a variável global consumoDiario
        window.consumoDiario = <?php echo json_encode($consumo_diario, JSON_NUMERIC_CHECK); ?>;
        console.log("Dados do consumoDiario (definidos no inline script):", window.consumoDiario);
    </script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
    <script src="script.js"></script>
</body>
</html>
