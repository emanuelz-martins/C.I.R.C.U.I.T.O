<?php
require_once '../includes/auth_check.php';
checkAccess(['laboratorista', 'admin']);

$page_title = 'Relatórios';
require_once '../includes/header.php';

$usuario_perfil = $_SESSION['auth_user']['perfil'] ?? 'laboratorista';
$is_admin = ($usuario_perfil === 'admin');
$relatoriosUrl = $is_admin ? '../pages_admin/relatorios.php' : './relatorio.php';
?>

<style>
    .main {
        padding: 60px 48px 80px;
        max-width: 1100px;
        margin: 0 auto;
    }

    /* ── Cabeçalho da página ── */
    .page-header {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        margin-bottom: 40px;
    }

    .page-title {
        font-size: 3rem;
        font-weight: 900;
        color: var(--texto-principal);
        line-height: 1;
    }

    .back-btn {
        width: 44px;
        height: 44px;
        border-radius: 50%;
        background: var(--bg-modal);
        border: 1.5px solid var(--borda-padrao);
        color: var(--texto-principal);
        display: flex;
        align-items: center;
        justify-content: center;
        text-decoration: none;
        transition: background 0.15s;
        flex-shrink: 0;
    }

    .back-btn:hover { background: var(--bg-controle); }
    .back-btn svg { width: 20px; height: 20px; }

    /* ── Cards de relatório ── */
    .relatorio-card {
        background: var(--bg-modal);
        border-radius: 16px;
        padding: 28px 32px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 24px;
        margin-bottom: 16px;
    }

    .relatorio-info h3 {
        font-size: 1.1rem;
        font-weight: 700;
        color: var(--texto-principal);
        margin-bottom: 6px;
    }

    .relatorio-info p {
        font-size: 0.875rem;
        color: var(--texto-secundario);
        line-height: 1.5;
        max-width: 420px;
    }

    /* Botão dos 3 pontos */
    .relatorio-menu-wrapper {
        position: relative;
        flex-shrink: 0;
    }

    .tres-pontos-btn {
        width: 46px;
        height: 46px;
        background: var(--bg-controle);
        border: 1.5px solid var(--borda-controle);
        border-radius: 10px;
        color: var(--texto-principal);
        display: flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: background 0.15s;
    }

    .tres-pontos-btn:hover { background: var(--bg-controle-hover); }
    .tres-pontos-btn svg { width: 22px; height: 22px; }

    /* Dropdown do menu */
    .relatorio-dropdown {
        display: none;
        position: absolute;
        top: calc(100% + 8px);
        right: 0;
        background: var(--bg-modal);
        border: 1px solid var(--borda-padrao);
        border-radius: 12px;
        width: max-content;
        min-width: min(210px, calc(100vw - 24px));
        max-width: calc(100vw - 24px);
        max-height: calc(100dvh - 24px);
        overflow: auto;
        box-shadow: var(--sombra-modal);
        z-index: 50;
    }

    .relatorio-menu-wrapper.open .relatorio-dropdown { display: block; }

    .main:has(.relatorio-menu-wrapper.open),
    .relatorio-card:has(.relatorio-menu-wrapper.open) {
        position: relative;
        z-index: 80;
    }

    .relatorio-dropdown:popover-open {
        display: block;
        position: fixed;
        inset: 0;
        margin: auto;
        animation: circuitoFadeIn 140ms ease;
    }

    @supports (position-area: bottom span-left) and (position-try-fallbacks: flip-block) {
        .relatorio-dropdown:popover-open {
            inset: auto;
            margin: 8px 0;
            position-area: bottom span-left;
            position-try-fallbacks: flip-block, flip-inline, flip-block flip-inline;
        }
    }

    .relatorio-dropdown a,
    .relatorio-dropdown button {
        display: flex;
        align-items: center;
        gap: 12px;
        width: 100%;
        padding: 14px 18px;
        color: var(--texto-principal);
        text-decoration: none;
        font-size: 0.9rem;
        background: none;
        border: none;
        border-bottom: 1px solid var(--borda-card);
        cursor: pointer;
        text-align: left;
        transition: background 0.15s;
    }

    .relatorio-dropdown a:last-child,
    .relatorio-dropdown button:last-child { border-bottom: none; }
    .relatorio-dropdown a:hover,
    .relatorio-dropdown button:hover { background: var(--bg-controle); }
    .relatorio-dropdown svg { width: 16px; height: 16px; color: var(--texto-suave); flex-shrink: 0; }

    /* ── Footer ── */
    .site-footer {
        background: var(--bg-campo-profundo);
        border-top: 1px solid var(--borda-sutil);
        padding: 56px 48px;
        display: flex;
        align-items: flex-start;
        gap: 80px;
        margin-top: 80px;
    }

    .footer-brand {
        flex-shrink: 0;
    }

    .footer-brand p {
        font-size: 0.9rem;
        color: var(--texto-placeholder);
        margin-bottom: 8px;
    }

    .footer-brand-name {
        font-family: 'Courier New', monospace;
        font-size: 1.6rem;
        font-weight: 900;
        letter-spacing: 0.06em;
        color: var(--texto-principal);
    }

    .footer-text {
        flex: 1;
        font-size: 0.83rem;
        color: var(--texto-placeholder);
        line-height: 1.7;
    }

    .footer-text ul {
        list-style: disc;
        padding-left: 18px;
        margin-top: 8px;
    }

    @media (max-width: 900px) {
        .main { padding: 40px 20px 60px; }
        .page-title { font-size: 2.2rem; }
        .site-footer { flex-direction: column; gap: 32px; padding: 40px 20px; }
        .relatorio-card { flex-direction: column; align-items: flex-start; }
    }
