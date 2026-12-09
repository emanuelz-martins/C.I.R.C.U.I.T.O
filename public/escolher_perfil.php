<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/auth_check.php';
checkAccess(['estudante', 'laboratorista', 'admin']);
header('Cache-Control: no-store');

$usuarioSessao = $_SESSION['auth_user'];
$idUser = (int) ($usuarioSessao['id'] ?? 0);
$perfilAtual = (string) ($usuarioSessao['perfil'] ?? 'estudante');
$origem = (string) ($usuarioSessao['origem'] ?? '');
$pendente = !empty($_SESSION['escolher_perfil_pendente']);

$basePath = rtrim((string) parse_url((string) env('APP_URL', ''), PHP_URL_PATH), '/');
if ($basePath === '' && isset($_SERVER['SCRIPT_NAME'])) {
    $scriptPath = str_replace('\\', '/', (string) $_SERVER['SCRIPT_NAME']);
    if (preg_match('#^(.*?/public)(?:/|$)#', $scriptPath, $m)) {
        $basePath = rtrim($m[1], '/');
    }
}

if ($perfilAtual === 'admin') {
    unset($_SESSION['escolher_perfil_pendente']);
    header('Location: ' . $basePath . '/pages_admin/index.php');
    exit;
}

$csrfEscolha = $_SESSION['csrf_escolher_perfil'] ??= bin2hex(random_bytes(32));
$erro = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $csrfRecebido = $_POST['csrf_escolher_perfil'] ?? '';
    $perfilEscolhido = (string) ($_POST['perfil'] ?? '');
    if (!is_string($csrfRecebido) || !hash_equals($csrfEscolha, $csrfRecebido)) {
        http_response_code(403);
        $erro = 'Sua sessão expirou. Atualize a página e escolha novamente.';
    } elseif (!in_array($perfilEscolhido, ['estudante', 'laboratorista'], true)) {
        http_response_code(422);
        $erro = 'Selecione uma opção válida: Aluno ou Laboratorista.';
    } else {
        try {
            $atualizado = definirPerfilVisitanteLocal(
                db(),
                $idUser,
                $perfilEscolhido,
                (string) ($_SERVER['REMOTE_ADDR'] ?? '')
            );
            $_SESSION['auth_user']['perfil'] = (string) $atualizado['tipo_perfil'];
            $_SESSION['auth_user']['nome'] = (string) $atualizado['nome'];
            unset($_SESSION['escolher_perfil_pendente'], $_SESSION['csrf_escolher_perfil']);
            if ($perfilEscolhido !== 'estudante') {
                unset($_SESSION['carrinho']);
            }
            $destino = $perfilEscolhido === 'laboratorista'
                ? ($basePath . '/pages_laboratorista/index.php')
                : ($basePath . '/index.php');
            header('Location: ' . $destino, true, 303);
            exit;
        } catch (Throwable) {
            http_response_code(500);
            $erro = 'Não foi possível associar o perfil escolhido agora. Tente novamente.';
        }
    }
}

$nomeUsuario = trim((string) ($usuarioSessao['nome'] ?? 'Visitante'));
if ($nomeUsuario === '') {
    $nomeUsuario = 'Visitante';
}
$primeiroNome = explode(' ', $nomeUsuario)[0];
$rotuloOrigem = match ($origem) {
    'google' => 'Conta Google',
    'sigaa' => 'SIGAA',
    'visitante' => 'Modo Visitante',
    'teste' => 'Conta Local',
    default => 'Acesso Demonstrativo',
};
$rotuloAtual = $perfilAtual === 'laboratorista' ? 'Laboratorista' : 'Aluno';
$voltarPainel = $perfilAtual === 'laboratorista'
    ? ($basePath . '/pages_laboratorista/index.php')
    : ($basePath . '/index.php');

