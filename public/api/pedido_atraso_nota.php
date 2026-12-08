<?php
require_once '../includes/auth_check.php';
checkAccess(['laboratorista', 'admin', 'estudante']);

require_once '../../src/config/database.php';
require_once '../../src/services/atraso_email.php';

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    exigirCsrfGeral();
}

$authUser = $_SESSION['auth_user'] ?? [];
$idUsuario = (int) ($authUser['id'] ?? $authUser['id_user'] ?? 0);
$perfil = (string) ($authUser['perfil'] ?? $authUser['tipo_perfil'] ?? '');

if ($idUsuario <= 0) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'erro' => 'Não autenticado']);
    exit;
}

$acao = trim((string) ($_POST['acao'] ?? $_GET['acao'] ?? ''));
$idPedido = (int) ($_POST['id_pedido'] ?? $_GET['id_pedido'] ?? 0);
$isLab = in_array($perfil, ['laboratorista', 'admin'], true);

try {
    $pdo = db();

    if ($acao === 'sincronizar_atrasos') {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'erro' => 'Método não permitido']);
            exit;
        }
        if (!$isLab) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'erro' => 'Sem permissão']);
            exit;
        }

        $resSync = atrasoSincronizarPendentes($pdo, 5, null, $idUsuario);
        echo json_encode([
            'ok' => true,
            'processados' => (int) ($resSync['processados'] ?? 0),
            'enviados' => (int) ($resSync['enviados'] ?? 0),
        ]);
        exit;
    }

    if ($acao === 'buscar' || $acao === 'reenviar_email') {
        if (!$isLab) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'erro' => 'Sem permissão']);
            exit;
        }
        if ($acao === 'reenviar_email' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'erro' => 'Método não permitido']);
            exit;
        }
        if ($idPedido <= 0) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'erro' => 'Parâmetros inválidos']);
            exit;
        }

        $resultado = atrasoProcessarPedido(
            $pdo,
            $idPedido,
            $idUsuario,
            $acao === 'reenviar_email'
        );

        if (empty($resultado['ok'])) {
            http_response_code((int) ($resultado['status_http'] ?? 400));
            echo json_encode([
                'ok' => false,
                'erro' => (string) ($resultado['erro'] ?? 'Não foi possível carregar o aviso de atraso.'),
            ]);
            exit;
        }

        echo json_encode($resultado, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    if ($acao === 'enviar_lab') {
        if (!$isLab) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'erro' => 'Sem permissão']);
            exit;
        }
        http_response_code(400);
        echo json_encode(['ok' => false, 'erro' => 'Canal de resposta desativado. O comunicado de atraso é enviado automaticamente por e-mail.']);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'erro' => 'Ação desconhecida']);
} catch (Throwable) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => 'Erro interno']);
}
