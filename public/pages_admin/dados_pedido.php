<?php
require_once '../includes/auth_check.php';
checkAccess(['admin']);

require_once '../../src/config/database.php';
require_once '../../src/services/schema_compat.php';

$page_title = 'Dados de Pedidos';
require_once '../includes/header.php';

$usuarios   = [];
$db_ok      = false;
$nome_admin = $_SESSION['auth_user']['nome'] ?? 'Administrador';

try {
    $pdo = db();

    garantirColunasTabela($pdo, 'Notificacao', [
        'tipo'      => "VARCHAR(20) NOT NULL DEFAULT 'automatica'",
        'humor'     => 'VARCHAR(10) NULL DEFAULT NULL',
        'id_pedido' => 'INT NULL',
    ]);

    $atorId = (int) ($_SESSION['auth_user']['id'] ?? 0);
    $stmt = $pdo->prepare("
        SELECT id_user, nome, tipo_perfil, bloqueado
        FROM Usuario
        WHERE tipo_perfil IN ('estudante','laboratorista')
          AND id_user <> :ator_id
        ORDER BY CASE WHEN tipo_perfil = 'estudante' THEN 0 ELSE 1 END, nome ASC, id_user ASC
    ");
    $stmt->execute(['ator_id' => $atorId]);
    $usuarios = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $db_ok = true;
} catch (Throwable) {}
?>

<link rel="stylesheet" href="../assets/css/pedido-calendario-preview.css?v=2">
<style>
    .main {
        padding: 48px 48px 80px;
        max-width: 1200px;
        margin: 0 auto;
    }

    .breadcrumb {
        display: flex;
        align-items: center;
        gap: 8px;
        margin-bottom: 28px;
        font-size: 0.85rem;
        color: var(--texto-secundario);
    }
    .breadcrumb a { color: var(--texto-secundario); text-decoration: none; transition: color .15s; }
    .breadcrumb a:hover { color: var(--texto-principal); }
    .breadcrumb span { color: var(--texto-placeholder); }

    .page-title {
        font-size: 2rem;
        font-weight: 800;
        color: var(--texto-principal);
        margin-bottom: 32px;
    }

    .search-bar { position: relative; margin-bottom: 20px; }
    .search-bar input {
        width: 100%;
        padding: 12px 44px 12px 18px;
        background: var(--bg-modal);
        border: 1.5px solid var(--borda-padrao);
        border-radius: 10px;
        color: var(--texto-principal);
        font-size: 0.95rem;
        outline: none;
        transition: border-color .2s;
    }
    .search-bar input::placeholder { color: var(--texto-placeholder); }
    .search-bar input:focus { border-color: var(--borda-forte); }
    .search-bar svg {
        position: absolute;
        right: 14px;
        top: 50%;
        transform: translateY(-50%);
        color: var(--texto-placeholder);
        width: 18px; height: 18px;
        pointer-events: none;
    }

    .table-card {
        background: var(--bg-superficie-tabela);
        border: 1.5px solid var(--borda-card);
        border-radius: 16px;
        overflow: visible;
    }

    .table-header {
        display: grid;
        grid-template-columns: 1fr 160px 60px;
        padding: 12px 20px;
        background: var(--bg-subpainel);
        border-bottom: 1px solid var(--borda-card);
        font-size: 0.78rem;
        font-weight: 700;
        color: var(--texto-auxiliar);
        text-transform: uppercase;
        letter-spacing: .05em;
    }

    .user-row {
        display: grid;
        grid-template-columns: 1fr 160px 60px;
        align-items: center;
        padding: 14px 20px;
        border-bottom: 1px solid var(--borda-sutil);
        transition: background .15s;
    }
    .user-row:last-child { border-bottom: none; }
    .user-row:hover { background: var(--bg-cabecalho-tabela); }

    .user-name { font: inherit; font-size: 0.95rem; font-weight: 600; color: var(--texto-principal); background: none; border: none; padding: 0; text-align: left; cursor: pointer; }
    .user-name:focus-visible { outline: 2px solid var(--cor-primaria); outline-offset: 4px; border-radius: 3px; }

    .badge {
        display: inline-flex;
        align-items: center;
        padding: 3px 10px;
        border-radius: 20px;
        font-size: 0.75rem;
        font-weight: 600;
    }
    .badge-estudante     { background: var(--bg-info-badge); color: var(--texto-info); }
    .badge-laboratorista { background: var(--bg-sucesso-badge); color: var(--texto-sucesso); }
    .badge-bloqueado     { background: var(--bg-erro-sutil); color: var(--cor-erro-claro); }

    .dot-menu-wrap { position: relative; display: flex; justify-content: flex-end; z-index: 120; }
    .dot-btn {
        background: none;
        border: none;
        color: var(--texto-auxiliar);
        cursor: pointer;
        padding: 6px;
        border-radius: 6px;
        display: flex;
        align-items: center;
        transition: background .15s, color .15s;
    }
    .dot-btn:hover { background: var(--bg-controle); color: var(--texto-principal); }
    .dot-btn svg { width: 18px; height: 18px; }

    .dot-dropdown {
        display: none;
        position: absolute;
        top: calc(100% + 4px);
        right: 0;
        background: var(--bg-modal);
        border: 1px solid var(--borda-padrao);
        border-radius: 10px;
        min-width: 200px;
        box-shadow: var(--sombra-dropdown);
        z-index: 999;
        overflow: hidden;
    }
    .dot-dropdown.open { display: block; }
    .dot-dropdown button {
        display: flex;
        align-items: center;
        gap: 10px;
        width: 100%;
        padding: 12px 16px;
        background: none;
        border: none;
        color: var(--texto-principal);
        font-size: 0.9rem;
        cursor: pointer;
        text-align: left;
        transition: background .15s;
        border-bottom: 1px solid var(--borda-card);
    }
    .dot-dropdown button:last-child { border-bottom: none; }
    .dot-dropdown button:hover { background: var(--bg-controle); }
    .dot-dropdown button svg { width: 16px; height: 16px; color: var(--texto-suave); flex-shrink: 0; }
    .dot-dropdown button.danger { color: var(--cor-erro-claro); }
    .dot-dropdown button.danger svg { color: var(--cor-erro-claro); }
    .dot-dropdown button.contact { color: var(--texto-info); }
    .dot-dropdown button.contact svg { color: var(--texto-info); }
    .dot-dropdown button:disabled {
        opacity: 0.45;
        cursor: not-allowed;
        color: var(--texto-auxiliar);
    }
    .dot-dropdown button:disabled svg { color: var(--texto-auxiliar); }
    .dot-dropdown button:disabled:hover { background: none; }

    /* Painel de pedidos */
    #pedidosPanel { display: none; margin-top: 4px; }
    #pedidosPanel.open { display: block; }

    .panel-header {
        display: flex;
        align-items: center;
        gap: 12px;
        margin-bottom: 20px;
    }
    .panel-back-btn {
        background: none;
        border: none;
        color: var(--texto-secundario);
        cursor: pointer;
        display: flex;
        align-items: center;
        gap: 6px;
        font-size: 0.88rem;
        padding: 6px 10px;
        border-radius: 8px;
        transition: background .15s, color .15s;
    }
    .panel-back-btn:hover { background: var(--bg-modal); color: var(--texto-principal); }
    .panel-back-btn svg { width: 16px; height: 16px; }

    .panel-title { font-size: 1.3rem; font-weight: 700; color: var(--texto-principal); }

    .pedidos-header {
        display: grid;
        grid-template-columns: 60px 150px 110px 145px minmax(180px, 1fr) 100px 50px;
        padding: 12px 20px;
        background: var(--bg-subpainel);
        border-bottom: 1px solid var(--borda-card);
        font-size: 0.78rem;
        font-weight: 700;
        color: var(--texto-auxiliar);
        text-transform: uppercase;
        letter-spacing: .05em;
    }

    .pedido-row {
        display: grid;
        grid-template-columns: 60px 150px 110px 145px minmax(180px, 1fr) 100px 50px;
        align-items: center;
        padding: 14px 20px;
        border-bottom: 1px solid var(--borda-sutil);
        transition: background .15s;
        cursor: pointer;
    }
    .pedido-row:last-child { border-bottom: none; }
    .pedido-row:hover { background: var(--bg-hover-linha); }
    .pedido-row:focus-visible { outline: 2px solid var(--borda-destaque); outline-offset: -2px; }

    .pedido-id { font-size: 0.88rem; font-weight: 700; color: var(--texto-suave); }
    .pedido-status {
        display: inline-flex;
        align-items: center;
        padding: 3px 10px;
        border-radius: 20px;
        font-size: 0.75rem;
        font-weight: 600;
    }
    .status-pendente,
    .status-enviado      { background:var(--status-enviado-bg); color:var(--status-enviado-texto); }
    .status-separacao    { background:var(--status-separacao-bg); color:var(--status-separacao-texto); }
    .status-pronto,
    .status-renovacao    { background:var(--status-pronto-bg); color:var(--status-pronto-texto); }
    .status-andamento    { background:var(--status-andamento-bg); color:var(--status-andamento-texto); }
    .status-finalizado   { background:var(--status-finalizado-bg); color:var(--status-finalizado-texto); }
    .status-negado,
    .status-cancelado,
    .status-atraso       { background:var(--status-cancelado-bg); color:var(--status-cancelado-texto); }
    .status-default      { background:var(--status-enviado-bg); color:var(--status-enviado-texto); }

    .pedido-data { font-size: 0.85rem; color: var(--texto-secundario); overflow-wrap: anywhere; }

    .relatorio-badge {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        font-size: 0.78rem;
        font-weight: 600;
        padding: 3px 10px;
        border-radius: 20px;
    }
    .relatorio-sim { background:var(--bg-sucesso-badge); color:var(--cor-sucesso); }
    .relatorio-nao { background:var(--bg-alerta-badge); color:var(--cor-laranja); }

    .loading-row { text-align:center; padding:40px; color:var(--texto-placeholder); font-size:.9rem; }

    .empty-state {
        text-align:center;
        padding:60px 20px;
        color:var(--texto-placeholder);
        font-size:.95rem;
    }
    .empty-state svg { width:48px; height:48px; margin-bottom:16px; color:var(--icone-vazio); display:block; margin-left:auto; margin-right:auto; }

    /* Modais */
    .overlay {
        display: none;
        position: fixed;
        inset: 0;
        background: var(--overlay-modal);
        z-index: 300;
        align-items: center;
        justify-content: center;
    }
    .overlay.open { display: flex; }
    .modal {
        background: var(--bg-modal);
        border: 1px solid var(--borda-padrao);
        border-radius: 20px;
        padding: 36px;
        width: 100%;
        max-width: 500px;
        display: flex;
        flex-direction: column;
        gap: 18px;
    }
    .modal-title { font-size: 1.3rem; font-weight: 800; color: var(--texto-principal); }
    .modal-sub   { font-size: 0.88rem; color: var(--texto-secundario); margin-top: -10px; }

    .modal textarea {
        width: 100%;
        padding: 12px 16px;
        background: var(--bg-subpainel);
        border: 1.5px solid var(--borda-padrao);
        border-radius: 10px;
        color: var(--texto-principal);
        font-size: 0.9rem;
        resize: none;
        height: 136px;
        min-height: 136px;
        max-height: 136px;
        overflow-y: auto;
        outline: none;
        transition: border-color .2s;
        font-family: inherit;
    }
    .modal textarea:focus { border-color: var(--borda-forte); }
    .modal textarea::placeholder { color: var(--texto-placeholder); }

    .modal-info {
        background: var(--bg-subpainel);
        border: 1px solid var(--borda-card);
        border-radius: 10px;
        padding: 14px 16px;
        font-size: 0.88rem;
        line-height: 1.6;
        color: var(--texto-medio);
    }
    .modal-info strong { color: var(--texto-principal); }
    .info-ok   { color: var(--cor-sucesso); }
    .info-warn { color: var(--cor-laranja); }

    .char-counter { font-size:.78rem; color:var(--texto-placeholder); text-align:right; margin-top:-10px; }

    .modal-btns { display:flex; gap:12px; justify-content:flex-end; }
    .btn-cancel {
        padding:10px 22px;
        background:none;
        border:1.5px solid var(--borda-padrao);
        border-radius:10px;
        color:var(--texto-suave);
        font-size:.9rem;
        cursor:pointer;
        transition:border-color .15s,color .15s;
    }
    .btn-cancel:hover { border-color:var(--borda-forte); color:var(--texto-principal); }
    .pedidos-lab-acoes { display:flex; flex-wrap:wrap; align-items:center; gap:8px; margin:0 0 14px; }
    .pedidos-lab-acoes[hidden] { display:none; }
    .pedidos-lab-acoes .btn-cancel[aria-pressed="true"] { background:var(--bg-acao-primaria); color:var(--texto-acao-primaria); }
    .pedidos-lab-acoes .consultar-relatorios { margin-inline-start:auto; }
    .pedidos-relatorios-dialog { width:min(420px, calc(100% - 32px)); margin:auto; padding:24px; border:1px solid var(--borda-controle); border-radius:16px; color:var(--texto-principal); background:var(--bg-superficie); }
    .pedidos-relatorios-dialog::backdrop { background:var(--overlay-modal); }
    .pedidos-relatorios-dialog p { margin:8px 0 18px; color:var(--texto-secundario); overflow-wrap:anywhere; }
    .pedidos-relatorios-dialog dl { margin:0 0 20px; }
    .pedidos-relatorios-dialog dl div { display:flex; justify-content:space-between; gap:12px; padding:9px 0; border-bottom:1px solid var(--borda-sutil); }
    .pedidos-relatorios-dialog dd { margin:0; font-weight:700; }
    .pedido-acoes-historico { list-style:none; display:grid; gap:8px; margin:0; padding:0; }
    .pedido-acoes-historico li { padding:10px 12px; border:1px solid var(--borda-sutil); border-radius:8px; overflow-wrap:anywhere; }
    .pedido-acoes-historico small, .pedido-acoes-vazio { color:var(--texto-secundario); }
    .pedido-acoes-historico p { margin:3px 0 0; }
    .btn-primary {
        padding:10px 22px;
        background:var(--cor-primaria);
        border:none;
        border-radius:10px;
        color:#ffffff;
        font-size:.9rem;
        font-weight:600;
        cursor:pointer;
        transition:background .15s;
    }
    .btn-primary:hover { background:var(--cor-primaria-hover); }
    .btn-primary:disabled { background:var(--cor-primaria-desabilitada); cursor:not-allowed; opacity:.6; }
    .btn-danger {
        padding:10px 22px;
        background:var(--cor-erro-forte);
        border:none;
        border-radius:10px;
        color:#ffffff;
        font-size:.9rem;
        font-weight:600;
        cursor:pointer;
        transition:background .15s;
    }
    .btn-danger:hover { background:var(--cor-erro-hover); }
    .btn-danger:disabled { opacity:.6; cursor:not-allowed; }
    .btn-contatar-lab {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 10px 18px;
        background: var(--cor-primaria);
        border: none;
        border-radius: 10px;
        color: #ffffff;
        font-size: .88rem;
        font-weight: 600;
        cursor: pointer;
        font-family: inherit;
        transition: background .15s, opacity .15s;
    }
    .btn-contatar-lab svg { width: 15px; height: 15px; flex-shrink: 0; }
    .btn-contatar-lab:hover:not(:disabled) { background: var(--cor-primaria-hover); }
    .btn-contatar-lab:disabled {
        background: var(--bg-controle);
        color: var(--texto-auxiliar);
        border: 1px solid var(--borda-padrao);
        cursor: not-allowed;
        opacity: .6;
    }
    .overlay.overlay-top { z-index: 340; }
    .contato-erro {
        margin: -8px 0 0;
        font-size: .82rem;
        color: var(--cor-erro-claro);
        min-height: 18px;
    }
    .contato-erro:empty { display: none; }

    @keyframes fadeUp { from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:none} }

    /* Modal Detalhes do Pedido (Admin) */
    body.preview-pedido-aberto { overflow: hidden; }
    .preview-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background-color: var(--overlay-modal);
        z-index: 310;
        align-items: center;
        justify-content: center;
        padding: 20px;
    }
    .preview-overlay.open { display: flex; }
    .preview-box {
        background-color: var(--bg-superficie-tabela);
        border: 1px solid var(--borda-padrao);
        border-radius: 22px;
        width: 100%;
        max-width: 660px;
        max-height: calc(100vh - 40px);
        max-height: calc(100dvh - 40px);
        overflow: hidden;
        display: flex;
        flex-direction: column;
    }
    .preview-header {
        display: flex;
        flex-direction: column;
        align-items: stretch;
        gap: 18px;
        padding: 24px;
        border-bottom: 1px solid var(--borda-card);
        background-color: var(--bg-subpainel);
        flex-shrink: 0;
    }
    .preview-title-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
    }
    .preview-eyebrow {
        font-size: 0.78rem;
        color: var(--texto-suave);
        margin: 0 0 5px;
    }
    .preview-title {
        font-size: 1.3rem;
        font-weight: 800;
        color: var(--texto-principal);
        margin: 0;
    }
    .preview-requester {
        display: flex;
        align-items: center;
        gap: 14px;
        min-width: 0;
    }
    .preview-requester-info { min-width: 0; }
    .preview-avatar {
        width: 48px;
        height: 48px;
        border-radius: 50%;
        object-fit: cover;
        border: 2px solid var(--borda-controle);
        background-color: var(--bg-controle);
        flex-shrink: 0;
    }
    .preview-avatar-placeholder {
        width: 48px;
        height: 48px;
        border-radius: 50%;
        background-color: var(--bg-controle);
        border: 2px solid var(--borda-controle);
        display: flex;
        align-items: center;
        justify-content: center;
        color: var(--texto-auxiliar);
        flex-shrink: 0;
    }
    .preview-nome {
        font-size: 1rem;
        font-weight: 700;
        color: var(--texto-principal);
        margin: 0;
        overflow-wrap: anywhere;
    }
    .preview-cadastro {
        color: var(--texto-suave);
        font-size: 0.8rem;
        margin: 4px 0 0;
        overflow-wrap: anywhere;
    }
    #modalDetalhesPedido [hidden] { display: none !important; }
    .preview-body {
        min-height: 0;
        padding: 24px;
        overflow-y: auto;
        overscroll-behavior: contain;
        scrollbar-width: thin;
        scrollbar-color: var(--borda-foco) var(--bg-superficie-tabela);
    }
    .preview-section + .preview-section {
        border-top: 1px solid var(--borda-padrao);
        padding-top: 22px;
        margin-top: 22px;
    }
    .preview-subtitle {
        font-size: 0.75rem;
        font-weight: 700;
        color: var(--texto-secundario);
        text-transform: uppercase;
        letter-spacing: 0.06em;
        margin: 0 0 14px;
    }
    .preview-summary {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 18px 24px;
        margin: 0;
    }
    .preview-summary dt { color: var(--texto-suave); font-size: 0.79rem; margin-bottom: 6px; }
    .preview-summary dd { color: var(--texto-forte); font-size: 0.9rem; line-height: 1.5; margin: 0; overflow-wrap: anywhere; }
    .preview-section-heading { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; }
    .preview-item-count { color: var(--texto-suave); font-size: 0.78rem; text-align: right; }
    .preview-items-list { display: flex; flex-direction: column; gap: 10px; }
    .preview-item {
        display: flex;
        align-items: center;
        gap: 14px;
        background-color: var(--bg-cabecalho-tabela);
        border: 1px solid var(--borda-padrao);
        border-radius: 12px;
        padding: 12px 14px;
    }
    .preview-item-img {
        width: 50px;
        height: 50px;
        border-radius: 8px;
        object-fit: cover;
        background-color: var(--bg-controle);
        flex-shrink: 0;
    }
    .preview-item-placeholder {
        width: 50px;
        height: 50px;
        border-radius: 8px;
        background-color: var(--bg-controle);
        display: flex;
        align-items: center;
        justify-content: center;
        color: var(--texto-placeholder);
        flex-shrink: 0;
    }
    .preview-item-info { flex: 1; min-width: 0; }
    .preview-item-nome { font-size: 0.9rem; font-weight: 600; color: var(--texto-principal); margin: 0; overflow-wrap: anywhere; }
    .preview-item-qtd { font-size: 0.8rem; color: var(--texto-suave); margin: 5px 0 0; }
    .preview-msg-box {
        background-color: var(--bg-cabecalho-tabela);
        border: 1px solid var(--borda-padrao);
        border-radius: 10px;
        padding: 14px;
        color: var(--texto-medio);
        font-size: 0.88rem;
        line-height: 1.6;
        white-space: pre-wrap;
        word-break: break-word;
    }
    .preview-atraso-alert {
        padding: 12px 14px;
        border-radius: 12px;
        border: 1px solid var(--borda-erro);
        background-color: var(--bg-erro-card);
        color: var(--texto-erro);
        font-size: 0.85rem;
        font-weight: 700;
        margin-bottom: 18px;
    }
    .admin-relatorio-box {
        border-radius: 12px;
        padding: 14px 16px;
        font-size: 0.86rem;
        line-height: 1.55;
        display: flex;
        flex-direction: column;
        gap: 10px;
    }
    .admin-relatorio-box.ok {
        background-color: var(--bg-sucesso-sutil);
        border: 1px solid var(--borda-sucesso);
        color: var(--texto-sucesso);
    }
    .admin-relatorio-box.pendente {
        background-color: var(--bg-alerta-sutil);
        border: 1px solid var(--borda-alerta);
        color: var(--texto-alerta);
    }
    .admin-relatorio-list {
        display: flex;
        flex-direction: column;
        gap: 8px;
    }
    .admin-relatorio-item {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        padding: 10px 12px;
        border-radius: 10px;
        background-color: var(--bg-superficie);
        border: 1px solid var(--borda-padrao);
        color: var(--texto-medio);
        font-size: 0.82rem;
    }
    .admin-relatorio-item strong { color: var(--texto-principal); }
    .admin-relatorio-link {
        color: var(--link-cor);
        font-weight: 700;
        text-decoration: none;
        white-space: nowrap;
    }
    .admin-relatorio-link:hover { text-decoration: underline; }
    .preview-close {
        display: flex;
        justify-content: flex-end;
        align-items: center;
        gap: 10px;
        padding: 16px 24px;
        border-top: 1px solid var(--borda-padrao);
        background: var(--bg-subpainel);
        flex-shrink: 0;
    }

    .pedido-field-label { display: none; }

    @media(max-width:900px) {
        .main { padding: 28px 16px 60px; }
        .page-title { font-size: 1.7rem; margin-bottom: 22px; }
        .breadcrumb { margin-bottom: 16px; }
        .pedidos-header,
        .pedido-row { grid-template-columns:50px 125px 95px 120px minmax(130px, 1fr) 80px 45px; }
    }
    @media(max-width:760px) {
        .table-header,
        .user-row {
            grid-template-columns: minmax(0, 1fr) auto 40px;
            gap: 10px;
            padding: 12px 14px;
        }
        .user-name { overflow-wrap: anywhere; font-size: 0.92rem; }
        .pedidos-header { display: none; }
        .pedido-row {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px 14px;
            padding: 16px;
            align-items: start;
        }
        .pedido-row .pedido-col-id { grid-column: 1; grid-row: 1; display: flex; align-items: center; gap: 8px; }
        .pedido-row .pedido-col-status { grid-column: 1 / -1; grid-row: 2; }
        .pedido-row .pedido-col-menu { grid-column: 2; grid-row: 1; justify-self: end; }
        .pedido-row .pedido-col-criado,
        .pedido-row .pedido-col-devolucao,
        .pedido-row .pedido-col-pessoa,
        .pedido-row .pedido-col-relatorio {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            gap: 3px;
        }
        .pedido-field-label {
            display: block;
            font-size: 0.7rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--texto-auxiliar);
        }
        .panel-header { flex-wrap: wrap; gap: 8px; }
        .panel-title { font-size: 1.12rem; overflow-wrap: anywhere; }
    }
    @media(max-width:540px) {
        .modal { margin: 16px; padding: 24px 20px; max-height: calc(100dvh - 32px); overflow-y: auto; }
        .modal-btns { flex-wrap: wrap; }
        .modal-btns button { flex: 1 1 120px; }
        .preview-overlay { padding: 12px; }
        .preview-box { max-height: calc(100dvh - 24px); border-radius: 18px; }
        .preview-header, .preview-body { padding: 18px; }
        .preview-close { padding: 14px 18px; }
        .preview-summary { grid-template-columns: 1fr; gap: 14px; }
    }
