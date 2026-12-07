<?php
require_once '../includes/auth_check.php';
checkAccess(['admin']);
unset($_SESSION['admin_visualizacao'], $_SESSION['carrinho_demonstracao']);
$_SESSION['csrf_visualizacao_admin'] ??= bin2hex(random_bytes(32));

require_once '../../src/config/database.php';

$page_title = 'Admin';
require_once '../includes/header.php';

/* ── Estatísticas ── */
$usuarios_ativos    = 0;
$relatorios_vistos  = 0;
$usuarios_bloqueados = 0;
$db_ok = false;

try {
    $pdo = db();

    $getCols = static function (PDO $pdo, string $table): array {
        $stmt = $pdo->prepare('
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table
        ');
        $stmt->execute(['table' => $table]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    };

    $usuarioCols = $getCols($pdo, 'Usuario');

    /* Usuários ativos (estudantes não bloqueados) */
    $bloqueadoCol = in_array('bloqueado', $usuarioCols, true) ? 'bloqueado' : null;
    if ($bloqueadoCol !== null) {
        $stmt = $pdo->query("SELECT COUNT(*) AS total FROM Usuario WHERE tipo_perfil IN ('estudante','laboratorista') AND bloqueado = 0");
    } else {
        $stmt = $pdo->query("SELECT COUNT(*) AS total FROM Usuario WHERE tipo_perfil IN ('estudante','laboratorista')");
    }
    $usuarios_ativos = (int) ($stmt->fetch()['total'] ?? 0);

    /* Relatórios para serem vistos (excluindo arquivados pelo próprio administrador) */
    $relCols = $getCols($pdo, 'Relatorio');
    if (!empty($relCols)) {
        $lidaCol  = in_array('lido',    $relCols, true) ? 'lido'
                  : (in_array('lida', $relCols, true)   ? 'lida' : null);
        $arqCols = $getCols($pdo, 'Relatorio_Arquivado');
        $adminId = (int) ($_SESSION['auth_user']['id'] ?? 0);
        if ($lidaCol !== null) {
            $somenteEnviados = in_array('enviado_em', $relCols, true) ? ' AND enviado_em IS NOT NULL' : '';
            if (!empty($arqCols) && $adminId > 0) {
                $stmt = $pdo->prepare(
                    "SELECT COUNT(*) AS total FROM Relatorio r
                     WHERE r.{$lidaCol} = 0{$somenteEnviados}
                       AND NOT EXISTS (
                           SELECT 1 FROM Relatorio_Arquivado ra
                           WHERE ra.id_relatorio = r.id_relatorio AND ra.id_user = :admin_id
                       )"
                );
                $stmt->execute(['admin_id' => $adminId]);
            } else {
                $stmt = $pdo->query("SELECT COUNT(*) AS total FROM Relatorio WHERE {$lidaCol} = 0{$somenteEnviados}");
            }
            $relatorios_vistos = (int) ($stmt->fetch()['total'] ?? 0);
        } else {
            $stmt = $pdo->query('SELECT COUNT(*) AS total FROM Relatorio');
            $relatorios_vistos = (int) ($stmt->fetch()['total'] ?? 0);
        }
    }

    /* Usuários bloqueados */
    if ($bloqueadoCol !== null) {
        $stmt = $pdo->query("SELECT COUNT(*) AS total FROM Usuario WHERE bloqueado = 1");
        $usuarios_bloqueados = (int) ($stmt->fetch()['total'] ?? 0);
    }

    $db_ok = true;
} catch (Throwable) {
    /* BD indisponível */
}
?>

<style>
    html, body {
        height: 100%;
    }

    body {
        display: flex;
        flex-direction: column;
        height: 100dvh;
        min-height: 100dvh;
        overflow: hidden;
    }

    .navbar {
        flex-shrink: 0;
    }

    .main {
        flex: 1;
        width: 100%;
        padding: clamp(28px, 4.5vh, 46px) 48px 32px;
        max-width: 1300px;
        margin: 0 auto;
        display: flex;
        flex-direction: column;
        justify-content: flex-start;
    }

    .dropdown-form {
        margin: 0;
        border-bottom: 1px solid var(--borda-padrao);
    }

    .dropdown-item-btn {
        width: 100%;
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 14px 20px;
        background: none;
        border: none;
        color: var(--texto-principal);
        font: 400 0.9rem/1.3 'Segoe UI', Arial, sans-serif;
        text-align: left;
        cursor: pointer;
        white-space: nowrap;
        transition: background-color 0.15s;
    }

    .dropdown-item-btn:hover { background-color: var(--bg-hover-menu); }

    .dropdown-item-btn svg {
        width: 18px;
        height: 18px;
        color: var(--texto-secundario);
        flex-shrink: 0;
    }

    /* ── Seção de estatísticas ─────────────── */
    .section-label {
        font-size: 1.1rem;
        font-weight: 600;
        color: var(--texto-principal);
        margin-bottom: 18px;
    }

    .ocorrencia-row {
        display: flex;
        gap: 16px;
        align-items: stretch;
        margin-bottom: clamp(26px, 4vh, 44px);
    }

    /* Card esquerdo — usuários ativos */
    .card-emprestimos {
        position: relative;
        background-color: var(--bg-superficie);
        border-radius: 16px;
        padding: 28px 32px;
        min-width: 260px;
        overflow: hidden;
        display: flex;
        align-items: center;
        gap: 18px;
        flex-shrink: 0;
    }

    .card-emprestimos-pattern {
        position: absolute;
        inset: 0;
        background-image: url('../assets/img/sempre/circuito-padrao.svg?v=2');
        background-repeat: repeat;
        background-size: 52px 48px;
        background-position: 50% calc(50% - 24px);
        filter: var(--filtro-padrao-circuito);
        opacity: var(--opacidade-padrao-circuito);
        pointer-events: none;
    }

    .card-emprestimos-num {
        font-size: 3.2rem;
        font-weight: 900;
        color: var(--texto-principal);
        line-height: 1;
        position: relative;
        z-index: 1;
        flex-shrink: 0;
    }

    .card-emprestimos-label {
        font-size: 1rem;
        font-weight: 600;
        color: var(--texto-principal);
        line-height: 1.35;
        position: relative;
        z-index: 1;
    }

    /* Card direito — stats */
    .card-stats {
        flex: 1;
        background-color: var(--bg-superficie);
        border: 1.5px solid var(--borda-padrao);
        border-radius: 16px;
        padding: 28px 40px;
        display: flex;
        align-items: center;
        gap: 0;
    }

    .stat-item {
        flex: 1;
        display: flex;
        align-items: center;
        gap: 18px;
    }

    .stat-item + .stat-item {
        border-left: 1px solid var(--borda-padrao);
        padding-left: 40px;
    }

    .stat-num {
        font-size: 3rem;
        font-weight: 900;
        line-height: 1;
        flex-shrink: 0;
    }

    .stat-num.blue { color: var(--cor-primaria); }
    .stat-num.red  { color: var(--cor-erro); }

    .stat-label {
        font-size: 1rem;
        font-weight: 600;
        color: var(--texto-principal);
        line-height: 1.35;
    }

    .stat-label.blue { color: var(--cor-primaria); }
    .stat-label.red  { color: var(--cor-erro); }

    /* ── Seção: Acessar funcionalidades ───── */
    .section-title {
        font-size: clamp(2.1rem, 3.6vw, 2.8rem);
        font-weight: 800;
        color: var(--texto-principal);
        margin-bottom: clamp(20px, 3vh, 32px);
    }

    .funcionalidades-grid {
        display: grid;
        grid-template-columns: repeat(4, 1fr);
        gap: 16px;
    }

    .func-card {
        background-color: var(--bg-modal);
        border-radius: 16px;
        min-height: 210px;
        padding: 32px 26px 38px;
        border: none;
        text-decoration: none;
        color: var(--texto-principal);
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        gap: 28px;
        transition: background-color 0.18s;
        cursor: pointer;
        width: 100%;
        text-align: left;
        font-family: inherit;
        -webkit-appearance: none;
        appearance: none;
    }

    .func-card:hover { background-color: var(--bg-controle-alt); }


    .func-icon {
        width: 48px;
        height: 48px;
        background-color: var(--bg-controle);
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }

    .func-icon svg {
        width: 26px;
        height: 26px;
        color: var(--texto-principal);
    }

    .func-label {
        font-size: 1.15rem;
        font-weight: 700;
        color: var(--texto-principal);
        line-height: 1.3;
    }

    /* ── Modal de escolha ─────────────────── */
    .choice-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background-color: var(--overlay-modal);
        z-index: 200;
        align-items: center;
        justify-content: center;
    }
    .choice-overlay.open { display: flex; }

    .choice-modal {
        background-color: var(--bg-modal);
        border: 1px solid var(--borda-padrao);
        border-radius: 20px;
        padding: 36px;
        width: 100%;
        max-width: 460px;
        display: flex;
        flex-direction: column;
        gap: 20px;
    }

    .choice-title {
        font-size: 1.4rem;
        font-weight: 800;
        color: var(--texto-principal);
    }

    .choice-subtitle {
        font-size: 0.9rem;
        color: var(--texto-secundario);
        margin-top: -12px;
    }

    .choice-btns {
        display: flex;
        gap: 14px;
    }

    .choice-btn {
        flex: 1;
        padding: 20px 16px;
        border-radius: 14px;
        border: 1.5px solid var(--borda-padrao);
        background-color: var(--bg-subpainel);
        color: var(--texto-principal);
        text-decoration: none;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 12px;
        font-size: 1rem;
        font-weight: 700;
        cursor: pointer;
        transition: border-color 0.15s, background-color 0.15s;
        text-align: center;
    }

    .choice-btn:hover { background-color: var(--bg-modal); border-color: var(--borda-foco); }

    .choice-btn svg { width: 36px; height: 36px; color: var(--texto-suave); }
    .choice-btn:hover svg { color: var(--texto-principal); }

    .choice-cancel {
        background: none;
        border: none;
        color: var(--texto-auxiliar);
        font-size: 0.85rem;
        cursor: pointer;
        align-self: center;
        padding: 4px 8px;
        transition: color 0.15s;
    }
    .choice-cancel:hover { color: var(--texto-suave); }

    /* ── Responsivo ───────────────────────── */
    @media (max-width: 900px), (max-height: 600px) {
        body {
            height: auto;
            overflow-y: auto;
        }
        .main {
            justify-content: flex-start;
            padding: 36px 20px 48px;
        }
    }

    @media (max-width: 900px) {
        .ocorrencia-row { flex-direction: column; }
        .card-stats { flex-direction: column; gap: 24px; align-items: flex-start; }
        .stat-item + .stat-item { border-left: none; padding-left: 0; border-top: 1px solid var(--borda-padrao); padding-top: 24px; }
        .funcionalidades-grid { grid-template-columns: repeat(2, 1fr); }
        .section-title { font-size: 2rem; }
    }

    @media (max-width: 480px) {
        .funcionalidades-grid { grid-template-columns: 1fr; }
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
                <?php foreach (['estudante' => 'Entrar como Estudante', 'laboratorista' => 'Entrar como Laboratorista'] as $modo => $rotulo): ?>
                <form method="POST" action="./visualizar.php" class="dropdown-form">
                    <input type="hidden" name="csrf_visualizacao_admin" value="<?= htmlspecialchars($_SESSION['csrf_visualizacao_admin'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="visualizacao" value="<?= $modo ?>">
                    <button type="submit" class="dropdown-item-btn" role="menuitem">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                        <?= $rotulo ?>
                    </button>
                </form>
                <?php endforeach; ?>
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
        const n = document.getElementById('navUser');
        if (!n.contains(e.target)) n.classList.remove('open');
    });