$temaJsUrl = ($basePath !== '' ? $basePath : '') . '/assets/js/tema.js';
$temaCssUrl = ($basePath !== '' ? $basePath : '') . '/assets/css/tema.css';
$animCssUrl = ($basePath !== '' ? $basePath : '') . '/assets/css/animacoes.css?v=1';
$esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <script src="<?= $esc($temaJsUrl) ?>"></script>
    <link rel="stylesheet" href="<?= $esc($temaCssUrl) ?>">
    <link rel="stylesheet" href="<?= $esc($animCssUrl) ?>">
    <link rel="icon" type="image/svg+xml" sizes="any" href="<?= $esc($basePath) ?>/assets/img/sempre/circuito.svg?v=2">
    <title>Escolher perfil</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            min-height: 100vh;
            background: var(--bg-pagina);
            color: var(--texto-principal);
            font-family: 'Segoe UI', Arial, sans-serif;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
        }
        body::before {
            content: '';
            position: fixed;
            inset: -100px;
            background: linear-gradient(var(--bg-login-blur-1), var(--bg-login-blur-2)), url('<?= $esc($basePath) ?>/assets/img/sempre/login-fundo.svg') center / cover no-repeat;
            filter: blur(28px);
            pointer-events: none;
        }
        .choice-shell {
            position: relative;
            width: min(780px, 100%);
            background: var(--bg-superficie);
            border: 1px solid var(--borda-padrao);
            border-radius: 22px;
            padding: 40px 38px 32px;
            box-shadow: var(--sombra-login);
            animation: cardIn .35s cubic-bezier(.22, 1, .36, 1) both;
        }
        @keyframes cardIn {
            from { opacity: 0; transform: translateY(14px) scale(.985); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }
        .choice-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 22px;
        }
        .brand-pill {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            font-family: 'Courier New', monospace;
            font-size: 0.98rem;
            font-weight: 800;
            letter-spacing: 0.12em;
            color: var(--texto-principal);
        }
        .brand-pill img {
            width: 24px;
            height: 24px;
        }
        .origin-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 12px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 600;
            background: var(--bg-campo);
            border: 1px solid var(--borda-campo);
            color: var(--texto-medio);
        }
        .choice-head h1 {
            font-size: clamp(1.65rem, 3.2vw, 2.15rem);
            line-height: 1.15;
            letter-spacing: -0.02em;
            margin-bottom: 10px;
        }
        .choice-head p {
            font-size: 0.94rem;
            line-height: 1.55;
            color: var(--texto-suave);
            max-width: 600px;
        }
        .choice-error {
            background: var(--bg-erro-card);
            border: 1px solid var(--borda-erro);
            color: var(--texto-erro);
            border-radius: 12px;
            padding: 12px 14px;
            margin-top: 18px;
            font-size: 0.88rem;
        }
        .role-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
            margin-top: 28px;
        }
        .role-card {
            position: relative;
            width: 100%;
            text-align: left;
            background: var(--bg-campo);
            border: 1px solid var(--borda-campo);
            border-radius: 16px;
            padding: 24px 22px;
            color: var(--texto-principal);
            font: inherit;
            cursor: pointer;
            display: flex;
            flex-direction: column;
            gap: 14px;
            transition: transform .18s ease, border-color .18s ease, background-color .18s ease, box-shadow .18s ease;
        }
        .role-card:hover {
            transform: translateY(-3px);
            background: var(--bg-hover-card);
            border-color: var(--borda-destaque);
            box-shadow: 0 12px 26px rgba(0, 0, 0, .18);
        }
        .role-card:focus-visible {
            outline: 2px solid var(--anel-foco);
            outline-offset: 3px;
        }
        .role-card.atual {
            border-color: var(--borda-destaque);
            background: var(--bg-selecionado);
        }
        .role-card-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }
        .role-icon {
            width: 46px;
            height: 46px;
            border-radius: 12px;
            background: var(--bg-superficie);
            border: 1px solid var(--borda-padrao);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: var(--texto-principal);
        }
        .role-icon svg {
            width: 23px;
            height: 23px;
        }
        .role-tag {
            font-size: 0.72rem;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 999px;
            background: rgba(34, 197, 94, .14);
            color: #22c55e;
            border: 1px solid rgba(34, 197, 94, .32);
        }
        .role-card h2 {
            font-size: 1.25rem;
            font-weight: 700;
            margin-bottom: 4px;
        }
        .role-card p {
            font-size: 0.86rem;
            line-height: 1.5;
            color: var(--texto-suave);
        }
        .role-list {
            list-style: none;
            display: flex;
            flex-direction: column;
            gap: 6px;
            margin-top: 2px;
        }
        .role-list li {
            font-size: 0.82rem;
            color: var(--texto-medio);
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .role-list li::before {
            content: '•';
            color: #22c55e;
            font-weight: 900;
        }
        .role-cta {
            margin-top: auto;
            padding-top: 8px;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 0.88rem;
            font-weight: 700;
            color: var(--texto-principal);
        }
        .role-cta svg {
            width: 16px;
            height: 16px;
            transition: transform .18s ease;
        }
        .role-card:hover .role-cta svg {
            transform: translateX(4px);
        }
        .choice-footer {
            margin-top: 26px;
            padding-top: 18px;
            border-top: 1px solid var(--borda-sutil);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            flex-wrap: wrap;
        }
        .choice-note {
            font-size: 0.81rem;
            color: var(--texto-suave);
            line-height: 1.45;
            max-width: 490px;
        }
        .choice-actions {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .choice-link {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 9px 14px;
            border-radius: 10px;
            border: 1px solid var(--borda-campo);
            background: var(--bg-campo);
            color: var(--texto-secundario);
            text-decoration: none;
            font-size: 0.84rem;
            font-weight: 600;
            transition: background-color .15s, border-color .15s, color .15s;
        }
        .choice-link:hover {
            background: var(--bg-hover-card);
            border-color: var(--borda-destaque);
            color: var(--texto-principal);
        }
        @media (max-width: 700px) {
            body { padding: 14px; }
            .choice-shell { padding: 26px 20px 22px; border-radius: 18px; }
            .role-grid { grid-template-columns: 1fr; gap: 14px; margin-top: 22px; }
            .role-card { padding: 20px 18px; }
            .choice-footer { flex-direction: column; align-items: stretch; }
            .choice-actions { justify-content: flex-end; }
        }
    </style>
</head>
<body>
    <main class="choice-shell">
        <div class="choice-top">
            <div class="brand-pill">
                <img src="<?= $esc($basePath) ?>/assets/img/sempre/circuito.svg?v=2" alt="">
                <span>C.I.R.C.U.I.T.O.</span>
            </div>
            <span class="origin-badge"><?= $esc($rotuloOrigem) ?></span>
        </div>

        <header class="choice-head">
            <h1>Olá, <?= $esc($primeiroNome) ?>! Como deseja entrar?</h1>
            <p>Escolha qual perfil deseja utilizar agora. A opção selecionada ficará associada automaticamente à sua conta e poderá ser alternada a qualquer momento pelo menu do perfil.</p>
        </header>

        <?php if ($erro !== ''): ?>
            <div class="choice-error" role="alert"><?= $esc($erro) ?></div>
        <?php endif; ?>

        <form method="POST" action="<?= $esc($basePath) ?>/escolher_perfil.php" class="role-grid">
            <input type="hidden" name="csrf_escolher_perfil" value="<?= $esc($csrfEscolha) ?>">

            <button type="submit" name="perfil" value="estudante" class="role-card<?= !$pendente && $perfilAtual === 'estudante' ? ' atual' : '' ?>">
                <div class="role-card-head">
                    <span class="role-icon" aria-hidden="true">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m3 9 9-5 9 5-9 5-9-5Z"/><path d="M7 11.2V17c3 2 7 2 10 0v-5.8M21 9v7"/></svg>
                    </span>
                    <?php if (!$pendente && $perfilAtual === 'estudante'): ?>
                        <span class="role-tag">Perfil atual</span>
                    <?php endif; ?>
                </div>
                <div>
                    <h2>Aluno</h2>
                    <p>Explore o painel de estudante e realize solicitações de componentes no laboratório.</p>
                </div>
                <ul class="role-list">
                    <li>Catálogo interativo com disponibilidade</li>
                    <li>Carrinho, agendamento e renovação de pedidos</li>
                    <li>Histórico, notificações e personalização do perfil</li>
                </ul>
                <span class="role-cta">
                    Entrar como Aluno
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                </span>
            </button>

            <button type="submit" name="perfil" value="laboratorista" class="role-card<?= !$pendente && $perfilAtual === 'laboratorista' ? ' atual' : '' ?>">
                <div class="role-card-head">
                    <span class="role-icon" aria-hidden="true">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M10 2v7.31"/><path d="M14 2v7.31"/><path d="M8.5 2h7"/><path d="M14 9.3a6.5 6.5 0 1 1-4 0"/><path d="M5.52 16h12.96"/></svg>
                    </span>
                    <?php if (!$pendente && $perfilAtual === 'laboratorista'): ?>
                        <span class="role-tag">Perfil atual</span>
                    <?php endif; ?>
                </div>
                <div>
                    <h2>Laboratorista</h2>
                    <p>Acesse o painel operacional para atender solicitações e administrar o estoque.</p>
                </div>
                <ul class="role-list">
                    <li>Aprovação, retirada e devolução de pedidos</li>
                    <li>Cadastro e edição de componentes e categorias</li>
                    <li>Emissão de relatórios em PDF e CSV</li>
                </ul>
                <span class="role-cta">
                    Entrar como Laboratorista
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                </span>
            </button>
        </form>

        <footer class="choice-footer">
            <p class="choice-note">
                <?php if (!$pendente): ?>
                    Seu perfil associado no momento é <strong><?= $esc($rotuloAtual) ?></strong>. Escolha uma opção acima para continuar ou alternar.
                <?php else: ?>
                    Ambiente de demonstração do C.I.R.C.U.I.T.O. aberto para visitantes explorarem ambos os painéis.
                <?php endif; ?>
            </p>
            <div class="choice-actions">
                <?php if (!$pendente): ?>
                    <a href="<?= $esc($voltarPainel) ?>" class="choice-link">Voltar ao painel</a>
                <?php endif; ?>
                <a href="<?= $esc($basePath) ?>/logout.php" class="choice-link">Sair</a>
            </div>
        </footer>
    </main>
</body>
</html>
