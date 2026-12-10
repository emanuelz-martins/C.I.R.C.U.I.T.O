<?php
require_once '../includes/auth_check.php';
checkAccess(['admin']);
unset($_SESSION['admin_visualizacao'], $_SESSION['carrinho_demonstracao']);
$_SESSION['csrf_visualizacao_admin'] ??= bin2hex(random_bytes(32));

require_once '../../src/config/database.php';

$page_title = 'C.I.R.C.U.I.T.O.';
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

    /* Usuários bloqueados (banidos, bloqueados manualmente ou com empréstimo em atraso) */
    $pedidoCols = $getCols($pdo, 'Pedido');
    $statusCol = in_array('status_pedido', $pedidoCols, true)
        ? 'status_pedido'
        : (in_array('status', $pedidoCols, true) ? 'status' : null);
    $devolucaoCol = in_array('data_devolucao_prevista', $pedidoCols, true) ? 'data_devolucao_prevista' : null;
    $hoje = (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');

    $condicoesBloq = [];
    $paramsBloq = [];
    if ($bloqueadoCol !== null) {
        $condicoesBloq[] = 'u.bloqueado = 1';
    }
    if (in_array('pre_bloqueado_manual', $usuarioCols, true)) {
        $condicoesBloq[] = 'u.pre_bloqueado_manual = 1';
    }
    if ($statusCol !== null) {
        $condAtraso = "p.{$statusCol} = 'em-atraso'";
        if ($devolucaoCol !== null) {
            $condAtraso .= " OR (p.{$statusCol} IN ('em-andamento','renovacao-solicitada') AND p.{$devolucaoCol} IS NOT NULL AND DATE(p.{$devolucaoCol}) < :hoje_atraso)";
            $paramsBloq['hoje_atraso'] = $hoje;
        }
        $condicoesBloq[] = "EXISTS (SELECT 1 FROM Pedido p WHERE p.id_user = u.id_user AND ({$condAtraso}))";
    }
    if (!empty($condicoesBloq)) {
        $stmtBloq = $pdo->prepare('SELECT COUNT(*) AS total FROM Usuario u WHERE ' . implode(' OR ', $condicoesBloq));
        $stmtBloq->execute($paramsBloq);
        $usuarios_bloqueados = (int) ($stmtBloq->fetch()['total'] ?? 0);
    }

    $db_ok = true;
} catch (Throwable) {
    /* BD indisponível */
}
?>