</script>

<!-- ══════════════════ CONTEÚDO ══════════════════ -->
<main class="main">

    <!-- ── Visão geral ─────────────────────────── -->
    <p class="section-label">Visão geral do sistema</p>

    <div class="ocorrencia-row">

        <!-- Usuários ativos -->
        <div class="card-emprestimos">
            <div class="card-emprestimos-pattern" aria-hidden="true"></div>
            <span class="card-emprestimos-num"><?= (int) $usuarios_ativos ?></span>
            <span class="card-emprestimos-label">usuários<br>ativos</span>
        </div>

        <!-- Estatísticas -->
        <div class="card-stats">

            <div class="stat-item">
                <span class="stat-num blue"><?= (int) $relatorios_vistos ?></span>
                <span class="stat-label blue">relatórios para<br>serem vistos</span>
            </div>

            <div class="stat-item">
                <span class="stat-num red"><?= (int) $usuarios_bloqueados ?></span>
                <span class="stat-label red">usuários<br>bloqueados</span>
            </div>

        </div>

    </div>

    <!-- ── Acessar funcionalidades ───────────── -->
    <h2 class="section-title">Acessar funcionalidades</h2>

    <div class="funcionalidades-grid">

        <!-- 1. Controlar dados -->
        <button class="func-card" onclick="openDadosModal()">
            <div class="func-icon">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <ellipse cx="12" cy="5" rx="9" ry="3"/>
                    <path d="M3 5v4c0 1.66 4.03 3 9 3s9-1.34 9-3V5"/>
                    <path d="M3 9v4c0 1.66 4.03 3 9 3s9-1.34 9-3V9"/>
                    <path d="M3 13v4c0 1.66 4.03 3 9 3s9-1.34 9-3v-4"/>
                </svg>
            </div>
            <span class="func-label">Controlar<br>dados</span>
        </button>

        <!-- 2. Relatórios omitidos pelo laboratorista -->
        <a href="./relatorios.php" class="func-card">
            <div class="func-icon">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="5" y="2" width="14" height="20" rx="2"/>
                    <line x1="9"  y1="7"  x2="15" y2="7"/>
                    <line x1="9"  y1="11" x2="15" y2="11"/>
                    <line x1="9"  y1="15" x2="13" y2="15"/>
                    <circle cx="17" cy="17" r="4"/>
                    <line x1="15.5" y1="15.5" x2="18.5" y2="18.5"/>
                </svg>
            </div>
            <span class="func-label">Relatórios<br>recebidos</span>
        </a>

        <!-- 3. Controle de Categorias -->
        <button class="func-card" onclick="openCatModal()">
            <div class="func-icon">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="8"  y1="6"  x2="21" y2="6"/>
                    <line x1="8"  y1="12" x2="21" y2="12"/>
                    <line x1="8"  y1="18" x2="21" y2="18"/>
                    <line x1="3"  y1="6"  x2="3.01" y2="6"/>
                    <line x1="3"  y1="12" x2="3.01" y2="12"/>
                    <line x1="3"  y1="18" x2="3.01" y2="18"/>
                </svg>
            </div>
            <span class="func-label">Controle de<br>Categorias</span>
        </button>

        <!-- 4. Gerenciar usuários -->
        <a class="func-card" href="./gerenciar_usuarios.php">
            <div class="func-icon">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
                    <circle cx="9" cy="7" r="4"/>
                    <path d="M23 21v-2a4 4 0 0 0-3-3.87"/>
                    <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                </svg>
            </div>
            <span class="func-label">Gerenciar<br>usuários</span>
        </a>

    </div>
