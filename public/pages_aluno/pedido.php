<?php
require_once '../includes/auth_check.php';
checkAccess(['estudante', 'admin']);

require_once '../../src/config/database.php';
require_once '../../src/services/pedidos_historico.php';
require_once '../../src/services/schema_compat.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'solicitar-renovacao') {
    exigirCsrfGeral();
    $id_usuario = (int) ($_SESSION['auth_user']['id'] ?? $_SESSION['auth_user']['id_user'] ?? 0);
    $id_pedido_post = (int) ($_POST['id_pedido'] ?? 0);
    $opcaoExtensao = trim((string) ($_POST['extensao_opcao'] ?? ''));
    $dataSolicitada = trim((string) ($_POST['extensao_data'] ?? ''));
    $justificativa = trim((string) ($_POST['extensao_justificativa'] ?? ''));

    $redirect = './pedido.php';
    if ($id_pedido_post > 0) {
        $redirect .= '?id=' . $id_pedido_post;
    }

    if ($id_usuario <= 0 || $id_pedido_post <= 0) {
        header('Location: ' . $redirect . '&erro=renovacao');
        exit;
    }

    if (!in_array($opcaoExtensao, ['1-3', '3-5', '3-7', '7+'], true)) {
        header('Location: ' . $redirect . '&erro=renovacao_opcao');
        exit;
    }

    if ($opcaoExtensao === '7+' && $justificativa === '') {
        header('Location: ' . $redirect . '&erro=renovacao_justificativa');
        exit;
    }

    if ($opcaoExtensao === '7+' && $dataSolicitada === '') {
        header('Location: ' . $redirect . '&erro=renovacao_data');
        exit;
    }

    if (mb_strlen($justificativa) > 300) {
        $justificativa = mb_substr($justificativa, 0, 300, 'UTF-8');
    }

    try {
        $pdo = db();

        $getCols = static function (PDO $pdo, string $table): array {
            $stmt = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table');
            $stmt->execute(['table' => $table]);
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        };

        $pedidoCols = $getCols($pdo, 'Pedido');
        $statusCol = in_array('status_pedido', $pedidoCols, true) ? 'status_pedido' : (in_array('status', $pedidoCols, true) ? 'status' : null);
        $updatedCol = in_array('data_atualizacao', $pedidoCols, true) ? 'data_atualizacao' : null;

        if ($statusCol === null) {
            header('Location: ' . $redirect . '&erro=renovacao');
            exit;
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS Renovacao (
            id_renovacao INT NOT NULL AUTO_INCREMENT,
            id_pedido INT NOT NULL,
            nova_data DATE NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'pendente',
            motivo TEXT NULL,
            PRIMARY KEY (id_renovacao)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        garantirColunasTabela($pdo, 'Renovacao', [
            'prazo_opcao' => 'VARCHAR(20) NULL',
            'justificativa' => 'TEXT NULL',
            'data_solicitada' => 'DATE NULL',
        ]);

        $temDevPrevCol = in_array('data_devolucao_prevista', $pedidoCols, true);
        $stmtPedido = $pdo->prepare('SELECT id_pedido, id_user, ' . $statusCol . ' AS status_atual, ' . ($temDevPrevCol ? 'data_devolucao_prevista' : 'NULL') . ' AS data_devolucao_prevista FROM Pedido WHERE id_pedido = :id_pedido LIMIT 1');
        $stmtPedido->execute(['id_pedido' => $id_pedido_post]);
        $pedidoRow = $stmtPedido->fetch();

        if (!$pedidoRow || (int) ($pedidoRow['id_user'] ?? 0) !== $id_usuario) {
            header('Location: ' . $redirect . '&erro=renovacao');
            exit;
        }

        $statusAtual = (string) ($pedidoRow['status_atual'] ?? '');
        if (!in_array($statusAtual, ['em-andamento', 'em-atraso'], true)) {
            header('Location: ' . $redirect . '&erro=renovacao_status');
            exit;
        }

        $hoje = (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
        $devolucaoAtual = trim((string) ($pedidoRow['data_devolucao_prevista'] ?? ''));
        $baseMinimaRenovacao = ($devolucaoAtual !== '' && $devolucaoAtual > $hoje) ? $devolucaoAtual : $hoje;

        $dataFinal = null;
        if ($opcaoExtensao === '7+') {
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $dataSolicitada, new DateTimeZone('America/Sao_Paulo'));
            $dataFinal = ($dt && $dt->format('Y-m-d') === $dataSolicitada) ? $dataSolicitada : null;
            if ($dataFinal === null) {
                header('Location: ' . $redirect . '&erro=renovacao_data');
                exit;
            }

            if ($dataFinal <= $baseMinimaRenovacao) {
                header('Location: ' . $redirect . '&erro=renovacao_data_passada');
                exit;
            }
        }

        $textoOpcao = [
            '1-3' => '1-3 dias',
            '3-5' => '3-5 dias',
            '3-7' => '3-7 dias',
            '7+' => '7+ dias',
        ][$opcaoExtensao] ?? $opcaoExtensao;

        $motivoCompleto = 'Proposta de extensão da data: ' . $textoOpcao;
        if ($dataFinal !== null) {
            $motivoCompleto .= '. Data proposta: ' . $dataFinal;
        }
        if ($justificativa !== '') {
            $motivoCompleto .= '. Justificativa: ' . $justificativa;
        }

        garantirTabelaPedidoHistorico($pdo);
        $pdo->beginTransaction();

        $stmtPend = $pdo->prepare('SELECT id_renovacao FROM Renovacao WHERE id_pedido = :id_pedido AND status = "pendente" ORDER BY id_renovacao DESC LIMIT 1');
        $stmtPend->execute(['id_pedido' => $id_pedido_post]);
        $idPend = (int) ($stmtPend->fetchColumn() ?: 0);

        if ($idPend > 0) {
            $pdo->prepare('UPDATE Renovacao SET status = "pendente", prazo_opcao = :opcao, data_solicitada = :data_solicitada, nova_data = :nova_data, justificativa = :justificativa, motivo = :motivo WHERE id_renovacao = :id')
                ->execute([
                    'opcao' => $opcaoExtensao,
                    'data_solicitada' => $dataFinal,
                    'nova_data' => $dataFinal ?? date('Y-m-d'),
                    'justificativa' => $justificativa !== '' ? $justificativa : null,
                    'motivo' => $motivoCompleto,
                    'id' => $idPend,
                ]);
        } else {
            $pdo->prepare('INSERT INTO Renovacao (id_pedido, nova_data, status, motivo, prazo_opcao, justificativa, data_solicitada) VALUES (:id_pedido, :nova_data, "pendente", :motivo, :opcao, :justificativa, :data_solicitada)')
                ->execute([
                    'id_pedido' => $id_pedido_post,
                    'nova_data' => $dataFinal ?? date('Y-m-d'),
                    'motivo' => $motivoCompleto,
                    'opcao' => $opcaoExtensao,
                    'justificativa' => $justificativa !== '' ? $justificativa : null,
                    'data_solicitada' => $dataFinal,
                ]);
        }

        $sets = ["{$statusCol} = 'renovacao-solicitada'"];
        if ($updatedCol !== null) $sets[] = "{$updatedCol} = NOW()";
        $pdo->prepare('UPDATE Pedido SET ' . implode(', ', $sets) . ' WHERE id_pedido = :id_pedido')
            ->execute(['id_pedido' => $id_pedido_post]);

        $descRenovacao = 'Solicitação de renovação enviada (' . $textoOpcao . ').';
        if ($dataFinal !== null) {
            $descRenovacao .= ' Nova data sugerida: ' . date('d/m/Y', strtotime($dataFinal)) . '.';
        }
        if ($justificativa !== '') {
            $descRenovacao .= ' Justificativa: ' . $justificativa;
        }
        registrarHistoricoPedido(
            $pdo,
            $id_pedido_post,
            'renovacao-solicitada',
            $descRenovacao,
            $id_usuario,
            (string) ($_SESSION['auth_user']['nome'] ?? ''),
            (string) ($_SESSION['auth_user']['perfil'] ?? 'estudante')
        );

        $pdo->commit();
        header('Location: ' . $redirect . '&renovacao=ok');
        exit;
    } catch (Throwable) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        header('Location: ' . $redirect . '&erro=renovacao');
        exit;
    }
}

