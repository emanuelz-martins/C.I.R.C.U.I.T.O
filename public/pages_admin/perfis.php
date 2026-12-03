<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
checkAccess(['admin']);
require_once __DIR__ . '/../../src/services/usuarios.php';

$_SESSION['csrf_perfis'] ??= bin2hex(random_bytes(32));
$perfis = ['estudante' => 'Aluno', 'laboratorista' => 'Laboratorista', 'admin' => 'Administrador'];
$busca = trim((string) ($_GET['q'] ?? ''));
$filtro = (string) ($_GET['perfil'] ?? '');
if (!isset($perfis[$filtro])) {
    $filtro = '';
}
$atorId = (int) $_SESSION['auth_user']['id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $params = [];
    if ($busca !== '') {
        $params['q'] = $busca;
    }
    if ($filtro !== '') {
        $params['perfis'] = [$filtro];
    }
    $query = http_build_query($params);
    header('Location: gerenciar_usuarios.php' . ($query !== '' ? '?' . $query : ''));
    exit;
}

$pdo = db();
$respostaJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
$erro = '';

if (!hash_equals($_SESSION['csrf_perfis'], (string) ($_POST['csrf_token'] ?? ''))) {
    http_response_code(403);
    $erro = 'Sua solicitação expirou. Recarregue a página e tente novamente.';
} else {
    try {
        alterarPerfilUsuario(
            $pdo,
            $atorId,
            (int) ($_POST['id_user'] ?? 0),
            (string) ($_POST['tipo_perfil'] ?? ''),
            (string) ($_SERVER['REMOTE_ADDR'] ?? '')
        );
        if ($respostaJson) {
            $stmt = $pdo->prepare('SELECT id_user, nome, login, matricula, email, forma_login, tipo_perfil, bloqueado FROM Usuario WHERE id_user = :id');
            $stmt->execute(['id' => (int) ($_POST['id_user'] ?? 0)]);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'usuario' => $stmt->fetch(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            exit;
        }
        $params = [];
        if ($busca !== '') {
            $params['q'] = $busca;
        }
        if ($filtro !== '') {
            $params['perfis'] = [$filtro];
        }
        $query = http_build_query($params);
        header('Location: gerenciar_usuarios.php' . ($query !== '' ? '?' . $query : ''), true, 303);
        exit;
    } catch (InvalidArgumentException $e) {
        http_response_code(422);
        $erro = $e->getMessage();
    } catch (Throwable $e) {
        http_response_code(500);
        error_log('Falha ao alterar perfil: ' . $e->getMessage());
        $erro = 'Não foi possível salvar o perfil. Tente novamente.';
    }
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => false, 'error' => $erro], JSON_UNESCAPED_UNICODE);
