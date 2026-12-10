<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/usuarios.php';
require_once __DIR__ . '/email_conta.php';

function iniciarSessaoSegura(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
}

function criarSessaoUsuario(array $user, string $origem): string
{
    iniciarSessaoSegura();
    if ((int) ($_SESSION['auth_user']['id'] ?? 0) !== (int) $user['id_user']) {
        unset($_SESSION['carrinho'], $_SESSION['csrf_carrinho'], $_SESSION['csrf_limite_pedidos']);
    }
    registrarFormaLogin(db(), (int) $user['id_user'], $origem);
    session_regenerate_id(true);
    unset($_SESSION['email_autorizacao'], $_SESSION['csrf_email_conta'], $_SESSION['csrf_perfil_pessoal'], $_SESSION['aviso_cadastro_email'], $_SESSION['csrf_login'], $_SESSION['csrf_token']);
    unset($_SESSION['csrf_perfis'], $_SESSION['csrf_avisos'], $_SESSION['csrf_gerenciar_user'], $_SESSION['google_login'], $_SESSION['admin_visualizacao'], $_SESSION['csrf_visualizacao_admin'], $_SESSION['csrf_relatorios']);
    unset($_SESSION['carrinho_demonstracao'], $_SESSION['csrf_escolher_perfil'], $_SESSION['escolher_perfil_pendente']);
    $_SESSION['auth_user'] = [
        'id' => (int) $user['id_user'], 'nome' => (string) $user['nome'],
        'login' => (string) $user['login'], 'perfil' => (string) $user['tipo_perfil'],
        'email' => (string) ($user['email'] ?? ''),
        'foto_perfil' => $user['foto_perfil'] ?? null, 'origem' => $origem,
    ];
    $atual = contaUsuario(db(), (int) $user['id_user']);
    if ($atual['tipo_perfil'] !== 'admin' && in_array($origem, ['google', 'sigaa', 'visitante'], true)) {
        $_SESSION['escolher_perfil_pendente'] = true;
    }
    if (contaCadastroPendente($atual, $origem)) {
        // O SIGAA acabou de autenticar a conta; não pede a senha de novo no primeiro acesso.
        if ($origem === 'sigaa') emailAutorizar($atual);
        return 'conta_email.php';
    }
    if (!empty($_SESSION['escolher_perfil_pendente'])) {
        return 'escolher_perfil.php';
    }
    return match ($user['tipo_perfil']) {
        'admin' => 'pages_admin/index.php',
        'laboratorista' => 'pages_laboratorista/index.php',
        default => 'index.php',
    };
}