</style>
</head>
<body>

<!-- ══ NAVBAR ══ -->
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
    function toggleDropdown() { document.getElementById('navUser').classList.toggle('open'); }
    document.addEventListener('click', e => {
        const n = document.getElementById('navUser');
        if (!n.contains(e.target)) n.classList.remove('open');
    });
</script>

<!-- ══ CONTEÚDO ══ -->
<main class="main">

    <nav class="breadcrumb">
        <a href="./index.php">Dashboard</a>
        <span>›</span>
        <span>Dados de Pedidos</span>
    </nav>

    <h1 class="page-title">Dados de Pedidos</h1>

    <?php if (!$db_ok): ?>
        <div style="background:var(--bg-erro-sutil);border:1px solid var(--borda-erro);border-radius:12px;padding:16px 20px;color:var(--cor-erro-claro);font-size:.9rem;">
            Banco de dados indisponível no momento.
        </div>
    <?php else: ?>

    <!-- Busca -->
    <div class="search-bar">
        <input type="text" id="searchInput" placeholder="Buscar usuário pelo nome…" oninput="filtrarUsuarios(this.value)">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
        </svg>
    </div>

    <!-- Lista de usuários -->
    <div class="table-card" id="usersTable">
        <div class="table-header">
            <span>Nome</span>
            <span>Tipo</span>
            <span></span>
        </div>

        <?php foreach ($usuarios as $u): ?>
        <?php
            $tipo = $u['tipo_perfil'];
            $bloq = (int) $u['bloqueado'];
            if ($bloq) {
                $badge = '<span class="badge badge-bloqueado">Bloqueado</span>';
            } elseif ($tipo === 'estudante') {
                $badge = '<span class="badge badge-estudante">Estudante</span>';
            } else {
                $badge = '<span class="badge badge-laboratorista">Laboratorista</span>';
            }
        ?>
        <div class="user-row" data-nome="<?= htmlspecialchars(mb_strtolower($u['nome'], 'UTF-8'), ENT_QUOTES, 'UTF-8') ?>">
            <button type="button" class="user-name" onclick="abrirPedidos(<?= (int)$u['id_user'] ?>, <?= htmlspecialchars(json_encode($u['nome'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>, <?= $u['tipo_perfil'] === 'laboratorista' ? 'true' : 'false' ?>)"><?= htmlspecialchars($u['nome']) ?></button>
            <span><?= $badge ?></span>
            <div class="dot-menu-wrap">
                <button class="dot-btn" onclick="toggleUserMenu(event, <?= (int)$u['id_user'] ?>)" title="Opções">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="5" r="1"/><circle cx="12" cy="12" r="1"/>
                        <circle cx="12" cy="19" r="1"/>
                    </svg>
                </button>
                <div class="dot-dropdown" id="userMenu-<?= (int)$u['id_user'] ?>">
                    <button onclick="abrirPedidos(<?= (int)$u['id_user'] ?>, <?= htmlspecialchars(json_encode($u['nome'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>, <?= $u['tipo_perfil'] === 'laboratorista' ? 'true' : 'false' ?>)">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="4" width="18" height="18" rx="2"/>
                            <line x1="16" y1="2" x2="16" y2="6"/>
                            <line x1="8"  y1="2" x2="8"  y2="6"/>
                            <line x1="3"  y1="10" x2="21" y2="10"/>
                        </svg>
                        Consultar Pedidos
                    </button>
                </div>
            </div>
        </div>
        <?php endforeach; ?>

        <?php if (empty($usuarios)): ?>
        <div class="empty-state">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                <circle cx="12" cy="7" r="4"/>
            </svg>
            <p>Nenhum usuário cadastrado.</p>
        </div>
        <?php endif; ?>
    </div>

    <!-- Painel de pedidos -->
    <div id="pedidosPanel">
        <div class="panel-header">
            <button class="panel-back-btn" onclick="fecharPainel()">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="19" y1="12" x2="5" y2="12"/>
                    <polyline points="12 19 5 12 12 5"/>
                </svg>
                Voltar
            </button>
            <h2 class="panel-title" id="panelTitle">Pedidos</h2>
        </div>
        <div class="pedidos-lab-acoes" id="pedidosLabAcoes" hidden>
            <button type="button" class="btn-cancel" data-filtro-atendimento="encerrados" aria-pressed="true" onclick="filtrarAtendimentos('encerrados')">Encerrados pelo laboratorista</button>
            <button type="button" class="btn-cancel" data-filtro-atendimento="atendidos" aria-pressed="false" onclick="filtrarAtendimentos('atendidos')">Todos os atendidos</button>
            <button type="button" class="btn-cancel" data-filtro-atendimento="compartilhados" aria-pressed="false" onclick="filtrarAtendimentos('compartilhados')">Abertos a todos <span id="totalPedidosCompartilhados"></span></button>
            <button type="button" class="btn-cancel consultar-relatorios" onclick="consultarRelatoriosLaboratorista()">Consultar relatórios</button>
        </div>

        <div class="table-card">
            <div class="pedidos-header">
                <span>ID</span>
                <span>Status</span>
                <span>Criado em</span>
                <span>Devolução prevista</span>
                <span id="pedidoPessoaHeader">Lab. responsável</span>
                <span>Relatório</span>
                <span></span>
            </div>
            <div id="pedidosBody">
                <div class="loading-row">Carregando…</div>
            </div>
        </div>
    </div>

    <?php endif; ?>