/* ── Dados do pedido: serão carregados do BD ── */
$id_pedido = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$id_pedido = ($id_pedido && $id_pedido > 0) ? $id_pedido : null;

$page_title = 'Pedido';
require_once '../includes/header.php';

$pedido = null;
$db_ok = false;
$renovacao_erro = (string) ($_GET['erro'] ?? '');
$renovacao_ok = (string) ($_GET['renovacao'] ?? '');
$renovacao_pendente = false;

try {
    $pdo = db();
    $id_usuario = (int) ($_SESSION['auth_user']['id'] ?? $_SESSION['auth_user']['id_user'] ?? 0);

    $pdo->exec("CREATE TABLE IF NOT EXISTS Pedido_Atraso_Nota (
        id_nota INT NOT NULL AUTO_INCREMENT,
        id_pedido INT NOT NULL,
        id_user INT NOT NULL,
        id_laboratorista INT NOT NULL,
        status VARCHAR(30) NOT NULL DEFAULT 'aguardando-aluno',
        obrigatoria TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id_nota),
        KEY idx_pan_pedido_status (id_pedido, status),
        KEY idx_pan_user_status (id_user, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS Renovacao (
        id_renovacao INT NOT NULL AUTO_INCREMENT,
        id_pedido INT NOT NULL,
        nova_data DATE NOT NULL,
        status VARCHAR(30) NOT NULL DEFAULT 'pendente',
        motivo TEXT NULL,
        PRIMARY KEY (id_renovacao)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    garantirColunasTabela($pdo, 'Renovacao', [
        'prazo_opcao' => 'VARCHAR(20) NULL',
        'justificativa' => 'TEXT NULL',
        'data_solicitada' => 'DATE NULL',
    ]);

    if ($id_usuario > 0) {
        $getCols = static function (PDO $pdo, string $table): array {
            $stmt = $pdo->prepare('
                SELECT COLUMN_NAME
                FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table
            ');
            $stmt->execute(['table' => $table]);
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        };

        $pedidoCols = $getCols($pdo, 'Pedido');
        if (!empty($pedidoCols)) {
            $statusCol = in_array('status_pedido', $pedidoCols, true) ? 'status_pedido'
                : (in_array('status', $pedidoCols, true) ? 'status' : null);
            $numeroCol = in_array('numero_pedido', $pedidoCols, true) ? 'numero_pedido' : null;
            $dataCriacaoCol = in_array('data_criacao', $pedidoCols, true) ? 'data_criacao' : null;
            $dataAtualizacaoCol = in_array('data_atualizacao', $pedidoCols, true) ? 'data_atualizacao' : null;

            $dataEntregaCol = null;
            foreach (['data_entrega', 'data_devolucao_prevista', 'data_retirada_prevista'] as $candidate) {
                if (in_array($candidate, $pedidoCols, true)) {
                    $dataEntregaCol = $candidate;
                    break;
                }
            }
            $temRetiradaPrevista = in_array('data_retirada_prevista', $pedidoCols, true);
            $temDevolucaoPrevista = in_array('data_devolucao_prevista', $pedidoCols, true);
            $temRespId = in_array('id_laboratorista_responsavel', $pedidoCols, true);
            $temRespNome = in_array('nome_laboratorista_responsavel', $pedidoCols, true);
            $temRetReal = in_array('data_retirada_real', $pedidoCols, true);
            $temRetReg = in_array('retirada_registrada_em', $pedidoCols, true);
            $temDevReal = in_array('data_devolucao_real', $pedidoCols, true);
            $temDevReg = in_array('devolucao_registrada_em', $pedidoCols, true);

            if ($statusCol !== null) {
                $select = [
                    'p.id_pedido',
                    ($numeroCol !== null ? "p.{$numeroCol}" : 'p.id_pedido') . ' AS numero_pedido',
                    "p.{$statusCol} AS status_pedido",
                    ($dataEntregaCol !== null ? "DATE_FORMAT(p.{$dataEntregaCol}, '%d/%m/%Y')" : 'NULL') . ' AS data_entrega',
                    ($temRetiradaPrevista ? "DATE_FORMAT(p.data_retirada_prevista, '%d/%m/%Y')" : 'NULL') . ' AS retirada_prevista',
                    ($temDevolucaoPrevista ? "DATE_FORMAT(p.data_devolucao_prevista, '%d/%m/%Y')" : 'NULL') . ' AS devolucao_prevista',
                    ($temDevolucaoPrevista ? 'p.data_devolucao_prevista' : 'NULL') . ' AS devolucao_prevista_iso',
                    ($dataCriacaoCol !== null ? "p.{$dataCriacaoCol}" : 'NULL') . ' AS data_criacao_raw',
                    ($dataAtualizacaoCol !== null ? "p.{$dataAtualizacaoCol}" : 'NULL') . ' AS data_atualizacao_raw',
                    ($dataCriacaoCol !== null ? "DATE_FORMAT(p.{$dataCriacaoCol}, '%d/%m/%Y')" : 'NULL') . ' AS data_criacao_fmt',
                    ($dataAtualizacaoCol !== null ? "DATE_FORMAT(p.{$dataAtualizacaoCol}, '%d/%m/%Y')" : 'NULL') . ' AS data_atualizacao_fmt',
                    ($temRespId ? 'p.id_laboratorista_responsavel' : 'NULL') . ' AS id_laboratorista_responsavel',
                    ($temRespNome ? 'p.nome_laboratorista_responsavel' : 'NULL') . ' AS nome_laboratorista_responsavel',
                    ($temRetReal ? 'p.data_retirada_real' : 'NULL') . ' AS data_retirada_real',
                    ($temRetReg ? 'p.retirada_registrada_em' : 'NULL') . ' AS retirada_registrada_em',
                    ($temDevReal ? 'p.data_devolucao_real' : 'NULL') . ' AS data_devolucao_real',
                    ($temDevReg ? 'p.devolucao_registrada_em' : 'NULL') . ' AS devolucao_registrada_em',
                ];

                $where = ['p.id_user = :id_user'];
                $params = ['id_user' => $id_usuario];
                if ($id_pedido !== null) {
                    $where[] = 'p.id_pedido = :id_pedido';
                    $params['id_pedido'] = $id_pedido;
                }

                $orderBy = $dataAtualizacaoCol !== null ? "p.{$dataAtualizacaoCol} DESC" : 'p.id_pedido DESC';
                $sql = '
                    SELECT ' . implode(",\n                           ", $select) . '
                    FROM Pedido p
                    WHERE ' . implode(' AND ', $where) . '
                    ORDER BY ' . $orderBy . ', p.id_pedido DESC
                    LIMIT 1
                ';

                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $row = $stmt->fetch();

                if ($row) {
                    $rawStatus = (string) ($row['status_pedido'] ?? 'pendente');
                    $statusUi = $rawStatus === 'pendente' ? 'enviado' : $rawStatus;

                    $pedido = [
                        'id_pedido' => (int) $row['id_pedido'],
                        'numero' => $row['numero_pedido'] ?? $row['id_pedido'],
                        'numero_pedido' => $row['numero_pedido'] ?? $row['id_pedido'],
                        'status' => $statusUi,
                        'status_pedido' => $rawStatus,
                        'data_entrega' => $row['data_entrega'] ?? 'N/A',
                        'retirada_prevista' => $row['retirada_prevista'] ?? null,
                        'devolucao_prevista' => $row['devolucao_prevista'] ?? null,
                        'devolucao_prevista_iso' => $row['devolucao_prevista_iso'] ?? null,
                        'itens' => [],
                        'historico' => [],
                    ];

                    $itemTable = null;
                    $itemCols = [];
                    foreach (['Item_Pedido', 'BemPedido'] as $candidate) {
                        $cols = $getCols($pdo, $candidate);
                        if (!empty($cols)) {
                            $itemTable = $candidate;
                            $itemCols = $cols;
                            break;
                        }
                    }

                    if ($itemTable !== null) {
                        $itemPedidoCol = in_array('id_pedido', $itemCols, true) ? 'id_pedido' : null;
                        $itemCompCol = in_array('id_comp', $itemCols, true) ? 'id_comp'
                            : (in_array('id_componente', $itemCols, true) ? 'id_componente' : null);
                        $itemQtdCol = in_array('qtd_solicitada', $itemCols, true) ? 'qtd_solicitada'
                            : (in_array('quantidade', $itemCols, true) ? 'quantidade' : null);

                        if ($itemPedidoCol !== null && $itemCompCol !== null && $itemQtdCol !== null) {
                            $stmtItens = $pdo->prepare('
                                SELECT
                                    c.id_comp,
                                    c.nome,
                                    c.descricao,
                                    c.imagem_url AS imagem,
                                    cat.nome AS categoria,
                                    i.' . $itemQtdCol . ' AS quantidade
                                FROM ' . $itemTable . ' i
                                JOIN Componente c ON c.id_comp = i.' . $itemCompCol . '
                                LEFT JOIN Categoria cat ON cat.id_cat = c.id_cat
                                WHERE i.' . $itemPedidoCol . ' = :id_pedido
                                ORDER BY c.nome ASC
                            ');
                            $stmtItens->execute(['id_pedido' => $pedido['id_pedido']]);
                            $pedido['itens'] = $stmtItens->fetchAll();
                        }
                    }

                    $pedido['historico'] = listarHistoricoPedido($pdo, $row, $usuario_nome);

                    $stmtRen = $pdo->prepare('SELECT 1 FROM Renovacao WHERE id_pedido = :id_pedido AND status = "pendente" LIMIT 1');
                    $stmtRen->execute(['id_pedido' => $pedido['id_pedido']]);
                    $renovacao_pendente = (bool) $stmtRen->fetchColumn();
                }
            }
        }
    }
    
    $db_ok = true;
} catch (Throwable) {
    /* BD indisponível */
}

$etapas = [
    ['key' => 'enviado',             'label' => 'Enviado'],
    ['key' => 'em-separacao',        'label' => 'Em separação'],
    ['key' => 'pronto-para-retirada','label' => 'Pronto para retirada'],
    ['key' => 'em-andamento',        'label' => 'Devolução pendente'],
    ['key' => 'finalizado',          'label' => 'Devolvido'],
];
$pedido_em_atraso = $pedido !== null
    && pedidoEstaEmAtraso((string) ($pedido['status_pedido'] ?? ''), $pedido['devolucao_prevista_iso'] ?? null);
$etapa_ativa_barra = $pedido !== null && in_array($pedido['status'] ?? '', ['em-atraso', 'renovacao-solicitada'], true)
    ? 'em-andamento'
    : (string) ($pedido['status'] ?? '');
?>

<style>
    /* ══════════════════════════════════════════
       CONTEÚDO PRINCIPAL
    ══════════════════════════════════════════ */
    .main {
        padding: 40px 40px 80px;
        max-width: 1100px;
        margin: 0 auto;
    }

    /* ── Cabeçalho da página ──────────────── */
    .page-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 36px;
    }

    .page-title {
        font-size: 3rem;
        font-weight: 800;
        color: var(--texto-principal);
        line-height: 1.1;
    }

    .btn-back {
        width: 44px;
        height: 44px;
        border-radius: 50%;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        text-decoration: none;
        transition: background-color 0.15s;
        flex-shrink: 0;
    }

    .btn-back:hover { background-color: var(--bg-controle-hover); }

    .btn-back svg {
        width: 20px;
        height: 20px;
    }

    /* ── Seção de estado ──────────────────── */
    .section-title {
        font-size: 1.8rem;
        font-weight: 800;
        color: var(--texto-principal);
        margin-bottom: 16px;
    }

    .estado-header {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        margin-bottom: 16px;
    }

    .data-entrega {
        font-size: 1.5rem;
        font-weight: 800;
        color: var(--texto-principal);
        white-space: nowrap;
    }

    .periodo-pedido {
        display: flex;
        flex-wrap: wrap;
        gap: 8px 18px;
        color: var(--texto-secundario);
    }

    /* ── Barra de progresso de status ──────── */
    .status-bar {
        display: flex;
        background-color: var(--bg-superficie);
        border: 1px solid var(--borda-card);
        border-radius: 50px;
        overflow: hidden;
        margin-bottom: 28px;
    }

    .renovacao-box {
        margin-bottom: 32px;
        padding: 14px 16px;
        border: 1px solid var(--borda-card);
        border-radius: 12px;
        background-color: var(--bg-subpainel);
    }

    .renovacao-texto {
        font-size: 0.95rem;
        color: var(--texto-suave);
        line-height: 1.45;
        margin-bottom: 12px;
    }

    .renovacao-texto strong { color: var(--texto-principal); }

    .btn-solicitar-renovacao {
        width: 100%;
        border: none;
        border-radius: 10px;
        padding: 10px 14px;
        background-color: var(--bg-acao-primaria);
        color: var(--texto-acao-primaria);
        font-size: 0.92rem;
        font-weight: 700;
        cursor: pointer;
        font-family: inherit;
    }

    .btn-solicitar-renovacao:hover { background-color: var(--bg-acao-primaria-hover); }

    .btn-solicitar-renovacao:disabled {
        background-color: var(--bg-controle);
        color: var(--texto-secundario);
        cursor: not-allowed;
    }

    .renovacao-feedback {
        margin-top: 10px;
        font-size: 0.84rem;
        font-weight: 600;
    }

    .renovacao-feedback.ok { color: var(--texto-sucesso); }
    .renovacao-feedback.erro { color: var(--texto-erro); }

    .modal-renovacao-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background-color: var(--overlay-modal);
        z-index: 240;
        align-items: center;
        justify-content: center;
        padding: 18px;
    }

    .modal-renovacao-overlay.open { display: flex; }

    .modal-renovacao {
        width: 100%;
        max-width: 540px;
        background-color: var(--bg-modal);
        border: 1px solid var(--borda-padrao);
        border-radius: 16px;
        padding: 22px;
    }

    .modal-renovacao h3 {
        font-size: 1.2rem;
        font-weight: 800;
        color: var(--texto-principal);
        margin-bottom: 8px;
    }

    .modal-renovacao p {
        color: var(--texto-suave);
        font-size: 0.88rem;
        margin-bottom: 14px;
    }

    .renovacao-opcoes {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
        margin-bottom: 14px;
    }

    .renovacao-opcoes label {
        display: flex;
        align-items: center;
        gap: 8px;
        padding: 10px 12px;
        border: 1px solid var(--borda-forte);
        border-radius: 10px;
        cursor: pointer;
        background-color: var(--bg-campo-interno);
        color: var(--texto-forte);
        font-size: 0.84rem;
        font-weight: 600;
    }

    .renovacao-opcoes input[type="radio"] { accent-color: var(--texto-principal); }

    .renovacao-campos-extra {
        display: none;
        margin-top: 10px;
    }

    .renovacao-campos-extra.open { display: block; }

    .renovacao-campos-extra label {
        display: block;
        font-size: 0.82rem;
        color: var(--texto-medio);
        margin-bottom: 6px;
        font-weight: 600;
    }

    .renovacao-campos-extra input,
    .renovacao-campos-extra textarea {
        width: 100%;
        border-radius: 10px;
        border: 1.5px solid var(--borda-forte);
        background-color: var(--bg-campo-profundo);
        color: var(--texto-principal);
        padding: 10px 12px;
        font-size: 0.86rem;
        font-family: inherit;
        outline: none;
        margin-bottom: 10px;
    }

    .renovacao-campos-extra textarea {
        min-height: 90px;
        resize: none;
        margin-bottom: 4px;
    }

    .renovacao-contador {
        display: block;
        text-align: right;
        font-size: 0.74rem;
        color: var(--texto-auxiliar);
        font-variant-numeric: tabular-nums;
        margin-bottom: 8px;
    }

    .renovacao-erro {
        min-height: 18px;
        font-size: 0.8rem;
        color: var(--cor-erro-claro);
        margin-bottom: 8px;
    }

    .renovacao-actions {
        display: flex;
        justify-content: flex-end;
        gap: 10px;
    }

    .btn-renovacao-cancelar,
    .btn-renovacao-enviar {
        border-radius: 10px;
        padding: 10px 14px;
        font-size: 0.84rem;
        font-weight: 700;
        font-family: inherit;
        cursor: pointer;
    }

    .btn-renovacao-cancelar {
        background: none;
        color: var(--texto-suave);
        border: 1px solid var(--borda-controle);
    }

    .btn-renovacao-enviar {
        border: none;
        background-color: var(--bg-acao-primaria);
        color: var(--texto-acao-primaria);
    }

    .status-step {
        flex: 1;
        padding: 10px 4px;
        text-align: center;
        font-size: 0.82rem;
        color: var(--texto-secundario);
        border-radius: 50px;
        cursor: default;
        white-space: nowrap;
        transition: background-color 0.2s, color 0.2s;
    }

    .status-step.active {
        background-color: var(--bg-acao-primaria);
        color: var(--texto-acao-primaria);
        font-weight: 700;
    }

    /* ── Chat de acompanhamento ───────────── */
    .chat-bloco {
        margin-bottom: 40px;
        background-color: var(--bg-superficie);
        border: 1px solid var(--borda-card);
        border-radius: 16px;
        overflow: hidden;
    }

    .chat-header {
        padding: 14px 18px;
        border-bottom: 1px solid var(--borda-card);
        display: flex;
        align-items: center;
        justify-content: space-between;
    }

    .chat-title {
        font-size: 0.95rem;
        font-weight: 700;
        color: var(--texto-principal);
    }

    .chat-status {
        font-size: 0.78rem;
        color: var(--texto-suave);
    }

    .chat-status.atrasado {
        color: var(--texto-erro);
        font-weight: 700;
    }

    .chat-mensagens {
        max-height: 260px;
        overflow-y: auto;
        padding: 14px 18px;
        display: flex;
        flex-direction: column;
        gap: 10px;
        border-bottom: 1px solid var(--borda-card);
    }

    .chat-vazio {
        color: var(--texto-secundario);
        text-align: center;
        padding: 10px 0;
        font-size: 0.84rem;
    }

    .chat-baloon {
        max-width: 85%;
        border-radius: 12px;
        padding: 10px 12px;
        font-size: 0.84rem;
        line-height: 1.45;
        white-space: pre-wrap;
        word-break: break-word;
    }

    .chat-baloon.aluno {
        align-self: flex-end;
        background-color: var(--chat-aluno-bg);
        border: 1px solid var(--chat-aluno-borda);
        color: var(--chat-aluno-texto);
    }

    .chat-baloon.laboratorista {
        align-self: flex-start;
        background-color: var(--chat-lab-bg);
        border: 1px solid var(--chat-lab-borda);
        color: var(--chat-lab-texto);
    }

    .chat-baloon.sistema {
        align-self: center;
        background-color: var(--chat-sistema-bg);
        border: 1px solid var(--chat-sistema-borda);
        color: var(--chat-sistema-texto);
    }

    .chat-acoes {
        padding: 12px 18px 0;
        display: flex;
        gap: 10px;
    }

    .btn-renovar-chat {
        border: none;
        border-radius: 10px;
        padding: 10px 12px;
        background-color: var(--bg-acao-primaria);
        color: var(--texto-acao-primaria);
        font-size: 0.82rem;
        font-weight: 700;
        cursor: pointer;
        font-family: inherit;
    }

    .chat-form {
        padding: 12px 18px 16px;
    }

    .chat-textarea {
        width: 100%;
        min-height: 90px;
        border-radius: 10px;
        border: 1.5px solid var(--borda-forte);
        background-color: var(--bg-campo-profundo);
        color: var(--texto-principal);
        font-size: 0.88rem;
        padding: 10px 12px;
        resize: none;
        outline: none;
        font-family: inherit;
    }

    .chat-erro {
        margin-top: 8px;
        color: var(--cor-erro-claro);
        font-size: 0.8rem;
        min-height: 16px;
    }

    .chat-form-actions {
        display: flex;
        justify-content: flex-end;
        margin-top: 10px;
    }

    .btn-chat-enviar {
        border: none;
        border-radius: 10px;
        padding: 10px 14px;
        background-color: var(--cor-erro-forte);
        color: #ffffff;
        font-size: 0.84rem;
        font-weight: 700;
        cursor: pointer;
        font-family: inherit;
    }

    /* ── Itens do pedido ──────────────────── */
    .itens-list {
        display: flex;
        flex-direction: column;
        gap: 10px;
        margin-bottom: 32px;
    }

    .item-card {
        background-color: var(--bg-superficie);
        border: 1px solid var(--borda-card);
        border-radius: 14px;
        padding: 12px 16px;
        display: flex;
        align-items: center;
        gap: 14px;
    }

    .item-img {
        width: 58px;
        height: 58px;
        border-radius: 10px;
        background-color: var(--bg-controle);
        object-fit: cover;
        flex-shrink: 0;
    }

    .item-img-placeholder {
        width: 58px;
        height: 58px;
        border-radius: 10px;
        background-color: var(--bg-controle);
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        color: var(--texto-auxiliar);
    }

    .item-info {
        flex: 1;
        min-width: 0;
    }

    .item-categoria {
        font-size: 0.76rem;
        color: var(--texto-secundario);
        margin-bottom: 2px;
    }

    .item-nome {
        font-size: 0.96rem;
        font-weight: 700;
        color: var(--texto-principal);
        margin-bottom: 0;
    }

    .item-descricao {
        font-size: 0.82rem;
        color: var(--texto-suave);
    }

    .item-quantidade {
        font-size: 0.94rem;
        font-weight: 700;
        color: var(--texto-principal);
        white-space: nowrap;
        flex-shrink: 0;
    }

    /* ── Histórico de atualizações (linha do tempo) ── */
    .historico-list {
        position: relative;
        display: flex;
        flex-direction: column;
        gap: 14px;
        padding-left: 26px;
    }

    .historico-list::before {
        content: '';
        position: absolute;
        left: 7px;
        top: 18px;
        bottom: 18px;
        width: 2px;
        background-color: var(--borda-controle);
        border-radius: 2px;
    }

    .historico-card {
        position: relative;
        background-color: var(--bg-superficie);
        border: 1px solid var(--borda-card);
        border-radius: 14px;
        padding: 18px 22px;
        display: flex;
        flex-direction: column;
        gap: 10px;
    }

    .historico-card::before {
        content: '';
        position: absolute;
        left: -24px;
        top: 22px;
        width: 12px;
        height: 12px;
        border-radius: 50%;
        background-color: var(--bg-controle);
        border: 2px solid var(--borda-forte);
    }

    .historico-card:last-child::before {
        background-color: var(--cor-primaria);
        border-color: var(--cor-primaria);
    }

    .historico-topo {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
    }

    .historico-data {
        font-size: 0.9rem;
        font-weight: 700;
        color: var(--texto-principal);
    }

    .historico-descricao {
        font-size: 0.92rem;
        line-height: 1.55;
        color: var(--texto-medio);
        overflow-wrap: anywhere;
    }

    .historico-autor {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 0.8rem;
        color: var(--texto-secundario);
        padding-top: 8px;
        border-top: 1px solid var(--borda-sutil);
    }

    .historico-autor svg {
        width: 14px;
        height: 14px;
        flex-shrink: 0;
        color: var(--texto-suave);
    }

    .historico-autor strong {
        color: var(--texto-principal);
        font-weight: 600;
    }

    .status-badge {
        padding: 7px 14px;
        border-radius: 8px;
        font-size: 0.8rem;
        font-weight: 700;
        white-space: nowrap;
        text-align: center;
    }

    .status-badge.em-andamento         { background-color: var(--status-andamento-bg); color: var(--status-andamento-texto); }
    .status-badge.pronto-para-retirada,
    .status-badge.renovacao-solicitada { background-color: var(--status-pronto-bg); color: var(--status-pronto-texto); }
    .status-badge.em-separacao         { background-color: var(--status-separacao-bg); color: var(--status-separacao-texto); }
    .status-badge.enviado              { background-color: var(--status-enviado-bg); color: var(--status-enviado-texto); }
    .status-badge.finalizado           { background-color: var(--status-finalizado-bg); color: var(--status-finalizado-texto); }
    .status-badge.cancelado,
    .status-badge.negado,
    .status-badge.em-atraso            { background-color: var(--status-cancelado-bg); color: var(--status-cancelado-texto); }

    @media (max-width: 720px) {
        .main { padding: 24px 16px 64px; }
        .page-title { font-size: 2rem; }
        .page-header { margin-bottom: 24px; }
        .section-title { font-size: 1.35rem; }

        .estado-header {
            flex-direction: column;
            align-items: flex-start;
            gap: 10px;
        }

        .status-bar {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 6px;
            border-radius: 16px;
            padding: 8px;
            overflow: visible;
        }

        .status-step {
            white-space: normal;
            line-height: 1.25;
            padding: 9px 10px;
            font-size: 0.78rem;
            border-radius: 10px;
            background-color: var(--bg-campo);
        }

        .status-step:last-child:nth-child(odd) {
            grid-column: 1 / -1;
        }

        .itens-list {
            gap: 8px;
            margin-bottom: 24px;
        }

        .item-card {
            padding: 10px 12px;
            gap: 12px;
        }

        .item-img,
        .item-img-placeholder {
            width: 48px;
            height: 48px;
        }

        .item-nome {
            font-size: 0.9rem;
        }

        .item-quantidade {
            font-size: 0.85rem;
        }
    }
</style>
</head>
<body>

<!-- ══════════════════ NAVBAR ══════════════════ -->
<nav class="navbar">

    <a href="../index.php" class="nav-logo">C.I.R.C.U.I.T.O.</a>

    <form class="nav-search" action="../index.php" method="GET">
        <input
            type="text"
            name="q"
            placeholder="Pesquise por categoria, nome do item, etc."
            value="<?= htmlspecialchars($_GET['q'] ?? '') ?>"
        >
        <button type="submit" aria-label="Buscar">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor" stroke-width="2.5"
                 stroke-linecap="round" stroke-linejoin="round">
                <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
            </svg>
        </button>
    </form>

    <div class="nav-actions">

        <a href="./carrinho.php" class="nav-action-btn">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/>
                <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
            </svg>
            Carrinho
        </a>

        <!-- Usuário + dropdown -->
        <div class="nav-user" id="navUser">
            <button class="nav-user-btn" onclick="toggleDropdown()" aria-haspopup="true">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                    <circle cx="12" cy="7" r="4"/>
                </svg>
                <div class="greeting">
                    <span>Bem vindo,</span>
                    <strong><?= htmlspecialchars($usuario_nome) ?>!</strong>
                </div>
            </button>

            <div class="dropdown" role="menu">
                <?php require __DIR__ . '/../includes/menu_perfil.php'; ?>
                <?php require __DIR__ . '/../includes/menu_notificacoes.php'; ?>
                <a href="../logout.php" role="menuitem">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                        <polyline points="16 17 21 12 16 7"/>
                        <line x1="21" y1="12" x2="9" y2="12"/>
                    </svg>
                    Logout
                </a>
            </div>
        </div>

    </div>
</nav>

<script>
    function toggleDropdown() {
        document.getElementById('navUser').classList.toggle('open');
    }

    document.addEventListener('click', function (e) {
        const navUser = document.getElementById('navUser');
        if (!navUser.contains(e.target)) navUser.classList.remove('open');
    });
</script>

<!-- ══════════════════ CONTEÚDO ══════════════════ -->
<main class="main">

    <!-- Cabeçalho -->
    <?php if (!$db_ok || !$pedido): ?>
    <div style="background-color: var(--bg-superficie); border: 1px solid var(--borda-erro-sutil); border-radius: 16px; padding: 40px; text-align: center; color: var(--texto-suave);">
        <h2 style="color: var(--cor-erro); margin-bottom: 8px;">Pedido não encontrado</h2>
        <p>Não foi possível carregar os dados deste pedido. Verifique a conexão com o MySQL ou volte à página anterior.</p>
    </div>
    <?php else: ?>
    <div class="page-header">
        <h1 class="page-title">Pedido #<?= htmlspecialchars($pedido['numero'] ?? $pedido['numero_pedido'] ?? '') ?></h1>
        <a href="javascript:history.back()" class="btn-back" aria-label="Voltar">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="15 18 9 12 15 6"/>
            </svg>
        </a>
    </div>

    <!-- Estado atual -->
    <div class="estado-header">
        <div style="display:flex;align-items:center;flex-wrap:wrap;gap:10px;">
            <h2 class="section-title" style="margin-bottom:0;">Estado atual do pedido</h2>
            <?php if ($pedido_em_atraso): ?>
                <span class="status-badge em-andamento">Devolução pendente</span>
                <span class="status-badge em-atraso">Em atraso</span>
            <?php else:
                $infoTopo = pedidoStatusInfo((string) ($pedido['status_pedido'] ?? 'enviado'), 'estudante');
            ?>
                <span class="status-badge <?= htmlspecialchars($infoTopo['class']) ?>"><?= htmlspecialchars($infoTopo['label']) ?></span>
            <?php endif; ?>
        </div>
        <?php if (!empty($pedido['retirada_prevista']) && !empty($pedido['devolucao_prevista'])): ?>
            <div class="periodo-pedido">
                <span>Retirada prevista: <strong><?= htmlspecialchars($pedido['retirada_prevista']) ?></strong></span>
                <span>Devolução prevista: <strong><?= htmlspecialchars($pedido['devolucao_prevista']) ?></strong></span>
            </div>
        <?php else: ?>
            <span class="data-entrega">Data de entrega: <?= htmlspecialchars($pedido['data_entrega'] ?? 'N/A') ?></span>
        <?php endif; ?>
    </div>

    <div class="status-bar">
        <?php foreach ($etapas as $etapa): ?>
            <div class="status-step <?= $etapa_ativa_barra === $etapa['key'] ? 'active' : '' ?>">
                <?= htmlspecialchars($etapa['label']) ?>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if (in_array($pedido['status_pedido'] ?? '', ['em-andamento', 'em-atraso', 'renovacao-solicitada'], true)): ?>
    <div class="renovacao-box">
        <p class="renovacao-texto">
            Precisa de um prazo maior? <strong>Solicite renovação e espere a confirmação do responsável.</strong>
            Você será notificado em caso de sucesso ou negação do pedido.
        </p>
        <button
            type="button"
            class="btn-solicitar-renovacao"
            onclick="abrirModalRenovacao()"
            <?= $renovacao_pendente ? 'disabled' : '' ?>
        >
            <?= $renovacao_pendente ? 'Renovação já solicitada' : 'Solicitar renovação' ?>
        </button>

        <?php if ($renovacao_ok === 'ok'): ?>
            <p class="renovacao-feedback ok">Solicitação enviada com sucesso ao laboratorista.</p>
        <?php elseif (str_starts_with($renovacao_erro, 'renovacao')): ?>
            <p class="renovacao-feedback erro">Não foi possível enviar sua solicitação de renovação. Escolha uma data posterior ao prazo atual e tente novamente.</p>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Itens do pedido -->
    <h2 class="section-title">Itens do pedido</h2>

    <?php if (isset($pedido['itens']) && !empty($pedido['itens'])): ?>
    <div class="itens-list">
    <?php foreach ($pedido['itens'] as $item): ?>
    <?php $itemPedImg = resolverUrlImagem($item['imagem'] ?? ''); ?>
    <div class="item-card">
        <?php if ($itemPedImg !== ''): ?>
            <img src="<?= htmlspecialchars($itemPedImg) ?>" alt="<?= htmlspecialchars($item['nome']) ?>" class="item-img" onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
            <div class="item-img-placeholder" style="display:none;">
                <svg xmlns="http://www.w3.org/2000/svg" width="26" height="26" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/>
                    <polyline points="21 15 16 10 5 21"/>
                </svg>
            </div>
        <?php else: ?>
            <div class="item-img-placeholder">
                <svg xmlns="http://www.w3.org/2000/svg" width="26" height="26" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/>
                    <polyline points="21 15 16 10 5 21"/>
                </svg>
            </div>
        <?php endif; ?>

        <div class="item-info">
            <p class="item-categoria"><?= htmlspecialchars($item['categoria']) ?></p>
            <p class="item-nome"><?= htmlspecialchars($item['nome']) ?></p>    
        </div>

        <span class="item-quantidade">Quantidade: <?= (int)$item['quantidade'] ?></span>
    </div>
    <?php endforeach; ?>
    </div>
    <?php else: ?>
    <p style="color: var(--texto-secundario); text-align: center; padding: 20px;">Nenhum item neste pedido.</p>
    <?php endif; ?>

    <!-- Histórico de atualizações -->
    <h2 class="section-title">Histórico de atualizações</h2>

    <?php if (isset($pedido['historico']) && !empty($pedido['historico'])): ?>
    <div class="historico-list">
        <?php foreach ($pedido['historico'] as $entrada): ?>
        <article class="historico-card">
            <div class="historico-topo">
                <span class="historico-data"><?= htmlspecialchars($entrada['data']) ?></span>
                <span class="status-badge <?= htmlspecialchars($entrada['status_class'] ?? $entrada['status']) ?>">
                    <?= htmlspecialchars($entrada['status_label']) ?>
                </span>
            </div>
            <?php if (!empty($entrada['descricao'])): ?>
            <p class="historico-descricao"><?= htmlspecialchars($entrada['descricao']) ?></p>
            <?php endif; ?>
            <?php if (!empty($entrada['ator_nome'])): ?>
            <div class="historico-autor">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                    <circle cx="12" cy="7" r="4"/>
                </svg>
                <span><?= htmlspecialchars($entrada['ator_rotulo'] ?? 'Responsável') ?>: <strong><?= htmlspecialchars($entrada['ator_nome']) ?></strong></span>
            </div>
            <?php endif; ?>
        </article>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <p style="color: var(--texto-secundario); text-align: center; padding: 20px;">Nenhuma atualização registrada ainda.</p>
    <?php endif; ?>
    <?php endif; ?>

</main>

<?php if ($db_ok && $pedido && in_array($pedido['status_pedido'] ?? '', ['em-andamento', 'em-atraso', 'renovacao-solicitada'], true)): ?>
<div class="modal-renovacao-overlay" id="modalRenovacao" role="dialog" aria-modal="true" aria-label="Solicitar renovação">
    <div class="modal-renovacao">
        <h3>Solicitar renovação</h3>
        <p>Escolha o tempo que você quer estender este pedido.</p>

        <form method="POST" action="./pedido.php?id=<?= (int) ($pedido['id_pedido'] ?? 0) ?>" id="formRenovacao">
            <?= csrfCampoInput() ?>
            <input type="hidden" name="action" value="solicitar-renovacao">
            <input type="hidden" name="id_pedido" value="<?= (int) ($pedido['id_pedido'] ?? 0) ?>">

            <div class="renovacao-opcoes">
                <label><input type="radio" name="extensao_opcao" value="1-3" checked> 1-3 dias</label>
                <label><input type="radio" name="extensao_opcao" value="3-5"> 3-5 dias</label>
                <label><input type="radio" name="extensao_opcao" value="3-7"> 3-7 dias</label>
                <label><input type="radio" name="extensao_opcao" value="7+"> 7+ dias</label>
            </div>

            <div class="renovacao-campos-extra" id="campos7Mais">
                <label for="extensaoData">Data sugerida (obrigatória em 7+)</label>
                <input type="date" id="extensaoData" name="extensao_data">

                <label for="extensaoJustificativa">Justificativa (obrigatória em 7+)</label>
                <textarea id="extensaoJustificativa" name="extensao_justificativa" maxlength="300" placeholder="Explique por que você precisa dessa extensão."></textarea>
                <span class="renovacao-contador" id="extensaoContador">0/300</span>
            </div>

            <p class="renovacao-erro" id="erroRenovacao"></p>

            <div class="renovacao-actions">
                <button type="button" class="btn-renovacao-cancelar" onclick="fecharModalRenovacao()">Cancelar</button>
                <button type="submit" class="btn-renovacao-enviar">Enviar proposta</button>
            </div>
        </form>
    </div>
</div>

<script>
function abrirModalRenovacao() {
    const modal = document.getElementById('modalRenovacao');
    if (modal) modal.classList.add('open');
}

function fecharModalRenovacao() {
    const modal = document.getElementById('modalRenovacao');
    if (modal) modal.classList.remove('open');
}

function atualizarCampos7Mais() {
    const selecionado = document.querySelector('input[name="extensao_opcao"]:checked');
    const isSeteMais = selecionado && selecionado.value === '7+';
    const campos = document.getElementById('campos7Mais');
    const data = document.getElementById('extensaoData');
    const texto = document.getElementById('extensaoJustificativa');

    if (!campos || !data || !texto) return;

    const hoje = new Date();
    const hojeIso = new Date(hoje.getTime() - hoje.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
    const devolucaoIso = <?= json_encode((string) ($pedido['devolucao_prevista_iso'] ?? '')) ?>;
    const baseIso = devolucaoIso && devolucaoIso > hojeIso ? devolucaoIso : hojeIso;
    const minDate = new Date(baseIso + 'T00:00:00Z');
    minDate.setUTCDate(minDate.getUTCDate() + 1);
    data.min = minDate.toISOString().slice(0, 10);

    campos.classList.toggle('open', isSeteMais);
    data.required = !!isSeteMais;
    texto.required = !!isSeteMais;

    if (!isSeteMais) {
        data.value = '';
        texto.value = '';
        const cont = document.getElementById('extensaoContador');
        if (cont) cont.textContent = '0/300';
    }
}

document.getElementById('extensaoJustificativa')?.addEventListener('input', function () {
    const cont = document.getElementById('extensaoContador');
    if (cont) cont.textContent = this.value.length + '/300';
});

document.querySelectorAll('input[name="extensao_opcao"]').forEach(function (el) {
    el.addEventListener('change', atualizarCampos7Mais);
});

document.getElementById('formRenovacao')?.addEventListener('submit', function (e) {
    const selecionado = document.querySelector('input[name="extensao_opcao"]:checked');
    const isSeteMais = selecionado && selecionado.value === '7+';
    const data = document.getElementById('extensaoData')?.value?.trim() || '';
    const texto = document.getElementById('extensaoJustificativa')?.value?.trim() || '';
    const erro = document.getElementById('erroRenovacao');

    if (erro) erro.textContent = '';

    if (isSeteMais && data === '') {
        e.preventDefault();
        if (erro) erro.textContent = 'Para 7+ dias, escolha uma data.';
        return;
    }

    if (isSeteMais && texto === '') {
        e.preventDefault();
        if (erro) erro.textContent = 'Para 7+ dias, escreva a justificativa.';
        return;
    }

    if (isSeteMais && data !== '') {
        const minPermitido = document.getElementById('extensaoData')?.min || '';
        if (minPermitido && data < minPermitido) {
            e.preventDefault();
            if (erro) erro.textContent = 'Escolha uma data posterior ao prazo de devolução atual.';
        }
    }
});

document.getElementById('modalRenovacao')?.addEventListener('click', function (e) {
    if (e.target === this) fecharModalRenovacao();
});

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') fecharModalRenovacao();
});

atualizarCampos7Mais();
</script>
<?php endif; ?>

</body>
</html>
