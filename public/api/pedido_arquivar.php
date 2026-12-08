<?php
/* ══════════════════════════════════════════════════════════
   ENDPOINT: Arquivar / desarquivar pedido
   POST { id: int, acao: "arquivar"|"desarquivar" }
   Resposta JSON { ok: bool, erro?: string }
══════════════════════════════════════════════════════════ */

require_once '../includes/auth_check.php';
checkAccess(['estudante', 'admin']);
exigirMetodoPost();
exigirCsrfGeral();

require_once '../../src/config/database.php';
require_once '../../src/services/schema_compat.php';

header('Content-Type: application/json');

$id_usuario = (int) ($_SESSION['auth_user']['id'] ?? 0);
if ($id_usuario <= 0) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'erro' => 'Não autenticado']);
    exit;
}

$id   = (int) ($_POST['id']   ?? 0);
$acao = trim($_POST['acao']   ?? '');

if ($id <= 0 || !in_array($acao, ['arquivar', 'desarquivar'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'erro' => 'Parâmetros inválidos']);
    exit;
}

try {
    $pdo = db();

    garantirColunasTabela($pdo, 'Pedido', [
        'arquivado' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ]);

    $valor = ($acao === 'arquivar') ? 1 : 0;

    if ($acao === 'arquivar') {
        $stmtCheck = $pdo->prepare('SELECT status FROM Pedido WHERE id_pedido = :id AND id_user = :uid LIMIT 1');
        $stmtCheck->execute(['id' => $id, 'uid' => $id_usuario]);
        $rowPed = $stmtCheck->fetch(PDO::FETCH_ASSOC);
        if (!$rowPed) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'erro' => 'Pedido não encontrado']);
            exit;
        }
        $stPed = mb_strtolower(trim((string) ($rowPed['status'] ?? '')));
        if (!in_array($stPed, ['finalizado', 'devolvido', 'negado', 'cancelado'], true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'erro' => 'Só é possível arquivar pedidos já finalizados, negados ou cancelados.']);
            exit;
        }
    }

    $stmt = $pdo->prepare('
        UPDATE Pedido
        SET    arquivado = :val
        WHERE  id_pedido = :id
          AND  id_user   = :uid
    ');
    $stmt->execute(['val' => $valor, 'id' => $id, 'uid' => $id_usuario]);

    if ($stmt->rowCount() === 0) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'erro' => 'Pedido não encontrado']);
        exit;
    }

    echo json_encode(['ok' => true]);

} catch (Throwable) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => 'Erro interno']);
}
