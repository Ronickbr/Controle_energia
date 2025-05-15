<?php
session_start();
require_once 'config.php';

// Função para gerar token CSRF
function generateCsrfToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

// Função para buscar leituras e calcular consumo diário para o GRÁFICO
// Esta função agora retorna TODAS as leituras com seu consumo diário calculado,
// a agregação para semanal/mensal será feita no JavaScript.
function obterDadosCompletosConsumoParaGrafico($pdo) {
    $query = "
        SELECT 
            l.id, 
            l.leitura_kwh, 
            l.data_leitura,
            n.nota,
            LAG(l.leitura_kwh) OVER (ORDER BY l.data_leitura ASC, l.id ASC) as leitura_anterior
        FROM leituras l
        LEFT JOIN notas n ON n.leitura_id = l.id
        ORDER BY l.data_leitura ASC, l.id ASC
    "; // Ordenar também por ID para garantir consistência se houver múltiplas leituras no mesmo dia

    try {
        $stmt = $pdo->query($query);
        $leituras_db = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Erro na query de leituras para gráfico: " . $e->getMessage());
        return []; // Retorna array vazio em caso de erro
    }

    $consumo_diario_grafico = [];
    $leituras_completas_tabela = []; // Para a tabela, pode ter uma lógica de filtro diferente

    foreach ($leituras_db as $leitura_item) {
        $consumo = null;
        if ($leitura_item['leitura_anterior'] !== null) {
            // Considerar troca de relógio (se a leitura atual for menor que a anterior)
            // A nota "[TROCA DE RELÓGIO]" é um indicador.
            // Se for troca, o consumo do dia é a própria leitura atual (assumindo que o relógio zerou e essa é a primeira leitura do novo)
            // OU, se a leitura for menor e NÃO for troca, é um erro de entrada e o consumo deve ser 0 ou ignorado.
            $is_troca_relogio = stripos($leitura_item['nota'] ?? '', 'troca de relógio') !== false;

            if ($leitura_item['leitura_kwh'] < $leitura_item['leitura_anterior'] && $is_troca_relogio) {
                // Se é troca de relógio e a leitura é menor, o consumo do "dia" (ou período desde a última leitura)
                // é a própria leitura atual, assumindo que o relógio foi zerado.
                // Esta é uma simplificação; o ideal seria ter uma leitura "zero" no momento da troca.
                $consumo = (int)$leitura_item['leitura_kwh'];
            } else if ($leitura_item['leitura_kwh'] >= $leitura_item['leitura_anterior']) {
                $consumo = (int)round($leitura_item['leitura_kwh'] - $leitura_item['leitura_anterior']);
            } else {
                // Leitura menor que anterior e não é troca de relógio - provável erro de entrada.
                // Consumo é 0 para não poluir o gráfico com valores negativos ou incorretos.
                $consumo = 0; 
            }
            
            $consumo = $consumo >= 0 ? $consumo : 0; // Garante não negativo

            if ($consumo > 0) { // Apenas adicionar ao array do gráfico se houver consumo
               $consumo_diario_grafico[] = [
                    'data_leitura' => $leitura_item['data_leitura'],
                    'consumo' => $consumo
                ];
            }
        }
        // Para a tabela, mantemos a informação de consumo, mesmo que seja 0 ou N/A
        $leitura_item_tabela = $leitura_item;
        $leitura_item_tabela['consumo_calculado_dia'] = $consumo; // Adiciona o consumo calculado para a tabela
        $leituras_completas_tabela[] = $leitura_item_tabela;
    }
    
    // Retornar ambos: dados brutos para o gráfico (JS fará agregação) e dados para tabela
    return ['consumo_diario_para_grafico_global' => $consumo_diario_grafico, 'leituras_para_tabela' => $leituras_completas_tabela];
}


// --- Processamento de Formulários (POST/GET) ---
$erro = null; // Inicializa a variável de erro