</main>

<dialog class="pedidos-relatorios-dialog" id="resumoRelatoriosDialog" aria-labelledby="resumoRelatoriosTitulo">
    <h2 id="resumoRelatoriosTitulo">Relatórios do laboratorista</h2>
    <p id="resumoRelatoriosNome"></p>
    <dl id="resumoRelatoriosNumeros">
        <div><dt>Relatórios gerados</dt><dd id="resumoRelatoriosGerados">0</dd></div>
        <div><dt>Enviados</dt><dd id="resumoRelatoriosEnviados">0</dd></div>
        <div><dt>Rascunhos</dt><dd id="resumoRelatoriosRascunhos">0</dd></div>
    </dl>
    <p id="resumoRelatoriosErro" hidden>O resumo de relatórios está indisponível.</p>
    <form method="dialog" class="modal-btns"><button type="submit" class="btn-cancel" autofocus>Fechar</button></form>
</dialog>

<!-- ══ MODAL: Confirmar Apagar ══ -->
<div class="overlay" id="modalApagar" onclick="if(event.target===this)fecharModalApagar()">
    <div class="modal" role="dialog" aria-modal="true">
        <h2 class="modal-title">Apagar Pedido do Banco de Dados</h2>
        <div class="modal-info">
            <p>Tem certeza que quer apagar este pedido do Banco de Dados?</p>
            <br>
            <p><strong>Pedido #<span id="apagarPedidoId"></span></strong></p>
            <br>
            <p>Verifique se já foi realizado o relatório desse pedido ao lado:</p>
            <p id="apagarRelatorio" style="margin-top:8px;font-weight:600;"></p>
        </div>
        <div class="modal-btns">
            <button class="btn-cancel" onclick="fecharModalApagar()">Cancelar</button>
            <button class="btn-danger" id="btnConfirmarApagar" onclick="confirmarApagar()">Sim, apagar</button>
        </div>
    </div>