</main>


<!-- ══════ MODAL: Controlar Dados ══════ -->
<div class="choice-overlay" id="dadosModal" onclick="if(event.target===this)closeDadosModal()">
    <div class="choice-modal" role="dialog" aria-modal="true">
        <h2 class="choice-title">Controlar Dados</h2>
        <p class="choice-subtitle">Escolha qual conjunto de dados deseja gerenciar:</p>

        <div class="choice-btns" style="flex-direction:column;gap:10px;">
            <a href="./dados_pedido.php" class="choice-btn" style="flex-direction:row;justify-content:flex-start;gap:16px;text-align:left;">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="4" width="18" height="18" rx="2"/>
                    <line x1="16" y1="2" x2="16" y2="6"/>
                    <line x1="8"  y1="2" x2="8"  y2="6"/>
                    <line x1="3"  y1="10" x2="21" y2="10"/>
                </svg>
                Dados de Pedidos
            </a>
            <a href="./dados_itens.php" class="choice-btn" style="flex-direction:row;justify-content:flex-start;gap:16px;text-align:left;">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="2" y="7" width="20" height="14" rx="2"/>
                    <path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
                </svg>
                Dados de Itens
            </a>
            <a href="./dados_fotos.php" class="choice-btn" style="flex-direction:row;justify-content:flex-start;gap:16px;text-align:left;">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="3" width="18" height="18" rx="2"/>
                    <circle cx="8.5" cy="8.5" r="1.5"/>
                    <polyline points="21 15 16 10 5 21"/>
                </svg>
                Dados de Fotos
            </a>
        </div>

        <button class="choice-cancel" onclick="closeDadosModal()">Cancelar</button>
    </div>