// Registrar nova leitura
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['leitura_atual'], $_POST['data_leitura']) && !isset($_POST['edit_id'])) {
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        $erro = "Token CSRF inválido.";
    } else {
        try {
            $leitura_atual_input = $_POST['leitura_atual'];
            $data_leitura = $_POST['data_leitura'];
            $nota = $_POST['nota'] ?? '';
            $troca_relogio_checkbox = isset($_POST['troca_relogio']) ? 1 : 0;

            if (empty($leitura_atual_input) && $leitura_atual_input !== '0') { // Permite 0
                throw new Exception("A leitura atual é obrigatória.");
            }
            if (!is_numeric($leitura_atual_input) || $leitura_atual_input != (int)$leitura_atual_input) { // Deve ser inteiro
                throw new Exception("A leitura deve ser um número inteiro.");
            }
            if ((int)$leitura_atual_input < 0) {
                throw new Exception("A leitura não pode ser negativa.");
            }
            if (empty($data_leitura) || !strtotime($data_leitura)) {
                throw new Exception("A data da leitura é inválida.");
            }

            $leitura_atual_int = (int)$leitura_atual_input;

            // Validação contra leitura anterior
            $stmt_check = $pdo->prepare("SELECT leitura_kwh, data_leitura, nota FROM leituras ORDER BY data_leitura DESC, id DESC LIMIT 1");
            $stmt_check->execute();
            $ultima_leitura_db = $stmt_check->fetch(PDO::FETCH_ASSOC);
            
            $pode_registrar = true;
            if ($ultima_leitura_db && !$troca_relogio_checkbox) {
                // Se a data for a mesma, a nova leitura deve ser maior
                if (strtotime($data_leitura) == strtotime($ultima_leitura_db['data_leitura']) && $leitura_atual_int <= $ultima_leitura_db['leitura_kwh']) {
                     $pode_registrar = false;
                     $erro = "Já existe uma leitura para ".date('d/m/Y', strtotime($data_leitura)).". A nova leitura ({$leitura_atual_int} kWh) deve ser maior que a anterior ({$ultima_leitura_db['leitura_kwh']} kWh) para o mesmo dia, a menos que seja uma troca de relógio.";
                } 
                // Se a data for posterior, a nova leitura não pode ser menor que a última geral
                elseif (strtotime($data_leitura) > strtotime($ultima_leitura_db['data_leitura']) && $leitura_atual_int < $ultima_leitura_db['leitura_kwh']) {
                    $pode_registrar = false;
                    $erro = "A leitura para uma data posterior (".date('d/m/Y', strtotime($data_leitura)).") deve ser maior ou igual à última leitura registrada ({$ultima_leitura_db['leitura_kwh']} kWh em ".date('d/m/Y', strtotime($ultima_leitura_db['data_leitura'])).").";
                }
                // Se a data for anterior, verificar se a leitura é menor que a próxima leitura já registrada
                elseif (strtotime($data_leitura) < strtotime($ultima_leitura_db['data_leitura'])) {
                    $stmt_next_reading = $pdo->prepare("SELECT leitura_kwh FROM leituras WHERE data_leitura > :data_atual ORDER BY data_leitura ASC, id ASC LIMIT 1");
                    $stmt_next_reading->execute(['data_atual' => $data_leitura]);
                    $proxima_leitura_db = $stmt_next_reading->fetch(PDO::FETCH_ASSOC);
                    if ($proxima_leitura_db && $leitura_atual_int > $proxima_leitura_db['leitura_kwh']) {
                        $pode_registrar = false;
                        $erro = "Ao inserir uma leitura retroativa, ela ({$leitura_atual_int} kWh) não pode ser maior que a leitura subsequente já registrada ({$proxima_leitura_db['leitura_kwh']} kWh).";
                    }
                }
            }

            if ($pode_registrar) {
                if ($troca_relogio_checkbox && stripos($nota, "[TROCA DE RELÓGIO]") === false) {
                    $nota = "[TROCA DE RELÓGIO] " . $nota;
                }
                
                $stmt = $pdo->prepare("INSERT INTO leituras (leitura_kwh, data_leitura) VALUES (?, ?)");
                $stmt->execute([$leitura_atual_int, $data_leitura]);
                $leitura_id = $pdo->lastInsertId();
                
                if (!empty(trim($nota))) {
                    $stmt = $pdo->prepare("INSERT INTO notas (leitura_id, nota) VALUES (?, ?)");
                    $stmt->execute([$leitura_id, trim($nota)]);
                }
                $_SESSION['success_message'] = "Leitura registrada com sucesso!";
                header("Location: index.php");
                exit;
            }
        } catch (Exception $e) {
            $erro = $e->getMessage();
        } catch (PDOException $e) {
            $erro_db = $e->getMessage();
            if (strpos($erro_db, 'Duplicate entry') !== false && strpos($erro_db, 'data_leitura_unique') !== false) {
                 $erro = "Já existe uma leitura registrada para esta data (".date('d/m/Y', strtotime($data_leitura))."). Para registrar múltiplas leituras no mesmo dia, edite a existente ou certifique-se que os horários (se implementados) sejam diferentes.";
            } else {
                $erro = "Erro de banco de dados ao registrar leitura: " . $erro_db;
            }
        }
    }
}