</div>

<!-- ══ MODAL: Contatar Laboratorista ══ -->
<div class="overlay overlay-top" id="modalContatarLab" onclick="if(event.target===this)fecharModalContatarLab()">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="contatarLabTitulo">
        <h2 class="modal-title" id="contatarLabTitulo">Contatar laboratorista</h2>
        <p class="modal-sub" id="contatarLabSub">—</p>
        <div>
            <textarea
                id="contatarLabMensagem"
                maxlength="500"
                placeholder="Escreva a orientação ou aviso sobre este pedido…"
                oninput="atualizarContadorContatoLab()"
            ></textarea>
        </div>
        <div class="char-counter" id="contatarLabContador">0/500</div>
        <p class="contato-erro" id="contatarLabErro" role="alert"></p>
        <div class="modal-btns">
            <button type="button" class="btn-cancel" onclick="fecharModalContatarLab()">Cancelar</button>
            <button type="button" class="btn-primary" id="btnEnviarContatoLab" onclick="enviarContatoLab()">Enviar notificação</button>
        </div>
    </div>
</div>

<!-- ══ MODAL: Detalhes do Pedido ══ -->
<div class="preview-overlay" id="modalDetalhesPedido" role="dialog" aria-modal="true" aria-labelledby="detalheTitulo" aria-hidden="true" onclick="if(event.target===this)fecharDetalhesPedido()">
    <div class="preview-box">
        <div class="preview-header">
            <div class="preview-title-row">
                <div>
                    <p class="preview-eyebrow">Detalhes do pedido</p>
                    <h2 class="preview-title" id="detalheTitulo">Pedido</h2>
                </div>
                <div class="preview-status-group">
                    <span class="pedido-status" id="detalheStatus"></span>
                    <button type="button" class="btn-info-finalizado" id="detalheInfoFinalizadoBtn" hidden aria-expanded="false" aria-controls="detalheInfoFinalizadoBox" title="Ver avaliação da devolução" aria-label="Ver avaliação da devolução">i</button>
                </div>
            </div>
            <div class="preview-requester">
                <div id="detalheFoto"></div>
                <div class="preview-requester-info">
                    <p class="preview-eyebrow">Solicitado por</p>
                    <p class="preview-nome" id="detalheNome"></p>
                    <p class="preview-cadastro" id="detalheCadastro" hidden></p>
                </div>
            </div>
        </div>
        <div class="preview-body">
            <div class="info-finalizado-box" id="detalheInfoFinalizadoBox" hidden></div>
            <div class="preview-atraso-alert" id="detalheAtrasoAlert" hidden></div>

            <section class="preview-section" aria-labelledby="detalheRelatorioTitulo">
                <h3 class="preview-subtitle" id="detalheRelatorioTitulo">Relatório do pedido</h3>
                <div id="detalheRelatorioBox"></div>
            </section>

            <section class="preview-section" aria-labelledby="detalheResumoTitulo">
                <h3 class="preview-subtitle" id="detalheResumoTitulo">Resumo do pedido</h3>
                <dl class="preview-summary">
                    <div><dt>Solicitado em</dt><dd id="detalheCriacao"></dd></div>
                    <div><dt>Prazo solicitado</dt><dd id="detalhePrazo"></dd></div>
                    <div><dt>Devolução prevista</dt><dd id="detalheDevolucao"></dd></div>
                    <div><dt>Laboratorista responsável</dt><dd id="detalheResponsavel"></dd></div>
                    <div id="detalheRetiradaPrevistaWrap" hidden><dt>Retirada prevista</dt><dd id="detalheRetiradaPrevista"></dd></div>
                    <div id="detalheRetiradaRealWrap" hidden><dt>Retirado em</dt><dd id="detalheRetiradaReal"></dd></div>
                    <div id="detalheDevolucaoRealWrap" hidden><dt>Devolvido em</dt><dd id="detalheDevolucaoReal"></dd></div>
                </dl>
            </section>

            <section class="preview-section" aria-labelledby="detalheAcoesTitulo">
                <h3 class="preview-subtitle" id="detalheAcoesTitulo">Ações do laboratório</h3>
                <ol class="pedido-acoes-historico" id="detalheAcoes"></ol>
                <p class="pedido-acoes-vazio" id="detalheAcoesVazio">Nenhuma ação do laboratório registrada para este pedido.</p>
            </section>

            <section class="preview-section" id="detalheCalendarioSection" aria-labelledby="detalheCalendarioTitulo" hidden>
                <div class="pedido-cal-head">
                    <h3 class="preview-subtitle" id="detalheCalendarioTitulo" style="margin:0;">Período solicitado</h3>
                    <span class="pedido-cal-pill" id="detalheCalendarioDias"></span>
                </div>
                <div id="detalheCalendario"></div>
            </section>

            <section class="preview-section" aria-labelledby="detalheItensTitulo">
                <div class="preview-section-heading">
                    <h3 class="preview-subtitle" id="detalheItensTitulo">Itens solicitados</h3>
                    <span class="preview-item-count" id="detalheItensTotal"></span>
                </div>
                <div class="preview-items-list" id="detalheItens"></div>
            </section>

            <section class="preview-section" id="detalheJustificativaWrap" aria-labelledby="detalheJustificativaTitulo" hidden>
                <h3 class="preview-subtitle" id="detalheJustificativaTitulo">Motivo do pedido</h3>
                <div id="detalheJustificativa" class="preview-msg-box"></div>
            </section>

            <section class="preview-section" id="detalheObsWrap" aria-labelledby="detalheObsTitulo" hidden>
                <h3 class="preview-subtitle" id="detalheObsTitulo">Observações do pedido</h3>
                <div id="detalheObs" class="preview-msg-box"></div>
            </section>
        </div>
        <div class="preview-close" style="display:flex;align-items:center;justify-content:flex-end;gap:10px;flex-wrap:wrap;">
            <button type="button" class="btn-contatar-lab" id="detalheContatarLabBtn">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
                </svg>
                <span>Contatar laboratorista</span>
            </button>
            <button type="button" class="btn-cancel" id="detalheFecharBtn" onclick="fecharDetalhesPedido()">Fechar</button>
        </div>
    </div>
