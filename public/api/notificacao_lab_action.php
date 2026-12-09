<?php
require_once '../includes/auth_check.php';
checkAccess(['laboratorista', 'admin']);
exigirMetodoPost();
exigirCsrfGeral();

require_once '../../src/config/database.php';
require_once '../../src/services/notificacoes.php';

header('Content-Type: application/json');

$id_usuario = $_SESSION['auth_user']['id'] ?? null;
$acao       = $_POST['acao'] ?? '';
$id         = (int) ($_POST['id'] ?? 0);

if (!$id_usuario) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'erro' => 'Não autenticado']);
    exit;
}

if ($acao === 'marcar_todas_lidas') {
    $grupo = $_POST['grupo'] ?? 'avisos';
    if (!in_array($grupo, ['avisos', 'novos_pedidos'], true)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'erro' => 'Grupo inválido']);
        exit;
    }
    try {
        $pdo = db();
        $ids = notificacoesIdsValidos($_POST['ids'] ?? '');
        $marcadas = $ids === [] && (isset($_POST['ids']) || $grupo === 'novos_pedidos')
            ? 0 : marcarNotificacoesLidas($pdo, (int) $id_usuario, $grupo, $ids);
        echo json_encode([
            'ok' => true,
            'marcadas' => $marcadas,
            'resumo' => resumoNotificacoesNaoLidas($pdo, (int) $id_usuario, (string) $_SESSION['auth_user']['perfil']),
        ]);
    } catch (Throwable) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'erro' => 'Erro interno']);
    }
    exit;
}

if (!$id) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'erro' => 'Dados inválidos']);
    exit;
}

try {
    $pdo = db();

    $stmtNot = $pdo->prepare('
        SELECT id_not FROM Notificacao
        WHERE id_not = ? AND id_user = ? AND tipo IN (\'aviso_adm\', \'aviso\', ?)
    ');
    $stmtNot->execute([$id, $id_usuario, NOTIFICACAO_NOVO_PEDIDO_LAB]);

    if (!$stmtNot->fetch()) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'erro' => 'Notificação não encontrada']);
        exit;
    }

    if ($acao === 'marcar_lida') {
        $pdo->prepare('UPDATE Notificacao SET lida = 1 WHERE id_not = ? AND id_user = ?')
            ->execute([$id, $id_usuario]);
        echo json_encode(['ok' => true, 'resumo' => resumoNotificacoesNaoLidas($pdo, (int) $id_usuario, (string) $_SESSION['auth_user']['perfil'])]);

    } elseif ($acao === 'excluir') {
        $pdo->prepare('DELETE FROM Notificacao WHERE id_not = ? AND id_user = ?')
            ->execute([$id, $id_usuario]);
        echo json_encode(['ok' => true, 'resumo' => resumoNotificacoesNaoLidas($pdo, (int) $id_usuario, (string) $_SESSION['auth_user']['perfil'])]);

    } else {
        http_response_code(400);
        echo json_encode(['ok' => false, 'erro' => 'Ação desconhecida']);
    }

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => 'Erro interno']);
}
