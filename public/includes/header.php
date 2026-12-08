<?php
require_once __DIR__ . '/../../src/config/database.php';
loadEnv(dirname(__DIR__, 2) . '/.env');
$basePath = rtrim((string) parse_url((string) env('APP_URL', ''), PHP_URL_PATH), '/');
if ($basePath === '' && isset($_SERVER['SCRIPT_NAME'])) {
    $scriptPath = str_replace('\\', '/', (string) $_SERVER['SCRIPT_NAME']);
    if (preg_match('#^(.*?/public)(?:/|$)#', $scriptPath, $m)) {
        $basePath = rtrim($m[1], '/');
    }
}
$faviconUrl = $basePath . '/assets/img/sempre/circuito.svg?v=2';
$temaJsUrl = $basePath . '/assets/js/tema.js';
$temaCssUrl = $basePath . '/assets/css/tema.css?v=2';
$animCssUrl = $basePath . '/assets/css/animacoes.css?v=2';
$animJsUrl = $basePath . '/assets/js/animacoes.js?v=1';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$authUser = $_SESSION['auth_user'] ?? [];

$usuario_nome = $usuario_nome ?? (is_array($authUser) ? (string) ($authUser['nome'] ?? 'Usuário') : 'Usuário');
$usuario_tipo_conta = $usuario_tipo_conta ?? (is_array($authUser) ? (string) ($authUser['perfil'] ?? 'Conta local') : 'Conta local');
$csrfGeralMeta = function_exists('csrfTokenGeral')
    ? csrfTokenGeral()
    : ($_SESSION['csrf_token'] ??= bin2hex(random_bytes(32)));
?>

