<?php
require_once '../includes/auth_check.php';
checkAccess(['laboratorista', 'admin']);
require_once '../../src/config/database.php';
require_once '../../src/services/schema_compat.php';
require_once '../../src/services/usuarios.php';
require_once '../includes/pre_bloqueio_aluno.php';
$_SESSION['csrf_gerenciar_user'] ??= bin2hex(random_bytes(32));

/* ── Ações AJAX ─────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');

    if (!hash_equals($_SESSION['csrf_gerenciar_user'], (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_gerenciar_user'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Solicitação inválida. Recarregue a página.']);
        exit;
    }
    if ($_POST['action'] === 'toggle_block') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Banimentos são gerenciados somente pelo administrador no painel administrativo.']);
        exit;
    }

    try {
        $pdo     = db();
        $id_user = (int) ($_POST['id_user'] ?? 0);
        $authUser = $_SESSION['auth_user'] ?? [];
        $atorNome = trim((string) ($authUser['nome'] ?? 'Usuário'));
        $atorPerfil = (string) ($authUser['perfil'] ?? $authUser['tipo_perfil'] ?? 'laboratorista');
        $atorLabel = $atorPerfil === 'admin' ? 'Administrador' : 'Laboratorista';

        // A lista mostra alunos; o mesmo limite vale para IDs enviados manualmente.
        if ($atorPerfil !== 'admin' && $_POST['action'] !== 'toggle_preblock') {
            $alvo = $pdo->prepare('SELECT tipo_perfil FROM Usuario WHERE id_user = :id AND removido_em IS NULL');
            $alvo->execute(['id' => $id_user]);
            if ($alvo->fetchColumn() !== 'estudante') {
                negarAcesso(403, 'Laboratoristas só podem gerenciar alunos.');
            }
        }

        garantirColunasTabela($pdo, 'Usuario', [
            'pre_bloqueado_manual' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'pre_bloqueio_motivo' => 'TEXT NULL',
            'pre_bloqueado_por_nome' => 'VARCHAR(150) NULL',
            'pre_bloqueado_por_tipo' => 'VARCHAR(30) NULL',
            'pre_bloqueado_em' => 'DATETIME NULL',
        ]);

        if (!$id_user) {
            echo json_encode(['ok' => false, 'error' => 'ID de usuário inválido']);
            exit;
        }

        if ($_POST['action'] === 'toggle_preblock') {
            $motivo = mb_substr(trim((string) ($_POST['motivo'] ?? '')), 0, 500);
            $acaoBloqueio = $_POST['bloquear'] ?? null;
            if ($acaoBloqueio !== null && !in_array($acaoBloqueio, ['0', '1'], true)) {
                negarAcesso(422, 'Ação de bloqueio inválida.');
            }
            garantirColunasTabela($pdo, 'Notificacao', [
                'tipo'         => "VARCHAR(20) NOT NULL DEFAULT 'automatica'",
                'humor'        => 'VARCHAR(10) NULL DEFAULT NULL',
                'id_remetente' => 'INT NULL',
            ]);

            $pdo->beginTransaction();
            $stmtStatus = $pdo->prepare('SELECT nome, tipo_perfil, bloqueado, pre_bloqueado_manual, pre_bloqueio_motivo,
                pre_bloqueado_por_nome, pre_bloqueado_por_tipo FROM Usuario WHERE id_user = :id AND removido_em IS NULL FOR UPDATE');
            $stmtStatus->execute(['id' => $id_user]);
            $row = $stmtStatus->fetch();

            if (!$row) {
                $pdo->rollBack();
                negarAcesso(404, 'Usuário não encontrado.');
            }
            if ($row['tipo_perfil'] !== 'estudante') {
                $pdo->rollBack();
                negarAcesso(403, 'O bloqueio nesta tela se aplica a alunos.');
            }
            if ((int) $row['bloqueado'] === 1) {
                $pdo->rollBack();
                negarAcesso(422, 'Esta conta está banida. O administrador pode rever o banimento.');
            }

            $jaPreBloqueado = (int) ($row['pre_bloqueado_manual'] ?? 0) === 1;
            $bloquear = $acaoBloqueio === null ? !$jaPreBloqueado : $acaoBloqueio === '1';
            if ($bloquear && !$jaPreBloqueado && $motivo === '') {
                $pdo->rollBack();
                negarAcesso(422, 'Informe o motivo do bloqueio.');
            }
            if (!$bloquear && $jaPreBloqueado) {
                $pdo->prepare('UPDATE Usuario SET pre_bloqueado_manual = 0, pre_bloqueio_motivo = NULL, pre_bloqueado_por_nome = NULL, pre_bloqueado_por_tipo = NULL, pre_bloqueado_em = NULL WHERE id_user = :id')
                    ->execute(['id' => $id_user]);
            }
            if ($bloquear && !$jaPreBloqueado) {
                $pdo->prepare('UPDATE Usuario SET pre_bloqueado_manual = 1, pre_bloqueio_motivo = :motivo, pre_bloqueado_por_nome = :ator_nome, pre_bloqueado_por_tipo = :ator_tipo, pre_bloqueado_em = NOW() WHERE id_user = :id')
                    ->execute([
                    'motivo' => $motivo,
                    'ator_nome' => $atorNome,
                    'ator_tipo' => $atorPerfil,
                    'id' => $id_user,
                    ]);
                $mensagemNotif = sprintf(
                    'Prezado, %s. Você foi bloqueado pelo %s %s para novos pedidos.' . "\n\nMotivo: %s",
                    $row['nome'], $atorLabel, $atorNome, $motivo
                );
                $atorIdRemetente = (int) ($authUser['id'] ?? 0) ?: null;
                $pdo->prepare('INSERT INTO Notificacao (id_user, id_remetente, titulo, mensagem, tipo, humor) VALUES (:u, :rem, :t, :m, :tp, :h)')
                    ->execute(['u' => $id_user, 'rem' => $atorIdRemetente, 't' => 'Bloqueio aplicado', 'm' => $mensagemNotif, 'tp' => 'aviso', 'h' => 'neutro']);
            }
            $statusAuto = aluno_pre_bloqueio_status($pdo, $id_user);
            $pdo->commit();
            $nomeBloqueador = $jaPreBloqueado ? $row['pre_bloqueado_por_nome'] : $atorNome;
            $papelBloqueador = ($jaPreBloqueado ? $row['pre_bloqueado_por_tipo'] : $atorPerfil) === 'admin' ? 'Adm.' : 'Lab.';
            echo json_encode([
                'ok' => true,
                'pre_bloqueado' => (int) $bloquear,
                'motivo' => $bloquear ? ($jaPreBloqueado ? $row['pre_bloqueio_motivo'] : $motivo) : '',
                'pre_bloqueado_auto' => (bool) ($statusAuto['pre_bloqueado_auto'] ?? false),
                'motivo_auto' => !$bloquear ? (string) ($statusAuto['motivo'] ?? '') : '',
                'pre_manual_ativo' => $bloquear,
                'pre_manual_label' => $bloquear ? 'Bloqueado, por ' . $papelBloqueador . ': ' . ($nomeBloqueador ?: 'Usuário') : '',
            ]);
            exit;
        }

        /* ── Mandar aviso (hierarquia: Laboratorista envia somente para Estudante) ── */
        if ($_POST['action'] === 'send_notice') {
            $stmtDestLab = $pdo->prepare('SELECT tipo_perfil FROM Usuario WHERE id_user = :id AND removido_em IS NULL LIMIT 1');
            $stmtDestLab->execute(['id' => $id_user]);
            $perfilDestLab = $stmtDestLab->fetchColumn();
            if ($perfilDestLab === false) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Usuário não encontrado.']);
                exit;
            }
            if ((string) $perfilDestLab !== 'estudante') {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => 'Laboratoristas só podem enviar avisos para estudantes.']);
                exit;
            }

            $titulo   = mb_substr(trim($_POST['titulo'] ?? ''), 0, 150, 'UTF-8');
            $mensagem = mb_substr(trim($_POST['mensagem'] ?? ''), 0, 500, 'UTF-8');
            $humor    = trim($_POST['humor']    ?? '');

            if (!in_array($humor, ['feliz', 'triste', 'neutro'], true)) $humor = '';

            if ($titulo   === '') $titulo   = 'Aviso do Laboratório';
            if ($mensagem === '') {
                echo json_encode(['ok' => false, 'error' => 'A mensagem não pode estar vazia.']);
                exit;
            }

            $mensagem = 'Laboratorista ' . (string) $_SESSION['auth_user']['nome'] . " te enviou:\n\n" . $mensagem;
            $atorIdRemetente = (int) ($authUser['id'] ?? 0) ?: null;

            garantirColunasTabela($pdo, 'Notificacao', [
                'tipo'         => "VARCHAR(20) NOT NULL DEFAULT 'automatica'",
                'humor'        => 'VARCHAR(10) NULL DEFAULT NULL',
                'id_remetente' => 'INT NULL',
            ]);

            if ($humor !== '') {
                $pdo->prepare('INSERT INTO Notificacao (id_user, id_remetente, titulo, mensagem, tipo, humor) VALUES (:u, :rem, :t, :m, :tp, :h)')
                    ->execute(['u' => $id_user, 'rem' => $atorIdRemetente, 't' => $titulo, 'm' => $mensagem, 'tp' => 'aviso', 'h' => $humor]);
            } else {
                $pdo->prepare('INSERT INTO Notificacao (id_user, id_remetente, titulo, mensagem, tipo) VALUES (:u, :rem, :t, :m, :tp)')
                    ->execute(['u' => $id_user, 'rem' => $atorIdRemetente, 't' => $titulo, 'm' => $mensagem, 'tp' => 'aviso']);
            }

            echo json_encode(['ok' => true]);
            exit;
        }

        echo json_encode(['ok' => false, 'error' => 'Ação desconhecida']);
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('Gerenciar alunos: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Não foi possível concluir a ação. Tente novamente.']);
    }
    exit;
}

