<?php
declare(strict_types=1);

require_once __DIR__ . '/../../src/config/database.php';
require_once __DIR__ . '/../../src/services/sessao.php';
require_once __DIR__ . '/../../src/services/visualizacao_admin.php';
require_once __DIR__ . '/../../src/services/url_imagem.php';
require_once __DIR__ . '/../../src/services/retencao_historicos.php';

iniciarSessaoSegura();

function csrfTokenGeral(): string
{
    return $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
}

function csrfCampoInput(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfTokenGeral(), ENT_QUOTES, 'UTF-8') . '">';
}

function exigirMetodoPost(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        negarAcesso(405, 'Método não permitido.');
    }
}

function exigirCsrfGeral(?array $jsonBody = null): void
{
    $esperado = $_SESSION['csrf_token'] ?? '';
    $recebido = '';
    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        $recebido = $_POST['csrf_token'];
    } elseif ($jsonBody !== null && isset($jsonBody['csrf_token']) && is_string($jsonBody['csrf_token'])) {
        $recebido = $jsonBody['csrf_token'];
    } elseif (isset($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $recebido = $_SERVER['HTTP_X_CSRF_TOKEN'];
    }

    if (!is_string($esperado) || $esperado === '' || $recebido === '' || !hash_equals($esperado, $recebido)) {
        negarAcesso(403, 'Sessão expirada ou requisição inválida. Atualize a página e tente novamente.');
    }
}

function negarAcesso(int $status, string $mensagem): never
{
    http_response_code($status);
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $json = str_contains($script, '/api/')
        || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $mensagem, 'mensagem' => $mensagem], JSON_UNESCAPED_UNICODE);
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo $mensagem;
    }
    exit;
}

/** O banco é a fonte do perfil, inclusive para sessões abertas antes de uma alteração. */
function checkAccess(string|array $allowed_roles): void
{
    if (empty($_SESSION['auth_user']) || !is_array($_SESSION['auth_user'])) {
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        if (str_contains($script, '/api/')
            || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            negarAcesso(401, 'Faça login para prosseguir.');
        }
        loadEnv(dirname(__DIR__, 2) . '/.env');
        $publicPath = rtrim((string) parse_url((string) env('APP_URL', '/'), PHP_URL_PATH), '/');
        header('Location: ' . $publicPath . '/login.php');
        exit;
    }

    try {
        $pdo = db();
        $stmt = $pdo->prepare('SELECT nome, login, tipo_perfil, bloqueado, forma_login, google_sub,
            email, email_verificado_em, nome_confirmado_em, cadastro_sigaa FROM Usuario WHERE id_user = :id AND removido_em IS NULL');
        $stmt->execute(['id' => (int) ($_SESSION['auth_user']['id'] ?? 0)]);
        $usuario = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        negarAcesso(503, 'Não foi possível verificar suas permissões. Tente novamente.');
    }

    if (!$usuario || (int) $usuario['bloqueado'] !== 0
        || !in_array($usuario['tipo_perfil'], ['estudante', 'laboratorista', 'admin'], true)) {
        unset($_SESSION['auth_user'], $_SESSION['csrf_perfis']);
        negarAcesso(403, 'Acesso indisponível. Entre em contato com o administrador.');
    }

    $_SESSION['auth_user']['nome'] = (string) $usuario['nome'];
    $_SESSION['auth_user']['login'] = (string) $usuario['login'];
    $_SESSION['auth_user']['perfil'] = (string) $usuario['tipo_perfil'];

    if ($usuario['tipo_perfil'] !== 'admin') unset($_SESSION['admin_visualizacao']);
    if ($usuario['tipo_perfil'] === 'admin') {
        $script = rawurldecode(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '')));
        if (adminAcaoRestrita($script, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_POST, $_GET, isset($_SESSION['admin_visualizacao']))) {
            header('X-Circuito-Permissao: visualizacao-admin');
            negarAcesso(403, AVISO_PERMISSAO_ADMIN);
        }
    }

    if (!in_array($usuario['tipo_perfil'], (array) $allowed_roles, true)) {
        negarAcesso(403, 'Acesso negado. Você não tem permissão para acessar esta página.');
    }

    if ((int) ($_SESSION['ultima_verificacao_historicos'] ?? 0) < time() - 600) {
        $_SESSION['ultima_verificacao_historicos'] = time();
        try {
            limparHistoricosVencidos($pdo);
        } catch (Throwable $erro) {
            error_log('Limpeza dos históricos: ' . $erro::class . ' (' . $erro->getCode() . ')');
        }
    }

    // A regra vale também para requisições POST diretas: fechar o aviso não libera pedidos.
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (contaCadastroPendente($usuario, $_SESSION['auth_user']['origem'] ?? null)
        && !in_array(basename($script), ['conta_email.php', 'email_conta.php', 'logout.php'], true)) {
        $base = rtrim((string) parse_url((string) env('APP_URL', '/'), PHP_URL_PATH), '/');
        if (str_contains($script, '/api/') || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
            || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'Complete seu nome e confirme seu e-mail antes de continuar.',
                'mensagem' => 'Complete seu nome e confirme seu e-mail antes de continuar.', 'cadastro_pendente' => true,
                'destino' => $base . '/conta_email.php'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        header('Location: ' . $base . '/conta_email.php');
        exit;
    }

    if (!empty($_SESSION['escolher_perfil_pendente']) && $usuario['tipo_perfil'] !== 'admin'
        && !in_array(basename($script), ['escolher_perfil.php', 'conta_email.php', 'email_conta.php', 'logout.php'], true)) {
        $base = rtrim((string) parse_url((string) env('APP_URL', '/'), PHP_URL_PATH), '/');
        if (str_contains($script, '/api/') || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
            || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            negarAcesso(403, 'Escolha seu perfil de acesso (Aluno ou Laboratorista) antes de continuar.');
        }
        header('Location: ' . $base . '/escolher_perfil.php');
        exit;
    }
}
