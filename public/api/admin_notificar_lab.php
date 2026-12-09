<?php
declare(strict_types=1);

require_once '../includes/auth_check.php';
checkAccess(['admin']);
exigirMetodoPost();
exigirCsrfGeral();

require_once '../../src/config/database.php';
require_once '../../src/services/schema_compat.php';
require_once '../../src/services/auditoria_admin.php';

header('Content-Type: application/json; charset=utf-8');

$idPedido = (int) ($_POST['id_pedido'] ?? 0);
$mensagem = trim((string) ($_POST['mensagem'] ?? ''));

if ($idPedido <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'erro' => 'Pedido inválido.'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($mensagem === '') {
    http_response_code(422);
    echo json_encode(['ok' => false, 'erro' => 'Escreva uma mensagem antes de enviar.'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (mb_strlen($mensagem, 'UTF-8') > 500) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'erro' => 'A mensagem pode ter no máximo 500 caracteres.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = db();

    garantirColunasTabela($pdo, 'Notificacao', [
        'tipo'         => "VARCHAR(20) NOT NULL DEFAULT 'automatica'",
        'humor'        => 'VARCHAR(10) NULL DEFAULT NULL',
        'id_pedido'    => 'INT NULL',
        'id_remetente' => 'INT NULL',
    ]);

    $pedidoCols = $pdo->query("
        SELECT COLUMN_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Pedido'
    ")->fetchAll(PDO::FETCH_COLUMN);

    $selNumero = in_array('numero_pedido', $pedidoCols, true) ? 'p.numero_pedido' : 'p.id_pedido';
    $selLabId  = in_array('id_laboratorista_responsavel', $pedidoCols, true) ? 'p.id_laboratorista_responsavel' : 'NULL';
    $selLabNom = in_array('nome_laboratorista_responsavel', $pedidoCols, true) ? 'p.nome_laboratorista_responsavel' : 'NULL';
    $selFluxo  = in_array('fluxo_livre_laboratoristas', $pedidoCols, true) ? 'p.fluxo_livre_laboratoristas' : '0';

    $stmtPed = $pdo->prepare("
        SELECT p.id_pedido,
               {$selNumero} AS numero_pedido,
               {$selLabId} AS id_laboratorista_responsavel,
               {$selLabNom} AS nome_laboratorista_responsavel,
               {$selFluxo} AS fluxo_livre_laboratoristas
        FROM Pedido p
        WHERE p.id_pedido = ?
        LIMIT 1
    ");
    $stmtPed->execute([$idPedido]);
    $pedido = $stmtPed->fetch(PDO::FETCH_ASSOC);

    if (!$pedido) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'erro' => 'Pedido não encontrado.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $fluxoLivre = (int) ($pedido['fluxo_livre_laboratoristas'] ?? 0) === 1;
    $idLabResp  = (int) ($pedido['id_laboratorista_responsavel'] ?? 0);

    $usuarioCols = $pdo->query("
        SELECT COLUMN_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Usuario'
    ")->fetchAll(PDO::FETCH_COLUMN);
    $filtroBanido = in_array('banido', $usuarioCols, true) ? ' AND COALESCE(banido, 0) = 0' : '';

    $destinatarios = [];
    $destinoLabel  = '';

    if ($fluxoLivre) {
        $stmtLabs = $pdo->query("
            SELECT id_user, nome
            FROM Usuario
            WHERE tipo_perfil = 'laboratorista'{$filtroBanido}
            ORDER BY id_user ASC
        ");
        $destinatarios = $stmtLabs->fetchAll(PDO::FETCH_ASSOC);
        if (empty($destinatarios)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'erro' => 'Nenhum laboratorista ativo encontrado para receber a notificação.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $destinoLabel = 'todos os laboratoristas';
    } elseif ($idLabResp > 0) {
        $stmtLab = $pdo->prepare("
            SELECT id_user, nome
            FROM Usuario
            WHERE id_user = ?{$filtroBanido}
            LIMIT 1
        ");
        $stmtLab->execute([$idLabResp]);
        $labRow = $stmtLab->fetch(PDO::FETCH_ASSOC);
        if (!$labRow) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'erro' => 'Laboratorista responsável não encontrado ou inativo.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $destinatarios = [$labRow];
        $destinoLabel = trim((string) ($labRow['nome'] ?? '')) ?: 'o laboratorista';
    } else {
        http_response_code(422);
        echo json_encode(['ok' => false, 'erro' => 'Este pedido ainda não possui laboratorista responsável.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $idAdmin   = (int) ($_SESSION['auth_user']['id'] ?? 0);
    $nomeAdmin = trim((string) ($_SESSION['auth_user']['nome'] ?? '')) ?: 'Administrador';
    $numFmt    = str_pad((string) ((int) ($pedido['numero_pedido'] ?: $idPedido)), 3, '0', STR_PAD_LEFT);
    $titulo    = "Contato sobre o Pedido #{$numFmt}";
    $textoFull = "Admin {$nomeAdmin} te enviou:\n{$mensagem}";

    $pdo->beginTransaction();
    $stmtIns = $pdo->prepare("
        INSERT INTO Notificacao (id_user, titulo, mensagem, tipo, humor, lida, data, id_pedido, id_remetente)
        VALUES (:id_user, :titulo, :mensagem, 'aviso_adm', NULL, 0, NOW(), :id_pedido, :id_remetente)
    ");

    foreach ($destinatarios as $dest) {
        $stmtIns->execute([
            'id_user'      => (int) $dest['id_user'],
            'titulo'       => $titulo,
            'mensagem'     => $textoFull,
            'id_pedido'    => $idPedido,
            'id_remetente' => $idAdmin > 0 ? $idAdmin : null,
        ]);
    }
    $pdo->commit();

    registrarAuditoriaAdmin(
        $pdo,
        $idAdmin,
        'laboratorista_contatado',
        'Pedido',
        [
            'id_pedido' => $idPedido,
            'fluxo_livre' => $fluxoLivre,
            'destinatarios' => count($destinatarios),
            'destino' => $destinoLabel,
        ]
    );

    echo json_encode([
        'ok'       => true,
        'enviados' => count($destinatarios),
        'destino'  => $destinoLabel,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => 'Erro interno ao enviar notificação.'], JSON_UNESCAPED_UNICODE);
}