<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars($csrfGeralMeta, ENT_QUOTES, 'UTF-8') ?>">
    <script src="<?= htmlspecialchars($temaJsUrl, ENT_QUOTES, 'UTF-8') ?>"></script>
    <link rel="stylesheet" href="<?= htmlspecialchars($temaCssUrl, ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars($animCssUrl, ENT_QUOTES, 'UTF-8') ?>">
    <script src="<?= htmlspecialchars($animJsUrl, ENT_QUOTES, 'UTF-8') ?>" defer></script>
    <link rel="icon" type="image/svg+xml" sizes="any" href="<?= htmlspecialchars($faviconUrl, ENT_QUOTES, 'UTF-8') ?>">
    <title><?= isset($page_title) && trim((string) $page_title) !== '' ? htmlspecialchars((string) $page_title, ENT_QUOTES, 'UTF-8') : 'C.I.R.C.U.I.T.O.' ?></title>
    <?php if (($authUser['perfil'] ?? '') === 'admin'):
        $previewScript = rawurldecode(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '')));
        $previewArquivo = basename($previewScript);
        $previewLab = str_contains($previewScript, '/pages_laboratorista/');
        $catalogoCompartilhadoAdmin = $previewLab && in_array($previewArquivo, ['catalogo.php', 'cadastrar_catalogo.php', 'cadastrar_categoria.php'], true);
        $previewRestrito = $previewLab && !in_array($previewArquivo, ['index.php', 'catalogo.php', 'cadastrar_catalogo.php', 'cadastrar_categoria.php', 'ajuda.php'], true);
        $previewAluno = $previewArquivo !== 'perfil.php' && (str_contains($previewScript, '/pages_aluno/') || (($_SESSION['admin_visualizacao'] ?? '') === 'estudante' && !$previewLab && !str_contains($previewScript, '/pages_admin/')));
        $previewAtivo = $previewAluno || ($previewLab && (!$catalogoCompartilhadoAdmin || (($_SESSION['admin_visualizacao'] ?? '') === 'laboratorista')));
    ?>
    <script id="adminPreviewConfig" type="application/json"><?= json_encode(['adminId' => (int) ($authUser['id'] ?? 0), 'labRestrito' => $previewRestrito, 'aluno' => $previewAluno, 'ativo' => $previewAtivo, 'modo' => $previewLab ? 'Laboratorista' : 'Estudante', 'mensagem' => AVISO_PERMISSAO_ADMIN, 'voltar' => $basePath . '/pages_admin/index.php'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
    <script src="<?= htmlspecialchars($basePath . '/assets/js/historico-navegador-admin.js?v=1', ENT_QUOTES, 'UTF-8') ?>" defer></script>
    <script src="<?= htmlspecialchars($basePath . '/assets/js/visualizacao-admin.js', ENT_QUOTES, 'UTF-8') ?>" defer></script>
    <?php endif; ?>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        html {
            overflow-x: clip;
        }

        body {
            background-color: var(--bg-pagina);
            color: var(--texto-principal);
            font-family: 'Segoe UI', Arial, sans-serif;
            min-height: 100vh;
            overflow-x: clip;
        }

        /* ══════════════════════════════════════════
           NAVBAR
        ══════════════════════════════════════════ */
        .navbar {
            display: flex;
            align-items: center;
            gap: 20px;
            padding: 0 40px;
            height: 64px;
            background-color: var(--bg-pagina);
            position: sticky;
            top: 0;
            z-index: 100;
            border-bottom: 1px solid var(--borda-sutil);
        }

        .nav-logo {
            font-family: 'Courier New', monospace;
            font-size: 1.15rem;
            font-weight: 900;
            letter-spacing: 0.06em;
            color: var(--texto-principal);
            text-decoration: none;
            white-space: nowrap;
            flex-shrink: 0;
        }

        /* Barra de pesquisa */
        .nav-search {
            flex: 1;
            max-width: 520px;
            position: relative;
        }

        .nav-search input {
            width: 100%;
            padding: 10px 44px 10px 18px;
            background-color: var(--bg-controle);
            border: 1.5px solid var(--borda-campo);
            border-radius: 50px;
            color: var(--texto-principal);
            font-size: 0.875rem;
            outline: none;
            transition: border-color 0.2s;
        }

        .nav-search input::placeholder { color: var(--texto-auxiliar); }
        .nav-search input:focus { border-color: var(--borda-foco); }

        .nav-search button {
            position: absolute;
            right: 14px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            cursor: pointer;
            color: var(--texto-secundario);
            padding: 0;
            display: flex;
            align-items: center;
        }

        /* Ações do nav */
        .nav-actions {
            margin-left: auto;
            display: flex;
            align-items: center;
            gap: 28px;
        }

        .nav-action-btn {
            display: flex;
            align-items: center;
            gap: 7px;
            background: none;
            border: none;
            color: var(--texto-principal);
            font-size: 0.875rem;
            cursor: pointer;
            text-decoration: none;
            white-space: nowrap;
            transition: color 0.15s;
        }

        .nav-action-btn:hover { color: var(--texto-medio); }

        .nav-action-btn svg {
            width: 22px;
            height: 22px;
            flex-shrink: 0;
        }

        /* Usuário + dropdown */
        .nav-user {
            position: relative;
        }

        .nav-user-btn {
            display: flex;
            align-items: center;
            gap: 8px;
            background: none;
            border: none;
            color: var(--texto-principal);
            cursor: pointer;
            font-size: 0.875rem;
            text-align: left;
        }

        .nav-user-btn { position:relative; }
        .nav-user-btn.has-unread-notifications::after { content:''; position:absolute; left:20px; top:0; width:8px; height:8px; border-radius:50%; background:#dc3545; box-shadow:0 0 0 2px var(--bg-pagina); }
        .notif-count-badge { margin-left:auto; display:inline-grid; place-items:center; min-width:20px; height:20px; padding:0 5px; border-radius:20px; background:#dc3545; color:#fff; font-size:.7rem; font-weight:700; }
        .notif-count-badge[hidden] { display:none; }

        .nav-user-btn svg {
            width: 26px;
            height: 26px;
            flex-shrink: 0;
        }

        .nav-user-btn .greeting { line-height: 1.3; min-width: 0; }

        .nav-user-btn .greeting span {
            display: block;
            color: var(--texto-secundario);
            font-size: 0.78rem;
        }

        .nav-user-btn .greeting strong {
            display: block;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 240px;
        }

        .dropdown {
            display: none;
            position: absolute;
            top: calc(100% + 12px);
            right: 0;
            background-color: var(--bg-superficie-alt);
            border: 1px solid var(--borda-card);
            border-radius: 12px;
            min-width: 210px;
            max-width: calc(100vw - 24px);
            overflow: hidden;
            box-shadow: var(--sombra-dropdown);
            z-index: 200;
        }

        .nav-user.open .dropdown { display: block; }

        .dropdown a {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 14px 20px;
            color: var(--texto-principal);
            text-decoration: none;
            font-size: 0.9rem;
            transition: background-color 0.15s;
            border-bottom: 1px solid var(--borda-padrao);
        }

        .dropdown a:last-child { border-bottom: none; }
        .dropdown a:hover { background-color: var(--bg-hover-menu); }

        .dropdown a svg {
            width: 18px;
            height: 18px;
            color: var(--texto-secundario);
            flex-shrink: 0;
        }

        @media (max-width: 920px) {
            .navbar {
                flex-wrap: wrap;
                height: auto;
                min-height: 60px;
                padding: 12px 20px;
                gap: 10px 14px;
            }

            .nav-logo {
                order: 1;
                font-size: 1.05rem;
            }

            .nav-actions {
                order: 2;
                margin-left: auto;
                gap: 14px;
                min-width: 0;
            }

            .nav-search {
                order: 3;
                flex: 1 0 100%;
                max-width: 100%;
            }

            .nav-user-btn .greeting strong {
                max-width: 165px;
            }
        }

        @media (max-width: 640px) {
            .navbar {
                padding: 10px 16px;
                gap: 10px 8px;
            }

            .nav-logo {
                font-size: 0.96rem;
                letter-spacing: 0.04em;
            }

            .nav-actions {
                gap: 8px;
            }

            .nav-action-btn {
                padding: 7px 10px;
                border-radius: 10px;
                background-color: var(--bg-controle);
                border: 1px solid var(--borda-card);
                font-size: 0.78rem;
                font-weight: 600;
                gap: 5px;
            }

            .nav-action-btn svg {
                width: 17px;
                height: 17px;
            }

            .nav-user-btn {
                padding: 6px 10px;
                border-radius: 10px;
                background-color: var(--bg-controle);
                border: 1px solid var(--borda-card);
                gap: 6px;
                max-width: 170px;
            }

            .nav-user-btn svg {
                width: 20px;
                height: 20px;
            }

            .nav-user-btn.has-unread-notifications::after {
                left: 22px;
                top: 4px;
            }

            .nav-user-btn .greeting span {
                display: none;
            }

            .nav-user-btn .greeting strong {
                font-size: 0.8rem;
                max-width: 120px;
            }

            .nav-actions:has(.nav-action-btn) .nav-user-btn {
                width: 36px;
                height: 36px;
                padding: 0;
                justify-content: center;
            }

            .nav-actions:has(.nav-action-btn) .nav-user-btn.has-unread-notifications::after {
                left: 22px;
                top: 5px;
            }

            .nav-actions:has(.nav-action-btn) .nav-user-btn .greeting {
                display: none;
            }

            .nav-search input {
                padding: 9px 42px 9px 14px;
                font-size: 0.84rem;
            }
        }

        @media (max-width: 390px) {
            .navbar {
                padding: 10px 12px;
            }

            .nav-logo {
                font-size: 0.88rem;
                letter-spacing: 0.03em;
            }

            .nav-action-btn {
                padding: 6px 8px;
                font-size: 0.74rem;
                gap: 4px;
            }

            .nav-action-btn svg {
                width: 15px;
                height: 15px;
            }
        }
    </style>