/* ── Carrega usuários ────────────────────────────────────────── */
$usuarios = [];
$db_ok    = false;
$search   = trim($_GET['q'] ?? '');
$preBloqueioAutoMap = [];

try {
    $pdo    = db();
    garantirColunasTabela($pdo, 'Usuario', [
        'pre_bloqueado_manual' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'pre_bloqueio_motivo' => 'TEXT NULL',
        'pre_bloqueado_por_nome' => 'VARCHAR(150) NULL',
        'pre_bloqueado_por_tipo' => 'VARCHAR(30) NULL',
    ]);

    $atorId = (int) ($_SESSION['auth_user']['id'] ?? 0);
    $sql    = "SELECT id_user, nome, matricula, tipo_perfil, forma_login, google_sub, cadastro_sigaa, bloqueado, foto_perfil,
                      pre_bloqueado_manual, pre_bloqueio_motivo, pre_bloqueado_por_nome, pre_bloqueado_por_tipo
               FROM   Usuario
               WHERE  removido_em IS NULL AND tipo_perfil = 'estudante' AND id_user <> :ator_id";
    $params = ['ator_id' => $atorId];

    if ($search !== '') {
        $sql .= ' AND (nome LIKE :q_nome OR matricula LIKE :q_matricula)';
        $params['q_nome'] = '%' . $search . '%';
        $params['q_matricula'] = '%' . $search . '%';
    }

    $sql .= ' ORDER BY nome ASC, id_user ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $usuarios = $stmt->fetchAll();

    foreach ($usuarios as $usr) {
        $uid = (int) ($usr['id_user'] ?? 0);
        if ($uid <= 0) continue;

        try {
            $st = aluno_pre_bloqueio_status($pdo, $uid);
            $preBloqueioAutoMap[$uid] = [
                'pre_bloqueado' => (($st['pre_bloqueado'] ?? false) === true),
                'motivo' => (string) ($st['motivo'] ?? ''),
            ];
        } catch (Throwable) {
            $preBloqueioAutoMap[$uid] = [
                'pre_bloqueado' => false,
                'motivo' => '',
            ];
        }
    }

    foreach ($usuarios as &$usuario) {
        $usuario['ordem_situacao'] = usuarioOrdemSituacao($usuario, $preBloqueioAutoMap[(int) $usuario['id_user']]['pre_bloqueado'] ?? false);
    }
    unset($usuario);
    usort($usuarios, static fn (array $a, array $b): int => $a['ordem_situacao'] <=> $b['ordem_situacao']);
    $db_ok    = true;
} catch (Throwable) { /* BD indisponível */ }

$page_title = 'Usuários';
require_once '../includes/header.php';
?>

