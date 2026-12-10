<?php
require_once __DIR__ . '/includes/auth_check.php';
checkAccess(['estudante', 'laboratorista', 'admin']);
require_once __DIR__ . '/includes/perfil_pessoal.php';
$csrfPerfil = tokenPerfilPessoal();

require_once __DIR__ . '/../src/config/database.php';
require_once __DIR__ . '/../src/services/pedidos_historico.php';
require_once __DIR__ . '/../src/services/pedidos_limites.php';
require_once __DIR__ . '/../src/services/auditoria_admin.php';
require_once __DIR__ . '/includes/pre_bloqueio_aluno.php';

/* ── Dados do usuário: carregados da sessão ── */
$perfilAtual = $_SESSION['auth_user']['perfil'];
$ehEstudante = $perfilAtual === 'estudante';
$ehAdmin = $perfilAtual === 'admin';
$abaPedidos = ($_GET['aba'] ?? '') === 'vagas' ? 'vagas' : 'historico';
$abaAdmin = ($_GET['aba'] ?? '') === 'limite' ? 'limite' : 'historico';
$filtroHistoricoAdmin = (string) ($_GET['filtro'] ?? 'todos');
if (!isset(AUDITORIA_ADMIN_FILTROS[$filtroHistoricoAdmin])) {
    $filtroHistoricoAdmin = 'todos';
}
$paginaHistoricoAdmin = filter_var(
    $_GET['pagina'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1, 'max_range' => 100000]]
) ?: 1;
$vagasPerfil = null;
$csrfLimitePedidos = $ehAdmin ? ($_SESSION['csrf_limite_pedidos'] ??= bin2hex(random_bytes(32))) : '';
$limitePedidos = null;
$erroLimitePedidos = '';
$limiteSalvo = $ehAdmin && ($_GET['limite_pedidos'] ?? '') === 'salvo';
$historicoAdmin = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'salvar-limite-pedidos') {
    if (!$ehAdmin) {
        negarAcesso(403, 'Somente administradores podem alterar o limite de pedidos.');
    }
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrfLimitePedidos, $_POST['csrf'])) {
        negarAcesso(403, 'Atualize a página para alterar o limite de pedidos.');
    }
    $novoLimite = filter_var(
        $_POST['limite_ativos'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 2147483647]]
    );
    if ($novoLimite === false) {
        $erroLimitePedidos = 'Informe um número inteiro maior que zero.';
        $abaAdmin = 'limite';
    } else {
        try {
            $pdoLimite = db();
            $limiteAnterior = pedidoLimiteAtivos($pdoLimite);
            $pdoLimite->prepare(
                'INSERT INTO Configuracao_Pedidos (id_configuracao, limite_ativos) VALUES (1, ?)
                 ON DUPLICATE KEY UPDATE limite_ativos = VALUES(limite_ativos)'
            )->execute([$novoLimite]);
            registrarAuditoriaAdmin(
                $pdoLimite,
                (int) ($_SESSION['auth_user']['id'] ?? 0),
                'alterar_limite_pedidos',
                'Configuracao_Pedidos',
                ['limite_anterior' => $limiteAnterior, 'limite_novo' => $novoLimite]
            );
            header('Location: ./perfil.php?aba=limite&limite_pedidos=salvo#adminPerfil', true, 303);
            exit;
        } catch (Throwable $erro) {
            error_log('Limite de pedidos: ' . $erro::class . ' (' . $erro->getCode() . ')');
            $erroLimitePedidos = 'Não foi possível salvar o limite agora.';
            $abaAdmin = 'limite';
        }
    }
}