</div>

<!-- ══════ MODAL: Controle de Categorias ══════ -->
<div class="choice-overlay" id="catModal" onclick="if(event.target===this)closeCatModal()">
    <div class="choice-modal" role="dialog" aria-modal="true">
        <h2 class="choice-title">Controle de Categorias</h2>
        <p class="choice-subtitle">Escolha qual tipo de categoria deseja gerenciar:</p>

        <div class="choice-btns">
            <a href="./categoria_itens.php" class="choice-btn">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="2" y="7" width="20" height="14" rx="2"/>
                    <path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
                </svg>
                Categorias de<br>produtos
            </a>
            <a href="./categoria_turma.php" class="choice-btn">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
                    <circle cx="9" cy="7" r="4"/>
                    <path d="M23 21v-2a4 4 0 0 0-3-3.87"/>
                    <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                </svg>
                Categorias de<br>turmas
            </a>
        </div>

        <button class="choice-cancel" onclick="closeCatModal()">Cancelar</button>
    </div>
</div>

<script>
    function openDadosModal()  { document.getElementById('dadosModal').classList.add('open'); }
    function closeDadosModal() { document.getElementById('dadosModal').classList.remove('open'); }
    function openCatModal()    { document.getElementById('catModal').classList.add('open'); }
    function closeCatModal()   { document.getElementById('catModal').classList.remove('open'); }
    document.addEventListener('keydown', e => { if (e.key === 'Escape') { closeDadosModal(); closeCatModal(); } });
</script>

</body>
</html>