<style>
    .main {
        padding: 40px 40px 80px;
        max-width: 1100px;
        margin: 0 auto;
    }

    /* ── Cabeçalho ──────────────────────────────────────── */
    .page-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 36px;
    }

    .page-title {
        font-size: 3rem;
        font-weight: 800;
        color: var(--texto-principal);
        line-height: 1.1;
    }

    .btn-back {
        width: 44px;
        height: 44px;
        border-radius: 50%;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        text-decoration: none;
        transition: background-color 0.15s;
        flex-shrink: 0;
    }

    .btn-back:hover { background-color: var(--bg-controle-hover); }
    .btn-back svg   { width: 20px; height: 20px; }

    /* ── Barra de busca + filtro ─────────────────────── */
    .toolbar {
        display: flex;
        gap: 16px;
        margin-bottom: 28px;
        align-items: center;
    }

    .search-wrap {
        flex: 1;
        position: relative;
    }

    .search-input {
        width: 100%;
        padding: 14px 50px 14px 20px;
        background-color: var(--bg-modal);
        border: 1.5px solid var(--borda-padrao);
        border-radius: 12px;
        color: var(--texto-principal);
        font-size: 0.95rem;
        outline: none;
        transition: border-color 0.2s;
    }

    .search-input::placeholder { color: var(--texto-placeholder); }
    .search-input:focus { border-color: var(--borda-foco); }

    .search-btn {
        position: absolute;
        right: 14px;
        top: 50%;
        transform: translateY(-50%);
        background: none;
        border: none;
        color: var(--texto-suave);
        cursor: pointer;
        display: flex;
        align-items: center;
        padding: 0;
    }

    .search-btn svg { width: 20px; height: 20px; }

    .btn-filter {
        display: flex;
        align-items: center;
        gap: 8px;
        padding: 14px 24px;
        background-color: var(--bg-acao-primaria);
        color: var(--texto-acao-primaria);
        border: none;
        border-radius: 12px;
        font-size: 0.95rem;
        font-weight: 700;
        cursor: pointer;
        white-space: nowrap;
        transition: background-color 0.15s;
    }

    .btn-filter:hover { background-color: var(--bg-acao-primaria-hover); }
    .btn-filter svg   { width: 18px; height: 18px; }

    /* ── Lista de usuários ──────────────────────────── */
    .user-list {
        display: flex;
        flex-direction: column;
        gap: 12px;
    }

    .user-card {
        background-color: var(--bg-modal);
        border: 1px solid var(--borda-card);
        border-radius: 16px;
        padding: 20px 24px;
        display: flex;
        align-items: center;
        gap: 16px;
        transition: border-color 0.15s;
    }

    .user-card.bloqueado { border-color: var(--borda-erro); }
    .user-card.prebloqueado {
        border-color: var(--borda-erro);
        background: var(--gradiente-prebloqueado);
    }

    .user-avatar {
        width: 46px;
        height: 46px;
        border-radius: 10px;
        background-color: var(--bg-controle);
        flex-shrink: 0;
        overflow: hidden;
        display: flex;
        align-items: center;
        justify-content: center;
    }

    .user-avatar img {
        width: 100%;
        height: 100%;
        object-fit: cover;
    }

    .user-avatar svg {
        width: 26px;
        height: 26px;
        color: var(--texto-placeholder);
    }

    .user-info { flex: 1; min-width: 0; }

    .user-nome {
        font-size: 1.05rem;
        font-weight: 700;
        color: var(--texto-principal);
        margin-bottom: 4px;
    }

    .user-sub { display:inline-block; padding:2px 8px; border:1px solid var(--borda-sutil); border-radius:9px; background:var(--bg-controle-alt); font-size:0.78rem; color:var(--texto-secundario); }
    .user-matricula { margin-top:4px; color:var(--texto-auxiliar); font-size:.78rem; }

    .user-badges {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        flex-shrink: 0;
    }

    .badge-bloqueado {
        font-size: 0.75rem;
        font-weight: 700;
        background-color: var(--bg-erro-badge);
        color: var(--texto-erro);
        padding: 3px 10px;
        border-radius: 20px;
        white-space: nowrap;
        flex-shrink: 0;
    }

    .badge-prebloqueado {
        font-size: 0.75rem;
        font-weight: 700;
        background-color: var(--bg-erro-badge);
        color: var(--texto-erro);
        padding: 3px 10px;
        border-radius: 20px;
        white-space: nowrap;
        flex-shrink: 0;
    }

    /* ── Botão de menu (3 riscos) ───────────────────── */
    .btn-menu {
        width: 44px;
        height: 44px;
        border-radius: 10px;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        transition: background-color 0.15s;
    }

    .btn-menu:hover { background-color: var(--bg-controle-hover); }
    .btn-menu svg   { width: 20px; height: 20px; }

    /* ── Dropdown de ações ──────────────────────────── */
    .menu-wrap { position: relative; }

    .action-dropdown {
        display: none;
        position: absolute;
        right: 0;
        top: calc(100% + 8px);
        background-color: var(--bg-modal);
        border: 1px solid var(--borda-padrao);
        border-radius: 12px;
        min-width: 200px;
        overflow: hidden;
        box-shadow: var(--sombra-modal);
        z-index: 50;
    }

    .menu-wrap.open .action-dropdown { display: block; }

    .action-dropdown button {
        display: flex;
        align-items: center;
        gap: 10px;
        width: 100%;
        padding: 14px 18px;
        background: none;
        border: none;
        border-bottom: 1px solid var(--borda-card);
        color: var(--texto-principal);
        font-size: 0.9rem;
        cursor: pointer;
        text-align: left;
        transition: background-color 0.15s;
    }

    .action-dropdown button:last-child { border-bottom: none; }
    .action-dropdown button:hover      { background-color: var(--bg-controle); }

    .action-dropdown button svg {
        width: 17px;
        height: 17px;
        flex-shrink: 0;
        color: var(--texto-suave);
    }

    .action-dropdown button.danger      { color: var(--cor-erro); }
    .action-dropdown button.danger  svg { color: var(--cor-erro); }
    .action-dropdown button.unblock     { color: var(--cor-sucesso); }
    .action-dropdown button.unblock svg { color: var(--cor-sucesso); }

    .user-card[hidden], .empty-state[hidden] { display: none; }
    .filter-group { border: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 10px; }
    .filter-group legend { color: var(--texto-suave); font-size: .85rem; font-weight: 600; margin-bottom: 8px; }
    .modal .filter-option { display: flex; align-items: center; gap: 10px; font-weight: 500; cursor: pointer; margin-bottom: 0; color: var(--texto-principal); }
    .modal .filter-option input { width: 18px; height: 18px; padding: 0; accent-color: var(--texto-principal); flex-shrink: 0; }
    .btn-filter-badge { display: inline-grid; place-items: center; min-width: 20px; height: 20px; padding: 0 6px; border-radius: 999px; background: var(--bg-pagina); color: var(--texto-principal); font-size: 0.72rem; font-weight: 700; }
    .btn-filter-badge[hidden] { display: none; }

    @media (max-width: 640px) {
        .main { padding: 24px 16px 64px; }
        .page-title { font-size: 2rem; }
        .toolbar { gap: 10px; }
        .btn-filter { padding: 11px 14px; font-size: 0.85rem; }
        .user-card { flex-wrap: wrap; padding: 16px; gap: 12px; }
        .user-info { min-width: 0; flex: 1 1 160px; }
        .user-nome { font-size: 0.98rem; overflow-wrap: anywhere; }
        .badge-bloqueado, .badge-prebloqueado { white-space: normal; max-width: 100%; }
    }

    /* ── Estado vazio ───────────────────────────────── */
    .empty-state {
        text-align: center;
        padding: 60px 0;
        color: var(--texto-placeholder);
        font-size: 1rem;
    }

    /* ══════════════════════════════════════════════════
       MODAL DE AVISO
    ══════════════════════════════════════════════════ */
    .modal-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background-color: var(--overlay-modal);
        z-index: 200;
        align-items: center;
        justify-content: center;
    }

    .modal-overlay.open { display: flex; }
    .block-dialog { width:min(520px, calc(100% - 32px)); margin:auto; padding:0; border:0; background:transparent; }
    .block-dialog::backdrop { background:var(--overlay-modal); }
    .block-dialog .modal { margin:0; }
    .block-dialog [hidden] { display:none; }
    .block-dialog .block-error { color:var(--texto-erro); font-size:.85rem; }

    .modal {
        background-color: var(--bg-modal);
        border: 1px solid var(--borda-padrao);
        border-radius: 20px;
        padding: 36px;
        width: 100%;
        max-width: 520px;
        display: flex;
        flex-direction: column;
        gap: 20px;
    }

    .modal-title {
        font-size: 1.4rem;
        font-weight: 800;
        color: var(--texto-principal);
    }

    .modal-recipient {
        font-size: 0.9rem;
        color: var(--texto-secundario);
        margin-top: -12px;
    }

    .modal-recipient span {
        color: var(--texto-principal);
        font-weight: 600;
    }

    .modal label {
        display: block;
        font-size: 0.85rem;
        font-weight: 600;
        color: var(--texto-suave);
        margin-bottom: 8px;
    }

    .modal input,
    .modal textarea {
        width: 100%;
        background-color: var(--bg-subpainel);
        border: 1.5px solid var(--borda-padrao);
        border-radius: 10px;
        color: var(--texto-principal);
        font-size: 0.95rem;
        font-family: inherit;
        outline: none;
        padding: 12px 16px;
        transition: border-color 0.2s;
        resize: none;
    }

    .notice-contador {
        display: block;
        text-align: right;
        margin-top: 6px;
        font-size: 0.75rem;
        color: var(--texto-auxiliar);
        font-variant-numeric: tabular-nums;
    }

    .modal input::placeholder,
    .modal textarea::placeholder { color: var(--icone-vazio); }

    .modal input:focus,
    .modal textarea:focus { border-color: var(--borda-foco); }

    .modal textarea { min-height: 120px; }

    .modal-actions {
        display: flex;
        gap: 12px;
        justify-content: flex-end;
    }

    .btn-cancel {
        padding: 12px 24px;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        border-radius: 10px;
        color: var(--texto-principal);
        font-size: 0.9rem;
        font-weight: 600;
        cursor: pointer;
        transition: background-color 0.15s;
    }

    .btn-cancel:hover { background-color: var(--bg-controle-hover); }

    .btn-send {
        padding: 12px 24px;
        background-color: var(--bg-acao-primaria);
        border: none;
        border-radius: 10px;
        color: var(--texto-acao-primaria);
        font-size: 0.9rem;
        font-weight: 700;
        cursor: pointer;
        transition: background-color 0.15s;
    }

    .btn-send:hover    { background-color: var(--bg-acao-primaria-hover); }
    .btn-send:disabled { opacity: 0.5; cursor: not-allowed; }

    /* ── Toast ──────────────────────────────────────── */
    .toast {
        position: fixed;
        bottom: 28px;
        left: 50%;
        transform: translateX(-50%) translateY(60px);
        background-color: var(--bg-modal);
        border: 1px solid var(--borda-padrao);
        border-radius: 12px;
        padding: 14px 24px;
        color: var(--texto-principal);
        font-size: 0.9rem;
        font-weight: 600;
        z-index: 300;
        transition: transform 0.3s ease, opacity 0.3s ease;
        opacity: 0;
        pointer-events: none;
        white-space: nowrap;
    }

    .toast.show    { transform: translateX(-50%) translateY(0); opacity: 1; }
    .toast.success { border-color: var(--borda-sucesso); color: var(--cor-sucesso); }
    .toast.error   { border-color: var(--borda-erro); color: var(--cor-erro-claro); }

    /* ── Seletor de rosto ───────────────────── */
    .face-picker {
        display: flex;
        gap: 10px;
        margin-top: 4px;
    }

    .face-btn {
        flex: 1;
        padding: 10px 6px;
        background-color: var(--bg-subpainel);
        border: 1.5px solid var(--borda-padrao);
        border-radius: 10px;
        cursor: pointer;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 6px;
        transition: border-color 0.15s, background-color 0.15s;
        color: var(--texto-suave);
        font-size: 0.75rem;
        font-weight: 600;
    }

    .face-btn svg { width: 32px; height: 32px; }

    .face-btn:hover { background-color: var(--bg-modal); }

    .face-btn[data-humor="feliz"].selected  { border-color: var(--cor-sucesso); background-color: var(--bg-sucesso-sutil); color: var(--cor-sucesso); }
    .face-btn[data-humor="triste"].selected { border-color: var(--cor-erro); background-color: var(--bg-erro-sutil); color: var(--cor-erro); }
    .face-btn[data-humor="neutro"].selected { border-color: var(--cor-alerta); background-color: var(--bg-alerta-sutil); color: var(--cor-alerta); }

    /* ── Modal de aviso: bloqueio automático ── */
    .auto-block-modal { max-width: 480px; padding: 28px; gap: 20px; }
    .auto-block-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 16px;
    }
    .auto-block-sub {
        font-size: 0.875rem;
        color: var(--texto-secundario);
        margin-top: 6px;
    }
    .auto-block-sub strong { color: var(--texto-principal); }
    .auto-block-close {
        width: 34px;
        height: 34px;
        border-radius: 50%;
        padding: 0;
        background: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        transition: background-color 0.15s;
    }
    .auto-block-close:hover { background-color: var(--bg-controle-hover); }
    .auto-block-close svg { width: 16px; height: 16px; display: block; }
    .auto-block-box {
        display: flex;
        gap: 14px;
        align-items: flex-start;
        padding: 16px 18px;
        border-radius: 14px;
        background: var(--bg-subpainel);
        border: 1px solid var(--borda-padrao);
        color: var(--texto-medio);
        font-size: 0.92rem;
        line-height: 1.55;
    }
    .auto-block-icon {
        width: 38px;
        height: 38px;
        border-radius: 10px;
        background: var(--bg-alerta-icone);
        color: var(--cor-alerta);
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .auto-block-icon svg { width: 20px; height: 20px; }
    .auto-block-link {
        color: var(--link-cor);
        font-weight: 700;
        text-decoration: underline;
        text-underline-offset: 3px;
        transition: opacity 0.15s;
    }
    .auto-block-link:hover { opacity: 0.82; }

    .btn-filter-badge {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 20px;
        height: 20px;
        padding: 0 6px;
        border-radius: 999px;
        background: var(--texto-acao-primaria);
        color: var(--bg-acao-primaria);
        font-size: 0.74rem;
        font-weight: 800;
    }
    .btn-filter-badge[hidden] { display: none; }

    @media (max-width: 720px) {
        .main { padding: 24px 16px 64px; }
        .page-header { margin-bottom: 22px; gap: 12px; }
        .page-title { font-size: clamp(1.75rem, 7.5vw, 2.35rem); }
        .toolbar { gap: 10px; margin-bottom: 20px; }
        .search-input { padding: 12px 42px 12px 14px; font-size: 0.9rem; }
        .btn-filter { padding: 12px 14px; font-size: 0.88rem; gap: 6px; }
        .user-card {
            display: grid;
            grid-template-columns: 44px minmax(0, 1fr) 38px;
            align-items: center;
            gap: 10px 12px;
            padding: 14px;
        }
        .user-avatar { grid-column: 1; grid-row: 1; width: 44px; height: 44px; }
        .user-info { grid-column: 2; grid-row: 1; min-width: 0; }
        .user-nome { font-size: 0.95rem; line-height: 1.28; overflow-wrap: anywhere; margin-bottom: 2px; }
        .user-sub { font-size: 0.8rem; }
        .user-card > .menu-wrap { grid-column: 3; grid-row: 1; }
        .user-card > .menu-wrap .btn-menu { width: 38px; height: 38px; }
        .user-badges { grid-column: 1 / -1; grid-row: 2; gap: 6px; }
        .user-badges:not(:has(> span:not([style*="display:none"]):not([style*="display: none"]))) { display: none; }
        .badge-bloqueado,
        .badge-prebloqueado { white-space: normal; font-size: 0.72rem; }
        .modal { margin: 16px; padding: 24px 20px; max-height: calc(100dvh - 32px); overflow-y: auto; }
        .modal-actions { flex-wrap: wrap; }
        .modal-actions button { flex: 1 1 110px; padding: 11px 14px; }
        .toast { max-width: calc(100vw - 32px); white-space: normal; text-align: center; }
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
                <?php $notificacoesPerfil = './notificacao.php'; require __DIR__ . '/../includes/menu_notificacoes.php'; ?>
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
    <input type="hidden" id="gerenciarUserCsrf" name="csrf_gerenciar_user" value="<?= htmlspecialchars($_SESSION['csrf_gerenciar_user'], ENT_QUOTES, 'UTF-8') ?>">

    <div class="page-header">
        <h1 class="page-title">Usuários</h1>
        <a href="./index.php" class="btn-back" aria-label="Voltar">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="15 18 9 12 15 6"/>
            </svg>
        </a>
    </div>

    <!-- Barra de busca -->
    <form class="toolbar" method="GET" action="">
        <div class="search-wrap">
            <input
                class="search-input"
                type="text"
                name="q"
                placeholder="Pesquisar por usuário"
                value="<?= htmlspecialchars($search) ?>"
            >
            <button type="submit" class="search-btn" aria-label="Buscar">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="11" cy="11" r="8"/>
                    <line x1="21" y1="21" x2="16.65" y2="16.65"/>
                </svg>
            </button>
        </div>

        <button type="button" class="btn-filter" id="openFilterBtn" onclick="abrirFiltroUsuarios()" aria-haspopup="dialog" aria-controls="filterUsersModal" aria-expanded="false">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/>
            </svg>
            Filtrar
            <span class="btn-filter-badge" id="filterCountBadge" hidden>0</span>
        </button>
    </form>

    <?php if (!$db_ok): ?>
    <div style="background-color:var(--bg-superficie);border:1px solid var(--borda-erro-sutil);border-radius:16px;padding:40px;text-align:center;color:var(--texto-suave);">
        <h2 style="color:var(--cor-erro);margin-bottom:8px;">Banco de dados indisponível</h2>
        <p>Não foi possível carregar os usuários. Verifique a conexão com o MySQL.</p>
    </div>
    <?php elseif (empty($usuarios)): ?>
        <p class="empty-state">Nenhum usuário encontrado<?= $search !== '' ? ' para "' . htmlspecialchars($search) . '"' : '' ?>.</p>
    <?php else: ?>

    <p class="empty-state" id="filterEmptyUsers" hidden>Nenhum usuário encontrado com os filtros selecionados.</p>
    <div class="user-list">
        <?php foreach ($usuarios as $u): ?>
        <?php
            $preBloqueadoManual = (int) ($u['pre_bloqueado_manual'] ?? 0) === 1;
            $preAutoStatus = $preBloqueioAutoMap[(int) $u['id_user']] ?? ['pre_bloqueado' => false, 'motivo' => ''];
            $preBloqueadoAuto = (($preAutoStatus['pre_bloqueado'] ?? false) === true);
            $motivoAuto = trim((string) ($preAutoStatus['motivo'] ?? ''));
            $mostrarPreBadge = $preBloqueadoManual || $preBloqueadoAuto;
            $preTipoRaw = mb_strtolower(trim((string) ($u['pre_bloqueado_por_tipo'] ?? '')));
            $preTipo = $preTipoRaw === 'admin' ? 'Adm.' : 'Lab.';
            $preNome = trim((string) ($u['pre_bloqueado_por_nome'] ?? ''));
            if ($preNome === '') $preNome = 'Usuário';
            $preBadgeText = $preBloqueadoManual
                ? ('Bloqueado, por ' . $preTipo . ': ' . $preNome)
                : ($preBloqueadoAuto ? 'Bloqueado, automaticamente.' : 'Bloqueado');
            $preBadgeTitle = $preBloqueadoManual
                ? (string) ($u['pre_bloqueio_motivo'] ?? '')
                : $motivoAuto;
            $preBlockMode = $preBloqueadoManual
                ? 'remover_manual'
                : ($preBloqueadoAuto ? 'auto' : 'bloquear');
            $preBlockIsUnblock = ($preBlockMode !== 'bloquear');
        ?>
        <div class="user-card <?= $u['bloqueado'] ? 'bloqueado' : '' ?> <?= $mostrarPreBadge ? 'prebloqueado' : '' ?>" id="card-<?= $u['id_user'] ?>" data-user-id="<?= (int) $u['id_user'] ?>" data-user-name="<?= htmlspecialchars($u['nome'], ENT_QUOTES, 'UTF-8') ?>">

            <div class="user-avatar">
                <?php $fotoUserUrl = resolverUrlImagem($u['foto_perfil'] ?? ''); ?>
                <?php if ($fotoUserUrl !== ''): ?>
                    <img src="<?= htmlspecialchars($fotoUserUrl) ?>" alt="Foto de <?= htmlspecialchars($u['nome']) ?>" onerror="this.style.display='none';this.nextElementSibling.style.display='block';">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" style="display:none">
                        <path d="M12 12c2.7 0 4.8-2.1 4.8-4.8S14.7 2.4 12 2.4 7.2 4.5 7.2 7.2 9.3 12 12 12zm0 2.4c-3.2 0-9.6 1.6-9.6 4.8v2.4h19.2v-2.4c0-3.2-6.4-4.8-9.6-4.8z"/>
                    </svg>
                <?php else: ?>
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M12 12c2.7 0 4.8-2.1 4.8-4.8S14.7 2.4 12 2.4 7.2 4.5 7.2 7.2 9.3 12 12 12zm0 2.4c-3.2 0-9.6 1.6-9.6 4.8v2.4h19.2v-2.4c0-3.2-6.4-4.8-9.6-4.8z"/>
                    </svg>
                <?php endif; ?>
            </div>

            <div class="user-info">
                <p class="user-nome"><?= htmlspecialchars($u['nome']) ?></p>
                <p class="user-sub">Aluno • <?= htmlspecialchars(usuarioOrigemAcesso($u)) ?></p>
                <?php if ($u['matricula'] !== null && $u['matricula'] !== ''): ?>
                    <p class="user-matricula">Matrícula: <?= htmlspecialchars($u['matricula']) ?></p>
                <?php endif; ?>
            </div>

            <div class="user-badges">
                <span
                    class="badge-bloqueado"
                    id="badge-<?= $u['id_user'] ?>"
                    <?= $u['bloqueado'] ? '' : 'style="display:none"' ?>
                >Banido</span>

                <span
                    class="badge-prebloqueado"
                    id="prebadge-<?= $u['id_user'] ?>"
                    <?= $mostrarPreBadge ? '' : 'style="display:none"' ?>
                    title="<?= htmlspecialchars($preBadgeTitle) ?>"
                ><?= htmlspecialchars($preBadgeText) ?></span>
            </div>

            <div class="menu-wrap" id="menu-<?= $u['id_user'] ?>">
                <button
                    class="btn-menu"
                    onclick="toggleMenu(<?= $u['id_user'] ?>, event)"
                    aria-label="Ações"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="8"  y1="6"  x2="21" y2="6"/>
                        <line x1="8"  y1="12" x2="21" y2="12"/>
                        <line x1="8"  y1="18" x2="21" y2="18"/>
                        <line x1="3"  y1="6"  x2="3.01" y2="6"/>
                        <line x1="3"  y1="12" x2="3.01" y2="12"/>
                        <line x1="3"  y1="18" x2="3.01" y2="18"/>
                    </svg>
                </button>

                <div class="action-dropdown" role="menu">

                    <button type="button" onclick="openNoticeModal(<?= (int) $u['id_user'] ?>, this.closest('.user-card').dataset.userName)">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/>
                            <path d="M13.73 21a2 2 0 0 1-3.46 0"/>
                        </svg>
                        Mandar aviso
                    </button>

                    <?php if (!$u['bloqueado']): ?>
                    <button type="button"
                        class="<?= $preBlockIsUnblock ? 'unblock' : 'danger' ?>"
                        id="btn-preblock-<?= $u['id_user'] ?>"
                        data-pre-mode="<?= $preBlockMode ?>"
                        onclick="togglePreBlock(this)"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="9"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                        <?= $preBlockIsUnblock ? 'Remover bloqueio' : 'Bloquear' ?>
                    </button>
                    <?php endif; ?>

                </div>
            </div>

        </div>
        <?php endforeach; ?>
    </div>

    <?php endif; ?>

</main>

<!-- ══════════════════ MODAL ══════════════════ -->
<div class="modal-overlay" id="noticeModal" onclick="closeModalOnBackdrop(event)">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
        <h2 class="modal-title" id="modalTitle">Mandar aviso</h2>
        <p class="modal-recipient">Para: <span id="modalRecipient">—</span></p>

        <div>
            <label for="noticeTitulo">Título</label>
            <input
                type="text"
                id="noticeTitulo"
                placeholder="Ex: Devolução pendente"
                maxlength="150"
            >
        </div>

        <div>
            <label for="noticeMensagem">Mensagem</label>
            <textarea
                id="noticeMensagem"
                placeholder="Escreva a mensagem para o estudante…"
                maxlength="500"
            ></textarea>
            <span class="notice-contador" id="noticeContador">0/500</span>
        </div>

        <div>
            <label>Rosto da notificação <span style="color:var(--texto-placeholder);font-weight:400">(opcional)</span></label>
            <div class="face-picker" id="facePicker">
                <button type="button" class="face-btn" data-humor="feliz" onclick="selectFace(this)">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="2" y="3" width="20" height="16" rx="3"/>
                        <circle cx="8" cy="10" r="1" fill="currentColor"/>
                        <circle cx="16" cy="10" r="1" fill="currentColor"/>
                        <path d="M9 14c.8 1 5.2 1 6 0"/>
                        <line x1="12" y1="19" x2="12" y2="21"/>
                        <line x1="8" y1="21" x2="16" y2="21"/>
                    </svg>
                    Feliz
                </button>
                <button type="button" class="face-btn" data-humor="neutro" onclick="selectFace(this)">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="2" y="3" width="20" height="16" rx="3"/>
                        <circle cx="8" cy="10" r="1" fill="currentColor"/>
                        <circle cx="16" cy="10" r="1" fill="currentColor"/>
                        <line x1="9" y1="14" x2="15" y2="14"/>
                        <line x1="12" y1="19" x2="12" y2="21"/>
                        <line x1="8" y1="21" x2="16" y2="21"/>
                    </svg>
                    Neutro
                </button>
                <button type="button" class="face-btn" data-humor="triste" onclick="selectFace(this)">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="2" y="3" width="20" height="16" rx="3"/>
                        <circle cx="8" cy="10" r="1" fill="currentColor"/>
                        <circle cx="16" cy="10" r="1" fill="currentColor"/>
                        <path d="M9 15c.8-1 5.2-1 6 0"/>
                        <line x1="12" y1="19" x2="12" y2="21"/>
                        <line x1="8" y1="21" x2="16" y2="21"/>
                    </svg>
                    Triste
                </button>
            </div>
        </div>

        <div class="modal-actions">
            <button class="btn-cancel" onclick="closeNoticeModal()">Cancelar</button>
            <button class="btn-send" id="btnSend" onclick="sendNotice()">Enviar</button>
        </div>
    </div>
</div>

<!-- ══════════════════ MODAL BLOQUEIO AUTOMÁTICO ══════════════════ -->
<div class="modal-overlay" id="autoBlockModal" onclick="if (event.target === this) closeAutoBlockModal()">
    <div class="modal auto-block-modal" role="dialog" aria-modal="true" aria-labelledby="autoBlockTitle">
        <div class="auto-block-head">
            <div>
                <h2 class="modal-title" id="autoBlockTitle">Bloqueio automático</h2>
                <p class="auto-block-sub">Usuário: <strong id="autoBlockUserName">—</strong></p>
            </div>
            <button type="button" class="auto-block-close" onclick="closeAutoBlockModal()" aria-label="Fechar aviso">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>

        <div class="auto-block-box">
            <span class="auto-block-icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="12" y1="8" x2="12" y2="12"/>
                    <line x1="12" y1="16" x2="12.01" y2="16"/>
                </svg>
            </span>
            <div>
                <p>O desbloqueio só acontece quando o usuário devolver o produto — assim que a devolução for confirmada, ele será desbloqueado automaticamente.</p>
                <p style="margin-top:8px;">Caso ele já tenha devolvido, <a href="./acessar.php" class="auto-block-link">clique aqui</a>.</p>
            </div>
        </div>

        <div class="modal-actions">
            <button type="button" class="btn-send" id="btnAutoBlockOk" onclick="closeAutoBlockModal()">Entendi</button>
        </div>
    </div>
</div>

<!-- Toast -->
<dialog class="block-dialog" id="manualBlockDialog" aria-labelledby="manualBlockTitle">
    <form class="modal" id="manualBlockForm">
        <h2 class="modal-title" id="manualBlockTitle">Bloquear novos pedidos</h2>
        <p class="modal-recipient" id="manualBlockStudent"></p>
        <div id="manualBlockReasonField">
            <label for="manualBlockReason">Motivo do bloqueio</label>
            <textarea id="manualBlockReason" maxlength="500"></textarea>
        </div>
        <p class="block-error" id="manualBlockError" role="alert" hidden></p>
        <div class="modal-actions">
            <button type="button" class="btn-cancel" id="manualBlockCancel">Cancelar</button>
            <button type="submit" class="btn-send" id="manualBlockSubmit">Confirmar</button>
        </div>
    </form>
</dialog>

<div class="toast" id="toast" role="status"></div>

<script src="../assets/js/gestao-usuarios.js?v=1"></script>
<script>
/* ── Menus de ação ───────────────────────────────── */
function toggleMenu(id, e) {
    e.stopPropagation();
    const wrap   = document.getElementById('menu-' + id);
    const isOpen = wrap.classList.contains('open');
    closeAllMenus();
    if (!isOpen) wrap.classList.add('open');
}

function closeAllMenus() {
    document.querySelectorAll('.menu-wrap.open').forEach(el => el.classList.remove('open'));
}

document.addEventListener('click', closeAllMenus);

const csrfGerenciarUser = document.getElementById('gerenciarUserCsrf').value;
function svgAlertCircle() {
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>`;
}

function atualizarBotaoPreBlock(botao, preManualAtivo, preAutoAtivo) {
    if (!botao) return;
    botao.style.display = '';
    if (preManualAtivo) {
        botao.className = 'unblock';
        botao.dataset.preMode = 'remover_manual';
        botao.innerHTML = svgAlertCircle() + ' Remover bloqueio';
    } else if (preAutoAtivo) {
        botao.className = 'unblock';
        botao.dataset.preMode = 'auto';
        botao.innerHTML = svgAlertCircle() + ' Remover bloqueio';
    } else {
        botao.className = 'danger';
        botao.dataset.preMode = 'bloquear';
        botao.innerHTML = svgAlertCircle() + ' Bloquear';
    }
}

function openAutoBlockModal(nome) {
    const nomeEl = document.getElementById('autoBlockUserName');
    if (nomeEl) nomeEl.textContent = nome || 'Usuário';
    const modal = document.getElementById('autoBlockModal');
    if (!modal) return;
    modal.classList.add('open');
    setTimeout(() => document.getElementById('btnAutoBlockOk')?.focus(), 50);
}

function closeAutoBlockModal() {
    document.getElementById('autoBlockModal')?.classList.remove('open');
}

const manualBlockDialog = document.getElementById('manualBlockDialog');
const manualBlockForm = document.getElementById('manualBlockForm');
const manualBlockReason = document.getElementById('manualBlockReason');
const manualBlockError = document.getElementById('manualBlockError');
const manualBlockSubmit = document.getElementById('manualBlockSubmit');
const manualBlockCancel = document.getElementById('manualBlockCancel');

function togglePreBlock(botao) {
    const card = botao.closest('.user-card');
    closeAllMenus();

    if (botao.dataset.preMode === 'auto') {
        openAutoBlockModal(card.dataset.userName);
        return;
    }
    const bloquear = botao.dataset.preMode !== 'remover_manual';
    manualBlockForm.dataset.userId = card.dataset.userId;
    manualBlockForm.dataset.bloquear = bloquear ? '1' : '0';
    document.getElementById('manualBlockTitle').textContent = bloquear ? 'Bloquear novos pedidos' : 'Remover bloqueio manual';
    document.getElementById('manualBlockStudent').textContent = card.dataset.userName;
    document.getElementById('manualBlockReasonField').hidden = !bloquear;
    manualBlockReason.required = bloquear;
    manualBlockReason.value = '';
    manualBlockError.hidden = true;
    manualBlockDialog.showModal();
    (bloquear ? manualBlockReason : manualBlockCancel).focus();
}

manualBlockCancel.addEventListener('click', () => manualBlockDialog.close());
manualBlockDialog.addEventListener('cancel', event => {
    if (manualBlockSubmit.disabled) event.preventDefault();
});

manualBlockForm.addEventListener('submit', event => {
    event.preventDefault();
    if (manualBlockSubmit.disabled) return;
    const id = manualBlockForm.dataset.userId;
    manualBlockError.hidden = true;
    manualBlockSubmit.disabled = manualBlockCancel.disabled = true;
    fetch('./gerenciar_user.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrfGerenciarUser, 'Accept': 'application/json' },
        body: new URLSearchParams({
            action: 'toggle_preblock',
            id_user: id,
            bloquear: manualBlockForm.dataset.bloquear,
            motivo: manualBlockReason.value.trim(),
        })
    })
    .then(r => r.json())
    .then(data => {
        if (!data.ok) {
            throw new Error(data.error || 'Não foi possível alterar o bloqueio.');
        }

        manualBlockDialog.close();
        const card = document.getElementById('card-' + id);
        const badge = document.getElementById('prebadge-' + id);
        const botao = document.getElementById('btn-preblock-' + id);
        const preManualLabel = (data.pre_manual_label || '').trim();
        const preAutoAtivo = (data.pre_bloqueado_auto ?? false) === true || (data.pre_bloqueado_auto ?? 0) === 1;
        const motivoAuto = (data.motivo_auto || '').trim();

        if ((data.pre_bloqueado ?? 0) === 1) {
            card.classList.add('prebloqueado');
            if (badge) {
                badge.style.display = '';
                badge.textContent = preManualLabel || 'Bloqueado';
                badge.title = data.motivo || '';
            }
            atualizarBotaoPreBlock(botao, true, preAutoAtivo);
            showToast('Usuário bloqueado e notificado.', 'error');
        } else {
            if (preAutoAtivo) {
                card.classList.add('prebloqueado');
                if (badge) {
                    badge.style.display = '';
                    badge.textContent = 'Bloqueado, automaticamente.';
                    badge.title = motivoAuto || 'Bloqueado automático';
                }
            } else {
                card.classList.remove('prebloqueado');
                if (badge) {
                    badge.style.display = 'none';
                    badge.textContent = 'Bloqueado';
                    badge.title = '';
                }
            }
            atualizarBotaoPreBlock(botao, false, preAutoAtivo);
            showToast('Bloqueio removido.', 'success');
        }
        reordenarUsuariosPorSituacao();
        aplicarFiltroUsuarios();
        if (!card.hidden) card.querySelector('.btn-menu').focus();
    })
    .catch(erro => {
        manualBlockError.textContent = erro instanceof SyntaxError
            ? 'A resposta do servidor foi inválida. Recarregue a página.'
            : erro.message || 'Falha de comunicação.';
        manualBlockError.hidden = false;
    })
    .finally(() => { manualBlockSubmit.disabled = manualBlockCancel.disabled = false; });
});

/* ── Modal de aviso ──────────────────────────────── */
let currentUserId = null;
let selectedHumor = '';

function selectFace(btn) {
    document.querySelectorAll('#facePicker .face-btn').forEach(b => b.classList.remove('selected'));
    if (selectedHumor === btn.dataset.humor) {
        selectedHumor = '';
    } else {
        btn.classList.add('selected');
        selectedHumor = btn.dataset.humor;
    }
}

function openNoticeModal(id, nome) {
    closeAllMenus();
    currentUserId = id;
    selectedHumor = '';
    document.getElementById('modalRecipient').textContent  = nome;
    document.getElementById('noticeTitulo').value          = '';
    document.getElementById('noticeMensagem').value        = '';
    const noticeCont = document.getElementById('noticeContador');
    if (noticeCont) noticeCont.textContent = '0/500';
    document.querySelectorAll('#facePicker .face-btn').forEach(b => b.classList.remove('selected'));
    document.getElementById('noticeModal').classList.add('open');
    setTimeout(() => document.getElementById('noticeTitulo').focus(), 50);
}

document.getElementById('noticeMensagem')?.addEventListener('input', function () {
    const noticeCont = document.getElementById('noticeContador');
    if (noticeCont) noticeCont.textContent = this.value.length + '/500';
});

function closeNoticeModal() {
    document.getElementById('noticeModal').classList.remove('open');
    currentUserId = null;
}

function closeModalOnBackdrop(e) {
    if (e.target === document.getElementById('noticeModal')) closeNoticeModal();
}

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
        closeNoticeModal();
        closeAutoBlockModal();
        fecharFiltroUsuarios();
    }
});

/* ── Modal de filtro de usuários ─────────────────── */
function abrirFiltroUsuarios() {
    const modal = document.getElementById('filterUsersModal');
    if (!modal) return;
    modal.classList.add('open');
    document.getElementById('openFilterBtn')?.setAttribute('aria-expanded', 'true');
}

function fecharFiltroUsuarios() {
    const modal = document.getElementById('filterUsersModal');
    if (!modal) return;
    modal.classList.remove('open');
    document.getElementById('openFilterBtn')?.setAttribute('aria-expanded', 'false');
}

function aplicarFiltroUsuarios() {
    const selecionados = [...document.querySelectorAll('input[name="filtro_situacao"]:checked')].map(el => el.value);
    const cards = [...document.querySelectorAll('.user-list .user-card')];
    let visiveis = 0;

    cards.forEach(card => {
        const banido = card.classList.contains('bloqueado');
        const bloqueado = card.classList.contains('prebloqueado');
        let mostrar = true;
        if (selecionados.length > 0) {
            mostrar = (
                (selecionados.includes('ativos') && !banido && !bloqueado) ||
                (selecionados.includes('bloqueados') && bloqueado && !banido) ||
                (selecionados.includes('banidos') && banido)
            );
        }
        card.hidden = !mostrar;
        if (mostrar) visiveis++;
    });

    const badge = document.getElementById('filterCountBadge');
    if (badge) {
        badge.textContent = String(selecionados.length);
        badge.hidden = selecionados.length === 0;
    }

    const empty = document.getElementById('filterEmptyUsers');
    if (empty) {
        empty.hidden = cards.length === 0 || visiveis > 0;
    }
    fecharFiltroUsuarios();
}

function limparFiltroUsuarios() {
    document.querySelectorAll('input[name="filtro_situacao"]').forEach(el => { el.checked = false; });
    aplicarFiltroUsuarios();
}

function sendNotice() {
    if (!currentUserId) return;

    const titulo   = document.getElementById('noticeTitulo').value.trim();
    const mensagem = document.getElementById('noticeMensagem').value.trim();

    if (!mensagem) {
        document.getElementById('noticeMensagem').focus();
        showToast('Escreva uma mensagem antes de enviar.', 'error');
        return;
    }

    const btn = document.getElementById('btnSend');
    btn.disabled    = true;
    btn.textContent = 'Enviando…';

    fetch('', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrfGerenciarUser, 'Accept': 'application/json' },
        body: new URLSearchParams({
            action:   'send_notice',
            id_user:  currentUserId,
            titulo:   titulo || 'Aviso do Laboratório',
            mensagem: mensagem,
            humor:    selectedHumor
        })
    })
    .then(r => r.json())
    .then(data => {
        if (data.ok) {
            closeNoticeModal();
            showToast('Aviso enviado com sucesso!', 'success');
        } else {
            showToast('Erro: ' + data.error, 'error');
        }
    })
    .catch(() => showToast('Falha de comunicação.', 'error'))
    .finally(() => {
        btn.disabled    = false;
        btn.textContent = 'Enviar';
    });
}

/* ── Toast ───────────────────────────────────────── */
let toastTimer = null;

function showToast(msg, type = '') {
    const el = document.getElementById('toast');
    el.textContent = msg;
    el.className   = 'toast ' + type;
    void el.offsetWidth;
    el.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => el.classList.remove('show'), 3000);
}
</script>

<!-- ══════════════════ MODAL FILTRAR USUÁRIOS ══════════════════ -->
<div class="modal-overlay" id="filterUsersModal" onclick="if (event.target === this) fecharFiltroUsuarios()">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="filterUsersTitle" style="max-width:420px;">
        <h2 class="modal-title" id="filterUsersTitle">Filtrar alunos</h2>
        <fieldset class="filter-group">
            <legend>Situação da conta</legend>
            <label class="filter-option">
                <input type="checkbox" name="filtro_situacao" value="ativos">
                <span>Sem bloqueio (ativos)</span>
            </label>
            <label class="filter-option">
                <input type="checkbox" name="filtro_situacao" value="bloqueados">
                <span>Bloqueados (manual ou atraso)</span>
            </label>
            <label class="filter-option">
                <input type="checkbox" name="filtro_situacao" value="banidos">
                <span>Banidos</span>
            </label>
        </fieldset>
        <div class="modal-actions">
            <button type="button" class="btn-cancel" onclick="limparFiltroUsuarios()">Limpar</button>
            <button type="button" class="btn-send" onclick="aplicarFiltroUsuarios()">Aplicar</button>
        </div>
    </div>
</div>

</body>
</html>