// Editar leitura
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_id'])) {
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        $erro = "Token CSRF inválido.";
    } else {
        try {
            $edit_id = (int)$_POST['edit_id'];
            $leitura_atual_input = $_POST['edit_leitura_atual'];
            $data_leitura = $_POST['edit_data_leitura'];
            $nota = $_POST['edit_nota'] ?? '';

            if (empty($leitura_atual_input) && $leitura_atual_input !== '0') {
                throw new Exception("A leitura atual é obrigatória.");
            }
            if (!is_numeric($leitura_atual_input) || $leitura_atual_input != (int)$leitura_atual_input) {
                throw new Exception("A leitura deve ser um número inteiro.");
            }
            if ((int)$leitura_atual_input < 0) {
                throw new Exception("A leitura não pode ser negativa.");
            }
            if (empty($data_leitura) || !strtotime($data_leitura)) {
                throw new Exception("A data da leitura é inválida.");
            }

            $leitura_atual_int = (int)$leitura_atual_input;
            
            // Adicionar aqui validações de consistência para edição, similar ao registro,
            // comparando com a leitura anterior e posterior à que está sendo editada.
            // Ex: $leitura_atual_int não pode ser menor que a leitura do dia anterior (a menos que seja troca)
            // E não pode ser maior que a leitura do dia seguinte.

            $stmt = $pdo->prepare("UPDATE leituras SET leitura_kwh = ?, data_leitura = ? WHERE id = ?");
            $stmt->execute([$leitura_atual_int, $data_leitura, $edit_id]);

            $stmt_delete_nota = $pdo->prepare("DELETE FROM notas WHERE leitura_id = ?");
            $stmt_delete_nota->execute([$edit_id]);

            if (!empty(trim($nota))) {
                $stmt_insert_nota = $pdo->prepare("INSERT INTO notas (leitura_id, nota) VALUES (?, ?)");
                $stmt_insert_nota->execute([$edit_id, trim($nota)]);
            }
            $_SESSION['success_message'] = "Leitura atualizada com sucesso!";
            header("Location: index.php");
            exit;
        } catch (Exception $e) {
            $erro = $e->getMessage();
        } catch (PDOException $e) {
            $erro = "Erro ao editar leitura: " . $e->getMessage();
        }
    }
}

// Deletar leitura
if (isset($_GET['delete_id'])) {
    try {
        $delete_id = (int)$_GET['delete_id'];
        // Primeiro deletar notas associadas para evitar problemas de chave estrangeira se implementado
        $stmt_delete_notas = $pdo->prepare("DELETE FROM notas WHERE leitura_id = ?");
        $stmt_delete_notas->execute([$delete_id]);

        $stmt_delete_leitura = $pdo->prepare("DELETE FROM leituras WHERE id = ?");
        $stmt_delete_leitura->execute([$delete_id]);
        
        $_SESSION['success_message'] = "Leitura deletada com sucesso!";
        header("Location: index.php");
        exit;
    } catch (PDOException $e) {
        $erro = "Erro ao deletar leitura: " . $e->getMessage();
    }
}

// Atualizar configurações
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tarifa_kwh'], $_POST['orcamento_mensal'])) {
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        $erro = "Token CSRF inválido.";
    } else {
        try {
            $tarifa_kwh_input = str_replace(',', '.', $_POST['tarifa_kwh']); 
            $orcamento_mensal_input = str_replace(',', '.', $_POST['orcamento_mensal']);
            $meta_consumo_kwh_input = isset($_POST['meta_consumo_kwh']) ? str_replace(',', '.', $_POST['meta_consumo_kwh']) : null;

            if (!is_numeric($tarifa_kwh_input) || (float)$tarifa_kwh_input <= 0) {
                throw new Exception("A tarifa deve ser um número maior que zero.");
            }
            if (!is_numeric($orcamento_mensal_input) || (float)$orcamento_mensal_input <= 0) {
                throw new Exception("O orçamento deve ser um número maior que zero.");
            }
            if ($meta_consumo_kwh_input !== null && $meta_consumo_kwh_input !== '' && (!is_numeric($meta_consumo_kwh_input) || (float)$meta_consumo_kwh_input <= 0)) {
                throw new Exception("A meta de consumo kWh, se definida, deve ser um número maior que zero.");
            }

            $tarifa_kwh_float = (float)$tarifa_kwh_input;
            $orcamento_mensal_float = (float)$orcamento_mensal_input;
            $meta_consumo_kwh_float = ($meta_consumo_kwh_input !== null && $meta_consumo_kwh_input !== '') ? (float)$meta_consumo_kwh_input : null;

            $stmt_check_config = $pdo->query("SELECT id FROM configuracoes LIMIT 1");
            $existing_config = $stmt_check_config->fetch();

            if ($existing_config) {
                 $stmt = $pdo->prepare("UPDATE configuracoes SET tarifa_kwh = ?, orcamento_mensal = ?, meta_consumo_kwh = ? WHERE id = ?");
                 $stmt->execute([$tarifa_kwh_float, $orcamento_mensal_float, $meta_consumo_kwh_float, $existing_config['id']]);
            } else {
                $stmt = $pdo->prepare("INSERT INTO configuracoes (tarifa_kwh, orcamento_mensal, meta_consumo_kwh) VALUES (?, ?, ?)");
                $stmt->execute([$tarifa_kwh_float, $orcamento_mensal_float, $meta_consumo_kwh_float]);
            }
            $_SESSION['success_message'] = "Configurações salvas com sucesso!";
            header("Location: index.php");
            exit;
        } catch (Exception $e) {
            $erro = $e->getMessage();
        } catch (PDOException $e) {
            $erro = "Erro ao salvar configurações: " . $e->getMessage();
        }
    }
}
// --- Fim do Processamento de Formulários ---