</style>
</head>
<body>

<!-- ══════════════════ NAVBAR ══════════════════ -->
<nav class="navbar">
    <a href="./index.php" class="nav-logo">C.I.R.C.U.I.T.O.</a>
    <div class="nav-actions">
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
                <?php if (!$is_admin): $notificacoesPerfil = './notificacao.php'; require __DIR__ . '/../includes/menu_notificacoes.php'; endif; ?>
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

    <div class="page-header">
        <h1 class="page-title">Relatórios</h1>
        <a href="./index.php" class="back-btn" title="Voltar">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="15 18 9 12 15 6"/>
            </svg>
        </a>
    </div>

    <!-- Card: Relatório de estoque -->
    <div class="relatorio-card">
        <div class="relatorio-info">
            <h3>Emitir relatório de estoque</h3>
            <p>Lista todos os itens, seus códigos, suas categorias e quantos estão sendo emprestados e quantos estão em estoque.</p>
        </div>
        <div class="relatorio-menu-wrapper">
            <button type="button" class="tres-pontos-btn" popovertarget="menuEstoque" aria-label="Opções do relatório de estoque">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="3" width="7" height="7" rx="1"/>
                    <rect x="14" y="3" width="7" height="7" rx="1"/>
                    <rect x="3" y="14" width="7" height="7" rx="1"/>
                    <rect x="14" y="14" width="7" height="7" rx="1"/>
                </svg>
            </button>
            <div class="relatorio-dropdown" id="menuEstoque" popover="auto">
                <a href="<?= $relatoriosUrl ?>?view=gerar&amp;tipo=estoque">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                        <polyline points="14 2 14 8 20 8"/>
                        <line x1="16" y1="13" x2="8" y2="13"/>
                        <line x1="16" y1="17" x2="8" y2="17"/>
                        <polyline points="10 9 9 9 8 9"/>
                    </svg>
                    Emitir
                </a>
                <a href="<?= $relatoriosUrl ?>?view=historico&amp;tipo=estoque">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                        <circle cx="12" cy="12" r="3"/>
                    </svg>
                    Ver relatórios gerados
                </a>
            </div>
        </div>
    </div>

    <!-- Card: Relatório de empréstimos -->
    <div class="relatorio-card">
        <div class="relatorio-info">
            <h3>Emitir relatório de empréstimos</h3>
            <p>Lista todos os empréstimos, seus usuários, estado do pedido, data da última atualização e data de entrega.</p>
        </div>
        <div class="relatorio-menu-wrapper">
            <button type="button" class="tres-pontos-btn" popovertarget="menuEmprestimos" aria-label="Opções do relatório de empréstimos">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="3" width="7" height="7" rx="1"/>
                    <rect x="14" y="3" width="7" height="7" rx="1"/>
                    <rect x="3" y="14" width="7" height="7" rx="1"/>
                    <rect x="14" y="14" width="7" height="7" rx="1"/>
                </svg>
            </button>
            <div class="relatorio-dropdown" id="menuEmprestimos" popover="auto">
                <a href="<?= $relatoriosUrl ?>?view=gerar&amp;tipo=emprestimos">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                        <polyline points="14 2 14 8 20 8"/>
                        <line x1="16" y1="13" x2="8" y2="13"/>
                        <line x1="16" y1="17" x2="8" y2="17"/>
                        <polyline points="10 9 9 9 8 9"/>
                    </svg>
                    Emitir
                </a>
                <a href="<?= $relatoriosUrl ?>?view=historico&amp;tipo=emprestimos">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                        <circle cx="12" cy="12" r="3"/>
                    </svg>
                    Ver relatórios gerados
                </a>
            </div>
        </div>
    </div>

</main>

<!-- ══════════════════ FOOTER ══════════════════ -->
<?php require __DIR__ . '/../includes/sobre_projeto.php'; ?>

<script>
    if (!('showPopover' in HTMLElement.prototype)) {
        const botoes = document.querySelectorAll('.relatorio-menu-wrapper [popovertarget]');
        let botaoAberto = null;

        function fecharMenuLegado() {
            if (!botaoAberto) return;
            botaoAberto.parentElement.classList.remove('open');
            botaoAberto.setAttribute('aria-expanded', 'false');
            botaoAberto = null;
        }

        botoes.forEach(botao => {
            botao.setAttribute('aria-expanded', 'false');
            botao.setAttribute('aria-controls', botao.getAttribute('popovertarget'));
            botao.addEventListener('click', () => {
                const estavaAberto = botao === botaoAberto;
                fecharMenuLegado();
                if (estavaAberto) return;
                botao.parentElement.classList.add('open');
                botao.setAttribute('aria-expanded', 'true');
                botaoAberto = botao;
            });
        });
        document.addEventListener('click', evento => {
            if (!evento.target.closest('.relatorio-menu-wrapper')) fecharMenuLegado();
        });
        document.addEventListener('keydown', evento => {
            if (evento.key !== 'Escape' || !botaoAberto) return;
            botaoAberto.focus();
            fecharMenuLegado();
        });
    }
</script>

</body>
</html>