<style>
    html, body {
        min-height: 100%;
    }

    body {
        display: flex;
        flex-direction: column;
        min-height: 100dvh;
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

    /* ── Redirecionador discreto abaixo das 4 caixas ── */
    .visualizar-bar {
        margin-top: 22px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        flex-wrap: wrap;
        padding: 14px 20px;
        border-radius: 14px;
        background-color: var(--bg-superficie);
        border: 1px solid var(--borda-card);
    }

    .visualizar-bar-info {
        display: flex;
        align-items: center;
        gap: 12px;
        min-width: 0;
    }

    .visualizar-bar-icon {
        width: 36px;
        height: 36px;
        border-radius: 10px;
        background-color: var(--bg-controle);
        color: var(--texto-secundario);
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }

    .visualizar-bar-icon svg {
        width: 18px;
        height: 18px;
    }

    .visualizar-bar-text {
        min-width: 0;
    }

    .visualizar-bar-title {
        font-size: 0.9rem;
        font-weight: 700;
        color: var(--texto-principal);
        line-height: 1.3;
    }

    .visualizar-bar-desc {
        font-size: 0.8rem;
        color: var(--texto-secundario);
        line-height: 1.4;
        margin-top: 2px;
    }

    .btn-abrir-visualizacao {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 10px 18px;
        border-radius: 10px;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        font-size: 0.86rem;
        font-weight: 600;
        font-family: inherit;
        cursor: pointer;
        white-space: nowrap;
        transition: background-color 0.16s, border-color 0.16s, transform 0.16s;
    }

    .btn-abrir-visualizacao:hover {
        background-color: var(--bg-controle-hover);
        border-color: var(--borda-foco);
    }

    .btn-abrir-visualizacao svg {
        width: 16px;
        height: 16px;
        flex-shrink: 0;
    }

    /* ── Modal de visualização de outros painéis ── */
    .vis-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background-color: var(--overlay-modal);
        z-index: 300;
        align-items: center;
        justify-content: center;
        padding: 18px;
    }

    .vis-overlay.open {
        display: flex;
    }

    .vis-modal {
        width: 100%;
        max-width: 500px;
        background-color: var(--bg-modal);
        border: 1px solid var(--borda-padrao);
        border-radius: 20px;
        padding: 28px;
        display: flex;
        flex-direction: column;
        gap: 18px;
        box-shadow: var(--sombra-modal);
    }

    .vis-modal-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 14px;
    }

    .vis-modal-title {
        font-size: 1.32rem;
        font-weight: 800;
        color: var(--texto-principal);
        line-height: 1.25;
        margin: 0;
    }

    .vis-modal-sub {
        font-size: 0.85rem;
        color: var(--texto-secundario);
        margin-top: 4px;
        line-height: 1.45;
    }

    .vis-close {
        width: 34px;
        height: 34px;
        border-radius: 50%;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        flex-shrink: 0;
        transition: background-color 0.15s;
    }

    .vis-close:hover { background-color: var(--bg-controle-hover); }
    .vis-close svg { width: 16px; height: 16px; }

    .vis-info-box {
        display: flex;
        gap: 14px;
        align-items: flex-start;
        padding: 16px 18px;
        border-radius: 14px;
        background-color: var(--bg-subpainel);
        border: 1px solid var(--borda-card);
        color: var(--texto-medio);
        font-size: 0.9rem;
        line-height: 1.6;
    }

    .vis-info-icon {
        width: 38px;
        height: 38px;
        border-radius: 10px;
        background-color: var(--bg-info-icone);
        color: var(--texto-info-icone);
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }

    .vis-info-icon svg { width: 20px; height: 20px; }
    .vis-info-box p + p { margin-top: 10px; }

    .vis-opcoes {
        display: grid;
        gap: 12px;
    }

    .vis-opcao-form { margin: 0; }

    .vis-opcao-btn {
        width: 100%;
        display: flex;
        align-items: center;
        gap: 14px;
        padding: 16px 18px;
        border-radius: 14px;
        background-color: var(--bg-subpainel);
        border: 1.5px solid var(--borda-padrao);
        color: var(--texto-principal);
        text-align: left;
        font-family: inherit;
        cursor: pointer;
        transition: border-color 0.16s, background-color 0.16s;
    }

    .vis-opcao-btn:hover {
        background-color: var(--bg-controle);
        border-color: var(--borda-foco);
    }

    .vis-opcao-icon {
        width: 42px;
        height: 42px;
        border-radius: 11px;
        background-color: var(--bg-controle);
        color: var(--texto-principal);
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }

    .vis-opcao-icon svg { width: 20px; height: 20px; }

    .vis-opcao-texto {
        display: flex;
        flex-direction: column;
        gap: 3px;
        min-width: 0;
    }

    .vis-opcao-texto strong {
        font-size: 0.95rem;
        font-weight: 700;
        color: var(--texto-principal);
    }

    .vis-opcao-texto span {
        font-size: 0.8rem;
        color: var(--texto-secundario);
        line-height: 1.4;
    }

    .vis-actions {
        display: flex;
        justify-content: flex-end;
        gap: 10px;
        padding-top: 4px;
    }

    .vis-btn-sec,
    .vis-btn-pri {
        padding: 10px 20px;
        border-radius: 10px;
        font-size: 0.88rem;
        font-weight: 600;
        font-family: inherit;
        cursor: pointer;
        transition: background-color 0.15s, border-color 0.15s;
    }

    .vis-btn-sec {
        background: none;
        border: 1.5px solid var(--borda-padrao);
        color: var(--texto-suave);
    }

    .vis-btn-sec:hover {
        border-color: var(--borda-forte);
        color: var(--texto-principal);
    }

    .vis-btn-pri {
        background-color: var(--bg-acao-primaria);
        border: 1.5px solid transparent;
        color: var(--texto-acao-primaria);
        font-weight: 700;
    }

    .vis-btn-pri:hover {
        background-color: var(--bg-acao-primaria-hover);
    }

    .vis-step {
        display: flex;
        flex-direction: column;
        gap: 18px;
    }

    .vis-step[hidden] { display: none; }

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

    /* ── Responsivo ───────────────────────── */
    @media (max-width: 900px) {
        .main {
            justify-content: flex-start;
            padding: 28px 18px 40px;
        }
        .ocorrencia-row { flex-direction: column; gap: 12px; margin-bottom: 28px; }
        .card-emprestimos { min-width: 0; width: 100%; padding: 20px 22px; }
        .card-emprestimos-num { font-size: 2.4rem; }
        .card-stats { flex-direction: column; gap: 18px; align-items: stretch; padding: 20px 22px; }
        .stat-item { gap: 16px; }
        .stat-item + .stat-item { border-left: none; padding-left: 0; border-top: 1px solid var(--borda-padrao); padding-top: 18px; }
        .stat-num { font-size: 2.3rem; }
        .funcionalidades-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .func-card { min-height: 152px; padding: 20px 18px 22px; gap: 18px; border-radius: 14px; }
        .func-icon { width: 42px; height: 42px; }
        .func-icon svg { width: 22px; height: 22px; }
        .func-label { font-size: 1rem; }
        .section-title { font-size: 1.75rem; margin-bottom: 18px; }
        .visualizar-bar { padding: 14px 16px; }
        .btn-abrir-visualizacao { width: 100%; justify-content: center; }
        .vis-modal { padding: 22px 20px; }
    }

    @media (max-width: 340px) {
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
            <span class="card-emprestimos-label"><?= $usuarios_ativos === 1 ? 'usuário<br>ativo' : 'usuários<br>ativos' ?></span>
        </div>

        <!-- Estatísticas -->
        <div class="card-stats">

            <div class="stat-item">
                <span class="stat-num blue"><?= (int) $relatorios_vistos ?></span>
                <span class="stat-label blue"><?= $relatorios_vistos === 1 ? 'relatório para<br>ser visto' : 'relatórios para<br>serem vistos' ?></span>
            </div>

            <div class="stat-item">
                <span class="stat-num red"><?= (int) $usuarios_bloqueados ?></span>
                <span class="stat-label red"><?= $usuarios_bloqueados === 1 ? 'usuário<br>bloqueado' : 'usuários<br>bloqueados' ?></span>
            </div>

        </div>

    </div>

    <!-- ── Acessar funcionalidades ───────────── -->
    <h2 class="section-title">Acessar funcionalidades</h2>

    <div class="funcionalidades-grid">

        <!-- 1. Controlar dados -->
        <a href="./dados_pedido.php" class="func-card">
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
        </a>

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

        <!-- 3. Controlar itens -->
        <a class="func-card" href="../pages_laboratorista/catalogo.php">
            <div class="func-icon">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>
                    <polyline points="3.27 6.96 12 12.01 20.73 6.96"/>
                    <line x1="12" y1="22.08" x2="12" y2="12"/>
                </svg>
            </div>
            <span class="func-label">Controlar<br>itens</span>
        </a>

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

    <!-- ── Redirecionador para visualização de outros painéis ── -->
    <section class="visualizar-bar" aria-label="Visualização de outros painéis">
        <div class="visualizar-bar-info">
            <div class="visualizar-bar-icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                    <circle cx="12" cy="12" r="3"/>
                </svg>
            </div>
            <div class="visualizar-bar-text">
                <p class="visualizar-bar-title">Visualizar outros painéis</p>
                <p class="visualizar-bar-desc">Acesse as interfaces de laboratorista ou aluno para conferência e testes.</p>
            </div>
        </div>
        <button type="button" class="btn-abrir-visualizacao" id="btnAbrirVisualizacao" onclick="abrirModalVisualizacao()">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                <circle cx="12" cy="12" r="3"/>
            </svg>
            <span>Acessar modo de visualização</span>
        </button>
    </section>
</main>

<?php require __DIR__ . '/../includes/sobre_projeto.php'; ?>

<!-- ══════════════════ MODAL: VISUALIZAÇÃO DE OUTROS PAINÉIS ══════════════════ -->
<div class="vis-overlay" id="modalVisualizacao" role="dialog" aria-modal="true" aria-labelledby="visModalTitulo" onclick="if (event.target === this) fecharModalVisualizacao()">
    <div class="vis-modal">
        <!-- Etapa 1: Explicação -->
        <div class="vis-step" id="visEtapaAviso">
            <div class="vis-modal-head">
                <div>
                    <h2 class="vis-modal-title" id="visModalTitulo">Visualização de outros painéis</h2>
                    <p class="vis-modal-sub">Informação sobre este recurso administrativo.</p>
                </div>
                <button type="button" class="vis-close" onclick="fecharModalVisualizacao()" aria-label="Fechar janela">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                </button>
            </div>

            <div class="vis-info-box">
                <span class="vis-info-icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                        <circle cx="12" cy="12" r="3"/>
                    </svg>
                </span>
                <div>
                    <p>Este recurso tem o intuito de apresentar os respectivos painéis dos demais perfis do sistema, possibilitando a conferência das funcionalidades, a demonstração da plataforma e a realização de testes operacionais.</p>
                    <p>Ao prosseguir, você poderá escolher qual interface deseja explorar e retornar ao painel administrativo a qualquer momento.</p>
                </div>
            </div>

            <div class="vis-actions">
                <button type="button" class="vis-btn-sec" onclick="fecharModalVisualizacao()">Cancelar</button>
                <button type="button" class="vis-btn-pri" id="btnVisOk" onclick="mostrarOpcoesVisualizacao()">OK</button>
            </div>
        </div>

        <!-- Etapa 2: Escolha do perfil -->
        <div class="vis-step" id="visEtapaOpcoes" hidden>
            <div class="vis-modal-head">
                <div>
                    <h2 class="vis-modal-title">Escolha o perfil de visualização</h2>
                    <p class="vis-modal-sub">Selecione qual painel você deseja abrir agora.</p>
                </div>
                <button type="button" class="vis-close" onclick="fecharModalVisualizacao()" aria-label="Fechar janela">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                </button>
            </div>

            <div class="vis-opcoes">
                <form method="POST" action="./visualizar.php" class="vis-opcao-form">
                    <input type="hidden" name="csrf_visualizacao_admin" value="<?= htmlspecialchars($_SESSION['csrf_visualizacao_admin'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="visualizacao" value="laboratorista">
                    <button type="submit" class="vis-opcao-btn">
                        <span class="vis-opcao-icon" aria-hidden="true">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                        </span>
                        <span class="vis-opcao-texto">
                            <strong>Entrar como Laboratorista</strong>
                            <span>Acessar pedidos, catálogo, gerenciamento de usuários e emissão de relatórios.</span>
                        </span>
                    </button>
                </form>

                <form method="POST" action="./visualizar.php" class="vis-opcao-form">
                    <input type="hidden" name="csrf_visualizacao_admin" value="<?= htmlspecialchars($_SESSION['csrf_visualizacao_admin'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="visualizacao" value="estudante">
                    <button type="submit" class="vis-opcao-btn">
                        <span class="vis-opcao-icon" aria-hidden="true">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                        </span>
                        <span class="vis-opcao-texto">
                            <strong>Entrar como Aluno</strong>
                            <span>Acessar o catálogo de componentes, o carrinho de solicitações e o acompanhamento de pedidos.</span>
                        </span>
                    </button>
                </form>
            </div>

            <div class="vis-actions">
                <button type="button" class="vis-btn-sec" onclick="fecharModalVisualizacao()">Cancelar</button>
            </div>
        </div>
    </div>
</div>

<script>
    function abrirModalVisualizacao() {
        document.getElementById('visEtapaAviso').hidden = false;
        document.getElementById('visEtapaOpcoes').hidden = true;
        document.getElementById('modalVisualizacao').classList.add('open');
        const okBtn = document.getElementById('btnVisOk');
        if (okBtn) setTimeout(() => okBtn.focus(), 40);
    }

    function mostrarOpcoesVisualizacao() {
        document.getElementById('visEtapaAviso').hidden = true;
        document.getElementById('visEtapaOpcoes').hidden = false;
    }

    function fecharModalVisualizacao() {
        document.getElementById('modalVisualizacao').classList.remove('open');
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') fecharModalVisualizacao();
    });
</script>

</body>
</html>