// Carregar dados para o gráfico e leituras da tabela
$dadosConsumoCompletos = obterDadosCompletosConsumoParaGrafico($pdo);
$consumo_diario_para_grafico_global = $dadosConsumoCompletos['consumo_diario_para_grafico_global'];
$leituras_para_tabela = $dadosConsumoCompletos['leituras_para_tabela'];


// Carregar configurações
$stmt_config = $pdo->query("SELECT tarifa_kwh, orcamento_mensal FROM configuracoes ORDER BY id DESC LIMIT 1");
$config = $stmt_config->fetch(PDO::FETCH_ASSOC);
$tarifa_kwh = $config['tarifa_kwh'] ?? 1.10; 
$orcamento_mensal = $config['orcamento_mensal'] ?? 280.00; 
$meta_consumo_kwh_config = null; // A coluna não existe na tabela, definindo como null


// Calcular métricas do mês ATUAL para os cards
$data_inicio_mes_atual = date('Y-m-01');
$data_fim_mes_atual = date('Y-m-t');

$consumo_total_mes_atual = 0;
$dias_com_consumo_mes_atual = 0; // Dias onde o consumo foi > 0

// Usar $consumo_diario_para_grafico_global que já tem os consumos diários calculados
foreach ($consumo_diario_para_grafico_global as $consumo_dia) {
    if (strtotime($consumo_dia['data_leitura']) >= strtotime($data_inicio_mes_atual) && strtotime($consumo_dia['data_leitura']) <= strtotime($data_fim_mes_atual)) {
        $consumo_total_mes_atual += $consumo_dia['consumo'];
        if ($consumo_dia['consumo'] > 0) {
            $dias_com_consumo_mes_atual++;
        }
    }
}

$media_diaria_mes_atual = $dias_com_consumo_mes_atual > 0 ? round($consumo_total_mes_atual / $dias_com_consumo_mes_atual, 1) : 0;
$custo_estimado_mes_atual = round($consumo_total_mes_atual * $tarifa_kwh, 2);

// Contar dias distintos com leituras no mês atual
$stmt_leituras_count_mes = $pdo->prepare("SELECT COUNT(DISTINCT DATE(data_leitura)) as total FROM leituras WHERE data_leitura BETWEEN :inicio AND :fim");
$stmt_leituras_count_mes->execute(['inicio' => $data_inicio_mes_atual, 'fim' => $data_fim_mes_atual]);
$leituras_registradas_mes_atual = $stmt_leituras_count_mes->fetch(PDO::FETCH_ASSOC)['total'];


// Calcular métricas do mês ANTERIOR para comparação
$data_inicio_mes_anterior = date('Y-m-01', strtotime('-1 month'));
$data_fim_mes_anterior = date('Y-m-t', strtotime('-1 month'));

$consumo_total_mes_anterior = 0;
foreach ($consumo_diario_para_grafico_global as $consumo_dia) {
    if (strtotime($consumo_dia['data_leitura']) >= strtotime($data_inicio_mes_anterior) && strtotime($consumo_dia['data_leitura']) <= strtotime($data_fim_mes_anterior)) {
        $consumo_total_mes_anterior += $consumo_dia['consumo'];
    }
}

// Variações Percentuais
function calcularVariacao($atual, $anterior) {
    if ($anterior > 0) {
        return (($atual - $anterior) / $anterior) * 100;
    }
    return $atual > 0 ? 100 : ($atual == 0 && $anterior == 0 ? 0 : ($atual < $anterior ? -100 : 0) );
}

$variacao_consumo_total = calcularVariacao($consumo_total_mes_atual, $consumo_total_mes_anterior);

// Última leitura para placeholder no formulário
$stmt_ultima = $pdo->query("SELECT leitura_kwh, data_leitura FROM leituras ORDER BY data_leitura DESC, id DESC LIMIT 1");
$ultima_leitura_registrada = $stmt_ultima->fetch(PDO::FETCH_ASSOC);
$placeholder_leitura_kwh = $ultima_leitura_registrada ? (int)$ultima_leitura_registrada['leitura_kwh'] : 0;
$placeholder_data_ultima_leitura = $ultima_leitura_registrada ? date('d/m/Y', strtotime($ultima_leitura_registrada['data_leitura'])) : 'N/A';