if ($ehAdmin && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['formato'] ?? '') === 'json_historico') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $idAdmin = (int) ($_SESSION['auth_user']['id'] ?? 0);
        $dadosHist = listarHistoricoAdmin(db(), $idAdmin, $filtroHistoricoAdmin, $paginaHistoricoAdmin);
        echo json_encode(['ok' => true] + $dadosHist, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (Throwable $erro) {
        error_log('Histórico admin JSON: ' . $erro::class . ' (' . $erro->getCode() . ')');
        http_response_code(500);
        echo json_encode(['ok' => false, 'erro' => 'Não foi possível carregar o histórico agora.'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

$page_title = 'Perfil';
require_once __DIR__ . '/includes/header.php';
$usuario_role = match ($perfilAtual) {
    'admin' => 'Administrador',
    'laboratorista' => 'Laboratorista',
    default => 'Aluno',
};
$painelPerfil = $basePath . match ($perfilAtual) {
    'admin' => '/pages_admin/index.php',
    'laboratorista' => '/pages_laboratorista/index.php',
    default => '/index.php',
};
$notificacoesPerfil = match ($perfilAtual) {
    'estudante' => $basePath . '/pages_aluno/notificacoes.php',
    'laboratorista' => $basePath . '/pages_laboratorista/notificacao.php',
    default => null,
};
$alunoPreBloqueado = false;

/* ── Pedidos: serão carregados do BD ── */
$pedidos = [];
$db_ok = false;

$foto_perfil      = null;
$perfil_email     = '';
$perfil_matricula = '';
$perfil_google = false;
$perfil_visitante = false;
$perfil_email_verificado = false;

try {
    $pdo = db();
    $id_usuario = $_SESSION['auth_user']['id'] ?? null;

    if ($id_usuario) {
        if ($ehEstudante) {
            $statusPreBloqueio = aluno_pre_bloqueio_status($pdo, (int) $id_usuario);
            $alunoPreBloqueado = ($statusPreBloqueio['pre_bloqueado'] ?? false) === true;
        }

        $stmt = $pdo->prepare('SELECT nome, foto_perfil, email, matricula, google_sub, forma_login, email_verificado_em FROM Usuario WHERE id_user = :id');
        $stmt->execute(['id' => $id_usuario]);
        $row_up           = $stmt->fetch();
        $foto_perfil      = $row_up ? ($row_up['foto_perfil'] ?: null) : null;
        $perfil_email     = $row_up ? (string)($row_up['email']     ?? '') : '';
        $usuario_nome = $row_up ? (string) $row_up['nome'] : $usuario_nome;
        $perfil_matricula = $row_up ? (string) ($row_up['matricula'] ?? '') : '';
        $perfil_google = $row_up && $row_up['google_sub'] !== null;
        $perfil_visitante = $row_up && ($row_up['forma_login'] ?? '') === 'visitante';
        $perfil_email_verificado = $row_up && !empty($row_up['email_verificado_em']);

        /* Sincroniza sessão */
        $_SESSION['auth_user']['foto_perfil'] = $foto_perfil;

        if ($ehEstudante) {
            $getCols = static function (PDO $pdo, string $table): array {
                $stmtCols = $pdo->prepare('
                    SELECT COLUMN_NAME
                    FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table
                ');
                $stmtCols->execute(['table' => $table]);
                return $stmtCols->fetchAll(PDO::FETCH_COLUMN);
            };

            $pedidoCols = $getCols($pdo, 'Pedido');
            $statusCol = in_array('status_pedido', $pedidoCols, true) ? 'status_pedido'
                : (in_array('status', $pedidoCols, true) ? 'status' : null);
            $numeroCol = in_array('numero_pedido', $pedidoCols, true) ? 'numero_pedido' : null;
            $dataCriacaoCol = in_array('data_criacao', $pedidoCols, true) ? 'data_criacao' : null;
            $dataAtualizacaoCol = in_array('data_atualizacao', $pedidoCols, true) ? 'data_atualizacao' : null;
            $devolucaoPrevistaCol = in_array('data_devolucao_prevista', $pedidoCols, true) ? 'data_devolucao_prevista' : null;

            if ($statusCol !== null) {
                try {
                    $limite = pedidoLimiteAtivos($pdo);
                    $ocupadas = pedidoContarAtivos($pdo, (int) $id_usuario, $statusCol);
                    $vagasPerfil = ['limite' => $limite, 'ocupadas' => $ocupadas, 'livres' => max(0, $limite - $ocupadas)];
                } catch (Throwable $erro) {
                    error_log('Vagas do perfil: ' . $erro::class . ' (' . $erro->getCode() . ')');
                }

                $selectNumero = ($numeroCol !== null ? 'p.' . $numeroCol : 'p.id_pedido') . ' AS numero_pedido';
                $selectStatus = 'p.' . $statusCol . ' AS status_pedido';
                $selectDevPrev = ($devolucaoPrevistaCol !== null ? 'p.' . $devolucaoPrevistaCol : 'NULL') . ' AS data_devolucao_prevista';

                if ($dataAtualizacaoCol !== null && $dataCriacaoCol !== null) {
                    $selectData = "DATE_FORMAT(COALESCE(p.{$dataAtualizacaoCol}, p.{$dataCriacaoCol}), '%d/%m/%Y') AS ultima_atualizacao";
                } elseif ($dataAtualizacaoCol !== null) {
                    $selectData = "DATE_FORMAT(p.{$dataAtualizacaoCol}, '%d/%m/%Y') AS ultima_atualizacao";
                } elseif ($dataCriacaoCol !== null) {
                    $selectData = "DATE_FORMAT(p.{$dataCriacaoCol}, '%d/%m/%Y') AS ultima_atualizacao";
                } else {
                    $selectData = 'NULL AS ultima_atualizacao';
                }

                $orderBy = $dataAtualizacaoCol !== null ? 'p.' . $dataAtualizacaoCol . ' DESC, p.id_pedido DESC' : 'p.id_pedido DESC';
                $datasHistorico = array_map(static fn ($col) => 'p.' . $col, array_filter([$dataAtualizacaoCol, $dataCriacaoCol]));
                $whereHistorico = '';
                if ($datasHistorico) {
                    $dataHistorico = count($datasHistorico) > 1 ? 'COALESCE(' . implode(', ', $datasHistorico) . ')' : $datasHistorico[0];
                    $whereHistorico = "AND (p.{$statusCol} " . PEDIDOS_STATUS_ABERTOS_SQL
                        . " OR {$dataHistorico} IS NULL OR {$dataHistorico} >= " . HISTORICO_CORTE_SQL . ')';
                }

                $stmt = $pdo->prepare("
                    SELECT
                        p.id_pedido,
                        {$selectNumero},
                        {$selectStatus},
                        {$selectData},
                        {$selectDevPrev}
                    FROM Pedido p
                    WHERE p.id_user = :id_user
                    {$whereHistorico}
                    ORDER BY {$orderBy}
                    LIMIT 20
                ");
                $stmt->execute(['id_user' => $id_usuario]);
                $pedidosDb = $stmt->fetchAll();
                $itensPorPedido = !empty($pedidosDb)
                    ? pedidoResumoItensLote($pdo, array_column($pedidosDb, 'id_pedido'))
                    : [];

                foreach ($pedidosDb as $row) {
                    $idPed = (int) $row['id_pedido'];
                    $status = (string) ($row['status_pedido'] ?? 'pendente');
                    $statusInfo = pedidoStatusInfo($status, 'estudante');
                    $emAtraso = pedidoEstaEmAtraso($status, $row['data_devolucao_prevista'] ?? null);
                    $resumoPed = $itensPorPedido[$idPed] ?? null;

                    $pedidos[] = [
                        'id_pedido' => $idPed,
                        'numero' => $row['numero_pedido'] ?? $row['id_pedido'],
                        'numero_pedido' => $row['numero_pedido'] ?? $row['id_pedido'],
                        'titulo_item' => $resumoPed['titulo'] ?? '',
                        'extras_item' => $resumoPed['extras'] ?? '',
                        'resumo_itens' => $resumoPed['resumo_completo'] ?? '',
                        'ultima_atualizacao' => $row['ultima_atualizacao'] ?? '—',
                        'status' => $statusInfo['class'],
                        'status_pedido' => $status,
                        'status_label' => $statusInfo['label'],
                        'em_atraso' => $emAtraso,
                    ];
                }
            }
        } elseif ($ehAdmin) {
            try {
                $limitePedidos = pedidoLimiteAtivos($pdo);
            } catch (Throwable $erro) {
                error_log('Limite de pedidos (perfil): ' . $erro::class . ' (' . $erro->getCode() . ')');
            }
            try {
                $historicoAdmin = listarHistoricoAdmin(
                    $pdo,
                    (int) $id_usuario,
                    $filtroHistoricoAdmin,
                    $paginaHistoricoAdmin
                );
            } catch (Throwable $erro) {
                error_log('Histórico admin (perfil): ' . $erro::class . ' (' . $erro->getCode() . ')');
            }
        }
    }
    $db_ok = true;
} catch (Throwable) {
    /* BD indisponível */
    $foto_perfil = $_SESSION['auth_user']['foto_perfil'] ?? null;
}

$usuario_role = $alunoPreBloqueado ? 'Aluno | Bloqueado para pedidos' : $usuario_role;
?>

<style>
    /* ══════════════════════════════════════════
       CONTEÚDO PRINCIPAL
    ══════════════════════════════════════════ */
        .main {
            padding: 40px 40px 60px;
            max-width: 1300px;
            margin: 0 auto;
        }

        /* ── Cabeçalho da página ──────────────── */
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

        .btn-back svg {
            width: 20px;
            height: 20px;
        }

        /* ── Card de perfil ───────────────────── */
        .profile-card {
            background-color: var(--bg-superficie);
            border: 1px solid var(--borda-padrao);
            border-radius: 20px;
            padding: 28px 36px;
            display: flex;
            align-items: center;
            gap: 32px;
            margin-bottom: 48px;
        }

        .profile-card.prebloqueado {
            background-color: var(--bg-erro-card);
            border-color: var(--borda-erro);
        }

        .profile-card.prebloqueado .profile-role {
            color: var(--texto-erro);
            font-weight: 700;
        }

        .profile-avatar-wrap {
            position: relative;
            width: 110px;
            height: 110px;
            padding: 0;
            border: 0;
            border-radius: 12px;
            background: none;
            color: inherit;
            font: inherit;
            flex-shrink: 0;
            cursor: pointer;
        }

        .profile-avatar {
            width: 110px;
            height: 110px;
            border-radius: 12px;
            background-color: var(--bg-controle);
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            transition: filter 0.2s;
        }

        .profile-avatar-wrap:hover .profile-avatar {
            filter: brightness(0.55);
        }

        .profile-avatar svg {
            width: 64px;
            height: 64px;
            color: var(--texto-auxiliar);
        }

        .profile-avatar img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .avatar-overlay {
            position: absolute;
            inset: 0;
            border-radius: 12px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 4px;
            opacity: 0;
            transition: opacity 0.2s;
            pointer-events: none;
            color: #fff;
            font-size: 0.72rem;
            font-weight: 600;
            text-align: center;
        }

        .profile-avatar-wrap:hover .avatar-overlay,
        .profile-avatar-wrap:focus-visible .avatar-overlay {
            opacity: 1;
        }

        .avatar-overlay svg {
            width: 24px;
            height: 24px;
        }

        .avatar-hint {
            font-size: 0.75rem;
            color: var(--texto-auxiliar);
            margin-top: 6px;
            text-align: center;
            line-height: 1.3;
        }

        /* Toast de feedback */
        .toast {
            position: fixed;
            bottom: 28px;
            left: 50%;
            transform: translateX(-50%) translateY(20px);
            background-color: var(--bg-superficie);
            border: 1px solid var(--borda-controle);
            color: var(--texto-principal);
            padding: 12px 24px;
            border-radius: 12px;
            font-size: 0.9rem;
            box-shadow: var(--sombra-toast);
            opacity: 0;
            transition: opacity 0.25s, transform 0.25s;
            z-index: 9999;
            pointer-events: none;
            white-space: nowrap;
        }

        .toast.show {
            opacity: 1;
            transform: translateX(-50%) translateY(0);
        }

        .toast.erro { border-color: var(--borda-erro); color: var(--texto-erro); }
        .toast.ok   { border-color: var(--borda-sucesso); color: var(--texto-sucesso); }

        .profile-info {
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            gap: 6px;
        }

        .profile-role {
            font-size: 0.9rem;
            color: var(--texto-secundario);
        }

        .profile-name {
            font-size: 2.2rem;
            font-weight: 800;
            color: var(--texto-principal);
            text-align: right;
            overflow-wrap: anywhere;
        }

        /* Toggle tema */
        .theme-toggle {
            display: flex;
            align-items: center;
            background-color: var(--bg-controle);
            border: 1px solid var(--borda-controle);
            border-radius: 50px;
            overflow: hidden;
            margin-top: 8px;
        }

        .theme-toggle button {
            padding: 5px 18px;
            background: none;
            border: none;
            color: var(--texto-secundario);
            font-size: 0.8rem;
            cursor: pointer;
            border-radius: 50px;
            transition: background-color 0.15s, color 0.15s;
        }

        .theme-toggle button.active {
            background-color: var(--bg-acao-primaria);
            color: var(--texto-acao-primaria);
            font-weight: 600;
        }

        /* ── Histórico de pedidos ─────────────── */
        .perfil-pedidos-nav {
            display: flex;
            justify-content: flex-end;
            margin-bottom: 15px;
        }

        .perfil-pedidos-tabs {
            position: relative;
            isolation: isolate;
            display: inline-grid;
            grid-template-columns: repeat(2, minmax(92px, 1fr));
            padding: 4px;
            border: 1px solid var(--borda-controle);
            border-radius: 999px;
            background: var(--bg-controle);
        }

        .perfil-pedidos-tabs::before {
            content: '';
            position: absolute;
            z-index: -1;
            inset: 4px auto 4px 4px;
            width: calc((100% - 8px) / 2);
            border-radius: 999px;
            background: var(--bg-acao-primaria);
            transition: transform 180ms ease;
        }

        .perfil-pedidos-tabs[data-aba="vagas"]::before,
        .perfil-pedidos-tabs.perfil-admin-tabs[data-aba="limite"]::before { transform: translateX(100%); }
        .perfil-admin-tabs { grid-template-columns: repeat(2, minmax(126px, 1fr)); }
        .perfil-pedidos-tabs a {
            padding: 7px 14px;
            text-align: center;
            text-decoration: none;
            border-radius: 999px;
            color: var(--texto-secundario);
            font-size: .86rem;
            font-weight: 650;
            white-space: nowrap;
        }

        .perfil-pedidos-tabs a[aria-selected="true"] { color: var(--texto-acao-primaria); }
        .perfil-pedidos-tabs a:focus-visible,
        .perfil-vagas a:focus-visible,
        .admin-historico-filtros a:focus-visible,
        .admin-historico-paginacao a:focus-visible { outline: 2px solid var(--texto-info-icone); outline-offset: 2px; }
        #pedidosPerfil [hidden],
        #adminPerfil [hidden] { display: none; }

        /* ── Painel do administrador no perfil ─── */
        .admin-limite-card {
            display: grid;
            gap: 18px;
            padding: clamp(18px, 3vw, 26px);
            border: 1px solid var(--borda-padrao);
            border-radius: 16px;
            background: var(--bg-superficie);
        }
        .admin-limite-form {
            display: grid;
            gap: 8px;
        }
        .admin-limite-form label {
            color: var(--texto-secundario);
            font-size: .88rem;
            font-weight: 600;
        }
        .admin-limite-form-row {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }
        .admin-limite-form input {
            width: 140px;
            padding: 10px 14px;
            border-radius: 10px;
            border: 1.5px solid var(--borda-campo);
            background: var(--bg-campo-interno);
            color: var(--texto-principal);
            font: 600 1rem/1.3 'Segoe UI', Arial, sans-serif;
            outline: none;
            transition: border-color .15s;
        }
        .admin-limite-form input:focus { border-color: var(--borda-foco); }
        .admin-limite-form button {
            padding: 11px 20px;
            border-radius: 10px;
            border: 1px solid transparent;
            background: var(--bg-acao-primaria);
            color: var(--texto-acao-primaria);
            font: 650 .9rem/1.2 'Segoe UI', Arial, sans-serif;
            cursor: pointer;
            transition: background-color .15s;
        }
        .admin-limite-form button:hover { background: var(--bg-acao-primaria-hover); }
        .admin-limite-status {
            padding: 10px 14px;
            border-radius: 10px;
            font-size: .88rem;
            font-weight: 600;
            margin: 0;
        }
        .admin-limite-status.ok {
            background: var(--bg-sucesso-sutil);
            border: 1px solid var(--borda-sucesso);
            color: var(--cor-sucesso);
        }
        .admin-limite-status.erro {
            background: var(--bg-erro-sutil);
            border: 1px solid var(--borda-erro);
            color: var(--cor-erro-claro);
        }
        .admin-limite-hint {
            margin: 0;
            color: var(--texto-secundario);
            font-size: .86rem;
            line-height: 1.5;
        }

        .admin-historico-topo {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 16px;
        }
        .admin-historico-topo .section-title { margin-bottom: 0; }
        .admin-historico-total {
            padding: 5px 12px;
            border-radius: 999px;
            background: var(--bg-controle);
            border: 1px solid var(--borda-controle);
            color: var(--texto-secundario);
            font-size: .8rem;
            font-weight: 650;
        }
        .admin-historico-filtros {
            position: relative;
            isolation: isolate;
            display: inline-flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 6px;
            padding: 5px;
            margin-bottom: 18px;
            border-radius: 999px;
            background: var(--bg-controle);
            border: 1px solid var(--borda-controle);
        }
        .admin-filtro-indicador {
            position: absolute;
            top: 0;
            left: 0;
            z-index: 0;
            border-radius: 999px;
            background: var(--bg-acao-primaria);
            pointer-events: none;
            opacity: 0;
            transition: transform 280ms cubic-bezier(0.22, 1, 0.36, 1), width 280ms cubic-bezier(0.22, 1, 0.36, 1), height 280ms cubic-bezier(0.22, 1, 0.36, 1), opacity 180ms ease;
        }
        .admin-historico-filtros a {
            position: relative;
            z-index: 1;
            padding: 7px 14px;
            border-radius: 999px;
            background: transparent;
            border: 1px solid transparent;
            color: var(--texto-secundario);
            font-size: .82rem;
            font-weight: 650;
            text-decoration: none;
            transition: color 200ms ease, background-color 180ms ease;
            white-space: nowrap;
        }
        .admin-historico-filtros a:hover:not(.ativo) {
            color: var(--texto-principal);
            background: var(--bg-controle-hover);
        }
        .admin-historico-filtros a.ativo {
            color: var(--texto-acao-primaria);
        }
        .admin-historico-filtros.sem-indicador a.ativo {
            background: var(--bg-acao-primaria);
        }
        .admin-nav-barra {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            margin-bottom: 12px;
            animation: adminPainelEntrar 260ms cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .admin-nav-barra button {
            padding: 7px 14px;
            border-radius: 8px;
            background: var(--bg-controle);
            border: 1px solid var(--borda-controle);
            color: var(--texto-principal);
            font-size: .8rem;
            font-weight: 600;
            white-space: nowrap;
            flex-shrink: 0;
            cursor: pointer;
            transition: background-color .15s, border-color .15s, color .15s;
        }
        .admin-nav-barra button:hover {
            background: var(--bg-erro-hover);
            border-color: var(--borda-erro);
            color: var(--cor-erro-claro);
        }
        .admin-historico-conteudo {
            transition: opacity 180ms ease, transform 220ms cubic-bezier(0.22, 1, 0.36, 1);
        }
        .admin-historico-conteudo.carregando {
            opacity: .42;
            transform: translateY(4px);
            pointer-events: none;
        }
        @keyframes adminPainelEntrar {
            from { opacity: 0; transform: translateY(8px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        @keyframes adminCardEntrar {
            from { opacity: 0; transform: translateY(10px) scale(0.99); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }
        #adminPerfil [role="tabpanel"]:not([hidden]) {
            animation: adminPainelEntrar 280ms cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .admin-log-card {
            background-color: var(--bg-superficie);
            border: 1px solid var(--borda-padrao);
            border-radius: 16px;
            padding: 18px 22px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            animation: adminCardEntrar 320ms cubic-bezier(0.22, 1, 0.36, 1) both;
            animation-delay: var(--card-delay, 0ms);
            transition: transform 180ms ease, border-color 180ms ease, background-color 180ms ease;
        }
        .admin-log-card:hover {
            transform: translateY(-1px);
            border-color: var(--borda-forte);
        }
        @media (prefers-reduced-motion: reduce) {
            .admin-filtro-indicador,
            .admin-historico-conteudo,
            .admin-log-card,
            .admin-nav-barra,
            #adminPerfil [role="tabpanel"]:not([hidden]) {
                animation: none !important;
                transition: none !important;
            }
        }
        @media (max-width: 640px) {
            .admin-historico-filtros { border-radius: 16px; }
        }
        .admin-log-info {
            flex: 1;
            min-width: 0;
            display: grid;
            gap: 4px;
        }
        .admin-log-titulo {
            font-size: .98rem;
            font-weight: 700;
            color: var(--texto-principal);
            overflow-wrap: anywhere;
        }
        .admin-log-desc {
            font-size: .88rem;
            color: var(--texto-secundario);
            line-height: 1.4;
            overflow-wrap: anywhere;
        }
        .admin-log-badge {
            padding: 6px 13px;
            border-radius: 999px;
            font-size: .76rem;
            font-weight: 700;
            white-space: nowrap;
            flex-shrink: 0;
            border: 1px solid transparent;
        }
        .admin-log-badge.tom-info {
            background: var(--bg-info-badge);
            color: var(--texto-info);
            border-color: var(--borda-info);
        }
        .admin-log-badge.tom-sucesso {
            background: var(--bg-sucesso-badge);
            color: var(--texto-sucesso);
            border-color: var(--borda-sucesso);
        }
        .admin-log-badge.tom-alerta {
            background: var(--bg-alerta-badge);
            color: var(--texto-alerta);
            border-color: var(--borda-alerta);
        }
        .admin-log-badge.tom-erro {
            background: var(--bg-erro-badge);
            color: var(--texto-erro);
            border-color: var(--borda-erro);
        }
        .admin-log-badge.tom-neutro {
            background: var(--bg-controle);
            color: var(--texto-secundario);
            border-color: var(--borda-controle);
        }
        .admin-historico-paginacao {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 18px;
        }
        .admin-historico-paginacao a {
            padding: 8px 14px;
            border-radius: 10px;
            background: var(--bg-controle);
            border: 1px solid var(--borda-controle);
            color: var(--texto-principal);
            font-size: .84rem;
            font-weight: 600;
            text-decoration: none;
            transition: background-color .15s;
        }
        .admin-historico-paginacao a:hover { background: var(--bg-controle-hover); }
        .admin-historico-paginacao span {
            color: var(--texto-secundario);
            font-size: .84rem;
            font-weight: 600;
        }
        @media (max-width: 640px) {
            .admin-log-card { flex-direction: column; align-items: flex-start; gap: 10px; }
        }

        .perfil-vagas {
            display: grid;
            gap: 16px;
            padding: clamp(16px, 3vw, 24px);
            border: 1px solid var(--borda-padrao);
            border-radius: 16px;
            background: var(--bg-superficie);
        }

        .perfil-vagas-resumo { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 128px), 1fr)); gap: 12px; margin: 0; }
        .perfil-vagas-resumo div { display: grid; gap: 5px; padding: 12px 15px; border-radius: 12px; background: var(--bg-controle); }
        .perfil-vagas-resumo dt, .perfil-vagas p { color: var(--texto-secundario); font-size: .88rem; }
        .perfil-vagas-resumo dd { margin: 0; color: var(--texto-principal); font-weight: 750; font-size: 1.3rem; }
        .perfil-vagas progress { width: 100%; height: 8px; border: 0; border-radius: 999px; accent-color: var(--texto-info-icone); background: var(--bg-controle); }
        .perfil-vagas progress::-webkit-progress-bar { border-radius: 999px; background: var(--bg-controle); }
        .perfil-vagas progress::-webkit-progress-value { border-radius: 999px; background: var(--texto-info-icone); }
        .perfil-vagas progress::-moz-progress-bar { border-radius: 999px; background: var(--texto-info-icone); }
        .perfil-vagas p { margin: 0; }
        .perfil-vagas a { justify-self: start; color: var(--texto-principal); font-size: .9rem; font-weight: 650; text-underline-offset: 3px; }
        @media (prefers-reduced-motion: reduce) { .perfil-pedidos-tabs::before { transition: none; } }

        @media (max-width: 640px) {
            .main { padding-inline: 18px; }
            .profile-card { gap: 14px; padding: 18px; }
            .profile-avatar-wrap, .profile-avatar { width: 64px; height: 64px; }
            .profile-avatar svg { width: 36px; height: 36px; }
            .profile-name { font-size: 1.4rem; }
            .theme-toggle button { padding-inline: 12px; }
        }

        .section-title {
            font-size: 1.8rem;
            font-weight: 800;
            color: var(--texto-principal);
            margin-bottom: 20px;
        }

        .orders-list {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .order-card {
            background-color: var(--bg-superficie);
            border: 1px solid var(--borda-padrao);
            border-radius: 16px;
            padding: 20px 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
        }

        .order-info {
            flex: 1;
            min-width: 0;
        }

        .order-title-row {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 5px;
        }

        .order-number {
            font-size: 1.02rem;
            font-weight: 700;
            color: var(--texto-principal);
            overflow-wrap: anywhere;
        }

        .order-code-tag {
            padding: 2px 9px;
            border-radius: 999px;
            background-color: var(--bg-controle);
            border: 1px solid var(--borda-controle);
            color: var(--texto-secundario);
            font-size: 0.74rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .order-date {
            font-size: 0.82rem;
            color: var(--texto-suave);
        }

        .order-actions {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-shrink: 0;
        }

        .status-badge {
            padding: 8px 18px;
            border-radius: 8px;
            font-size: 0.82rem;
            font-weight: 700;
            cursor: default;
            white-space: nowrap;
        }

        .status-badge.enviado {
            background-color: var(--status-enviado-bg);
            color: var(--status-enviado-texto);
        }

        .status-badge.em-separacao {
            background-color: var(--status-separacao-bg);
            color: var(--status-separacao-texto);
        }

        .status-badge.pronto-para-retirada,
        .status-badge.renovacao-solicitada {
            background-color: var(--status-pronto-bg);
            color: var(--status-pronto-texto);
        }

        .status-badge.em-andamento {
            background-color: var(--status-andamento-bg);
            color: var(--status-andamento-texto);
        }

        .status-badge.finalizado {
            background-color: var(--status-finalizado-bg);
            color: var(--status-finalizado-texto);
        }

        .status-badge.cancelado,
        .status-badge.negado,
        .status-badge.em-atraso {
            background-color: var(--status-cancelado-bg);
            color: var(--status-cancelado-texto);
        }

        .btn-details {
            width: 42px;
            height: 42px;
            border-radius: 10px;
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

        .btn-details:hover { background-color: var(--bg-controle-hover); }

        .btn-details svg {
            width: 20px;
            height: 20px;
        }
    </style>
<link rel="stylesheet" href="<?= htmlspecialchars($basePath . '/assets/css/recorte-foto-perfil.css?v=1', ENT_QUOTES, 'UTF-8') ?>">
</head>
<body>

<!-- ══════════════════ NAVBAR ══════════════════ -->
<nav class="navbar">

    <a href="<?= htmlspecialchars($painelPerfil) ?>" class="nav-logo">C.I.R.C.U.I.T.O.</a>

    <?php if ($ehEstudante): ?>
    <form class="nav-search" action="<?= htmlspecialchars($painelPerfil) ?>" method="GET">
        <input
            type="text"
            name="q"
            placeholder="Pesquise por categoria, nome do item, etc."
            value="<?= htmlspecialchars($_GET['q'] ?? '') ?>"
        >
        <button type="submit" aria-label="Buscar">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor" stroke-width="2.5"
                 stroke-linecap="round" stroke-linejoin="round">
                <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
            </svg>
        </button>
    </form>
    <?php endif; ?>

    <div class="nav-actions">

        <?php if ($ehEstudante): ?>
        <a href="<?= htmlspecialchars($basePath) ?>/pages_aluno/carrinho.php" class="nav-action-btn">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/>
                <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
            </svg>
            Carrinho
        </a>

        <a href="<?= htmlspecialchars($basePath) ?>/pages_aluno/verpedidos.php" class="nav-action-btn">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/>
                <line x1="3" y1="6" x2="21" y2="6"/>
                <path d="M16 10a4 4 0 0 1-8 0"/>
            </svg>
            Pedidos
        </a>

        <?php endif; ?>

        <!-- Usuário + dropdown -->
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
                <?php require __DIR__ . '/includes/menu_perfil.php'; ?>
                <?php if ($notificacoesPerfil !== null): ?>
                <?php require __DIR__ . '/includes/menu_notificacoes.php'; ?>
                <?php endif; ?>
                <a href="<?= htmlspecialchars($basePath) ?>/logout.php" role="menuitem">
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
    /* Dropdown do usuário */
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

    <!-- Cabeçalho -->
    <div class="page-header">
        <h1 class="page-title">Página do usuário</h1>
        <div style="display:flex;gap:10px;align-items:center;">
            <button class="btn-edit-perfil" onclick="openPerfilModal()" title="Editar meu perfil" aria-label="Editar perfil">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M17 3a2.828 2.828 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5L17 3z"/>
                </svg>
            </button>
            <a href="<?= htmlspecialchars($painelPerfil) ?>" class="btn-back" aria-label="Voltar">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="15 18 9 12 15 6"/>
                </svg>
            </a>
        </div>
    </div>

    <!-- Input de upload oculto -->
    <input type="file" id="inputFoto" accept="image/jpeg,image/png,image/webp,image/gif" style="display:none">

    <!-- Toast -->
    <div class="toast" id="toast"></div>

    <!-- Card de perfil -->
    <div class="profile-card <?= $alunoPreBloqueado ? 'prebloqueado' : '' ?>">
        <button type="button" class="profile-avatar-wrap" id="trocarAvatar" onclick="document.getElementById('inputFoto').click()" aria-label="Trocar foto de perfil">
            <span class="profile-avatar" id="avatarBox">
                <?php $fotoPerfilUrl = resolverUrlImagem($foto_perfil); ?>
                <?php if ($fotoPerfilUrl !== ''): ?>
                    <img src="<?= htmlspecialchars($fotoPerfilUrl) ?>" alt="Foto de perfil" id="avatarImg" onerror="this.style.display='none';this.nextElementSibling.style.display='block';">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" id="avatarIcon" style="display:none">
                        <path d="M12 12c2.7 0 4.8-2.1 4.8-4.8S14.7 2.4 12 2.4 7.2 4.5 7.2 7.2 9.3 12 12 12zm0 2.4c-3.2 0-9.6 1.6-9.6 4.8v2.4h19.2v-2.4c0-3.2-6.4-4.8-9.6-4.8z"/>
                    </svg>
                <?php else: ?>
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" id="avatarIcon">
                        <path d="M12 12c2.7 0 4.8-2.1 4.8-4.8S14.7 2.4 12 2.4 7.2 4.5 7.2 7.2 9.3 12 12 12zm0 2.4c-3.2 0-9.6 1.6-9.6 4.8v2.4h19.2v-2.4c0-3.2-6.4-4.8-9.6-4.8z"/>
                    </svg>
                <?php endif; ?>
            </span>
            <span class="avatar-overlay" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                    <polyline points="17 8 12 3 7 8"/>
                    <line x1="12" y1="3" x2="12" y2="15"/>
                </svg>
                Trocar foto
            </span>
        </button>
        <div class="profile-info">
            <span class="profile-role"><?= htmlspecialchars($usuario_role) ?></span>
            <span class="profile-name" id="perfilNomeResumo"><?= htmlspecialchars($usuario_nome) ?></span>

            <div class="theme-toggle" id="themeToggle">
                <button type="button" id="btnClaro" onclick="setTheme('claro')" aria-pressed="false">Claro</button>
                <button type="button" id="btnEscuro" onclick="setTheme('escuro')" class="active" aria-pressed="true">Escuro</button>
            </div>
        </div>
    </div>

    <?php if ($ehEstudante): ?>
    <section id="pedidosPerfil" aria-label="Pedidos no perfil">
        <div class="perfil-pedidos-nav">
            <div class="perfil-pedidos-tabs" role="tablist" aria-label="Acompanhamento de pedidos" data-aba="<?= $abaPedidos ?>">
                <a id="perfilTabHistorico" href="?aba=historico#pedidosPerfil" role="tab" aria-controls="perfilPainelHistorico" aria-selected="<?= $abaPedidos === 'historico' ? 'true' : 'false' ?>">Histórico</a>
                <a id="perfilTabVagas" href="?aba=vagas#pedidosPerfil" role="tab" aria-controls="perfilPainelVagas" aria-selected="<?= $abaPedidos === 'vagas' ? 'true' : 'false' ?>">Vagas</a>
            </div>
        </div>
    <div id="perfilPainelHistorico" role="tabpanel" aria-labelledby="perfilTabHistorico" tabindex="0"<?= $abaPedidos !== 'historico' ? ' hidden' : '' ?>>
    <!-- Histórico de pedidos -->
    <h2 class="section-title">Histórico de pedidos</h2>

    <?php if (!$db_ok): ?>
    <div style="background-color: var(--bg-superficie); border: 1px solid var(--borda-erro-sutil); border-radius: 16px; padding: 40px; text-align: center; color: var(--texto-secundario);">
        <h2 style="color: var(--cor-erro); margin-bottom: 8px;">Banco de dados indisponível</h2>
        <p>Não foi possível carregar seus pedidos. Verifique a conexão com o MySQL.</p>
    </div>
    <?php elseif (empty($pedidos)): ?>
    <div style="background-color: var(--bg-superficie); border: 1px solid var(--borda-padrao); border-radius: 16px; padding: 40px; text-align: center; color: var(--texto-suave);">
        <p>Você ainda não possui pedidos realizados.</p>
    </div>
    <?php else: ?>
    <div class="orders-list">
        <?php foreach ($pedidos as $pedido):
            $numPed = sprintf('%03d', (int) ($pedido['numero'] ?? $pedido['numero_pedido'] ?? 0));
            $tituloPed = trim((string) ($pedido['titulo_item'] ?? '')) !== ''
                ? (string) $pedido['titulo_item']
                : ('Pedido #' . $numPed);
            $extrasPed = trim((string) ($pedido['extras_item'] ?? ''));
            $resumoPed = trim((string) ($pedido['resumo_itens'] ?? '')) !== ''
                ? (string) $pedido['resumo_itens']
                : $tituloPed;
        ?>
        <div class="order-card">
            <div class="order-info">
                <div class="order-title-row">
                    <p class="order-number" title="<?= htmlspecialchars($resumoPed) ?>"><?= htmlspecialchars($tituloPed) ?></p>
                    <?php if ($extrasPed !== ''): ?>
                    <span class="order-code-tag"><?= htmlspecialchars($extrasPed) ?></span>
                    <?php endif; ?>
                    <span class="order-code-tag">Pedido #<?= htmlspecialchars($numPed) ?></span>
                </div>
                <p class="order-date">Data da última atualização: <?= htmlspecialchars($pedido['ultima_atualizacao'] ?? $pedido['data_ultima_atualizacao'] ?? '') ?></p>
            </div>
            <div class="order-actions">
                <?php if (!empty($pedido['em_atraso'])): ?>
                <span class="status-badge em-andamento">Devolução pendente</span>
                <span class="status-badge em-atraso">Em atraso</span>
                <?php else: ?>
                <span class="status-badge <?= htmlspecialchars($pedido['status'] ?? $pedido['status_pedido'] ?? '') ?>">
                    <?= htmlspecialchars($pedido['status_label'] ?? '') ?>
                </span>
                <?php endif; ?>
                <a href="<?= htmlspecialchars($basePath) ?>/pages_aluno/pedido.php?id=<?= (int) ($pedido['id_pedido'] ?? 0) ?>" class="btn-details" aria-label="Ver detalhes do pedido">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="8" y1="6" x2="21" y2="6"/>
                        <line x1="8" y1="12" x2="21" y2="12"/>
                        <line x1="8" y1="18" x2="21" y2="18"/>
                        <line x1="3" y1="6" x2="3.01" y2="6"/>
                        <line x1="3" y1="12" x2="3.01" y2="12"/>
                        <line x1="3" y1="18" x2="3.01" y2="18"/>
                    </svg>
                </a>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    </div>

    <div id="perfilPainelVagas" role="tabpanel" aria-labelledby="perfilTabVagas" tabindex="0"<?= $abaPedidos !== 'vagas' ? ' hidden' : '' ?>>
        <h2 class="section-title">Vagas de pedidos</h2>
        <div class="perfil-vagas">
            <?php if ($vagasPerfil): ?>
                <dl class="perfil-vagas-resumo">
                    <div><dt>Vagas ocupadas</dt><dd><?= $vagasPerfil['ocupadas'] ?> de <?= $vagasPerfil['limite'] ?></dd></div>
                    <div><dt>Vagas livres</dt><dd><?= $vagasPerfil['livres'] ?></dd></div>
                </dl>
                <progress max="<?= $vagasPerfil['limite'] ?>" value="<?= min($vagasPerfil['ocupadas'], $vagasPerfil['limite']) ?>" aria-label="Ocupação de vagas"></progress>
                <p>Pedidos pendentes de aprovação também ocupam vaga.</p>
            <?php else: ?>
                <p>Não foi possível consultar suas vagas agora.</p>
            <?php endif; ?>
            <a href="<?= htmlspecialchars($basePath) ?>/pages_aluno/verpedidos.php?filtro=ativos">Ver pedidos ativos</a>
        </div>
    </div>
    </section>
    <script>
        (() => {
            const seletor = document.querySelector('#pedidosPerfil [role="tablist"]');
            const abas = [...seletor.querySelectorAll('[role="tab"]')];

            function selecionar(aba) {
                for (const atual of abas) {
                    const ativa = atual === aba;
                    atual.setAttribute('aria-selected', String(ativa));
                    atual.tabIndex = ativa ? 0 : -1;
                    document.getElementById(atual.getAttribute('aria-controls')).hidden = !ativa;
                }
                seletor.dataset.aba = new URL(aba.href).searchParams.get('aba');
            }

            for (const [indice, aba] of abas.entries()) {
                aba.addEventListener('click', evento => {
                    if (evento.ctrlKey || evento.metaKey || evento.shiftKey || evento.altKey) return;
                    evento.preventDefault();
                    selecionar(aba);
                    history.replaceState(null, '', aba.href);
                });
                aba.addEventListener('keydown', evento => {
                    const destino = { ArrowLeft: 1 - indice, ArrowRight: 1 - indice, Home: 0, End: 1, ' ': indice }[evento.key];
                    if (destino === undefined) return;
                    evento.preventDefault();
                    abas[destino].focus();
                    abas[destino].click();
                });
            }

            selecionar(abas.find(aba => aba.getAttribute('aria-selected') === 'true'));
        })();
    </script>

    <?php elseif ($ehAdmin): ?>
    <section id="adminPerfil" aria-label="Configurações e histórico do administrador">
        <div class="perfil-pedidos-nav">
            <div class="perfil-pedidos-tabs perfil-admin-tabs" role="tablist" aria-label="Histórico e limite ativo da conta" data-aba="<?= htmlspecialchars($abaAdmin) ?>">
                <a id="adminTabHistorico" href="?aba=historico<?= $filtroHistoricoAdmin !== 'todos' ? '&amp;filtro=' . urlencode($filtroHistoricoAdmin) : '' ?>#adminPerfil" role="tab" aria-controls="adminPainelHistorico" aria-selected="<?= $abaAdmin === 'historico' ? 'true' : 'false' ?>">Histórico</a>
                <a id="adminTabLimite" href="?aba=limite#adminPerfil" role="tab" aria-controls="adminPainelLimite" aria-selected="<?= $abaAdmin === 'limite' ? 'true' : 'false' ?>">Limite ativo</a>
            </div>
        </div>

        <div id="adminPainelHistorico" role="tabpanel" aria-labelledby="adminTabHistorico" tabindex="0"<?= $abaAdmin !== 'historico' ? ' hidden' : '' ?>>
            <div class="admin-historico-topo">
                <h2 class="section-title">Histórico de ações</h2>
                <span class="admin-historico-total" id="adminHistoricoTotal">
                    <?php if (is_array($historicoAdmin)): ?>
                        <?= $historicoAdmin['total'] ?> <?= $historicoAdmin['total'] === 1 ? 'registro' : 'registros' ?>
                    <?php endif; ?>
                </span>
            </div>

            <div class="admin-historico-filtros sem-indicador" id="adminHistoricoFiltros" aria-label="Filtrar histórico de ações">
                <span class="admin-filtro-indicador" id="adminFiltroIndicador" aria-hidden="true"></span>
                <?php foreach (AUDITORIA_ADMIN_FILTROS as $chaveFiltro => $rotuloFiltro): ?>
                    <a href="?aba=historico<?= $chaveFiltro !== 'todos' ? '&amp;filtro=' . urlencode($chaveFiltro) : '' ?>#adminPerfil"
                       data-filtro="<?= htmlspecialchars($chaveFiltro) ?>"
                       class="<?= $filtroHistoricoAdmin === $chaveFiltro ? 'ativo' : '' ?>"
                       <?= $filtroHistoricoAdmin === $chaveFiltro ? 'aria-current="true"' : '' ?>>
                        <?= htmlspecialchars($rotuloFiltro) ?>
                    </a>
                <?php endforeach; ?>
            </div>

            <div class="admin-historico-conteudo" id="adminHistoricoConteudo">
            <?php if (!$db_ok || !is_array($historicoAdmin)): ?>
                <div style="background-color: var(--bg-superficie); border: 1px solid var(--borda-erro-sutil); border-radius: 16px; padding: 40px; text-align: center; color: var(--texto-secundario);">
                    <h3 style="color: var(--cor-erro); margin-bottom: 8px;">Histórico indisponível</h3>
                    <p>Não foi possível carregar o histórico de ações da sua conta no momento.</p>
                </div>
            <?php elseif ($filtroHistoricoAdmin === 'navegador'): ?>
                <div style="background-color: var(--bg-superficie); border: 1px solid var(--borda-padrao); border-radius: 16px; padding: 40px; text-align: center; color: var(--texto-suave);">
                    <p>Carregando histórico salvo neste navegador…</p>
                </div>
            <?php elseif (empty($historicoAdmin['itens'])): ?>
                <div style="background-color: var(--bg-superficie); border: 1px solid var(--borda-padrao); border-radius: 16px; padding: 40px; text-align: center; color: var(--texto-suave);">
                    <p><?= $filtroHistoricoAdmin === 'todos'
                        ? 'Nenhuma ação registrada na sua conta até o momento.'
                        : 'Nenhuma ação encontrada para este filtro.' ?></p>
                </div>
            <?php else: ?>
                <div class="orders-list">
                    <?php foreach ($historicoAdmin['itens'] as $indiceEv => $ev): ?>
                        <article class="admin-log-card" style="--card-delay: <?= min($indiceEv * 32, 260) ?>ms">
                            <div class="admin-log-info">
                                <p class="admin-log-titulo"><?= htmlspecialchars($ev['titulo']) ?></p>
                                <?php if ($ev['descricao'] !== ''): ?>
                                    <p class="admin-log-desc"><?= htmlspecialchars($ev['descricao']) ?></p>
                                <?php endif; ?>
                                <p class="order-date"><?= htmlspecialchars($ev['data_hora_fmt']) ?></p>
                            </div>
                            <span class="admin-log-badge tom-<?= htmlspecialchars($ev['tom']) ?>">
                                <?= htmlspecialchars($ev['categoria']) ?>
                            </span>
                        </article>
                    <?php endforeach; ?>
                </div>

                <?php if ($historicoAdmin['pagina'] > 1 || $historicoAdmin['tem_mais']):
                    $baseFiltro = $filtroHistoricoAdmin !== 'todos' ? '&filtro=' . urlencode($filtroHistoricoAdmin) : '';
                ?>
                    <nav class="admin-historico-paginacao" aria-label="Paginação do histórico">
                        <?php if ($historicoAdmin['pagina'] > 1): ?>
                            <a href="?aba=historico<?= htmlspecialchars($baseFiltro) ?>&amp;pagina=<?= $historicoAdmin['pagina'] - 1 ?>#adminPerfil" data-pagina="<?= $historicoAdmin['pagina'] - 1 ?>">← Anterior</a>
                        <?php endif; ?>
                        <span>Página <?= $historicoAdmin['pagina'] ?></span>
                        <?php if ($historicoAdmin['tem_mais']): ?>
                            <a href="?aba=historico<?= htmlspecialchars($baseFiltro) ?>&amp;pagina=<?= $historicoAdmin['pagina'] + 1 ?>#adminPerfil" data-pagina="<?= $historicoAdmin['pagina'] + 1 ?>">Próxima →</a>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
            </div>
        </div>

        <div id="adminPainelLimite" role="tabpanel" aria-labelledby="adminTabLimite" tabindex="0"<?= $abaAdmin !== 'limite' ? ' hidden' : '' ?>>
            <h2 class="section-title">Limite ativo por estudante</h2>
            <div class="admin-limite-card" id="configPedidos">
                <?php if ($limitePedidos !== null): ?>
                    <dl class="perfil-vagas-resumo">
                        <div>
                            <dt>Limite atual</dt>
                            <dd><?= $limitePedidos ?> <?= $limitePedidos === 1 ? 'pedido ativo' : 'pedidos ativos' ?></dd>
                        </div>
                        <div>
                            <dt>Aplicação</dt>
                            <dd>Todos os estudantes</dd>
                        </div>
                    </dl>

                    <?php if ($limiteSalvo): ?>
                        <p class="admin-limite-status ok" role="status">Limite atualizado com sucesso.</p>
                    <?php elseif ($erroLimitePedidos !== ''): ?>
                        <p class="admin-limite-status erro" role="alert"><?= htmlspecialchars($erroLimitePedidos) ?></p>
                    <?php endif; ?>

                    <form class="admin-limite-form" method="post" action="./perfil.php?aba=limite#adminPerfil">
                        <input type="hidden" name="acao" value="salvar-limite-pedidos">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfLimitePedidos) ?>">
                        <label for="inputLimiteAtivos">Pedidos ativos permitidos por estudante</label>
                        <div class="admin-limite-form-row">
                            <input id="inputLimiteAtivos" type="number" name="limite_ativos" min="1" max="2147483647" step="1" value="<?= $limitePedidos ?>" required>
                            <button type="submit">Salvar limite</button>
                        </div>
                    </form>

                    <p class="admin-limite-hint">Pedidos pendentes de aprovação e empréstimos em andamento ocupam vaga até a devolução registrada, cancelamento ou negação.</p>
                <?php else: ?>
                    <p class="admin-limite-hint">Não foi possível carregar a configuração do limite de pedidos agora.</p>
                <?php endif; ?>
            </div>
        </div>
    </section>
    <script>
        (() => {
            const seletor = document.querySelector('#adminPerfil [role="tablist"]');
            if (!seletor) return;
            const abas = [...seletor.querySelectorAll('[role="tab"]')];

            function selecionar(aba) {
                for (const atual of abas) {
                    const ativa = atual === aba;
                    atual.setAttribute('aria-selected', String(ativa));
                    atual.tabIndex = ativa ? 0 : -1;
                    document.getElementById(atual.getAttribute('aria-controls')).hidden = !ativa;
                }
                seletor.dataset.aba = new URL(aba.href).searchParams.get('aba') || 'historico';
            }

            for (const [indice, aba] of abas.entries()) {
                aba.addEventListener('click', evento => {
                    if (evento.ctrlKey || evento.metaKey || evento.shiftKey || evento.altKey) return;
                    evento.preventDefault();
                    selecionar(aba);
                    history.replaceState(null, '', aba.href);
                });
                aba.addEventListener('keydown', evento => {
                    const destino = { ArrowLeft: 1 - indice, ArrowRight: 1 - indice, Home: 0, End: 1, ' ': indice }[evento.key];
                    if (destino === undefined) return;
                    evento.preventDefault();
                    abas[destino].focus();
                    abas[destino].click();
                });
            }

            selecionar(abas.find(aba => aba.getAttribute('aria-selected') === 'true') || abas[0]);

            /* ── Filtros animados + Histórico do Navegador (localStorage) ── */
            const barraFiltros = document.getElementById('adminHistoricoFiltros');
            const indicador = document.getElementById('adminFiltroIndicador');
            const conteudo = document.getElementById('adminHistoricoConteudo');
            const totalBadge = document.getElementById('adminHistoricoTotal');
            const tabHistorico = document.getElementById('adminTabHistorico');
            if (!barraFiltros || !conteudo) return;

            const linksFiltro = [...barraFiltros.querySelectorAll('a[data-filtro]')];
            let filtroAtual = <?= json_encode($filtroHistoricoAdmin, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            let reqSeq = 0;

            function posicionarIndicador(link, imediato) {
                if (!indicador || !link || !link.offsetWidth) return;
                if (imediato) indicador.style.transition = 'none';
                indicador.style.width = link.offsetWidth + 'px';
                indicador.style.height = link.offsetHeight + 'px';
                indicador.style.transform = 'translate(' + link.offsetLeft + 'px, ' + link.offsetTop + 'px)';
                indicador.style.opacity = '1';
                barraFiltros.classList.remove('sem-indicador');
                if (imediato) {
                    void indicador.offsetWidth;
                    indicador.style.transition = '';
                }
            }

            function atualizarTotal(n) {
                if (!totalBadge) return;
                const qtd = Number(n) || 0;
                totalBadge.textContent = qtd + ' ' + (qtd === 1 ? 'registro' : 'registros');
            }

            function criarCard(ev, idx) {
                const art = document.createElement('article');
                art.className = 'admin-log-card';
                art.style.setProperty('--card-delay', Math.min(idx * 32, 260) + 'ms');

                const info = document.createElement('div');
                info.className = 'admin-log-info';

                const titulo = document.createElement('p');
                titulo.className = 'admin-log-titulo';
                titulo.textContent = ev.titulo || 'Ação registrada';
                info.appendChild(titulo);

                if (ev.descricao) {
                    const desc = document.createElement('p');
                    desc.className = 'admin-log-desc';
                    desc.textContent = ev.descricao;
                    info.appendChild(desc);
                }

                const dataEl = document.createElement('p');
                dataEl.className = 'order-date';
                dataEl.textContent = ev.data_hora_fmt || '—';
                info.appendChild(dataEl);

                const badge = document.createElement('span');
                const tomValido = ['info', 'sucesso', 'alerta', 'erro', 'neutro'].includes(ev.tom) ? ev.tom : 'neutro';
                badge.className = 'admin-log-badge tom-' + tomValido;
                badge.textContent = ev.categoria || 'Sistema';

                art.append(info, badge);
                return art;
            }

            function criarCaixaVazia(texto) {
                const box = document.createElement('div');
                box.style.cssText = 'background-color: var(--bg-superficie); border: 1px solid var(--borda-padrao); border-radius: 16px; padding: 40px; text-align: center; color: var(--texto-suave); animation: adminPainelEntrar 260ms cubic-bezier(0.22, 1, 0.36, 1) both;';
                const p = document.createElement('p');
                p.textContent = texto;
                box.appendChild(p);
                return box;
            }

            function renderizarLista(itens, opcoes) {
                const frag = document.createDocumentFragment();

                if (opcoes && opcoes.barraNavegador && itens.length > 0) {
                    const bar = document.createElement('div');
                    bar.className = 'admin-nav-barra';
                    const btnLimpar = document.createElement('button');
                    btnLimpar.type = 'button';
                    btnLimpar.textContent = 'Limpar navegador';
                    btnLimpar.addEventListener('click', () => {
                        window.circuitoHistoricoNavegador?.limpar();
                        showToast('Histórico do navegador limpo.', 'ok');
                    });
                    bar.appendChild(btnLimpar);
                    frag.appendChild(bar);
                }

                if (!itens.length) {
                    frag.appendChild(criarCaixaVazia(opcoes.vazioTexto));
                } else {
                    const lista = document.createElement('div');
                    lista.className = 'orders-list';
                    itens.forEach((ev, idx) => lista.appendChild(criarCard(ev, idx)));
                    frag.appendChild(lista);

                    if (opcoes.paginacao && (opcoes.paginacao.pagina > 1 || opcoes.paginacao.tem_mais)) {
                        const nav = document.createElement('nav');
                        nav.className = 'admin-historico-paginacao';
                        nav.setAttribute('aria-label', 'Paginação do histórico');
                        const baseFiltro = opcoes.filtro !== 'todos' ? '&filtro=' + encodeURIComponent(opcoes.filtro) : '';

                        if (opcoes.paginacao.pagina > 1) {
                            const ant = document.createElement('a');
                            const pAnt = opcoes.paginacao.pagina - 1;
                            ant.href = '?aba=historico' + baseFiltro + '&pagina=' + pAnt + '#adminPerfil';
                            ant.dataset.pagina = String(pAnt);
                            ant.textContent = '← Anterior';
                            nav.appendChild(ant);
                        }
                        const spanPag = document.createElement('span');
                        spanPag.textContent = 'Página ' + opcoes.paginacao.pagina;
                        nav.appendChild(spanPag);

                        if (opcoes.paginacao.tem_mais) {
                            const prox = document.createElement('a');
                            const pProx = opcoes.paginacao.pagina + 1;
                            prox.href = '?aba=historico' + baseFiltro + '&pagina=' + pProx + '#adminPerfil';
                            prox.dataset.pagina = String(pProx);
                            prox.textContent = 'Próxima →';
                            nav.appendChild(prox);
                        }
                        frag.appendChild(nav);
                    }
                }

                conteudo.replaceChildren(frag);
            }

            function renderizarNavegador() {
                const itens = window.circuitoHistoricoNavegador ? window.circuitoHistoricoNavegador.listar() : [];
                atualizarTotal(itens.length);
                renderizarLista(itens, {
                    barraNavegador: true,
                    vazioTexto: 'Nenhuma ação registrada no navegador ainda.',
                });
            }

            async function carregarFiltro(filtro, pagina, atualizarUrl) {
                filtroAtual = filtro;
                const seq = ++reqSeq;

                for (const link of linksFiltro) {
                    const ativo = link.dataset.filtro === filtro;
                    link.classList.toggle('ativo', ativo);
                    if (ativo) link.setAttribute('aria-current', 'true');
                    else link.removeAttribute('aria-current');
                    if (ativo) posicionarIndicador(link, false);
                }

                const qsFiltro = filtro !== 'todos' ? '&filtro=' + encodeURIComponent(filtro) : '';
                const qsPagina = pagina > 1 ? '&pagina=' + pagina : '';
                const novaUrl = '?aba=historico' + qsFiltro + qsPagina + '#adminPerfil';
                if (tabHistorico) tabHistorico.href = '?aba=historico' + qsFiltro + '#adminPerfil';
                if (atualizarUrl) history.replaceState(null, '', novaUrl);

                if (filtro === 'navegador') {
                    conteudo.classList.remove('carregando');
                    renderizarNavegador();
                    return;
                }

                conteudo.classList.add('carregando');
                try {
                    const res = await fetch('?aba=historico' + qsFiltro + qsPagina + '&formato=json_historico', {
                        headers: { 'Accept': 'application/json' },
                    });
                    const data = await res.json();
                    if (seq !== reqSeq) return;
                    if (!data.ok) throw new Error(data.erro || 'Erro');
                    atualizarTotal(data.total);
                    renderizarLista(data.itens || [], {
                        filtro: filtro,
                        paginacao: { pagina: data.pagina || 1, tem_mais: !!data.tem_mais },
                        vazioTexto: filtro === 'todos'
                            ? 'Nenhuma ação registrada na sua conta até o momento.'
                            : 'Nenhuma ação encontrada para este filtro.',
                    });
                } catch {
                    if (seq !== reqSeq) return;
                    conteudo.replaceChildren(criarCaixaVazia('Não foi possível carregar este filtro agora. Tente novamente.'));
                } finally {
                    if (seq === reqSeq) conteudo.classList.remove('carregando');
                }
            }

            linksFiltro.forEach(link => {
                link.addEventListener('click', ev => {
                    if (ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.altKey) return;
                    ev.preventDefault();
                    carregarFiltro(link.dataset.filtro || 'todos', 1, true);
                });
            });

            conteudo.addEventListener('click', ev => {
                const a = ev.target instanceof Element ? ev.target.closest('.admin-historico-paginacao a[data-pagina]') : null;
                if (!a || ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.altKey) return;
                ev.preventDefault();
                const pag = Number(a.dataset.pagina || 1);
                carregarFiltro(filtroAtual, pag, true);
            });

            window.addEventListener('circuito:nav-historico-atualizado', () => {
                if (filtroAtual === 'navegador') renderizarNavegador();
            });

            window.addEventListener('resize', () => {
                const ativo = barraFiltros.querySelector('a.ativo');
                if (ativo) posicionarIndicador(ativo, true);
            });

            const iniciar = () => {
                const ativo = barraFiltros.querySelector('a.ativo') || linksFiltro[0];
                if (ativo) posicionarIndicador(ativo, true);
                if (filtroAtual === 'navegador') renderizarNavegador();
            };

            /* Reposiciona indicador quando volta para a aba Histórico vindo de Limite ativo */
            if (tabHistorico) {
                tabHistorico.addEventListener('click', () => {
                    requestAnimationFrame(() => {
                        const ativo = barraFiltros.querySelector('a.ativo');
                        if (ativo) posicionarIndicador(ativo, true);
                    });
                });
            }

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', iniciar);
            } else {
                iniciar();
            }
        })();
    </script>

    <?php endif; ?>
</main>

<!-- ══════ MODAL: Editar perfil ══════ -->
<div class="perfil-overlay" id="perfilModal">
    <form class="perfil-modal" id="perfilForm" role="dialog" aria-modal="true" aria-labelledby="perfilModalTitulo" onsubmit="event.preventDefault(); savePerfilModal();">
        <div class="perfil-modal-header">
            <div>
                <h2 id="perfilModalTitulo">Editar meu perfil</h2>
                <p>Suas informações pessoais, em um só lugar.</p>
            </div>
            <button type="button" class="perfil-close" onclick="closePerfilModal()" aria-label="Fechar edição de perfil">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>
        <input type="hidden" id="csrfPerfil" name="csrf_perfil" value="<?= htmlspecialchars($csrfPerfil) ?>">
        <input type="file" id="perfilFotoInput" accept="image/jpeg,image/png,image/webp,image/gif" hidden onchange="onPerfilFoto(this)">

        <div class="perfil-foto-row">
            <div class="perfil-avatar-preview" id="perfilAvatarPreview">
                <?php if ($foto_perfil): ?>
                    <img src="<?= htmlspecialchars($foto_perfil) ?>" alt="Foto de perfil atual">
                <?php else: ?>
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                        <path d="M12 12c2.7 0 4.8-2.1 4.8-4.8S14.7 2.4 12 2.4 7.2 4.5 7.2 7.2 9.3 12 12 12zm0 2.4c-3.2 0-9.6 1.6-9.6 4.8v2.4h19.2v-2.4c0-3.2-6.4-4.8-9.6-4.8z"/>
                    </svg>
                <?php endif; ?>
            </div>
            <div class="perfil-foto-controls">
                <span class="perfil-foto-title">Foto de perfil</span>
                <button type="button" class="perfil-foto-btn" onclick="document.getElementById('perfilFotoInput').click()">Trocar foto</button>
                <p class="perfil-help">JPG, PNG, WEBP ou GIF. Até 5 MB.</p>
            </div>
        </div>

        <div class="perfil-fields">
            <div class="perfil-field-full">
                <label for="perfilNome">Nome completo</label>
                <input type="text" id="perfilNome" name="nome" value="<?= htmlspecialchars($usuario_nome) ?>" maxlength="150" autocomplete="name" required placeholder="Seu nome completo">
            </div>
            <div>
                <label for="perfilEmail">E-mail</label>
                <input type="email" id="perfilEmail" value="<?= htmlspecialchars($perfil_email) ?>" maxlength="150" readonly aria-describedby="perfilEmailHint" placeholder="Nenhum e-mail confirmado">
                <p class="perfil-help" id="perfilEmailHint"><?= $perfil_google ? 'Gerenciado pela sua conta Google.' : ($perfil_visitante ? 'Conta de visitante do ambiente de demonstração.' : ($perfil_email_verificado ? 'E-mail confirmado.' : 'Confirme o endereço para receber mensagens da sua conta.')) ?></p>
                <?php if (!$perfil_google && !$perfil_visitante): ?><a class="perfil-email-link" href="<?= htmlspecialchars($basePath) ?>/conta_email.php"><?= $perfil_email_verificado ? 'Trocar e-mail da conta' : ($perfil_email ? 'Confirmar e-mail da conta' : 'Cadastrar e-mail da conta') ?></a><?php endif; ?>
            </div>
            <div>
                <label for="perfilMatricula">Matrícula <span class="perfil-help">(opcional)</span></label>
                <input type="text" id="perfilMatricula" name="matricula" value="<?= htmlspecialchars($perfil_matricula) ?>" maxlength="50" placeholder="Sua matrícula">
            </div>
        </div>

        <div id="perfilNotice" class="perfil-notice" role="status"></div>
        <div class="perfil-modal-actions">
            <button type="button" class="perfil-btn-cancel" onclick="closePerfilModal()">Cancelar</button>
            <button type="submit" class="perfil-btn-save" id="perfilBtnSave">Salvar alterações</button>
        </div>
    </form>
</div>

<style>
    .btn-edit-perfil {
        width: 44px; height: 44px;
        border-radius: 50%;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        cursor: pointer;
        display: flex; align-items: center; justify-content: center;
        flex-shrink: 0;
        transition: background-color 0.15s;
    }
    .btn-edit-perfil:hover { background-color: var(--bg-controle-hover); }
    .btn-edit-perfil svg { width: 20px; height: 20px; }

    .perfil-foto-btn, .perfil-btn-cancel, .perfil-close {
        background: var(--bg-controle); border: 1px solid var(--borda-controle); color: var(--texto-principal);
        cursor: pointer; font: inherit; transition: background 0.15s;
    }
    .perfil-foto-btn:hover, .perfil-btn-cancel:hover, .perfil-close:hover { background: var(--bg-controle-hover); }
    .perfil-overlay { display: none; position: fixed; inset: 0; background: var(--overlay-modal); z-index: 200; align-items: center; justify-content: center; padding: 16px; }
    .perfil-overlay.open { display: flex; }
    .perfil-modal { background: var(--bg-modal); border: 1px solid var(--borda-card); border-radius: 20px; padding: 28px; width: 100%; max-width: 660px; display: flex; flex-direction: column; gap: 22px; max-height: calc(100dvh - 32px); overflow-y: auto; box-shadow: var(--sombra-modal); }
    .perfil-modal-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; }
    .perfil-modal h2 { font-size: 1.5rem; font-weight: 800; color: var(--texto-principal); margin: 0 0 6px; }
    .perfil-modal-header p { font-size: .875rem; line-height: 1.5; color: var(--texto-secundario); }
    .perfil-close { width: 34px; height: 34px; border-radius: 50%; padding: 0; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .perfil-close svg { width: 16px; height: 16px; display: block; }
    .perfil-foto-row { display: flex; align-items: center; gap: 18px; padding-bottom: 22px; border-bottom: 1px solid var(--borda-sutil); }
    .perfil-avatar-preview { width: 80px; height: 80px; border-radius: 16px; background: var(--bg-controle); border: 1px solid var(--borda-controle); overflow: hidden; flex-shrink: 0; display: flex; align-items: center; justify-content: center; }
    .perfil-avatar-preview img { width: 100%; height: 100%; object-fit: cover; }
    .perfil-avatar-preview svg { width: 38px; height: 38px; color: var(--texto-placeholder); }
    .perfil-foto-controls { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 14px; }
    .perfil-foto-title { font-size: .9rem; font-weight: 600; }
    .perfil-foto-controls .perfil-help { width: 100%; }
    .perfil-foto-btn { border-radius: 9px; padding: 8px 14px; font-size: .8rem; font-weight: 600; }
    .perfil-fields { display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr); gap: 20px 16px; }
    .perfil-fields > div { min-width: 0; }
    .perfil-field-full { grid-column: 1 / -1; }
    .perfil-modal label { display: block; font-size: .85rem; font-weight: 600; color: var(--texto-secundario); margin-bottom: 8px; }
    .perfil-modal input:not([type="hidden"]):not([type="file"]), .perfil-modal textarea {
        width: 100%; background: var(--bg-campo-interno); border: 1.5px solid var(--borda-card); border-radius: 10px;
        color: var(--texto-principal); font: .95rem/1.5 'Segoe UI', Arial, sans-serif; outline: none; padding: 10px 13px; transition: border-color .2s;
    }
    .perfil-modal textarea { resize: none; min-height: 100px; }
    .perfil-modal input::placeholder, .perfil-modal textarea::placeholder { color: var(--texto-placeholder); }
    .perfil-modal input:focus, .perfil-modal textarea:focus { border-color: var(--borda-foco); }
    .perfil-modal input[readonly] { color: var(--texto-secundario); background: var(--bg-controle); }
    .perfil-help, .perfil-counter { color: var(--texto-secundario); font-size: .75rem; line-height: 1.5; }
    .perfil-fields p.perfil-help { margin-top: 6px; }
    .perfil-email-link { display: inline-block; margin-top: 10px; font-size: .8rem; color: var(--texto-principal); text-underline-offset: 3px; }
    .perfil-description-meta { display: flex; justify-content: space-between; flex-wrap: wrap; gap: 4px 16px; margin-top: 6px; }
    .perfil-counter { margin-left: auto; font-variant-numeric: tabular-nums; }
    .perfil-counter.over-limit { color: var(--cor-erro); }
    .perfil-modal-actions { display: flex; gap: 12px; justify-content: flex-end; border-top: 1px solid var(--borda-sutil); padding-top: 20px; }
    .perfil-btn-cancel, .perfil-btn-save { padding: 11px 20px; border-radius: 10px; font-size: .875rem; font-weight: 600; }
    .perfil-btn-save { background: var(--bg-acao-primaria); color: var(--texto-acao-primaria); border: 1px solid transparent; cursor: pointer; }
    .perfil-btn-save:hover { background: var(--bg-acao-primaria-hover); }
    .perfil-btn-save:disabled { opacity: .5; cursor: not-allowed; }
    .perfil-notice { padding: 10px 14px; border-radius: 8px; font-size: .85rem; display: none; }
    .perfil-notice.ok { background: var(--bg-sucesso-sutil); border: 1px solid var(--borda-sucesso); color: var(--cor-sucesso); display: block; }
    .perfil-notice.erro { background: var(--bg-erro-sutil); border: 1px solid var(--borda-erro); color: var(--cor-erro-claro); display: block; }
    @media (max-width: 640px) {
        .perfil-fields { grid-template-columns: minmax(0, 1fr); }
        .perfil-modal { padding: 22px; gap: 20px; }
        .perfil-modal h2 { font-size: 1.3rem; }
        .perfil-modal-actions { gap: 10px; }
        .perfil-btn-cancel, .perfil-btn-save { flex: 1; padding: 11px 12px; }
    }

</style>

<?php require __DIR__ . '/includes/recorte_foto_perfil.php'; ?>
<script>
    let toastTimer;
    let focoAntesPerfil;
    let fotoSalva = <?= json_encode($foto_perfil, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let perfilSalvo = <?= json_encode(['nome' => $usuario_nome, 'email' => $perfil_email, 'matricula' => $perfil_matricula], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const fotoPendente = recorteFotoPerfil.rascunho(mostrarFotoPreview);

    function showToast(msg, tipo) {
        const t = document.getElementById('toast');
        t.textContent = msg;
        t.className = 'toast show ' + tipo;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { t.className = 'toast'; }, 3500);
    }

    function mostrarFotoPreview(url) {
        const preview = document.getElementById('perfilAvatarPreview');
        if (!url) return;
        const img = document.createElement('img');
        img.src = url;
        img.alt = 'Foto de perfil';
        preview.replaceChildren(img);
    }

    function atualizarFotoSalva(url) {
        fotoSalva = url;
        const box = document.getElementById('avatarBox');
        const img = document.createElement('img');
        img.id = 'avatarImg';
        img.alt = 'Foto de perfil';
        img.src = url;
        box.replaceChildren(img);
        if (!fotoPendente.arquivo) mostrarFotoPreview(url);
    }

    document.getElementById('inputFoto').addEventListener('change', async function () {
        let recorte;
        try {
            recorte = await recorteFotoPerfil.selecionar(this);
        } catch (erro) {
            showToast(erro.message, 'erro');
            return;
        }
        if (!recorte) return;
        const avatar = document.getElementById('trocarAvatar');
        avatar.disabled = true;
        const formData = new FormData();
        formData.append('foto', recorte);
        formData.append('csrf_perfil', document.getElementById('csrfPerfil').value);
        try {
            const res = await fetch(<?= json_encode($basePath . '/api/perfil_foto.php') ?>, { method: 'POST', body: formData });
            const data = await res.json();
            if (data.ok) {
                atualizarFotoSalva(data.url);
                showToast('Foto atualizada com sucesso!', 'ok');
            } else showToast(data.erro || 'Erro ao enviar foto.', 'erro');
        } catch {
            showToast('Erro de conexão ao enviar foto.', 'erro');
        } finally {
            avatar.disabled = false;
        }
    });

    function openPerfilModal() {
        focoAntesPerfil = document.activeElement;
        fotoPendente.limpar();
        document.getElementById('perfilForm').reset();
        document.getElementById('perfilNome').value = perfilSalvo.nome || '';
        document.getElementById('perfilEmail').value = perfilSalvo.email || '';
        document.getElementById('perfilMatricula').value = perfilSalvo.matricula || '';
        mostrarFotoPreview(fotoSalva);
        // Descarta a prévia de um arquivo cancelado quando ainda não há foto salva.
        if (!fotoSalva) document.getElementById('perfilAvatarPreview').replaceChildren(document.querySelector('#avatarBox svg').cloneNode(true));
        document.getElementById('perfilNotice').className = 'perfil-notice';
        document.getElementById('perfilModal').classList.add('open');
        document.querySelector('main').inert = true;
        document.querySelector('nav').inert = true;
        document.body.style.overflow = 'hidden';
        document.getElementById('perfilNome').focus();
    }
    function closePerfilModal() {
        if (document.getElementById('perfilBtnSave').disabled || recorteFotoPerfil.aberto()) return;
        fotoPendente.limpar();
        document.getElementById('perfilModal').classList.remove('open');
        document.querySelector('main').inert = false;
        document.querySelector('nav').inert = false;
        document.body.style.overflow = '';
        focoAntesPerfil?.focus();
    }
    document.getElementById('perfilModal').addEventListener('click', function (e) {
        if (e.target === this) closePerfilModal();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && document.getElementById('perfilModal').classList.contains('open')) closePerfilModal();
    });

    async function onPerfilFoto(input) {
        try {
            const recorte = await recorteFotoPerfil.selecionar(input);
            if (recorte) fotoPendente.definir(recorte);
        } catch (erro) {
            const notice = document.getElementById('perfilNotice');
            notice.className = 'perfil-notice erro';
            notice.textContent = erro.message;
        }
    }

    function atualizarResumoPerfil(perfil) {
        perfilSalvo = perfil;
        document.getElementById('perfilNomeResumo').textContent = perfil.nome;
        document.querySelector('.greeting strong').textContent = perfil.nome + '!';
    }

    async function savePerfilModal() {
        const btn = document.getElementById('perfilBtnSave');
        const notice = document.getElementById('perfilNotice');
        if (btn.disabled) return;
        if (!document.getElementById('perfilForm').reportValidity()) return;
        btn.disabled = true;
        btn.textContent = 'Salvando…';
        notice.className = 'perfil-notice';
        const fd = new FormData(document.getElementById('perfilForm'));
        fd.set('csrf_perfil', document.getElementById('csrfPerfil').value);
        if (fotoPendente.arquivo) fd.set('foto', fotoPendente.arquivo);
        try {
            const res = await fetch(<?= json_encode($basePath . '/api/perfil_atualizar.php') ?>, { method: 'POST', body: fd });
            const data = await res.json();
            if (data.ok) {
                atualizarResumoPerfil(data.perfil);
                if (data.foto) atualizarFotoSalva(data.foto);
                btn.disabled = false;
                closePerfilModal();
                showToast('Perfil atualizado com sucesso!', 'ok');
            } else {
                notice.className = 'perfil-notice erro';
                notice.textContent = data.erro || 'Erro ao salvar.';
            }
        } catch {
            notice.className = 'perfil-notice erro';
            notice.textContent = 'Falha de comunicação. Tente novamente.';
        } finally {
            btn.disabled = false;
            btn.textContent = 'Salvar alterações';
        }
    }
</script>

</body>
</html>