</div>

<script src="../assets/js/pedido-calendario-preview.js?v=2"></script>
<script>
    let pedidoAtual      = null;
    let pedidoContatoId  = null;
    let usuarioAtualId   = null;
    let usuarioAtualNome = null;
    let usuarioAtualEhLab = false;
    let pedidosDoUsuario = [];
    let resumoRelatoriosLab = null;
    let escopoAtendimento = 'encerrados';
    let consultaPedidos = 0;
    let pedidosCache = new Map();
    let hojeServidor = '';
    let detalheTrigger = null;

    /* Fechar menus ao clicar fora */
    document.addEventListener('click', e => {
        document.querySelectorAll('.dot-dropdown.open').forEach(d => {
            if (!d.parentElement.contains(e.target)) d.classList.remove('open');
        });
    });

    /* Menu 3 pontos do usuário */
    function toggleUserMenu(e, userId) {
        e.stopPropagation();
        const menu = document.getElementById('userMenu-' + userId);
        const isOpen = menu.classList.contains('open');
        document.querySelectorAll('.dot-dropdown.open').forEach(d => d.classList.remove('open'));
        if (!isOpen) menu.classList.add('open');
    }

    /* Filtrar usuários (case- e accent-insensitive) */
    function normalizarTextoBusca(str) {
        return String(str || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim();
    }

    function filtrarUsuarios(q) {
        const q2 = normalizarTextoBusca(q);
        document.querySelectorAll('#usersTable .user-row').forEach(row => {
            const nome = normalizarTextoBusca(row.dataset.nome || '');
            row.style.display = nome.includes(q2) ? '' : 'none';
        });
    }

    /* Abrir painel de pedidos */
    function abrirPedidos(userId, nome, ehLaboratorista) {
        const consulta = ++consultaPedidos;
        document.querySelectorAll('.dot-dropdown.open').forEach(d => d.classList.remove('open'));
        if (usuarioAtualId !== userId) escopoAtendimento = 'encerrados';
        usuarioAtualId   = userId;
        usuarioAtualNome = nome;
        usuarioAtualEhLab = ehLaboratorista;

        document.getElementById('panelTitle').textContent = (ehLaboratorista ? 'Atendimentos de ' : 'Pedidos de ') + nome;
        document.getElementById('pedidosLabAcoes').hidden = true;
        document.getElementById('pedidoPessoaHeader').textContent = ehLaboratorista ? 'Aluno' : 'Lab. responsável';
        document.getElementById('pedidosBody').innerHTML  = '<div class="loading-row">Carregando…</div>';
        const panel = document.getElementById('pedidosPanel');
        panel.style.display = 'block';
        const usersTable = document.getElementById('usersTable');
        if (usersTable) usersTable.style.display = 'none';
        const searchBar = document.querySelector('.search-bar');
        if (searchBar) searchBar.style.display = 'none';
        panel.scrollIntoView({ behavior: 'smooth', block: 'start' });

        fetch('../api/admin_pedidos_usuario.php?id_user=' + userId)
            .then(r => r.json())
            .then(data => {
                if (consulta !== consultaPedidos) return;
                if (!data.ok) { renderErro(data.erro || 'Erro ao carregar pedidos.'); return; }
                usuarioAtualEhLab = data.usuario.tipo_perfil === 'laboratorista';
                usuarioAtualNome = data.usuario.nome;
                hojeServidor = data.hoje || '';
                pedidosDoUsuario = data.pedidos;
                resumoRelatoriosLab = data.resumo_relatorios;
                document.getElementById('panelTitle').textContent = (usuarioAtualEhLab ? 'Atendimentos de ' : 'Pedidos de ') + usuarioAtualNome;
                document.getElementById('pedidoPessoaHeader').textContent = usuarioAtualEhLab ? 'Aluno' : 'Lab. responsável';
                document.getElementById('pedidosLabAcoes').hidden = !usuarioAtualEhLab;
                if (usuarioAtualEhLab) {
                    const totalCompartilhados = pedidosDoUsuario.filter(p => p.disponivel_para_todos).length;
                    document.getElementById('totalPedidosCompartilhados').textContent = totalCompartilhados > 0 ? '(' + totalCompartilhados + ')' : '';
                    filtrarAtendimentos(escopoAtendimento);
                }
                else renderPedidos(pedidosDoUsuario);
            })
            .catch(() => { if (consulta === consultaPedidos) renderErro('Erro de comunicação.'); });
    }

    function filtrarAtendimentos(escopo) {
        escopoAtendimento = escopo;
        document.querySelectorAll('[data-filtro-atendimento]').forEach(botao => {
            botao.setAttribute('aria-pressed', String(botao.dataset.filtroAtendimento === escopo));
        });
        const campo = {
            encerrados: 'encerrado_pelo_laboratorista',
            atendidos: 'atendido_pelo_laboratorista',
            compartilhados: 'disponivel_para_todos',
        }[escopo];
        renderPedidos(pedidosDoUsuario.filter(p => p[campo]), true);
    }

    function consultarRelatoriosLaboratorista() {
        document.getElementById('resumoRelatoriosNome').textContent = usuarioAtualNome;
        document.getElementById('resumoRelatoriosNumeros').hidden = !resumoRelatoriosLab;
        document.getElementById('resumoRelatoriosErro').hidden = Boolean(resumoRelatoriosLab);
        if (resumoRelatoriosLab) {
            const { gerados, enviados } = resumoRelatoriosLab;
            document.getElementById('resumoRelatoriosGerados').textContent = gerados;
            document.getElementById('resumoRelatoriosEnviados').textContent = enviados;
            document.getElementById('resumoRelatoriosRascunhos').textContent = gerados - enviados;
        }
        document.getElementById('resumoRelatoriosDialog').showModal();
    }

    function renderErro(msg) {
        document.getElementById('pedidosBody').innerHTML =
            '<div class="empty-state"><p>' + escaparPedidoHtml(msg) + '</p></div>';
    }

    function statusCssClass(s) {
        const m = {
            'pendente':'status-pendente',
            'enviado':'status-pendente',
            'em-separacao':'status-separacao',
            'pronto-para-retirada':'status-pronto',
            'em-andamento':'status-andamento',
            'finalizado':'status-finalizado',
            'negado':'status-negado',
            'cancelado':'status-cancelado',
            'em-atraso':'status-atraso',
            'renovacao-solicitada':'status-renovacao'
        };
        return m[s] || 'status-default';
    }

    function formatStatus(s) {
        const m = {
            'pendente':'Enviado',
            'enviado':'Enviado',
            'em-separacao':'Em separação',
            'pronto-para-retirada':'Pronto para retirada',
            'em-andamento':'Aguardando devolução',
            'em-atraso':'Em atraso',
            'finalizado':'Devolvido',
            'devolvido':'Devolvido',
            'negado':'Negado',
            'cancelado':'Cancelado',
            'renovacao-solicitada':'Renovação solicitada'
        };
        return m[s] || (s || '—');
    }

    function escaparPedidoHtml(valor) {
        return String(valor ?? '').replace(/[&<>"']/g, caractere => ({'&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'}[caractere]));
    }

    function formatarDataPedido(valor) {
        const partes = String(valor || '').slice(0, 10).match(/^(\d{4})-(\d{2})-(\d{2})$/);
        return partes ? partes[3] + '/' + partes[2] + '/' + partes[1] : '—';
    }

    function formatarDataHoraPedido(valor) {
        const txt = String(valor || '').trim();
        const m = txt.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);
        if (!m) return '—';
        const dataBr = `${m[3]}/${m[2]}/${m[1]}`;
        return m[4] && m[5] ? `${dataBr} às ${m[4]}:${m[5]}` : dataBr;
    }

    function formatarTipoRelatorio(tipo) {
        return {
            emprestimos: 'Empréstimos',
            estoque: 'Estoque',
            gerencial: 'Gerencial',
        }[tipo] || (tipo || 'Relatório');
    }

    function renderPedidos(pedidos, ehLaboratorista = false) {
        pedidosCache = new Map();
        if (!pedidos || pedidos.length === 0) {
            const mensagem = ehLaboratorista ? {
                encerrados: 'Este laboratorista ainda não encerrou pedidos.',
                atendidos: 'Nenhum atendimento registrado para este laboratorista.',
                compartilhados: 'Nenhum pedido está aberto a todos no momento.',
            }[escopoAtendimento] : 'Nenhum pedido encontrado para este usuário.';
            renderErro(mensagem);
            return;
        }

        const html = pedidos.map(p => {
            const sc  = statusCssClass(p.status);
            const sl  = escaparPedidoHtml(formatStatus(p.status));
            const temRelatorio = p.tem_relatorio;
            const rel = temRelatorio
                ? '<span class="relatorio-badge relatorio-sim">✓ Sim</span>'
                : '<span class="relatorio-badge relatorio-nao">✗ Não</span>';
            const fluxoLivre = Number(p.fluxo_livre_laboratoristas) === 1;
            const idLabResp = Number(p.id_laboratorista_responsavel || 0);
            const podeContatarLab = fluxoLivre || idLabResp > 0;
            const pessoaRaw = ehLaboratorista
                ? p.nome_aluno
                : (p.disponivel_para_todos ? 'Aberto a todos' : (p.nome_laboratorista_responsavel || '').trim());
            const pessoa = escaparPedidoHtml(pessoaRaw || '—');
            const data = formatarDataPedido(p.data_criacao);
            const devolucao = formatarDataPedido(p.data_devolucao_prevista);
            const temRel = temRelatorio ? 'true' : 'false';
            const pedidoId = Number(p.id_pedido);
            pedidosCache.set(pedidoId, p);

            const pessoaLabel = ehLaboratorista ? 'Aluno' : 'Lab. responsável';
            const btnContatarHtml = podeContatarLab
                ? `<button type="button" class="contact" onclick="abrirModalContatarLab(${pedidoId})">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
                        </svg>
                        Contatar laboratorista
                   </button>`
                : `<button type="button" disabled title="Este pedido ainda não possui laboratorista responsável">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
                        </svg>
                        Contatar laboratorista
                   </button>`;

            return `<div class="pedido-row" role="button" tabindex="0" aria-label="Ver detalhes do pedido #${pedidoId}" onclick="abrirDetalhesPedido(${pedidoId}, event, this)" onkeydown="if(event.target===this&&(event.key==='Enter'||event.key===' ')){event.preventDefault();abrirDetalhesPedido(${pedidoId},event,this);}">
                <span class="pedido-id pedido-col-id">#${pedidoId}</span>
                <span class="pedido-col-status"><span class="pedido-status ${sc}">${sl}</span></span>
                <span class="pedido-data pedido-col-criado"><span class="pedido-field-label">Criado em</span>${data}</span>
                <span class="pedido-data pedido-col-devolucao"><span class="pedido-field-label">Devolução prevista</span>${devolucao}</span>
                <span class="pedido-data pedido-col-pessoa" style="font-size:.82rem;color:var(--texto-auxiliar);"><span class="pedido-field-label">${pessoaLabel}</span>${pessoa}</span>
                <span class="pedido-col-relatorio"><span class="pedido-field-label">Relatório</span>${rel}</span>
                <div class="dot-menu-wrap pedido-col-menu">
                    <button class="dot-btn" onclick="togglePedMenu(event,${pedidoId})">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="5" r="1"/><circle cx="12" cy="12" r="1"/>
                            <circle cx="12" cy="19" r="1"/>
                        </svg>
                    </button>
                    <div class="dot-dropdown" id="pedMenu-${pedidoId}">
                        ${btnContatarHtml}
                        <button class="danger" onclick="abrirModalApagar(${pedidoId},${temRel})">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <polyline points="3 6 5 6 21 6"/>
                                <path d="M19 6l-1 14H6L5 6"/>
                                <path d="M10 11v6"/><path d="M14 11v6"/>
                                <path d="M9 6V4h6v2"/>
                            </svg>
                            Apagar Pedido
                        </button>
                    </div>
                </div>
            </div>`;
        }).join('');

        document.getElementById('pedidosBody').innerHTML = html;
    }

    function abrirDetalhesPedido(pedidoId, e, triggerEl) {
        if (e && e.target && e.target.closest('.dot-menu-wrap')) return;
        const p = pedidosCache.get(Number(pedidoId));
        if (!p) return;

        document.querySelectorAll('.dot-dropdown.open').forEach(d => d.classList.remove('open'));

        const numNum = Number(p.numero_pedido || p.id_pedido);
        const numFmt = String(numNum).padStart(3, '0');
        document.getElementById('detalheTitulo').textContent = `Pedido #${numFmt}`;

        const statusEl = document.getElementById('detalheStatus');
        statusEl.textContent = formatStatus(p.status);
        statusEl.className = 'pedido-status ' + statusCssClass(p.status);

        const foto = (p.foto_aluno || '').trim();
        const fotoFallbackHtml = '<div class="preview-avatar-placeholder" aria-hidden="true"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg></div>';
        const fotoContainer = document.getElementById('detalheFoto');
        if (foto) {
            fotoContainer.innerHTML = `<img src="${escaparPedidoHtml(foto)}" alt="" class="preview-avatar">`;
            const avatarImg = fotoContainer.querySelector('img');
            if (avatarImg) avatarImg.onerror = () => { fotoContainer.innerHTML = fotoFallbackHtml; };
        } else {
            fotoContainer.innerHTML = fotoFallbackHtml;
        }
        document.getElementById('detalheNome').textContent = p.nome_aluno || 'Sem nome';

        const acoes = p.acoes_laboratorio || [];
        document.getElementById('detalheAcoesVazio').hidden = acoes.length > 0;
        document.getElementById('detalheAcoes').innerHTML = acoes.map(acao => `
            <li><strong>${escaparPedidoHtml(acao.autor || 'Laboratorista')}</strong>
                <small> · ${escaparPedidoHtml(formatarDataHoraPedido(acao.criado_em))}</small>
                <p>${escaparPedidoHtml(acao.descricao)}</p>
            </li>`).join('');

        const cadastro = [
            p.matricula_aluno ? `Matrícula: ${p.matricula_aluno}` : '',
            p.turma_aluno ? `Turma: ${p.turma_aluno}` : ''
        ].filter(Boolean);
        document.getElementById('detalheCadastro').textContent = cadastro.join(' · ');
        document.getElementById('detalheCadastro').hidden = cadastro.length === 0;

        /* Cálculo de datas, prazo em dias e atraso */
        const calApi = window.CircuitoPedidoCalendario;
        if (calApi && typeof calApi.configurarInfoFinalizado === 'function') {
            calApi.configurarInfoFinalizado(
                document.getElementById('detalheInfoFinalizadoBtn'),
                document.getElementById('detalheInfoFinalizadoBox'),
                {
                    statusRaw: p.status || '',
                    itens: Array.isArray(p.itens) ? p.itens : [],
                    avaliacao: p.avaliacao_devolucao || null,
                }
            );
        }
        const obs = String(p.obs_laboratorista || '').trim();
        let prazoObs = '';
        let motivoObs = '';
        const mPrazo = obs.match(/Prazo solicitado pelo estudante:\s*([^\.]+)(?:\.|$)/);
        if (mPrazo) prazoObs = mPrazo[1].trim();
        const mMotivo = obs.match(/(?:Motivo do pedido|Proposta do aluno):\s*([\s\S]+)$/);
        if (mMotivo) motivoObs = mMotivo[1].trim();

        const retPrevIso = calApi ? calApi.normalizarIso(p.data_retirada_prevista) : '';
        const criacaoIso = calApi ? calApi.normalizarIso(p.data_criacao) : '';
        const devPrevIso = calApi ? calApi.normalizarIso(p.data_devolucao_prevista) : '';
        const inicioIso = retPrevIso || criacaoIso;
        const inicioLabel = retPrevIso ? 'Retirada prevista' : 'Solicitado em';

        const statusAtivo = ['em-andamento', 'em-atraso', 'renovacao-solicitada'].includes(p.status);
        let atrasado = p.status === 'em-atraso';
        let diasAtraso = 0;
        if (statusAtivo && devPrevIso && hojeServidor && hojeServidor > devPrevIso && calApi) {
            atrasado = true;
            const dInfo = calApi.calcularPrazoDias(devPrevIso, hojeServidor);
            diasAtraso = dInfo ? dInfo.dias : 0;
        }

        const atrasoAlert = document.getElementById('detalheAtrasoAlert');
        if (atrasado) {
            atrasoAlert.textContent = diasAtraso > 0
                ? `⚠ Produto atrasado há ${diasAtraso} ${diasAtraso === 1 ? 'dia' : 'dias'}. O estudante está bloqueado automaticamente para novos pedidos.`
                : '⚠ Produto em atraso. O estudante está bloqueado automaticamente para novos pedidos.';
            atrasoAlert.hidden = false;
        } else {
            atrasoAlert.hidden = true;
        }

        /* Relatórios vinculados ao pedido */
        const relBox = document.getElementById('detalheRelatorioBox');
        const rels = Array.isArray(p.relatorios_enviados) ? p.relatorios_enviados : [];
        if (p.tem_relatorio && rels.length > 0) {
            const listaHtml = rels.map(r => {
                const statusLido = r.lido ? 'Visto' : 'Não visto';
                return `<div class="admin-relatorio-item">
                    <div>
                        <strong>Relatório #${Number(r.id_relatorio)} (${escaparPedidoHtml(formatarTipoRelatorio(r.tipo))})</strong><br>
                        Enviado por ${escaparPedidoHtml(r.nome_autor || 'Laboratorista')} em ${escaparPedidoHtml(formatarDataHoraPedido(r.enviado_em))} · ${statusLido}
                    </div>
                    <a class="admin-relatorio-link" href="./relatorios.php?view=detalhe&amp;id=${Number(r.id_relatorio)}&amp;origem=recebidos">Abrir relatório →</a>
                </div>`;
            }).join('');
            relBox.innerHTML = `<div class="admin-relatorio-box ok">
                <div><strong>✓ Relatório emitido e enviado ao administrador</strong> (${rels.length} ${rels.length === 1 ? 'registro' : 'registros'})</div>
                <div class="admin-relatorio-list">${listaHtml}</div>
            </div>`;
        } else if (p.tem_relatorio_rascunho) {
            relBox.innerHTML = `<div class="admin-relatorio-box pendente">
                <div><strong>⚠ Relatório gerado pelo laboratorista, mas ainda não enviado ao administrador.</strong></div>
                <div>Assim que o laboratorista clicar em <em>Enviar ao administrador</em> no relatório que inclui este pedido, o status mudará para <strong>✓ Sim</strong>.</div>
            </div>`;
        } else {
            relBox.innerHTML = `<div class="admin-relatorio-box pendente">
                <div><strong>✗ Nenhum relatório enviado para este pedido.</strong></div>
                <div>Quando um laboratorista gerar um <em>Relatório de empréstimos</em> cobrindo este pedido (por exemplo, dos últimos 30 dias) e enviá-lo ao administrador, esta coluna será atualizada automaticamente para <strong>✓ Sim</strong>.</div>
            </div>`;
        }

        /* Resumo do pedido */
        const prazoInfo = (calApi && inicioIso && devPrevIso) ? calApi.calcularPrazoDias(inicioIso, devPrevIso) : null;
        const prazoTxt = calApi ? calApi.formatarPrazoDias(prazoInfo, prazoObs) : (prazoObs || 'Não informado');
        const responsavelTxt = p.disponivel_para_todos ? 'Aberto a todos os laboratoristas'
            : ((p.nome_laboratorista_responsavel || '').trim() || 'Sem responsável registrado');

        document.getElementById('detalheCriacao').textContent = formatarDataPedido(p.data_criacao);
        document.getElementById('detalhePrazo').textContent = prazoTxt;
        document.getElementById('detalheDevolucao').textContent = formatarDataPedido(p.data_devolucao_prevista);
        document.getElementById('detalheResponsavel').textContent = responsavelTxt;

        [
            ['detalheRetiradaPrevista', p.data_retirada_prevista],
            ['detalheRetiradaReal', p.data_retirada_real],
            ['detalheDevolucaoReal', p.data_devolucao_real],
        ].forEach(([elId, val]) => {
            const fmt = formatarDataPedido(val);
            document.getElementById(elId).textContent = fmt;
            document.getElementById(elId + 'Wrap').hidden = fmt === '—';
        });

        /* Calendário verde */
        const calSection = document.getElementById('detalheCalendarioSection');
        const calContainer = document.getElementById('detalheCalendario');
        const calPill = document.getElementById('detalheCalendarioDias');
        if (calApi && inicioIso && devPrevIso && devPrevIso >= inicioIso) {
            const calRes = calApi.renderizarCalendarioPedido(calContainer, {
                inicioIso: inicioIso,
                fimIso: devPrevIso,
                inicioLabel: inicioLabel,
                fimLabel: 'Devolução prevista',
                hojeIso: hojeServidor,
                atrasado: atrasado,
                diasAtraso: diasAtraso,
            });
            calSection.hidden = !calRes.ok;
            calPill.textContent = calRes.ok ? calRes.prazoTexto : '';
        } else {
            calSection.hidden = true;
            calContainer.innerHTML = '';
            calPill.textContent = '';
        }

        /* Itens solicitados */
        const itens = Array.isArray(p.itens) ? p.itens : [];
        document.getElementById('detalheItensTotal').textContent = `${itens.length} ${itens.length === 1 ? 'material' : 'materiais'}`;
        document.getElementById('detalheItens').innerHTML = itens.length > 0
            ? itens.map(item => {
                const imgHtml = item.imagem_url
                    ? `<img src="${escaparPedidoHtml(item.imagem_url)}" alt="${escaparPedidoHtml(item.nome_comp)}" class="preview-item-img" onerror="this.outerHTML='<div class=&quot;preview-item-placeholder&quot;>📦</div>'">`
                    : '<div class="preview-item-placeholder">📦</div>';
                return `<div class="preview-item">
                    ${imgHtml}
                    <div class="preview-item-info">
                        <p class="preview-item-nome">${escaparPedidoHtml(item.nome_comp)}</p>
                        <p class="preview-item-qtd">Quantidade solicitada: ${escaparPedidoHtml(String(item.qtd_solicitada))}${item.qtd_aprovada != null ? ` · Aprovada: ${escaparPedidoHtml(String(item.qtd_aprovada))}` : ''}</p>
                    </div>
                </div>`;
            }).join('')
            : '<p style="color:var(--texto-suave);font-size:.88rem;">Nenhum item registrado.</p>';

        /* Motivo / Observações */
        const temEstruturado = prazoObs !== '' || motivoObs !== '';
        document.getElementById('detalheJustificativaWrap').hidden = motivoObs === '';
        document.getElementById('detalheJustificativa').textContent = motivoObs;
        document.getElementById('detalheObsWrap').hidden = temEstruturado || obs === '';
        document.getElementById('detalheObs').textContent = obs;

        /* Botão Contatar laboratorista no rodapé do pop-up */
        const btnContatar = document.getElementById('detalheContatarLabBtn');
        const fluxoLivre = Number(p.fluxo_livre_laboratoristas) === 1;
        const idLabResp = Number(p.id_laboratorista_responsavel || 0);
        const podeContatar = fluxoLivre || idLabResp > 0;
        btnContatar.disabled = !podeContatar;
        btnContatar.title = podeContatar
            ? (fluxoLivre ? 'Enviar notificação para todos os laboratoristas' : `Enviar notificação para ${responsavelTxt}`)
            : 'Este pedido ainda não possui laboratorista responsável';
        btnContatar.onclick = podeContatar ? () => abrirModalContatarLab(Number(p.id_pedido)) : null;

        detalheTrigger = triggerEl || null;
        const modal = document.getElementById('modalDetalhesPedido');
        modal.classList.add('open');
        modal.setAttribute('aria-hidden', 'false');
        modal.querySelector('.preview-body').scrollTop = 0;
        document.body.classList.add('preview-pedido-aberto');
        document.getElementById('detalheFecharBtn').focus();
    }

    function fecharDetalhesPedido() {
        const modal = document.getElementById('modalDetalhesPedido');
        if (!modal || !modal.classList.contains('open')) return;
        modal.classList.remove('open');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('preview-pedido-aberto');
        if (detalheTrigger) detalheTrigger.focus();
    }

    function togglePedMenu(e, id) {
        e.stopPropagation();
        const m = document.getElementById('pedMenu-' + id);
        const wasOpen = m.classList.contains('open');
        document.querySelectorAll('.dot-dropdown.open').forEach(d => d.classList.remove('open'));
        if (!wasOpen) m.classList.add('open');
    }

    function fecharPainel() {
        consultaPedidos++;
        document.getElementById('pedidosPanel').style.display = 'none';
        const usersTable = document.getElementById('usersTable');
        if (usersTable) usersTable.style.display = '';
        const searchBar = document.querySelector('.search-bar');
        if (searchBar) searchBar.style.display = '';
        usuarioAtualId = usuarioAtualNome = null;
    }

    /* Modal Contatar Laboratorista */
    function abrirModalContatarLab(pedidoId) {
        document.querySelectorAll('.dot-dropdown.open').forEach(d => d.classList.remove('open'));
        const p = pedidosCache.get(Number(pedidoId));
        if (!p) return;

        const fluxoLivre = Number(p.fluxo_livre_laboratoristas) === 1;
        const idLabResp = Number(p.id_laboratorista_responsavel || 0);
        if (!fluxoLivre && idLabResp <= 0) return;

        pedidoContatoId = Number(p.id_pedido);
        const numFmt = String(Number(p.numero_pedido || p.id_pedido)).padStart(3, '0');
        const destino = fluxoLivre
            ? 'Todos os laboratoristas (pedido liberado para todos)'
            : ((p.nome_laboratorista_responsavel || '').trim() || 'Laboratorista responsável');

        document.getElementById('contatarLabSub').textContent = `Pedido #${numFmt} · Para: ${destino}`;
        const campo = document.getElementById('contatarLabMensagem');
        campo.value = '';
        atualizarContadorContatoLab();
        document.getElementById('contatarLabErro').textContent = '';

        const btn = document.getElementById('btnEnviarContatoLab');
        btn.disabled = false;
        btn.textContent = 'Enviar notificação';

        document.getElementById('modalContatarLab').classList.add('open');
        setTimeout(() => campo.focus(), 40);
    }

    function fecharModalContatarLab() {
        const modal = document.getElementById('modalContatarLab');
        if (!modal || !modal.classList.contains('open')) return;
        modal.classList.remove('open');
        pedidoContatoId = null;
    }

    function atualizarContadorContatoLab() {
        const campo = document.getElementById('contatarLabMensagem');
        const cont = document.getElementById('contatarLabContador');
        if (campo && cont) cont.textContent = `${campo.value.length}/500`;
    }

    function enviarContatoLab() {
        if (!pedidoContatoId) return;
        const campo = document.getElementById('contatarLabMensagem');
        const erroEl = document.getElementById('contatarLabErro');
        const btn = document.getElementById('btnEnviarContatoLab');
        const msg = (campo.value || '').trim();

        erroEl.textContent = '';
        if (!msg) {
            erroEl.textContent = 'Escreva uma mensagem antes de enviar.';
            campo.focus();
            return;
        }
        if (msg.length > 500) {
            erroEl.textContent = 'A mensagem pode ter no máximo 500 caracteres.';
            campo.focus();
            return;
        }

        btn.disabled = true;
        btn.textContent = 'Enviando…';

        const fd = new FormData();
        fd.append('id_pedido', String(pedidoContatoId));
        fd.append('mensagem', msg);

        const csrfMeta = document.querySelector('meta[name="csrf-token"]');
        const csrfToken = csrfMeta ? csrfMeta.content : '';

        fetch('../api/admin_notificar_lab.php', {
            method: 'POST',
            headers: csrfToken ? { 'X-CSRF-Token': csrfToken } : {},
            body: fd
        })
            .then(r => r.json())
            .then(data => {
                if (data.ok) {
                    fecharModalContatarLab();
                    toast(`Notificação enviada para ${data.destino || 'o laboratorista'}!`, 'ok');
                } else {
                    erroEl.textContent = data.erro || 'Não foi possível enviar a notificação.';
                    btn.disabled = false;
                    btn.textContent = 'Enviar notificação';
                }
            })
            .catch(() => {
                erroEl.textContent = 'Erro de comunicação ao enviar a notificação.';
                btn.disabled = false;
                btn.textContent = 'Enviar notificação';
            });
    }

    /* Modal Apagar */
    function abrirModalApagar(pedidoId, temRelatorio) {
        document.querySelectorAll('.dot-dropdown.open').forEach(d => d.classList.remove('open'));
        pedidoAtual = pedidoId;
        document.getElementById('apagarPedidoId').textContent = pedidoId;

        const el = document.getElementById('apagarRelatorio');
        if (temRelatorio) {
            el.innerHTML = '<span class="info-ok">✓ Este pedido possui relatório gerado.</span>';
        } else {
            el.innerHTML = '<span class="info-warn">⚠ Este pedido NÃO possui relatório. Verifique antes de apagar!</span>';
        }

        const btn = document.getElementById('btnConfirmarApagar');
        btn.disabled = false;
        btn.textContent = 'Sim, apagar';
        document.getElementById('modalApagar').classList.add('open');
    }

    function fecharModalApagar() {
        document.getElementById('modalApagar').classList.remove('open');
        pedidoAtual = null;
    }

    function confirmarApagar() {
        if (!pedidoAtual) return;
        const btn = document.getElementById('btnConfirmarApagar');
        btn.disabled = true;
        btn.textContent = 'Apagando…';

        const fd = new FormData();
        fd.append('id_pedido', pedidoAtual);

        const csrfMeta = document.querySelector('meta[name="csrf-token"]');
        const csrfToken = csrfMeta ? csrfMeta.content : '';

        fetch('../api/admin_apagar_pedido.php', {
            method: 'POST',
            headers: csrfToken ? { 'X-CSRF-Token': csrfToken } : {},
            body: fd
        })
            .then(r => r.json())
            .then(data => {
                if (data.ok) {
                    fecharModalApagar();
                    toast('Pedido apagado com sucesso.', 'ok');
                    if (usuarioAtualId) abrirPedidos(usuarioAtualId, usuarioAtualNome, usuarioAtualEhLab);
                } else {
                    alert('Erro: ' + (data.erro || 'Erro desconhecido'));
                    btn.disabled = false;
                    btn.textContent = 'Sim, apagar';
                }
            })
            .catch(() => {
                alert('Erro de comunicação.');
                btn.disabled = false;
                btn.textContent = 'Sim, apagar';
            });
    }

    /* Toast */
    function toast(msg, tipo) {
        const t = document.createElement('div');
        t.textContent = msg;
        t.style.cssText = `position:fixed;bottom:28px;right:28px;background:${tipo==='ok'?'#16a34a':'#dc2626'};color:#fff;padding:12px 22px;border-radius:10px;font-size:.9rem;font-weight:600;z-index:999;box-shadow:0 4px 16px rgba(0,0,0,.4);animation:fadeUp .3s ease;`;
        document.body.appendChild(t);
        setTimeout(() => t.remove(), 3500);
    }

    /* Esc fecha modais */
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape') {
            if (document.getElementById('modalContatarLab')?.classList.contains('open')) {
                fecharModalContatarLab();
                return;
            }
            fecharModalApagar();
            fecharDetalhesPedido();
        }
    });
</script>

</body>
</html>