// Período do gráfico para os botões de alternância
$periodo_grafico_ativo = $_GET['periodo_grafico_js'] ?? 'daily'; 

$success_message = null;
if (isset($_SESSION['success_message'])) {
    $success_message = $_SESSION['success_message'];
    unset($_SESSION['success_message']);
}

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>KMKZ Energy - Monitor de Consumo</title>
    <meta name="description" content="KMKZ Clan Energy - Acompanhe e gerencie seu consumo de energia.">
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
    <script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-zoom@2.0.1/dist/chartjs-plugin-zoom.min.js"></script>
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
                    <li class="nav-item"><a class="nav-link active" href="index.php" aria-current="page"><i class="bi bi-grid-1x2-fill me-1"></i>Dashboard</a></li>
                    <li class="nav-item"><a class="nav-link" href="relatorio.php"><i class="bi bi-file-earmark-bar-graph-fill me-1"></i>Relatórios</a></li>
                    <li class="nav-item">
                        <a class="nav-link" href="#" data-bs-toggle="modal" data-bs-target="#configModal"><i class="bi bi-gear-fill me-1"></i>Configurações</a>
                    </li>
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
        <header class="mb-4 text-center text-md-start" role="banner">
            <h1 class="display-5 fw-semibold text-dark">Controle de Consumo Energético</h1>
            <p class="lead text-muted">Acompanhe e gerencie seu consumo de energia de forma inteligente.</p>
        </header>

        <?php if ($erro): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert" aria-live="assertive">
                <i class="bi bi-exclamation-triangle-fill me-2"></i><?php echo htmlspecialchars($erro); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar alerta"></button>
            </div>
        <?php endif; ?>
        <?php if ($success_message): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert" aria-live="polite">
                <i class="bi bi-check-circle-fill me-2"></i><?php echo htmlspecialchars($success_message); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar alerta"></button>
            </div>
        <?php endif; ?>


        <section class="row g-4 mb-5" aria-labelledby="metricas-titulo">
            <h2 id="metricas-titulo" class="visually-hidden">Métricas de Consumo do Mês Atual</h2>
            <div class="col-md-6 col-lg-3">
                <div class="card h-100 shadow-sm">
                    <div class="card-body">
                        <div class="d-flex align-items-center mb-2">
                            <i class="bi bi-lightning-charge-fill fs-1 text-primary me-3"></i>
                            <div>
                                <h3 class="card-title text-muted mb-0">Consumo Total</h3>
                                <small class="text-muted">(Mês Atual)</small>
                            </div>
                        </div>
                        <p class="card-text display-6 fw-bold"><?php echo number_format($consumo_total_mes_atual, 0, ',', '.'); ?> <small>kWh</small></p>
                        <span class="badge <?php echo $variacao_consumo_total >= 0 ? ($variacao_consumo_total == 0 ? 'bg-info-subtle text-info' : 'bg-warning-subtle text-warning') : 'bg-success-subtle text-success'; ?>">
                            <?php echo sprintf("%+.1f%% vs. mês ant.", $variacao_consumo_total); ?>
                        </span>
                    </div>
                </div>
            </div>
            <div class="col-md-6 col-lg-3">
                <div class="card h-100 shadow-sm">
                    <div class="card-body">
                        <div class="d-flex align-items-center mb-2">
                            <i class="bi bi-calendar-day fs-1 text-info me-3"></i>
                            <div>
                                <h3 class="card-title text-muted mb-0">Média Diária</h3>
                                <small class="text-muted">(Mês Atual)</small>
                            </div>
                        </div>
                        <p class="card-text display-6 fw-bold"><?php echo number_format($media_diaria_mes_atual, 1, ',', '.'); ?> <small>kWh</small></p>
                         </div>
                </div>
            </div>
            <div class="col-md-6 col-lg-3">
                <div class="card h-100 shadow-sm">
                    <div class="card-body">
                        <div class="d-flex align-items-center mb-2">
                            <i class="bi bi-cash-coin fs-1 text-success me-3"></i>
                             <div>
                                <h3 class="card-title text-muted mb-0">Custo Estimado</h3>
                                <small class="text-muted">(Mês Atual)</small>
                            </div>
                        </div>
                        <p class="card-text display-6 fw-bold">R$ <?php echo number_format($custo_estimado_mes_atual, 2, ',', '.'); ?></p>
                        <?php
                        $percentual_orcamento = 0;
                        if ($orcamento_mensal > 0) {
                            $percentual_orcamento = ($custo_estimado_mes_atual / $orcamento_mensal) * 100;
                        }
                        $percentual_orcamento_display = round($percentual_orcamento);
                        $percentual_orcamento_style = min(100, $percentual_orcamento); // Para a barra não passar de 100% visualmente

                        $progress_bar_class = 'bg-success';
                        if ($percentual_orcamento >= 90) {
                            $progress_bar_class = 'bg-danger';
                        } elseif ($percentual_orcamento >= 70) {
                            $progress_bar_class = 'bg-warning text-dark';
                        }
                        ?>
                        <div class="mt-2">
                            <small class="text-muted d-block mb-1">
                                Orçamento: R$ <?php echo number_format($orcamento_mensal, 2, ',', '.'); ?>
                            </small>
                            <div class="progress" role="progressbar" aria-label="Progresso do Orçamento" aria-valuenow="<?php echo $percentual_orcamento_display; ?>" aria-valuemin="0" aria-valuemax="100" style="height: 20px;">
                                <div class="progress-bar <?php echo $progress_bar_class; ?> progress-bar-striped progress-bar-animated" style="width: <?php echo $percentual_orcamento_style; ?>%">
                                    <?php echo $percentual_orcamento_display; ?>%
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-6 col-lg-3">
                <div class="card h-100 shadow-sm">
                    <div class="card-body">
                         <div class="d-flex align-items-center mb-2">
                            <i class="bi bi-card-list fs-1 text-secondary me-3"></i>
                            <div>
                                <h3 class="card-title text-muted mb-0">Leituras</h3>
                                <small class="text-muted">(Dias c/ Leitura no Mês)</small>
                            </div>
                        </div>
                        <p class="card-text display-6 fw-bold"><?php echo $leituras_registradas_mes_atual; ?></p>
                        </div>
                </div>
            </div>
        </section>

        <section class="row g-4 mb-5">
            <div class="col-lg-4">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body">
                        <h2 class="h5 fw-semibold mb-3"><i class="bi bi-pencil-square me-2"></i>Registrar Nova Leitura</h2>
                        <form id="leituraForm" method="POST" action="index.php" novalidate>
                            <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
                            <div class="mb-3">
                                <label for="leitura_atual" class="form-label">Leitura atual (kWh)</label>
                                <input type="number" class="form-control" id="leitura_atual" name="leitura_atual" 
                                       value="" placeholder="<?php echo $placeholder_leitura_kwh; ?>"
                                       required aria-describedby="leituraHelp leituraError" min="0" pattern="\d+">
                                <div id="leituraHelp" class="form-text">
                                    Última leitura (<?php echo $placeholder_data_ultima_leitura; ?>): <?php echo $placeholder_leitura_kwh; ?> kWh.
                                </div>
                                <div id="leituraError" class="invalid-feedback"></div>
                            </div>
                            <div class="mb-3">
                                <label for="data_leitura" class="form-label">Data da leitura</label>
                                <input type="date" class="form-control" id="data_leitura" name="data_leitura" 
                                       value="<?php echo date('Y-m-d'); ?>" required aria-describedby="dataError" max="<?php echo date('Y-m-d'); ?>">
                                <div id="dataError" class="invalid-feedback"></div>
                            </div>
                            <div class="mb-3">
                                <label for="nota" class="form-label">Nota (opcional)</label>
                                <textarea class="form-control" id="nota" name="nota" rows="2" placeholder="Adicione uma observação..."></textarea>
                            </div>
                            <div class="mb-3 form-check">
                                <input type="checkbox" class="form-check-input" id="troca_relogio" name="troca_relogio">
                                <label class="form-check-label" for="troca_relogio">Houve troca de relógio (leitura zerada/menor)</label>
                            </div>
                            <button type="submit" class="btn btn-primary w-100"><i class="bi bi-save me-2"></i>Registrar Leitura</button>
                        </form>
                    </div>
                </div>
            </div>
            <div class="col-lg-8">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center mb-3">
                            <h2 class="h5 fw-semibold mb-2 mb-sm-0"><i class="bi bi-graph-up me-2"></i>Consumo Detalhado</h2>
                            <div class="btn-group" role="group" aria-label="Período do Gráfico">
                                <input type="radio" class="btn-check" name="chartPeriodToggle" id="periodDaily" autocomplete="off" value="daily" onchange="window.updateChart(this.value)" <?php echo $periodo_grafico_ativo === 'daily' ? 'checked' : ''; ?>>
                                <label class="btn btn-sm btn-outline-primary" for="periodDaily"><i class="bi bi-calendar3-day me-1"></i>Diário</label>

                                <input type="radio" class="btn-check" name="chartPeriodToggle" id="periodWeekly" autocomplete="off" value="weekly" onchange="window.updateChart(this.value)" <?php echo $periodo_grafico_ativo === 'weekly' ? 'checked' : ''; ?>>
                                <label class="btn btn-sm btn-outline-primary" for="periodWeekly"><i class="bi bi-calendar3-week me-1"></i>Semanal</label>

                                <input type="radio" class="btn-check" name="chartPeriodToggle" id="periodMonthly" autocomplete="off" value="monthly" onchange="window.updateChart(this.value)" <?php echo $periodo_grafico_ativo === 'monthly' ? 'checked' : ''; ?>>
                                <label class="btn btn-sm btn-outline-primary" for="periodMonthly"><i class="bi bi-calendar3-month me-1"></i>Mensal</label>
                            </div>
                        </div>
                        <div class="position-relative flex-grow-1" style="min-height: 320px;"> {/* Ajuste de altura mínima e flex-grow */}
                            <div id="chartLoader" class="spinner-border text-primary d-none" role="status" aria-hidden="true" style="position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); z-index:10;">
                                <span class="visually-hidden">Carregando...</span>
                            </div>
                            <canvas id="consumoChart" style="display: block; height: 100%; width: 100%;"></canvas> {/* Canvas ocupa todo o espaço */}
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="card shadow-sm border-0">
            <div class="card-body">
                <h2 class="h5 fw-semibold mb-3"><i class="bi bi-list-ul me-2"></i>Histórico de Leituras</h2>
                <div class="table-responsive">
                    <table class="table table-hover align-middle">
                        <thead>
                            <tr>
                                <th scope="col">Data</th>
                                <th scope="col">Leitura (kWh)</th>
                                <th scope="col">Consumo do Dia</th>
                                <th scope="col">Nota</th>
                                <th scope="col" class="text-end">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($leituras_para_tabela)): ?>
                                <tr>
                                    <td colspan="5" class="text-center text-muted py-4">
                                        <i class="bi bi-info-circle fs-3 d-block mb-2"></i>
                                        Nenhuma leitura registrada ainda.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach (array_reverse($leituras_para_tabela) as $leitura): // Mostrar mais recentes primeiro ?>
                                    <tr>
                                        <td data-label="Data"><?php echo date('d/m/Y', strtotime(htmlspecialchars($leitura['data_leitura']))); ?></td>
                                        <td data-label="Leitura (kWh)"><?php echo (int)$leitura['leitura_kwh']; ?></td>
                                        <td data-label="Consumo Dia">
                                            <?php 
                                            echo $leitura['consumo_calculado_dia'] !== null 
                                                ? (int)$leitura['consumo_calculado_dia'] . ' kWh' 
                                                : '<span class="text-muted">-</span>'; 
                                            ?>
                                        </td>
                                        <td data-label="Nota">
                                            <?php if(!empty(trim($leitura['nota'] ?? ''))): ?>
                                                <i class="bi bi-chat-left-text-fill text-muted me-1" data-bs-toggle="tooltip" data-bs-placement="top" title="<?php echo htmlspecialchars(trim($leitura['nota']), ENT_QUOTES); ?>"></i>
                                                <?php 
                                                    $nota_curta = trim($leitura['nota']);
                                                    if (stripos($nota_curta, "[TROCA DE RELÓGIO]") !== false) {
                                                        echo '<span class="badge bg-info-subtle text-info-emphasis">Troca de Relógio</span>';
                                                        $nota_curta = trim(str_ireplace("[TROCA DE RELÓGIO]", "", $nota_curta));
                                                        if (!empty($nota_curta)) echo "<br><small class='text-muted'>" . substr(htmlspecialchars($nota_curta), 0, 25) . (strlen($nota_curta) > 25 ? '...' : '') . "</small>";
                                                    } else {
                                                        echo substr(htmlspecialchars($nota_curta), 0, 30) . (strlen($nota_curta) > 30 ? '...' : '');
                                                    }
                                                ?>
                                            <?php else: ?>
                                                <span class="text-muted">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="Ações" class="text-end">
                                            <button class="btn btn-outline-warning btn-sm btn-icon me-1" 
                                                    onclick="fillEditModal(<?php echo $leitura['id']; ?>, <?php echo $leitura['leitura_kwh']; ?>, '<?php echo $leitura['data_leitura']; ?>', '<?php echo htmlspecialchars(addslashes(trim($leitura['nota'] ?? '')), ENT_QUOTES); ?>')"
                                                    data-bs-toggle="modal" data-bs-target="#editModal" 
                                                    data-tooltip="Editar leitura"
                                                    aria-label="Editar leitura de <?php echo htmlspecialchars($leitura['data_leitura']); ?>" title="Editar">
                                                <i class="bi bi-pencil-fill"></i>
                                            </button>
                                            <a href="index.php?delete_id=<?php echo $leitura['id']; ?>&csrf_token=<?php echo generateCsrfToken(); ?>"  // Adicionar CSRF para GET delete
                                               class="btn btn-outline-danger btn-sm btn-icon" 
                                               onclick="return confirm('Tem certeza que deseja excluir esta leitura? Esta ação não pode ser desfeita.');"
                                               data-tooltip="Excluir leitura"
                                               aria-label="Excluir leitura de <?php echo htmlspecialchars($leitura['data_leitura']); ?>" title="Excluir">
                                                <i class="bi bi-trash-fill"></i>
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    </div> <footer class="mt-5 py-4 text-center">
        <div class="container">
            <p class="text-muted mb-0">&copy; <?php echo date('Y'); ?> KMKZ Energy. Todos os direitos reservados.</p>
        </div>
    </footer>

    <div class="modal fade" id="configModal" tabindex="-1" aria-labelledby="configModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="configModalLabel"><i class="bi bi-sliders me-2"></i>Configurações</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <div class="modal-body">
                    <form id="configForm" method="POST" action="index.php" novalidate>
                        <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
                        <div class="mb-3">
                            <label for="tarifa_kwh" class="form-label">Tarifa por kWh (R$)</label>
                            <input type="text" inputmode="decimal" class="form-control" id="tarifa_kwh" name="tarifa_kwh" 
                                   value="<?php echo number_format($tarifa_kwh, 2, ',', '.'); ?>" required aria-describedby="tarifaError" placeholder="Ex: 1,10">
                            <div id="tarifaError" class="invalid-feedback"></div>
                        </div>
                        <div class="mb-3">
                            <label for="orcamento_mensal" class="form-label">Orçamento Mensal (R$)</label>
                            <input type="text" inputmode="decimal" class="form-control" id="orcamento_mensal" name="orcamento_mensal" 
                                   value="<?php echo number_format($orcamento_mensal, 2, ',', '.'); ?>" required aria-describedby="orcamentoError" placeholder="Ex: 280,00">
                            <div id="orcamentoError" class="invalid-feedback"></div>
                        </div>
                         <div class="mb-3">
                            <label for="meta_consumo_kwh" class="form-label">Meta de Consumo Mensal (kWh) <small class="text-muted">(Opcional)</small></label>
                            <input type="number" inputmode="numeric" class="form-control" id="meta_consumo_kwh" name="meta_consumo_kwh" 
                                   value="<?php echo $meta_consumo_kwh_config ? (int)$meta_consumo_kwh_config : ''; ?>" aria-describedby="metaConsumoError" placeholder="Ex: 250" min="0" step="1">
                            <div id="metaConsumoError" class="invalid-feedback"></div>
                        </div>
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check-lg me-2"></i>Salvar Configurações</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="editModal" tabindex="-1" aria-labelledby="editModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="editModalLabel"><i class="bi bi-pencil-fill me-2"></i>Editar Leitura</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <div class="modal-body">
                    <form id="editForm" method="POST" action="index.php" novalidate>
                        <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
                        <input type="hidden" name="edit_id" id="edit_id">
                        <div class="mb-3">
                            <label for="edit_leitura_atual" class="form-label">Leitura atual (kWh)</label>
                            <input type="number" class="form-control" id="edit_leitura_atual" name="edit_leitura_atual" 
                                   required aria-describedby="editLeituraError" min="0" pattern="\d+">
                            <div id="editLeituraError" class="invalid-feedback"></div>
                        </div>
                        <div class="mb-3">
                            <label for="edit_data_leitura" class="form-label">Data da leitura</label>
                            <input type="date" class="form-control" id="edit_data_leitura" name="edit_data_leitura" 
                                   required aria-describedby="editDataError" max="<?php echo date('Y-m-d'); ?>">
                            <div id="editDataError" class="invalid-feedback"></div>
                        </div>
                        <div class="mb-3">
                            <label for="edit_nota" class="form-label">Nota (opcional)</label>
                            <textarea class="form-control" id="edit_nota" name="edit_nota" rows="3"></textarea>
                        </div>
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check-lg me-2"></i>Salvar Alterações</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
    <script>
        // Passando dados do PHP para o JavaScript
        // consumo_diario_para_grafico_global contém os dados de consumo diário já processados (apenas consumo > 0)
        const consumoDiarioGlobal = <?php echo json_encode($consumo_diario_para_grafico_global); ?>;

        function fillEditModal(id, leitura_kwh, data_leitura, nota) {
            document.getElementById('edit_id').value = id;
            document.getElementById('edit_leitura_atual').value = leitura_kwh;
            document.getElementById('edit_data_leitura').value = data_leitura;
            const notaTextarea = document.createElement('textarea');
            notaTextarea.innerHTML = nota; // Decodifica HTML entities
            document.getElementById('edit_nota').value = notaTextarea.value;
        }
        
        // Ativar tooltips do Bootstrap
        var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'))
        var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
          return new bootstrap.Tooltip(tooltipTriggerEl)
        })
    </script>
    <script src="script.js"></script> 
</body>
</html>
