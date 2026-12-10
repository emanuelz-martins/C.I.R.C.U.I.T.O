<?php
require_once '../includes/auth_check.php';
checkAccess(['admin']);
require_once '../../src/config/database.php';
require_once '../includes/perfil_pessoal.php';
require_once '../includes/pre_bloqueio_aluno.php';
require_once '../../src/services/avisos_fixados.php';
require_once '../../src/services/foto_perfil.php';
require_once '../../src/services/usuarios.php';
require_once '../../src/services/remocao_usuario.php';
require_once '../../src/services/auditoria_admin.php';
require_once '../../src/services/schema_compat.php';
$_SESSION['csrf_avisos'] ??= bin2hex(random_bytes(32));

/* ── Ações AJAX ─────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');

    if (!hash_equals($_SESSION['csrf_avisos'], (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_avisos'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Recarregue a página e tente novamente.']);
        exit;
    }

    try {
        $pdo     = db();
        $id_user = (int) ($_POST['id_user'] ?? 0);
        $authUser = $_SESSION['auth_user'] ?? [];
        $atorNome = trim((string) ($authUser['nome'] ?? 'Usuário'));
        $atorPerfil = (string) ($authUser['perfil'] ?? $authUser['tipo_perfil'] ?? 'admin');
        $atorLabel = $atorPerfil === 'admin' ? 'Administrador' : 'Laboratorista';

        if ($_POST['action'] === 'set_pin') {
            if ($id_user <= 0 || !in_array($_POST['fixado'] ?? null, ['0', '1'], true)) {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => 'Dados de fixação inválidos.']);
                exit;
            }
            try {
                $fixados = definirUsuarioFixadoAvisos($pdo, (int) ($authUser['id'] ?? 0), $id_user, $_POST['fixado'] === '1');
                echo json_encode(['ok' => true, 'fixados' => $fixados]);
            } catch (LengthException | InvalidArgumentException $e) {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
            } catch (DomainException $e) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
            }
            exit;
        }

        if ($id_user <= 0) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'ID de usuário inválido']);
            exit;
        }

        if ($_POST['action'] === 'remove_user') {
            if (!in_array($_POST['total'] ?? null, ['0', '1'], true)) {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => 'Selecione um tipo de remoção válido.']);
                exit;
            }
            try {
                removerUsuario($pdo, (int) ($authUser['id'] ?? 0), $id_user, $_POST['total'] === '1', (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
                echo json_encode(['ok' => true]);
            } catch (DomainException $erro) {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => $erro->getMessage()]);
            } catch (Throwable $erro) {
                http_response_code(500);
                error_log('Remoção de usuário: ' . $erro::class . ' (' . $erro->getCode() . ')');
                echo json_encode(['ok' => false, 'error' => 'Não foi possível remover este usuário.']);
            }
            exit;
        }

        /* ── Banir / Remover banimento ── */
        if ($_POST['action'] === 'toggle_block') {
            if ($id_user === (int) ($authUser['id'] ?? 0)) {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => 'Você não pode banir a própria conta.']);
                exit;
            }
            $stmtUser = $pdo->prepare('SELECT nome, bloqueado, pre_bloqueado_manual, pre_bloqueado_por_nome, pre_bloqueado_por_tipo FROM Usuario WHERE id_user = :id AND removido_em IS NULL LIMIT 1');
            $stmtUser->execute(['id' => $id_user]);
            $userRow = $stmtUser->fetch();

            if (!$userRow) {
                echo json_encode(['ok' => false, 'error' => 'Usuário não encontrado']);
                exit;
            }

            $nomeAluno = (string) ($userRow['nome'] ?? 'Usuário');
            $bloqueadoAtual = (int) ($userRow['bloqueado'] ?? 0);
            $preManualAtivo = (int) ($userRow['pre_bloqueado_manual'] ?? 0) === 1;
            $preManualTipoRaw = mb_strtolower(trim((string) ($userRow['pre_bloqueado_por_tipo'] ?? '')));
            $preManualTipo = $preManualTipoRaw === 'admin' ? 'Adm.' : 'Lab.';
            $preManualNome = trim((string) ($userRow['pre_bloqueado_por_nome'] ?? ''));
            if ($preManualNome === '') $preManualNome = 'Usuário';
            $preManualLabel = 'Bloqueado, por ' . $preManualTipo . ': ' . $preManualNome;

            if ($bloqueadoAtual === 1) {
                $pedidoColsStmt = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t');
                $pedidoColsStmt->execute(['t' => 'Pedido']);
                $pedidoCols = $pedidoColsStmt->fetchAll(PDO::FETCH_COLUMN);

                $statusCol = in_array('status_pedido', $pedidoCols, true)
                    ? 'status_pedido'
                    : (in_array('status', $pedidoCols, true) ? 'status' : null);

                if ($statusCol !== null) {
                    $stmtPendente = $pdo->prepare('SELECT 1 FROM Pedido WHERE id_user = :id_user AND ' . $statusCol . ' IN ("em-andamento", "em-atraso") LIMIT 1');
                    $stmtPendente->execute(['id_user' => $id_user]);
                    $temPacotePendente = (bool) $stmtPendente->fetchColumn();

                    if ($temPacotePendente) {
                        echo json_encode(['ok' => false, 'error' => 'Não foi possível remover o banimento: o usuário ainda não devolveu o pacote.']);
                        exit;
                    }
                }

                $pdo->prepare('UPDATE Usuario SET bloqueado = 0 WHERE id_user = :id AND removido_em IS NULL')
                    ->execute(['id' => $id_user]);

                registrarAuditoriaAdmin(
                    $pdo,
                    (int) ($authUser['id'] ?? 0),
                    'desbanir_usuario',
                    'Usuario',
                    ['id_usuario' => $id_user, 'nome_usuario' => $nomeAluno]
                );

                $mensagemNotif = sprintf(
                    'Prezado, %s. Seu banimento foi removido pelo %s: %s.',
                    $nomeAluno,
                    $atorLabel,
                    $atorNome
                );

                $notCols = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t');
                $notCols->execute(['t' => 'Notificacao']);
                $cols = $notCols->fetchAll(PDO::FETCH_COLUMN);

                if (in_array('humor', $cols, true)) {
                    $pdo->prepare('INSERT INTO Notificacao (id_user, titulo, mensagem, tipo, humor) VALUES (:u, :t, :m, :tp, :h)')
                        ->execute(['u' => $id_user, 't' => 'Banimento removido', 'm' => $mensagemNotif, 'tp' => 'aviso', 'h' => 'neutro']);
                } else {
                    $pdo->prepare('INSERT INTO Notificacao (id_user, titulo, mensagem, tipo) VALUES (:u, :t, :m, :tp)')
                        ->execute(['u' => $id_user, 't' => 'Banimento removido', 'm' => $mensagemNotif, 'tp' => 'aviso']);
                }

                $statusAuto = aluno_pre_bloqueio_status($pdo, $id_user);
                echo json_encode([
                    'ok' => true,
                    'bloqueado' => 0,
                    'pre_bloqueado_auto' => (($statusAuto['pre_bloqueado'] ?? false) === true),
                    'motivo_auto' => (string) ($statusAuto['motivo'] ?? ''),
                    'pre_manual_ativo' => $preManualAtivo,
                    'pre_manual_label' => $preManualLabel,
                ]);
                exit;
            }

            $statusAnterior = aluno_pre_bloqueio_status($pdo, $id_user);
            if (!$preManualAtivo && ($statusAnterior['pre_bloqueado'] ?? false) !== true) {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => 'Bloqueie o usuário antes de banir.']);
                exit;
            }

            $pdo->prepare('UPDATE Usuario SET bloqueado = 1 WHERE id_user = :id')
                ->execute(['id' => $id_user]);

            registrarAuditoriaAdmin(
                $pdo,
                (int) ($authUser['id'] ?? 0),
                'banir_usuario',
                'Usuario',
                ['id_usuario' => $id_user, 'nome_usuario' => $nomeAluno]
            );

            $statusAuto = aluno_pre_bloqueio_status($pdo, $id_user);
            echo json_encode([
                'ok' => true,
                'bloqueado' => 1,
                'pre_bloqueado_auto' => (($statusAuto['pre_bloqueado'] ?? false) === true),
                'motivo_auto' => (string) ($statusAuto['motivo'] ?? ''),
                'pre_manual_ativo' => $preManualAtivo,
                'pre_manual_label' => $preManualLabel,
            ]);
            exit;
        }

        if ($_POST['action'] === 'toggle_preblock') {
            $motivo = trim((string) ($_POST['motivo'] ?? ''));

            $stmtStatus = $pdo->prepare('SELECT nome, pre_bloqueado_manual FROM Usuario WHERE id_user = :id AND removido_em IS NULL LIMIT 1');
            $stmtStatus->execute(['id' => $id_user]);
            $row = $stmtStatus->fetch();

            if (!$row) {
                echo json_encode(['ok' => false, 'error' => 'Usuário não encontrado']);
                exit;
            }

            $jaPreBloqueado = (int) ($row['pre_bloqueado_manual'] ?? 0) === 1;
            $nomeAluno = (string) ($row['nome'] ?? 'Usuário');

            if (!$jaPreBloqueado && $motivo === '') {
                echo json_encode(['ok' => false, 'error' => 'Informe o motivo do bloqueio.']);
                exit;
            }

            if ($jaPreBloqueado) {
                $pdo->prepare('UPDATE Usuario SET pre_bloqueado_manual = 0, pre_bloqueio_motivo = NULL, pre_bloqueado_por_nome = NULL, pre_bloqueado_por_tipo = NULL, pre_bloqueado_em = NULL WHERE id_user = :id')
                    ->execute(['id' => $id_user]);

                registrarAuditoriaAdmin(
                    $pdo,
                    (int) ($authUser['id'] ?? 0),
                    'desbloquear_usuario',
                    'Usuario',
                    ['id_usuario' => $id_user, 'nome_usuario' => $nomeAluno]
                );

                $statusAuto = aluno_pre_bloqueio_status($pdo, $id_user);
                echo json_encode([
                    'ok' => true,
                    'pre_bloqueado' => 0,
                    'motivo' => '',
                    'pre_bloqueado_auto' => (($statusAuto['pre_bloqueado'] ?? false) === true),
                    'motivo_auto' => (string) ($statusAuto['motivo'] ?? ''),
                    'pre_manual_ativo' => false,
                    'pre_manual_label' => '',
                ]);
                exit;
            }

            $pdo->prepare('UPDATE Usuario SET pre_bloqueado_manual = 1, pre_bloqueio_motivo = :motivo, pre_bloqueado_por_nome = :ator_nome, pre_bloqueado_por_tipo = :ator_tipo, pre_bloqueado_em = NOW() WHERE id_user = :id')
                ->execute([
                    'motivo' => $motivo,
                    'ator_nome' => $atorNome,
                    'ator_tipo' => $atorPerfil,
                    'id' => $id_user,
                ]);

            registrarAuditoriaAdmin(
                $pdo,
                (int) ($authUser['id'] ?? 0),
                'bloquear_usuario',
                'Usuario',
                ['id_usuario' => $id_user, 'nome_usuario' => $nomeAluno, 'motivo' => $motivo]
            );

            $mensagemNotif = sprintf(
                'Prezado, %s. Você foi bloqueado pelo %s: %s.',
                $nomeAluno,
                $atorLabel,
                $atorNome
            );
            $atorTipoLabel = $atorPerfil === 'admin' ? 'Adm.' : 'Lab.';
            $preManualLabel = 'Bloqueado, por ' . $atorTipoLabel . ': ' . $atorNome;

            $notCols = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t');
            $notCols->execute(['t' => 'Notificacao']);
            $cols = $notCols->fetchAll(PDO::FETCH_COLUMN);

            if (in_array('humor', $cols, true)) {
                $pdo->prepare('INSERT INTO Notificacao (id_user, titulo, mensagem, tipo, humor) VALUES (:u, :t, :m, :tp, :h)')
                    ->execute(['u' => $id_user, 't' => 'Bloqueio aplicado', 'm' => $mensagemNotif, 'tp' => 'aviso', 'h' => 'neutro']);
            } else {
                $pdo->prepare('INSERT INTO Notificacao (id_user, titulo, mensagem, tipo) VALUES (:u, :t, :m, :tp)')
                    ->execute(['u' => $id_user, 't' => 'Bloqueio aplicado', 'm' => $mensagemNotif, 'tp' => 'aviso']);
            }

            $statusAuto = aluno_pre_bloqueio_status($pdo, $id_user);
            echo json_encode([
                'ok' => true,
                'pre_bloqueado' => 1,
                'motivo' => $motivo,
                'pre_bloqueado_auto' => (($statusAuto['pre_bloqueado'] ?? false) === true),
                'motivo_auto' => (string) ($statusAuto['motivo'] ?? ''),
                'pre_manual_ativo' => true,
                'pre_manual_label' => $preManualLabel,
            ]);
            exit;
        }

        /* ── Mandar aviso (hierarquia: Administrador envia somente para Laboratorista) ── */
        if ($_POST['action'] === 'send_notice') {
            $stmtDestAviso = $pdo->prepare('SELECT nome, tipo_perfil FROM Usuario WHERE id_user = ? AND removido_em IS NULL LIMIT 1');
            $stmtDestAviso->execute([$id_user]);
            $destAvisoRow = $stmtDestAviso->fetch(PDO::FETCH_ASSOC);
            if (!$destAvisoRow) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Usuário não encontrado.']);
                exit;
            }
            if ((string) ($destAvisoRow['tipo_perfil'] ?? '') !== 'laboratorista') {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => 'Administradores só podem enviar avisos para laboratoristas.']);
                exit;
            }

            $titulo   = mb_substr(trim($_POST['titulo'] ?? ''), 0, 150, 'UTF-8');
            $mensagem = mb_substr(trim($_POST['mensagem'] ?? ''), 0, 500, 'UTF-8');
            $humor    = trim($_POST['humor']    ?? '');

            if (!in_array($humor, ['feliz', 'triste', 'neutro'], true)) $humor = '';

            if ($titulo === '') $titulo = 'Aviso do Administrador';
            if ($mensagem === '') {
                echo json_encode(['ok' => false, 'error' => 'A mensagem não pode estar vazia.']);
                exit;
            }

            $remetente        = 'Admin ' . ($_SESSION['auth_user']['nome'] ?? 'Administrador');
            $mensagemFormatada = $remetente . " te enviou:\n\n" . $mensagem;
            $atorIdRemetente = (int) ($authUser['id'] ?? 0) ?: null;

            garantirColunasTabela($pdo, 'Notificacao', [
                'tipo'         => "VARCHAR(20) NOT NULL DEFAULT 'automatica'",
                'humor'        => 'VARCHAR(10) NULL DEFAULT NULL',
                'id_remetente' => 'INT NULL',
            ]);

            if ($humor !== '') {
                $pdo->prepare('INSERT INTO Notificacao (id_user, id_remetente, titulo, mensagem, tipo, humor) VALUES (:u, :rem, :t, :m, :tp, :h)')
                    ->execute(['u' => $id_user, 'rem' => $atorIdRemetente, 't' => $titulo, 'm' => $mensagemFormatada, 'tp' => 'aviso_adm', 'h' => $humor]);
            } else {
                $pdo->prepare('INSERT INTO Notificacao (id_user, id_remetente, titulo, mensagem, tipo) VALUES (:u, :rem, :t, :m, :tp)')
                    ->execute(['u' => $id_user, 'rem' => $atorIdRemetente, 't' => $titulo, 'm' => $mensagemFormatada, 'tp' => 'aviso_adm']);
            }

            $nomeDestAviso = (string) ($destAvisoRow['nome'] ?? '');
            registrarAuditoriaAdmin(
                $pdo,
                (int) ($authUser['id'] ?? 0),
                'enviar_aviso',
                'Notificacao',
                ['id_usuario' => $id_user, 'nome_usuario' => $nomeDestAviso, 'titulo' => $titulo, 'humor' => $humor]
            );

            echo json_encode(['ok' => true]);
            exit;
        }

        /* ── Alterar perfil de acesso ── */
        if ($_POST['action'] === 'change_role') {
            try {
                alterarPerfilUsuario(
                    $pdo,
                    (int) ($authUser['id'] ?? 0),
                    $id_user,
                    (string) ($_POST['tipo_perfil'] ?? ''),
                    (string) ($_SERVER['REMOTE_ADDR'] ?? '')
                );
                $stmtRole = $pdo->prepare('SELECT id_user, nome, login, matricula, email, forma_login, tipo_perfil, bloqueado FROM Usuario WHERE id_user = :id');
                $stmtRole->execute(['id' => $id_user]);
                echo json_encode(['ok' => true, 'usuario' => $stmtRole->fetch(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE);
            } catch (InvalidArgumentException $e) {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
            } catch (RuntimeException $e) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
            }
            exit;
        }

        /* ── Editar usuário (login e descrição existente preservados) ── */
        if ($_POST['action'] === 'edit_user') {
            foreach (['nome', 'email', 'matricula', 'turma'] as $campo) {
                if (isset($_POST[$campo]) && !is_string($_POST[$campo])) {
                    http_response_code(422);
                    echo json_encode(['ok' => false, 'error' => 'Dados do perfil inválidos.', 'erro' => 'Dados do perfil inválidos.']);
                    exit;
                }
            }

            $identidadeStmt = $pdo->prepare('SELECT google_sub, email FROM Usuario WHERE id_user = ? AND removido_em IS NULL');
            $identidadeStmt->execute([$id_user]);
            $identidadeAtual = $identidadeStmt->fetch();
            if (!$identidadeAtual) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Usuário não encontrado.', 'erro' => 'Usuário não encontrado.']);
                exit;
            }
            $contaGoogle = $identidadeAtual['google_sub'] !== null;
            // Nem a edição administrativa pode marcar um endereço de terceiro como confirmado.
            if (array_key_exists('email', $_POST) && trim($_POST['email']) !== (string) ($identidadeAtual['email'] ?? '')) {
                http_response_code(422);
                $avisoEmail = 'O e-mail deve ser confirmado pelo próprio usuário na opção E-mail da conta.';
                echo json_encode(['ok' => false, 'error' => $avisoEmail, 'erro' => $avisoEmail]);
                exit;
            }

            /* verifica quais colunas existem em Usuario */
            $colStmt = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t');
            $colStmt->execute(['t' => 'Usuario']);
            $userCols = $colStmt->fetchAll(PDO::FETCH_COLUMN);

            $setParts = [];
            $params   = ['id' => $id_user];

            if (array_key_exists('nome', $_POST)) {
                $nome = trim($_POST['nome']);
                if ($nome === '' || mb_strlen($nome, 'UTF-8') > 150) {
                    http_response_code(422);
                    echo json_encode(['ok' => false, 'error' => 'Informe seu nome completo, com até 150 caracteres.', 'erro' => 'Informe seu nome completo, com até 150 caracteres.']);
                    exit;
                }
                $setParts[]     = 'nome = :nome';
                $params['nome'] = $nome;
            }

            if (array_key_exists('matricula', $_POST) && in_array('matricula', $userCols, true)) {
                $matricula = trim($_POST['matricula']);
                if (mb_strlen($matricula, 'UTF-8') > 50) {
                    http_response_code(422);
                    echo json_encode(['ok' => false, 'error' => 'A matrícula deve ter até 50 caracteres.', 'erro' => 'A matrícula deve ter até 50 caracteres.']);
                    exit;
                }
                $setParts[]          = 'matricula = :matricula';
                $params['matricula'] = $matricula ?: null;
            }


            if (array_key_exists('turma', $_POST) && in_array('turma', $userCols, true)) {
                $setParts[]      = 'turma = :turma';
                $params['turma'] = trim($_POST['turma'] ?? '') ?: null;
            }



            try {
                $foto = fotoPerfilUpload($_FILES['foto'] ?? null);
                $novaFoto = atualizarPerfilComFoto($pdo, $id_user, $setParts, $params, $foto);
            } catch (DomainException $erro) {
                http_response_code(422);
                echo json_encode(['ok' => false, 'erro' => $erro->getMessage()]);
                exit;
            } catch (Throwable) {
                http_response_code(500);
                echo json_encode(['ok' => false, 'erro' => 'Não foi possível salvar o perfil. Tente novamente.']);
                exit;
            }

            $dadosStmt = $pdo->prepare('SELECT nome, email, matricula FROM Usuario WHERE id_user = ?');
            $dadosStmt->execute([$id_user]);
            $perfilSalvo = $dadosStmt->fetch(PDO::FETCH_ASSOC);

            $camposAuditados = [];
            if (array_key_exists('nome', $_POST)) {
                $camposAuditados[] = 'nome';
            }
            if (array_key_exists('matricula', $_POST) && in_array('matricula', $userCols, true)) {
                $camposAuditados[] = 'matrícula';
            }
            if (array_key_exists('turma', $_POST) && in_array('turma', $userCols, true)) {
                $camposAuditados[] = 'turma';
            }
            if ($novaFoto !== null) {
                $camposAuditados[] = 'foto';
            }
            registrarAuditoriaAdmin(
                $pdo,
                (int) ($authUser['id'] ?? 0),
                'editar_usuario',
                'Usuario',
                [
                    'id_usuario' => $id_user,
                    'nome_usuario' => (string) ($perfilSalvo['nome'] ?? ''),
                    'campos' => $camposAuditados,
                ]
            );

            if ($id_user === (int) ($_SESSION['auth_user']['id'] ?? 0)) {
                if ($novaFoto !== null) {
                    $_SESSION['auth_user']['foto_perfil'] = $novaFoto;
                }
                if (isset($perfilSalvo['nome'])) {
                    $_SESSION['auth_user']['nome'] = $perfilSalvo['nome'];
                }
            }

            echo json_encode(['ok' => true, 'foto' => $novaFoto, 'perfil' => $perfilSalvo]);
            exit;
        }

        echo json_encode(['ok' => false, 'error' => 'Ação desconhecida']);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

/* ── Carrega usuários de todos os perfis ──────────────────────── */
$usuarios = [];
$usuariosFixados = [];
$db_ok    = false;
$search   = trim($_GET['q'] ?? '');
$preBloqueioAutoMap = [];
$rotulosPerfisFiltro = ['estudante' => 'Aluno', 'laboratorista' => 'Laboratorista', 'admin' => 'Administrador'];
$rotulosSituacoesFiltro = ['bloqueados' => 'Bloqueados', 'banidos' => 'Banidos'];
$perfisRaw = (array) ($_GET['perfis'] ?? []);
if (isset($_GET['perfil']) && is_string($_GET['perfil']) && $_GET['perfil'] !== '') {
    $perfisRaw[] = $_GET['perfil'];
}
$perfisFiltro = array_values(array_unique(array_intersect(
    array_filter($perfisRaw, 'is_string'), array_keys($rotulosPerfisFiltro)
)));
$situacoesFiltro = array_values(array_unique(array_intersect(
    array_filter((array) ($_GET['situacoes'] ?? []), 'is_string'), array_keys($rotulosSituacoesFiltro)
)));
$quantidadeFiltros = count($perfisFiltro) + count($situacoesFiltro);

try {
    $pdo = db();

    /* verifica quais colunas existem */
    $colStmt = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t');
    $colStmt->execute(['t' => 'Usuario']);
    $userCols = $colStmt->fetchAll(PDO::FETCH_COLUMN);

    $selectCols = ['id_user', 'nome', 'login', 'tipo_perfil', 'bloqueado', 'foto_perfil'];
    foreach (['matricula', 'email', 'turma', 'forma_login', 'google_sub', 'cadastro_sigaa', 'pre_bloqueado_manual', 'pre_bloqueio_motivo', 'pre_bloqueado_por_nome', 'pre_bloqueado_por_tipo'] as $col) {
        if (in_array($col, $userCols, true)) $selectCols[] = $col;
    }

    $atorId = (int) ($_SESSION['auth_user']['id'] ?? 0);
    $sql    = 'SELECT ' . implode(', ', $selectCols) . " FROM Usuario WHERE removido_em IS NULL AND tipo_perfil IN ('estudante', 'laboratorista', 'admin') AND id_user <> :ator_id";
    $params = ['ator_id' => $atorId];

    if ($perfisFiltro) {
        $marcadores = [];
        foreach ($perfisFiltro as $indice => $perfilFiltro) {
            $marcadores[] = ':perfil_' . $indice;
            $params['perfil_' . $indice] = $perfilFiltro;
        }
        $sql .= ' AND tipo_perfil IN (' . implode(', ', $marcadores) . ')';
    }

    if ($search !== '') {
        $digitosBusca = preg_replace('/\D/', '', $search);
        $loginNumerico = is_string($digitosBusca) && strlen($digitosBusca) === 11;
        $sql .= ' AND (nome LIKE :q_nome OR login LIKE :q_login';
        $params['q_nome'] = '%' . $search . '%';
        $params['q_login'] = '%' . $search . '%';
        if (in_array('email', $userCols, true)) {
            $sql .= ' OR email LIKE :q_email';
            $params['q_email'] = '%' . $search . '%';
        }
        if (in_array('matricula', $userCols, true)) {
            $sql .= ' OR matricula LIKE :q_matricula';
            $params['q_matricula'] = '%' . $search . '%';
        }
        if ($loginNumerico) {
            $sql .= " OR REPLACE(REPLACE(login, '.', ''), '-', '') = :q_login_num";
            $params['q_login_num'] = $digitosBusca;
        }
        $sql .= ')';
    }

    $sql .= ' ORDER BY nome ASC, id_user ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $usuarios = $stmt->fetchAll();
    $usuariosFixados = usuariosFixadosAvisos($pdo, (int) ($_SESSION['auth_user']['id'] ?? 0));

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
    if ($situacoesFiltro) {
        $usuarios = array_values(array_filter($usuarios, static fn (array $u): bool =>
            in_array(['ativos', 'bloqueados', 'banidos'][$u['ordem_situacao']], $situacoesFiltro, true)
        ));
    }

    $db_ok    = true;
} catch (Throwable) { /* BD indisponível */ }

$page_title = 'Gerenciar usuários';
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

    .user-card.bloqueado  { border-color: var(--borda-erro); }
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
        background-color: var(--bg-roxo-badge);
        color: var(--texto-roxo);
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
    .btn-pin[aria-pressed="true"] { background-color: var(--bg-controle-ativo); border-color: var(--borda-foco); }
    .btn-pin[aria-pressed="false"] svg { transform: rotate(35deg); }
    .btn-pin:disabled { opacity: 0.35; cursor: not-allowed; }
    .btn-pin:focus-visible { outline: 2px solid var(--anel-foco); outline-offset: 3px; }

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
    .action-dropdown button.ban, .action-dropdown button.ban svg { color: var(--texto-roxo); }

    /* ── Estado vazio ───────────────────────────────── */
    .empty-state {
        text-align: center;
        padding: 60px 0;
        color: var(--texto-placeholder);
        font-size: 1rem;
    }

    /* ══════════════════════════════════════════════════
       MODAIS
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
        max-height: 90vh;
        overflow-y: auto;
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

    .modal-sender {
        font-size: 0.85rem;
        color: var(--texto-auxiliar);
        margin-top: -12px;
    }

    .modal-sender span {
        color: var(--texto-suave);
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
    .modal select,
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
    .modal select:focus,
    .modal textarea:focus { border-color: var(--borda-foco); }
    .role-summary { background: var(--bg-subpainel); border: 1px solid var(--borda-card); border-radius: 12px; padding: 14px 16px; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px 16px; font-size: 0.85rem; }
    .role-summary dt { color: var(--texto-suave); font-size: 0.76rem; margin-bottom: 2px; }
    .role-summary dd { color: var(--texto-principal); font-weight: 600; margin: 0; overflow-wrap: anywhere; }

    .modal textarea { min-height: 120px; }
    .filter-group { border: none; padding: 0; margin: 0; }
    .filter-group legend { color: var(--texto-suave); font-size: .85rem; font-weight: 600; margin-bottom: 12px; }
    .modal .filter-option { display: flex; align-items: center; gap: 10px; font-weight: 400; cursor: pointer; }
    .modal .filter-option input { width: 18px; height: 18px; padding: 0; accent-color: var(--texto-principal); }
    .filter-actions { flex-wrap: wrap; }
    .user-card[hidden], .empty-state[hidden] { display: none; }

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

    /* ── Seletor de rosto (compacto e discreto) ── */
    .face-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        flex-wrap: wrap;
        margin-top: -4px;
    }

    .face-row-label {
        font-size: 0.76rem !important;
        font-weight: 500 !important;
        color: var(--texto-placeholder) !important;
        margin-bottom: 0 !important;
    }

    .face-picker {
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }

    .face-btn {
        padding: 4px 10px;
        background-color: transparent;
        border: 1px solid var(--borda-sutil);
        border-radius: 999px;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 5px;
        transition: border-color 0.15s, background-color 0.15s, color 0.15s, opacity 0.15s;
        color: var(--texto-placeholder);
        font-size: 0.72rem;
        font-weight: 600;
        opacity: 0.75;
    }

    .face-btn svg { width: 14px; height: 14px; flex-shrink: 0; }

    .face-btn:hover {
        background-color: var(--bg-subpainel);
        border-color: var(--borda-padrao);
        color: var(--texto-secundario);
        opacity: 1;
    }

    .face-btn[data-humor="feliz"].selected  { border-color: var(--cor-sucesso); background-color: var(--bg-sucesso-sutil); color: var(--cor-sucesso); opacity: 1; }
    .face-btn[data-humor="triste"].selected { border-color: var(--cor-erro); background-color: var(--bg-erro-sutil); color: var(--cor-erro); opacity: 1; }
    .face-btn[data-humor="neutro"].selected { border-color: var(--cor-alerta); background-color: var(--bg-alerta-sutil); color: var(--cor-alerta); opacity: 1; }

    /* ── Modal Editar Perfil (idêntico ao modal + de perfil.php) ── */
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
    .perfil-close {
        width: 34px;
        height: 34px;
        border-radius: 50%;
        padding: 0;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .perfil-close svg { width: 16px; height: 16px; display: block; }
    .perfil-foto-row { display: flex; align-items: center; gap: 18px; padding-bottom: 22px; border-bottom: 1px solid var(--borda-sutil); }
    .perfil-avatar-preview { width: 80px; height: 80px; border-radius: 16px; background: var(--bg-controle); border: 1px solid var(--borda-controle); overflow: hidden; flex-shrink: 0; display: flex; align-items: center; justify-content: center; }
    .perfil-avatar-preview img { width: 100%; height: 100%; object-fit: cover; }
    .perfil-avatar-preview svg { width: 38px; height: 38px; color: var(--texto-placeholder); }
    .perfil-foto-controls { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 14px; }
    .perfil-foto-title { font-size: .9rem; font-weight: 600; color: var(--texto-principal); }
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

    /* ── Fluxo Editar Perfil do Usuário (aviso + resumo com lápis + ícone e-mail + sub-aba) ── */
    .perfil-modal.perfil-modal-sm { max-width: 480px; }
    .perfil-overlay.overlay-top { z-index: 230; }
    .perfil-btn-remover { color: var(--cor-erro); }
    #removerUsuarioModal { margin: auto; max-width: min(480px, calc(100% - 32px)); color: var(--texto-principal); }
    #removerUsuarioModal:not([open]) { display: none; }
    #removerUsuarioModal::backdrop { background: rgba(0, 0, 0, .6); }
    .remover-total-label { display: flex; gap: 10px; align-items: start; margin: 18px 0 8px; }
    #removerUsuarioModal input[type="checkbox"] { width: 16px; margin-top: 3px; }
    .remover-total-ajuda { font-size: .85rem; color: var(--texto-secundario); margin-bottom: 16px; }
    .edit-aviso-box {
        display: flex;
        gap: 14px;
        align-items: flex-start;
        padding: 16px 18px;
        border-radius: 14px;
        background: var(--bg-subpainel);
        border: 1px solid var(--borda-padrao);
        color: var(--texto-medio);
        font-size: .92rem;
        line-height: 1.55;
    }
    .edit-aviso-box strong { color: var(--texto-principal); }
    .edit-aviso-icon {
        width: 38px;
        height: 38px;
        border-radius: 10px;
        background: var(--bg-info-icone);
        color: var(--texto-info-icone);
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .edit-aviso-icon svg { width: 20px; height: 20px; }
    .auto-block-icon {
        background: var(--bg-alerta-icone);
        color: var(--cor-alerta);
    }
    .auto-block-link {
        color: var(--link-cor);
        font-weight: 700;
        text-decoration: underline;
        text-underline-offset: 3px;
        transition: opacity 0.15s;
    }
    .auto-block-link:hover { opacity: 0.82; }

    .edit-user-summary {
        display: flex;
        align-items: center;
        gap: 14px;
        padding-bottom: 18px;
        border-bottom: 1px solid var(--borda-sutil);
    }
    .edit-user-summary .perfil-avatar-preview { width: 56px; height: 56px; border-radius: 14px; }
    .edit-user-summary .perfil-avatar-preview svg { width: 28px; height: 28px; }
    .edit-user-summary-meta { min-width: 0; display: grid; gap: 2px; }
    .edit-user-summary-meta strong { font-size: 1.02rem; color: var(--texto-principal); overflow-wrap: anywhere; }
    .edit-user-summary-meta span { font-size: .8rem; color: var(--texto-secundario); }

    .edit-user-list { display: grid; gap: 12px; }
    .edit-user-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        padding: 15px 18px;
        border-radius: 14px;
        background: var(--bg-subpainel);
        border: 1px solid var(--borda-padrao);
    }
    .edit-user-row-info { min-width: 0; display: grid; gap: 4px; }
    .edit-user-row-label { font-size: .78rem; font-weight: 600; color: var(--texto-secundario); text-transform: uppercase; letter-spacing: .04em; }
    .edit-user-row-value { font-size: .98rem; font-weight: 700; color: var(--texto-principal); overflow-wrap: anywhere; }
    .edit-user-row-muted { font-size: .86rem; font-weight: 500; color: var(--texto-secundario); }

    .edit-icon-btn {
        width: 42px;
        height: 42px;
        border-radius: 11px;
        background: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        transition: background-color .15s, border-color .15s, color .15s;
    }
    .edit-icon-btn:hover:not(:disabled) { background: var(--bg-controle-hover); border-color: var(--borda-foco); }
    .edit-icon-btn:focus-visible { outline: 2px solid var(--anel-foco); outline-offset: 2px; }
    .edit-icon-btn svg { width: 18px; height: 18px; }
    .edit-icon-btn.edit-mail-btn:not(:disabled) {
        background: var(--bg-info-icone);
        border-color: var(--borda-info);
        color: var(--texto-info-icone);
    }
    .edit-icon-btn.edit-mail-btn:hover:not(:disabled) {
        background: var(--bg-info-hover);
        color: var(--texto-info);
    }
    .edit-icon-btn:disabled { opacity: .4; cursor: not-allowed; }

    @media (max-width: 720px) {
        .main { padding: 24px 16px 64px; }
        .page-header { margin-bottom: 22px; gap: 12px; }
        .page-title { font-size: clamp(1.75rem, 7.5vw, 2.35rem); }
        .toolbar { gap: 10px; margin-bottom: 20px; }
        .search-input { padding: 12px 42px 12px 14px; font-size: 0.9rem; }
        .btn-filter { padding: 12px 14px; font-size: 0.88rem; gap: 6px; }
        .user-card {
            display: grid;
            grid-template-columns: 44px minmax(0, 1fr) 38px 38px;
            align-items: center;
            gap: 10px 10px;
            padding: 14px 14px;
        }
        .user-avatar { grid-column: 1; grid-row: 1; width: 44px; height: 44px; }
        .user-info { grid-column: 2; grid-row: 1; min-width: 0; }
        .user-nome { font-size: 0.95rem; line-height: 1.28; overflow-wrap: anywhere; margin-bottom: 2px; }
        .user-sub { font-size: 0.8rem; }
        .user-card > .btn-pin { grid-column: 3; grid-row: 1; width: 38px; height: 38px; }
        .user-card > .menu-wrap { grid-column: 4; grid-row: 1; }
        .user-card > .menu-wrap .btn-menu { width: 38px; height: 38px; }
        .user-badges {
            grid-column: 1 / -1;
            grid-row: 2;
            gap: 6px;
        }
        .user-badges:not(:has(> span:not([style*="display:none"]):not([style*="display: none"]))) {
            display: none;
        }
        .badge-bloqueado,
        .badge-prebloqueado { white-space: normal; font-size: 0.72rem; }
        .modal { margin: 16px; padding: 24px 20px; max-height: calc(100dvh - 32px); }
        .modal-actions { flex-wrap: wrap; }
        .modal-actions button { flex: 1 1 110px; padding: 11px 14px; }
        .toast { max-width: calc(100vw - 32px); white-space: normal; text-align: center; }
    }

    @media (max-width: 640px) {
        .perfil-fields { grid-template-columns: minmax(0, 1fr); }
        .perfil-modal { padding: 22px; gap: 20px; }
        .perfil-modal h2 { font-size: 1.3rem; }
        .perfil-modal-actions { gap: 10px; }
        .perfil-btn-cancel, .perfil-btn-save { flex: 1; padding: 11px 12px; }
    }
</style>
<link rel="stylesheet" href="<?= htmlspecialchars($basePath . '/assets/css/recorte-foto-perfil.css?v=1', ENT_QUOTES, 'UTF-8') ?>">
<script src="../assets/js/gestao-usuarios.js?v=1"></script>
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
    <input type="hidden" id="avisosCsrf" name="csrf_avisos" value="<?= htmlspecialchars($_SESSION['csrf_avisos'], ENT_QUOTES, 'UTF-8') ?>">

    <div class="page-header">
        <h1 class="page-title">Gerenciar usuários</h1>
        <a href="./index.php" class="btn-back" aria-label="Voltar">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="15 18 9 12 15 6"/>
            </svg>
        </a>
    </div>

    <!-- Barra de busca -->
    <form class="toolbar" method="GET" action="">
        <?php foreach ($perfisFiltro as $perfilFiltro): ?><input type="hidden" name="perfis[]" value="<?= htmlspecialchars($perfilFiltro) ?>"><?php endforeach; ?>
        <?php foreach ($situacoesFiltro as $situacaoFiltro): ?><input type="hidden" name="situacoes[]" value="<?= htmlspecialchars($situacaoFiltro) ?>"><?php endforeach; ?>
        <div class="search-wrap">
            <input
                class="search-input"
                type="text"
                name="q"
                id="avisosSearchInput"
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

        <button type="button" class="btn-filter" id="openFilter" onclick="abrirFiltroAvisos()" aria-haspopup="dialog" aria-controls="filterModal" aria-expanded="false">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/>
            </svg>
            Filtrar<?= $quantidadeFiltros > 0 ? ' (' . $quantidadeFiltros . ')' : '' ?>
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

    <p class="empty-state" id="filterEmpty" hidden>Nenhum usuário encontrado com os filtros selecionados.</p>
    <div class="user-list">
        <?php foreach ($usuarios as $u): ?>
        <?php
            $emailVal     = (string) ($u['email']     ?? '');
            $matriculaVal = (string) ($u['matricula'] ?? '');
            $formaLoginVal = (string) ($u['forma_login'] ?? '');
            $contaGoogle  = ($u['google_sub'] ?? null) !== null;
            $funcaoNotice = match ($u['tipo_perfil'] ?? '') {
                'laboratorista' => 'Laboratorista',
                'admin'         => 'Admin',
                default         => 'Estudante',
            };
            $cardClass = '';
            if ($u['bloqueado']) $cardClass .= ' bloqueado';
            $preBloqueadoManual = (int) ($u['pre_bloqueado_manual'] ?? 0) === 1;
            $preAutoStatus = $preBloqueioAutoMap[(int) $u['id_user']] ?? ['pre_bloqueado' => false, 'motivo' => ''];
            $preBloqueadoAuto = (($preAutoStatus['pre_bloqueado'] ?? false) === true);
            $motivoAuto = trim((string) ($preAutoStatus['motivo'] ?? ''));
            $mostrarPreBadge = $preBloqueadoManual || $preBloqueadoAuto || (int) ($u['bloqueado'] ?? 0) === 1;
            if ($mostrarPreBadge) $cardClass .= ' prebloqueado';
            $preTipoRaw = mb_strtolower(trim((string) ($u['pre_bloqueado_por_tipo'] ?? '')));
            $preTipo = $preTipoRaw === 'admin' ? 'Adm.' : 'Lab.';
            $preNome = trim((string) ($u['pre_bloqueado_por_nome'] ?? ''));
            if ($preNome === '') $preNome = 'Usuário';
            $preBadgeText = $preBloqueadoManual
                ? ('Bloqueado, por ' . $preTipo . ': ' . $preNome)
                : ($preBloqueadoAuto ? 'Bloqueado, automaticamente.' : 'Bloqueado');
            $preBadgeTitle = $preBloqueadoManual
                ? (string) ($u['pre_bloqueio_motivo'] ?? '')
                : ($motivoAuto !== '' ? $motivoAuto : ((int) ($u['bloqueado'] ?? 0) === 1 ? 'Usuário bloqueado' : ''));
            $preBlockMode = $preBloqueadoManual
                ? 'remover_manual'
                : ($preBloqueadoAuto ? 'auto' : 'bloquear');
            $preBlockIsUnblock = ($preBlockMode !== 'bloquear');
        ?>
        <div class="user-card <?= trim($cardClass) ?>" id="card-<?= $u['id_user'] ?>" data-user-id="<?= (int) $u['id_user'] ?>">

            <?php $fotoResolvida = resolverUrlImagem((string) ($u['foto_perfil'] ?? '')); ?>
            <div class="user-avatar" id="avatar-<?= $u['id_user'] ?>">
                <?php if ($fotoResolvida !== ''): ?>
                    <img src="<?= htmlspecialchars($fotoResolvida, ENT_QUOTES, 'UTF-8') ?>" alt="Foto de <?= htmlspecialchars($u['nome'], ENT_QUOTES, 'UTF-8') ?>" onerror="this.style.display='none';this.nextElementSibling.style.display='';">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" style="display:none" aria-hidden="true">
                        <path d="M12 12c2.7 0 4.8-2.1 4.8-4.8S14.7 2.4 12 2.4 7.2 4.5 7.2 7.2 9.3 12 12 12zm0 2.4c-3.2 0-9.6 1.6-9.6 4.8v2.4h19.2v-2.4c0-3.2-6.4-4.8-9.6-4.8z"/>
                    </svg>
                <?php else: ?>
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                        <path d="M12 12c2.7 0 4.8-2.1 4.8-4.8S14.7 2.4 12 2.4 7.2 4.5 7.2 7.2 9.3 12 12 12zm0 2.4c-3.2 0-9.6 1.6-9.6 4.8v2.4h19.2v-2.4c0-3.2-6.4-4.8-9.6-4.8z"/>
                    </svg>
                <?php endif; ?>
            </div>

            <div class="user-info">
                <p class="user-nome" id="nome-<?= $u['id_user'] ?>"><?= htmlspecialchars($u['nome']) ?></p>
                <p class="user-sub" id="sub-<?= $u['id_user'] ?>">
                    <span class="user-role"><?= htmlspecialchars(['estudante' => 'Aluno', 'laboratorista' => 'Laboratorista', 'admin' => 'Administrador'][$u['tipo_perfil']] ?? 'Usuário') ?></span>
                    • <?= htmlspecialchars(usuarioOrigemAcesso($u)) ?>
                </p>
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

            <?php $fixado = in_array((int) $u['id_user'], $usuariosFixados, true); ?>
            <button type="button" class="btn-menu btn-pin" onclick="alternarFixacao(<?= (int) $u['id_user'] ?>)"
                    aria-pressed="<?= $fixado ? 'true' : 'false' ?>"
                    aria-label="<?= $fixado ? 'Desafixar' : 'Fixar' ?> <?= htmlspecialchars($u['nome'], ENT_QUOTES, 'UTF-8') ?>"
                    title="<?= $fixado ? 'Desafixar usuário' : (count($usuariosFixados) >= 3 ? 'Limite de 3 usuários fixados. Desafixe um para fixar outro.' : 'Fixar usuário') ?>"
                    <?= !$fixado && count($usuariosFixados) >= 3 ? 'disabled' : '' ?>>
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M16 9V3H8v6l-3 4v2h14v-2l-3-4Z"/><path d="M12 15v6"/>
                </svg>
            </button>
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

                    <button
                        type="button"
                        id="btn-edit-<?= (int) $u['id_user'] ?>"
                        data-user-id="<?= (int) $u['id_user'] ?>"
                        data-nome="<?= htmlspecialchars((string) $u['nome'], ENT_QUOTES, 'UTF-8') ?>"
                        data-email="<?= htmlspecialchars($emailVal, ENT_QUOTES, 'UTF-8') ?>"
                        data-matricula="<?= htmlspecialchars($matriculaVal, ENT_QUOTES, 'UTF-8') ?>"
                        data-foto="<?= htmlspecialchars($fotoResolvida, ENT_QUOTES, 'UTF-8') ?>"
                        data-google="<?= $contaGoogle ? '1' : '0' ?>"
                        onclick="openEditModal(this)"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/>
                            <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>
                        </svg>
                        Editar perfil
                    </button>

                    <button
                        type="button"
                        id="btn-role-<?= (int) $u['id_user'] ?>"
                        data-user-id="<?= (int) $u['id_user'] ?>"
                        data-nome="<?= htmlspecialchars((string) $u['nome'], ENT_QUOTES, 'UTF-8') ?>"
                        data-email="<?= htmlspecialchars($emailVal, ENT_QUOTES, 'UTF-8') ?>"
                        data-matricula="<?= htmlspecialchars($matriculaVal, ENT_QUOTES, 'UTF-8') ?>"
                        data-forma-login="<?= htmlspecialchars($formaLoginVal, ENT_QUOTES, 'UTF-8') ?>"
                        data-perfil="<?= htmlspecialchars((string) ($u['tipo_perfil'] ?? 'estudante'), ENT_QUOTES, 'UTF-8') ?>"
                        onclick="openRoleModal(this)"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                        </svg>
                        Alterar perfil de acesso
                    </button>

                    <button
                        type="button"
                        id="btn-notice-<?= (int) $u['id_user'] ?>"
                        data-funcao="<?= htmlspecialchars($funcaoNotice, ENT_QUOTES, 'UTF-8') ?>"
                        style="<?= ($u['tipo_perfil'] ?? '') === 'laboratorista' ? '' : 'display:none' ?>"
                        onclick="openNoticeModal(<?= (int) $u['id_user'] ?>, '<?= htmlspecialchars(addslashes($u['nome'])) ?>', '<?= htmlspecialchars(addslashes($funcaoNotice)) ?>')"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/>
                            <path d="M13.73 21a2 2 0 0 1-3.46 0"/>
                        </svg>
                        Mandar aviso
                    </button>

                    <button
                        class="<?= $preBlockIsUnblock ? 'unblock' : 'danger' ?>"
                        id="btn-preblock-<?= $u['id_user'] ?>"
                        data-pre-mode="<?= $preBlockMode ?>"
                        onclick="togglePreBlock(<?= $u['id_user'] ?>, '<?= htmlspecialchars(addslashes($u['nome'])) ?>')"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="9"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                        <?= $preBlockIsUnblock ? 'Remover bloqueio' : 'Bloquear' ?>
                    </button>

                    <button
                        class="ban"
                        id="btn-block-<?= $u['id_user'] ?>"
                        style="<?= $mostrarPreBadge ? '' : 'display:none' ?>"
                        onclick="toggleBlock(<?= $u['id_user'] ?>)"
                    >
                        <?php if ($u['bloqueado']): ?>
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                            <path d="M7 11V7a5 5 0 0 1 9.9-1"/>
                        </svg>
                        Remover banimento
                        <?php else: ?>
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                            <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                        </svg>
                        Banir
                        <?php endif; ?>
                    </button>

                    <button type="button" class="danger" onclick="abrirRemocaoUsuario(this)" aria-haspopup="dialog" aria-controls="removerUsuarioModal">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M3 6h18M19 6l-1 14H6L5 6M10 11v6M14 11v6M9 6V4h6v2"/>
                        </svg>
                        Remover usuário
                    </button>
                </div>
            </div>

        </div>
        <?php endforeach; ?>
    </div>

    <?php endif; ?>

</main>

<!-- ══════════════════ MODAL FILTRAR ══════════════════ -->
<div class="modal-overlay" id="filterModal" onclick="if (event.target === this) fecharFiltroAvisos()">
    <form class="modal" id="avisosFilterForm" method="get" role="dialog" aria-modal="true" aria-labelledby="filterModalTitle">
        <h2 class="modal-title" id="filterModalTitle">Filtrar usuários</h2>
        <input type="hidden" name="q" id="filterSearch" value="<?= htmlspecialchars($search) ?>">
        <fieldset class="filter-group">
            <legend>Tipo de usuário</legend>
            <?php foreach ($rotulosPerfisFiltro as $valor => $rotulo): ?>
            <label class="filter-option"><input type="checkbox" name="perfis[]" value="<?= $valor ?>" <?= in_array($valor, $perfisFiltro, true) ? 'checked' : '' ?>><?= $rotulo ?></label>
            <?php endforeach; ?>
        </fieldset>
        <fieldset class="filter-group">
            <legend>Situação</legend>
            <?php foreach ($rotulosSituacoesFiltro as $valor => $rotulo): ?>
            <label class="filter-option"><input type="checkbox" name="situacoes[]" value="<?= $valor ?>" <?= in_array($valor, $situacoesFiltro, true) ? 'checked' : '' ?>><?= $rotulo ?></label>
            <?php endforeach; ?>
        </fieldset>
        <div class="modal-actions filter-actions">
            <button type="button" class="btn-cancel" onclick="limparFiltroAvisos()">Limpar filtros</button>
            <button type="button" class="btn-cancel" onclick="fecharFiltroAvisos()">Cancelar</button>
            <button type="submit" class="btn-send">Aplicar</button>
        </div>
    </form>
</div>

<!-- ══════════════════ MODAL AVISO ══════════════════ -->
<div class="modal-overlay" id="noticeModal" onclick="closeNoticeModalOnBackdrop(event)">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="noticeModalTitle">
        <h2 class="modal-title" id="noticeModalTitle">Mandar aviso</h2>
        <p class="modal-recipient">Para: <span id="noticeRecipient">—</span></p>
        <p class="modal-sender">De: <span id="noticeSender"><?= htmlspecialchars('Admin ' . ($_SESSION['auth_user']['nome'] ?? 'Administrador')) ?></span></p>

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
                placeholder="Escreva a mensagem para o laboratorista…"
                maxlength="500"
            ></textarea>
            <span class="notice-contador" id="noticeContador">0/500</span>
        </div>

        <div class="face-row">
            <label class="face-row-label">Rosto da notificação (opcional)</label>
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
<div class="perfil-overlay" id="autoBlockModal" onclick="if (event.target === this) closeAutoBlockModal()">
    <div class="perfil-modal perfil-modal-sm" role="dialog" aria-modal="true" aria-labelledby="autoBlockTitle">
        <div class="perfil-modal-header">
            <div>
                <h2 id="autoBlockTitle">Bloqueio automático</h2>
                <p>Usuário: <strong id="autoBlockUserName">—</strong></p>
            </div>
            <button type="button" class="perfil-close" onclick="closeAutoBlockModal()" aria-label="Fechar aviso">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>

        <div class="edit-aviso-box">
            <span class="edit-aviso-icon auto-block-icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="12" y1="8" x2="12" y2="12"/>
                    <line x1="12" y1="16" x2="12.01" y2="16"/>
                </svg>
            </span>
            <div>
                <p>O desbloqueio só acontece quando o usuário devolver o produto — assim que a devolução for confirmada, ele será desbloqueado automaticamente.</p>
                <p style="margin-top:8px;">Caso ele já tenha devolvido, <a href="./dados_pedido.php" class="auto-block-link">clique aqui</a>.</p>
            </div>
        </div>

        <div class="perfil-modal-actions">
            <button type="button" class="perfil-btn-save" id="btnAutoBlockOk" onclick="closeAutoBlockModal()">Entendi</button>
        </div>
    </div>
</div>

<!-- ══════════════════ MODAL AVISO: EDITAR PERFIL DO USUÁRIO ══════════════════ -->
<div class="perfil-overlay" id="editAvisoModal" onclick="if (event.target === this) closeEditAvisoModal()">
    <div class="perfil-modal perfil-modal-sm" role="dialog" aria-modal="true" aria-labelledby="editAvisoTitle">
        <div class="perfil-modal-header">
            <div>
                <h2 id="editAvisoTitle">Editar Perfil do Usuário</h2>
                <p>Aviso antes de continuar.</p>
            </div>
            <button type="button" class="perfil-close" onclick="closeEditAvisoModal()" aria-label="Fechar aviso">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>

        <div class="edit-aviso-box">
            <span class="edit-aviso-icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="12" y1="16" x2="12" y2="12"/>
                    <line x1="12" y1="8" x2="12.01" y2="8"/>
                </svg>
            </span>
            <div>
                <p>As únicas opções que devem ser trocadas por aqui são o <strong>nome</strong> ou a <strong>matrícula</strong> do usuário.</p>
                <p style="margin-top:8px;">Se quiser conversar diretamente com ele, basta clicar no <strong>ícone de e-mail</strong> na próxima tela.</p>
            </div>
        </div>

        <div class="perfil-modal-actions">
            <button type="button" class="perfil-btn-cancel" onclick="closeEditAvisoModal()">Cancelar</button>
            <button type="button" class="perfil-btn-save" id="btnEditAvisoOk" onclick="confirmarAvisoEdicao()">OK</button>
        </div>
    </div>
</div>

<!-- ══════════════════ MODAL EDITAR PERFIL DO USUÁRIO ══════════════════ -->
<div class="perfil-overlay" id="editModal" onclick="closeEditModalOnBackdrop(event)">
    <div class="perfil-modal perfil-modal-sm" role="dialog" aria-modal="true" aria-labelledby="editModalTitle">
        <div class="perfil-modal-header">
            <div>
                <h2 id="editModalTitle">Editar Perfil do Usuário</h2>
                <p>Clique no lápis para alterar nome ou matrícula, ou no ícone de e-mail para conversar diretamente.</p>
            </div>
            <button type="button" class="perfil-close" onclick="closeEditModal()" aria-label="Fechar edição de perfil">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>

        <div class="edit-user-summary">
            <div class="perfil-avatar-preview" id="fotoPreviewWrap">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" id="fotoPreviewSvg">
                    <path d="M12 12c2.7 0 4.8-2.1 4.8-4.8S14.7 2.4 12 2.4 7.2 4.5 7.2 7.2 9.3 12 12 12zm0 2.4c-3.2 0-9.6 1.6-9.6 4.8v2.4h19.2v-2.4c0-3.2-6.4-4.8-9.6-4.8z"/>
                </svg>
                <img id="fotoPreviewImg" src="" alt="Foto de perfil atual" style="display:none">
            </div>
            <div class="edit-user-summary-meta">
                <strong id="editHeaderNome">—</strong>
                <span>Conta selecionada</span>
            </div>
        </div>

        <div class="edit-user-list">
            <div class="edit-user-row">
                <div class="edit-user-row-info">
                    <span class="edit-user-row-label">Nome completo</span>
                    <span class="edit-user-row-value" id="editNomeResumo">—</span>
                </div>
                <button type="button" class="edit-icon-btn" onclick="openEditFieldModal('nome')" title="Editar nome" aria-label="Editar nome">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/>
                        <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>
                    </svg>
                </button>
            </div>

            <div class="edit-user-row">
                <div class="edit-user-row-info">
                    <span class="edit-user-row-label">Matrícula</span>
                    <span class="edit-user-row-value" id="editMatriculaResumo">Não informada</span>
                </div>
                <button type="button" class="edit-icon-btn" onclick="openEditFieldModal('matricula')" title="Editar matrícula" aria-label="Editar matrícula">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/>
                        <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>
                    </svg>
                </button>
            </div>

            <div class="edit-user-row">
                <div class="edit-user-row-info">
                    <span class="edit-user-row-label">E-mail</span>
                    <span class="edit-user-row-muted" id="editEmailHint">Clique no ícone para conversar diretamente</span>
                </div>
                <button type="button" class="edit-icon-btn edit-mail-btn" id="btnEditMailto" onclick="openEditMailto()" title="Conversar por e-mail" aria-label="Conversar por e-mail">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="2" y="4" width="20" height="16" rx="2"/>
                        <path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/>
                    </svg>
                </button>
            </div>
        </div>

        <div class="perfil-modal-actions">
            <button type="button" class="perfil-btn-cancel" onclick="closeEditModal()">Fechar</button>
        </div>
    </div>
</div>

<dialog id="removerUsuarioModal" class="perfil-modal perfil-modal-sm" aria-labelledby="removerUsuarioTitulo">
    <form id="removerUsuarioForm">
        <input type="hidden" name="id_user">
        <div class="perfil-modal-header">
            <div>
                <h2 id="removerUsuarioTitulo">Remover usuário</h2>
                <p>A conta de <strong id="removerUsuarioNome"></strong> perderá o acesso. Pedidos e relatórios serão preservados.</p>
            </div>
        </div>
        <label class="remover-total-label">
            <input type="checkbox" name="total" aria-describedby="removerUsuarioAjuda">
            <span>Excluir também os dados da conta</span>
        </label>
        <p class="remover-total-ajuda" id="removerUsuarioAjuda">Apaga os dados do perfil, carrinho e preferências. A exclusão é permanente.</p>
        <p class="perfil-notice" id="removerUsuarioErro" role="alert"></p>
        <div class="perfil-modal-actions">
            <button type="button" class="perfil-btn-cancel" onclick="document.getElementById('removerUsuarioModal').close()" autofocus>Cancelar</button>
            <button type="submit" class="perfil-btn-cancel perfil-btn-remover">Confirmar remoção</button>
        </div>
    </form>
</dialog>

<!-- ══════════════════ SUB-ABA: EDITAR NOME OU MATRÍCULA ══════════════════ -->
<div class="perfil-overlay overlay-top" id="editFieldModal" onclick="if (event.target === this) closeEditFieldModal()">
    <form class="perfil-modal perfil-modal-sm" id="editFieldForm" role="dialog" aria-modal="true" aria-labelledby="editFieldTitle" onsubmit="event.preventDefault(); saveEditField();">
        <div class="perfil-modal-header">
            <div>
                <h2 id="editFieldTitle">Editar campo</h2>
                <p id="editFieldSubtitle">Atualize a informação do usuário.</p>
            </div>
            <button type="button" class="perfil-close" onclick="closeEditFieldModal()" aria-label="Fechar edição">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>

        <div>
            <label for="editFieldInput" id="editFieldLabel">Valor</label>
            <input type="text" id="editFieldInput" maxlength="150" autocomplete="off">
        </div>

        <div id="editFieldNotice" class="perfil-notice" role="status"></div>
        <div class="perfil-modal-actions">
            <button type="button" class="perfil-btn-cancel" onclick="closeEditFieldModal()">Voltar</button>
            <button type="submit" class="perfil-btn-save" id="btnSaveField">Salvar</button>
        </div>
    </form>
</div>

<!-- ══════════════════ MODAL ALTERAR PERFIL DE ACESSO ══════════════════ -->
<div class="modal-overlay" id="roleModal" onclick="if (event.target === this) closeRoleModal()">
    <form class="modal" id="roleForm" role="dialog" aria-modal="true" aria-labelledby="roleModalTitle" onsubmit="event.preventDefault(); saveRoleModal();">
        <h2 class="modal-title" id="roleModalTitle">Alterar perfil de acesso</h2>
        <p class="modal-recipient">Conta: <span id="roleUserName">—</span></p>
        <dl class="role-summary">
            <div><dt>Matrícula</dt><dd id="roleUserMatricula">—</dd></div>
            <div><dt>Forma de login</dt><dd id="roleUserLoginMethod">—</dd></div>
            <div style="grid-column: 1 / -1;"><dt>E-mail</dt><dd id="roleUserEmail">—</dd></div>
        </dl>
        <div>
            <label for="roleSelect">Perfil de acesso</label>
            <select id="roleSelect" name="tipo_perfil" required>
                <?php foreach ($rotulosPerfisFiltro as $valor => $rotulo): ?>
                    <option value="<?= htmlspecialchars($valor, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($rotulo, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div id="roleNotice" class="perfil-notice" role="status"></div>
        <div class="modal-actions">
            <button type="button" class="btn-cancel" onclick="closeRoleModal()">Cancelar</button>
            <button type="submit" class="btn-send" id="btnSaveRole">Salvar perfil</button>
        </div>
    </form>
</div>

<!-- Toast -->
<div class="toast" id="toast"></div>

<?php require __DIR__ . '/../includes/recorte_foto_perfil.php'; ?>
<script>
/* ── Menus de ação ───────────────────────────────── */
const situacoesFiltroAtivas = <?= json_encode($situacoesFiltro, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

function abrirFiltroAvisos() {
    closeAllMenus();
    const formulario = document.getElementById('avisosFilterForm');
    formulario.reset();
    document.getElementById('filterSearch').value = document.getElementById('avisosSearchInput').value;
    document.getElementById('filterModal').classList.add('open');
    document.getElementById('openFilter').setAttribute('aria-expanded', 'true');
    formulario.querySelector('input[type="checkbox"]').focus();
}

function fecharFiltroAvisos() {
    document.getElementById('filterModal').classList.remove('open');
    document.getElementById('openFilter').setAttribute('aria-expanded', 'false');
    document.getElementById('openFilter').focus();
}

function limparFiltroAvisos() {
    const formulario = document.getElementById('avisosFilterForm');
    formulario.querySelectorAll('input[type="checkbox"]').forEach(input => { input.checked = false; });
    formulario.requestSubmit();
}

function atualizarFiltroSituacao(card, dados) {
    reordenarUsuariosPorSituacao();
    if (!situacoesFiltroAtivas.length) return;
    const banido = card.classList.contains('bloqueado');
    const bloqueado = !banido && (Boolean(dados.pre_manual_ativo)
        || Boolean(dados.pre_bloqueado_auto) || Number(dados.pre_bloqueado) === 1);
    card.hidden = !(situacoesFiltroAtivas.includes('banidos') && banido)
        && !(situacoesFiltroAtivas.includes('bloqueados') && bloqueado);
    const vazio = document.getElementById('filterEmpty');
    if (vazio) vazio.hidden = Array.from(document.querySelectorAll('.user-list .user-card')).some(item => !item.hidden);
}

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

/* ── Banir / Remover banimento ──────────────────── */
const csrfAvisos = document.getElementById('avisosCsrf').value;
let usuariosFixados = <?= json_encode($usuariosFixados) ?>;
let salvandoFixacao = false;

function atualizarFixacoes() {
    const cards = Array.from(document.querySelectorAll('.user-list .user-card'));
    cards.forEach(card => {
        const fixado = usuariosFixados.includes(Number(card.dataset.userId));
        const botao = card.querySelector('.btn-pin');
        const nome = card.querySelector('.user-nome').textContent.trim();
        botao.setAttribute('aria-pressed', String(fixado));
        botao.setAttribute('aria-label', (fixado ? 'Desafixar ' : 'Fixar ') + nome);
        botao.title = fixado ? 'Desafixar usuário' : (usuariosFixados.length >= 3
            ? 'Limite de 3 usuários fixados. Desafixe um para fixar outro.' : 'Fixar usuário');
        botao.disabled = salvandoFixacao || (!fixado && usuariosFixados.length >= 3);
    });
}

async function alternarFixacao(id) {
    if (salvandoFixacao) return;
    const fixar = !usuariosFixados.includes(id);
    salvandoFixacao = true;
    document.querySelectorAll('.btn-pin').forEach(botao => { botao.disabled = true; });
    closeAllMenus();
    try {
        const resposta = await fetch('', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrfAvisos, 'Accept': 'application/json' },
            body: new URLSearchParams({ action: 'set_pin', id_user: String(id), fixado: fixar ? '1' : '0' })
        });
        const dados = await resposta.json();
        if (!dados.ok) { showToast(dados.error || 'Não foi possível salvar a fixação.', 'error'); return; }
        usuariosFixados = dados.fixados.map(Number);
        const nomeFixado = document.getElementById('nome-' + id)?.textContent?.trim() || '';
        window.circuitoHistoricoNavegador?.registrar({
            titulo: fixar ? 'Fixou usuário na lista' : 'Desafixou usuário da lista',
            descricao: nomeFixado,
            categoria: 'Usuários',
            tom: 'neutro',
        });
        showToast(fixar ? 'Usuário fixado.' : 'Usuário desafixado.', 'success');
    } catch (_) {
        showToast('Falha de comunicação.', 'error');
    } finally {
        salvandoFixacao = false;
        atualizarFixacoes();
        const botao = document.querySelector('#card-' + id + ' .btn-pin');
        if (botao && !botao.disabled) botao.focus();
    }
}

function toggleBlock(id) {
    closeAllMenus();

    fetch('', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrfAvisos, 'Accept': 'application/json' },
        body: 'action=toggle_block&id_user=' + id
    })
    .then(r => r.json())
    .then(data => {
        if (!data.ok) { showToast('Erro: ' + data.error, 'error'); return; }

        const card  = document.getElementById('card-'      + id);
        const badge = document.getElementById('badge-'     + id);
        const btn   = document.getElementById('btn-block-' + id);

        const preBadge = document.getElementById('prebadge-' + id);
        const btnPre = document.getElementById('btn-preblock-' + id);
        const preManualAtivo = (data.pre_manual_ativo ?? false) === true || (data.pre_manual_ativo ?? 0) === 1;
        const preManualLabel = (data.pre_manual_label || '').trim();
        const preAutoAtivo = (data.pre_bloqueado_auto ?? false) === true || (data.pre_bloqueado_auto ?? 0) === 1;
        const motivoAuto = (data.motivo_auto || '').trim();

        if (data.bloqueado) {
            card.classList.add('bloqueado');
            card.classList.add('prebloqueado');
            badge.style.display = '';
            if (preBadge) {
                preBadge.style.display = '';
                preBadge.textContent = preManualAtivo ? (preManualLabel || 'Bloqueado') : (preAutoAtivo ? 'Bloqueado, automaticamente.' : 'Bloqueado');
                if (!preManualAtivo) preBadge.title = motivoAuto || 'Usuário bloqueado';
            }
            atualizarBotaoPreBlock(btnPre, preManualAtivo, preAutoAtivo);
            btn.className = 'ban';
            btn.style.display = '';
            btn.innerHTML = svgLockOpen() + ' Remover banimento';
            showToast('Usuário banido.', 'error');
        } else {
            card.classList.remove('bloqueado');
            if (!preManualAtivo && !preAutoAtivo) {
                card.classList.remove('prebloqueado');
                if (preBadge) {
                    preBadge.style.display = 'none';
                    preBadge.textContent = 'Bloqueado';
                    preBadge.title = '';
                }
            } else if (!preManualAtivo && preAutoAtivo) {
                card.classList.add('prebloqueado');
                if (preBadge) {
                    preBadge.style.display = '';
                    preBadge.textContent = 'Bloqueado, automaticamente.';
                    preBadge.title = motivoAuto || 'Bloqueado automático';
                }
            } else if (preManualAtivo) {
                if (preBadge) preBadge.textContent = preManualLabel || 'Bloqueado';
            }
            atualizarBotaoPreBlock(btnPre, preManualAtivo, preAutoAtivo);
            badge.style.display = 'none';
            btn.className = 'ban';
            btn.style.display = preManualAtivo || preAutoAtivo ? '' : 'none';
            btn.innerHTML = svgLockClosed() + ' Banir';
            showToast('Banimento removido.', 'success');
        }
        atualizarFiltroSituacao(card, data);
    })
    .catch(() => showToast('Falha de comunicação.', 'error'));
}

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

function togglePreBlock(id, nome) {
    closeAllMenus();

    const btn = document.getElementById('btn-preblock-' + id);
    const modo = btn?.dataset.preMode || 'bloquear';
    if (modo === 'auto') {
        openAutoBlockModal(nome);
        return;
    }
    const removendo = modo === 'remover_manual';

    let motivo = '';
    if (!removendo) {
        motivo = (window.prompt('Informe o motivo do bloqueio para ' + nome + ':') || '').trim();
        if (!motivo) {
            showToast('Motivo obrigatório para bloquear.', 'error');
            return;
        }
    }

    fetch('', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrfAvisos, 'Accept': 'application/json' },
        body: new URLSearchParams({
            action: 'toggle_preblock',
            id_user: id,
            motivo: motivo,
        })
    })
    .then(r => r.json())
    .then(data => {
        if (!data.ok) {
            showToast('Erro: ' + data.error, 'error');
            return;
        }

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
            const badgeBloqueado = document.getElementById('badge-' + id);
            const aindaBloqueado = badgeBloqueado && badgeBloqueado.style.display !== 'none';
            if (aindaBloqueado || preAutoAtivo) {
                card.classList.add('prebloqueado');
                if (badge) {
                    badge.style.display = '';
                    badge.textContent = preAutoAtivo ? 'Bloqueado, automaticamente.' : 'Bloqueado';
                    badge.title = motivoAuto || (aindaBloqueado ? 'Usuário bloqueado' : 'Bloqueado automático');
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
        const banir = document.getElementById('btn-block-' + id);
        if (banir) {
            banir.style.display = (data.pre_bloqueado ?? 0) === 1 || preAutoAtivo || card.classList.contains('bloqueado') ? '' : 'none';
        }
        atualizarFiltroSituacao(card, data);
    })
    .catch(() => showToast('Falha de comunicação.', 'error'));
}

function svgLockOpen() {
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
        <path d="M7 11V7a5 5 0 0 1 9.9-1"/>
    </svg>`;
}

function svgLockClosed() {
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
        <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
    </svg>`;
}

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

function openNoticeModal(id, nome, funcao) {
    closeAllMenus();
    currentUserId = id;
    selectedHumor = '';
    const nomeAtualEl = document.getElementById('nome-' + id);
    const nomeExibido = (nomeAtualEl ? nomeAtualEl.textContent.trim() : '') || nome || '';
    const btnNotice = document.getElementById('btn-notice-' + id);
    const funcaoExibida = funcao || (btnNotice && btnNotice.dataset.funcao) || 'Estudante';
    document.getElementById('noticeRecipient').textContent = funcaoExibida + ' ' + nomeExibido;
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

function closeNoticeModalOnBackdrop(e) {
    if (e.target === document.getElementById('noticeModal')) closeNoticeModal();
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
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrfAvisos, 'Accept': 'application/json' },
        body: new URLSearchParams({
            action:   'send_notice',
            id_user:  currentUserId,
            titulo:   titulo || 'Aviso do Administrador',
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

/* ── Modal Editar Perfil do Usuário (aviso → resumo com lápis e e-mail → sub-aba) ── */
const adminNomeContato = <?= json_encode(trim((string) ($_SESSION['auth_user']['nome'] ?? 'Administrador')), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let editUserId = null;
let editUserData = { nome: '', email: '', matricula: '', foto: '' };
let editFieldAtual = null;

function mostrarEditFotoPreview(url) {
    const previewImg = document.getElementById('fotoPreviewImg');
    const previewSvg = document.getElementById('fotoPreviewSvg');
    if (url) {
        previewImg.onerror = () => {
            previewImg.style.display = 'none';
            previewSvg.style.display = '';
        };
        previewImg.src           = url;
        previewImg.style.display = '';
        previewSvg.style.display = 'none';
    } else {
        previewImg.onerror       = null;
        previewImg.src           = '';
        previewImg.style.display = 'none';
        previewSvg.style.display = '';
    }
}

function atualizarResumoEdicaoUsuario() {
    document.getElementById('editHeaderNome').textContent = editUserData.nome || '—';
    document.getElementById('editNomeResumo').textContent = editUserData.nome || '—';
    document.getElementById('editMatriculaResumo').textContent = editUserData.matricula !== '' ? editUserData.matricula : 'Não informada';

    const temEmail = editUserData.email.trim() !== '';
    const btnMail = document.getElementById('btnEditMailto');
    const hintMail = document.getElementById('editEmailHint');
    btnMail.disabled = !temEmail;
    btnMail.title = temEmail ? 'Conversar por e-mail' : 'Usuário sem e-mail cadastrado';
    hintMail.textContent = temEmail
        ? 'Clique no ícone para conversar diretamente'
        : 'Este usuário não possui e-mail cadastrado';

    mostrarEditFotoPreview(editUserData.foto);
}

function openEditModal(triggerOrId, nomeArg, _loginArg, emailArg, _descricaoArg, fotoArg) {
    closeAllMenus();
    let id, nome, email, matricula, foto;
    if (triggerOrId && typeof triggerOrId === 'object' && triggerOrId.dataset) {
        id        = Number(triggerOrId.dataset.userId);
        nome      = triggerOrId.dataset.nome || '';
        email     = triggerOrId.dataset.email || '';
        matricula = triggerOrId.dataset.matricula || '';
        foto      = triggerOrId.dataset.foto || '';
    } else {
        id        = Number(triggerOrId);
        nome      = nomeArg || '';
        email     = emailArg || '';
        matricula = '';
        foto      = fotoArg || '';
    }

    editUserId = id;
    editUserData = {
        nome: nome.trim(),
        email: email.trim(),
        matricula: matricula.trim(),
        foto: foto,
    };

    document.getElementById('editAvisoModal').classList.add('open');
    setTimeout(() => document.getElementById('btnEditAvisoOk').focus(), 50);
}

function closeEditAvisoModal() {
    document.getElementById('editAvisoModal').classList.remove('open');
    editUserId = null;
}

function confirmarAvisoEdicao() {
    if (!editUserId) return;
    document.getElementById('editAvisoModal').classList.remove('open');
    atualizarResumoEdicaoUsuario();
    document.getElementById('editModal').classList.add('open');
}

function closeEditModal() {
    if (document.getElementById('editFieldModal').classList.contains('open')) return;
    document.getElementById('editModal').classList.remove('open');
    editUserId = null;
}

function closeEditModalOnBackdrop(e) {
    if (e.target === document.getElementById('editModal')) closeEditModal();
}

const modalRemocao = document.getElementById('removerUsuarioModal');
const formRemocao = document.getElementById('removerUsuarioForm');
const confirmarRemocao = formRemocao.querySelector('[type="submit"]');
let botaoAcoesRemocao = null;

function abrirRemocaoUsuario(gatilho) {
    const conta = gatilho.closest('.user-card');
    if (!conta?.dataset.userId || modalRemocao.open) return;
    botaoAcoesRemocao = conta.querySelector('.menu-wrap .btn-menu');
    closeAllMenus();
    formRemocao.reset();
    formRemocao.elements.id_user.value = conta.dataset.userId;
    document.getElementById('removerUsuarioNome').textContent = conta.querySelector('.user-nome').textContent.trim();
    document.getElementById('removerUsuarioErro').className = 'perfil-notice';
    modalRemocao.showModal();
}

modalRemocao.addEventListener('cancel', event => {
    if (confirmarRemocao.disabled) event.preventDefault();
});

modalRemocao.addEventListener('close', () => {
    formRemocao.elements.id_user.value = '';
    botaoAcoesRemocao?.focus({ preventScroll: true });
});

formRemocao.addEventListener('submit', async event => {
    event.preventDefault();
    const form = event.currentTarget;
    const idUsuario = form.elements.id_user.value;
    if (!modalRemocao.open || !idUsuario || confirmarRemocao.disabled) return;
    const controles = [...form.elements];
    const erro = document.getElementById('removerUsuarioErro');
    const dados = new FormData();
    dados.set('action', 'remove_user');
    dados.set('id_user', idUsuario);
    dados.set('total', form.elements.total.checked ? '1' : '0');
    controles.forEach(controle => controle.disabled = true);
    erro.className = 'perfil-notice';
    try {
        const resposta = await fetch('', { method: 'POST', headers: { 'X-CSRF-Token': csrfAvisos, Accept: 'application/json' }, body: dados });
        const resultado = await resposta.json();
        if (!resposta.ok || !resultado.ok) throw new Error(resultado.error || 'Não foi possível remover este usuário.');
        window.location.reload();
    } catch (falha) {
        erro.className = 'perfil-notice erro';
        erro.textContent = falha.message;
        controles.forEach(controle => controle.disabled = false);
    }
});

function openEditMailto() {
    const email = (editUserData.email || '').replace(/[\r\n\s]+/g, '');
    if (!email) return;
    const nomeAlvo = editUserData.nome || 'usuário';
    const assunto = 'Contato da Administração (C.I.R.C.U.I.T.O.)';
    const corpo =
        'Olá, ' + nomeAlvo + '!\r\n\r\n' +
        'Estou entrando em contato pela administração do sistema C.I.R.C.U.I.T.O. (Laboratório de Hardware / IFFar) para falar sobre o seu cadastro na plataforma.\r\n\r\n' +
        'Atenciosamente,\r\n' +
        adminNomeContato + '\r\n' +
        'Administração C.I.R.C.U.I.T.O.';

    window.location.href =
        'mailto:' + email +
        '?subject=' + encodeURIComponent(assunto) +
        '&body=' + encodeURIComponent(corpo);
}

function openEditFieldModal(campo) {
    if (!editUserId || (campo !== 'nome' && campo !== 'matricula')) return;
    editFieldAtual = campo;

    const tituloEl = document.getElementById('editFieldTitle');
    const subEl    = document.getElementById('editFieldSubtitle');
    const labelEl  = document.getElementById('editFieldLabel');
    const inputEl  = document.getElementById('editFieldInput');
    const noticeEl = document.getElementById('editFieldNotice');

    noticeEl.className = 'perfil-notice';
    noticeEl.textContent = '';

    if (campo === 'nome') {
        tituloEl.textContent = 'Editar nome';
        subEl.textContent    = 'Altere o nome completo do usuário.';
        labelEl.textContent  = 'Nome completo';
        inputEl.value        = editUserData.nome;
        inputEl.maxLength    = 150;
        inputEl.required     = true;
        inputEl.placeholder  = 'Informe o nome completo';
    } else {
        tituloEl.textContent = 'Editar matrícula';
        subEl.textContent    = 'Altere ou limpe a matrícula de ' + (editUserData.nome || 'usuário') + '.';
        labelEl.textContent  = 'Matrícula';
        inputEl.value        = editUserData.matricula;
        inputEl.maxLength    = 50;
        inputEl.required     = false;
        inputEl.placeholder  = 'Informe a matrícula (opcional)';
    }

    document.getElementById('editFieldModal').classList.add('open');
    setTimeout(() => { inputEl.focus(); inputEl.select(); }, 50);
}

function closeEditFieldModal() {
    if (document.getElementById('btnSaveField').disabled) return;
    document.getElementById('editFieldModal').classList.remove('open');
    editFieldAtual = null;
}

function saveEditField() {
    if (!editUserId || !editFieldAtual) return;
    const btn    = document.getElementById('btnSaveField');
    const notice = document.getElementById('editFieldNotice');
    const input  = document.getElementById('editFieldInput');
    if (btn.disabled) return;
    if (!document.getElementById('editFieldForm').reportValidity()) return;

    const valor = input.value.trim();
    if (editFieldAtual === 'nome' && valor === '') {
        notice.className = 'perfil-notice erro';
        notice.textContent = 'Informe o nome completo do usuário.';
        return;
    }

    btn.disabled = true;
    btn.textContent = 'Salvando…';
    notice.className = 'perfil-notice';

    const fd = new FormData();
    fd.append('action', 'edit_user');
    fd.append('id_user', editUserId);
    fd.append(editFieldAtual, valor);

    fetch('', { method: 'POST', headers: { 'X-CSRF-Token': csrfAvisos, 'Accept': 'application/json' }, body: fd })
    .then(r => r.json())
    .then(data => {
        if (data.ok) {
            const perfil = data.perfil || {};
            if (editFieldAtual === 'nome') {
                editUserData.nome = (perfil.nome ?? valor).trim();
                const nomeEl = document.getElementById('nome-' + editUserId);
                if (nomeEl) nomeEl.textContent = editUserData.nome;
                reordenarUsuariosPorSituacao();
            } else {
                editUserData.matricula = String(perfil.matricula ?? valor).trim();
            }

            const btnEdit = document.getElementById('btn-edit-' + editUserId);
            if (btnEdit) {
                btnEdit.dataset.nome      = editUserData.nome;
                btnEdit.dataset.matricula = editUserData.matricula;
            }
            const btnRole = document.getElementById('btn-role-' + editUserId);
            if (btnRole) {
                btnRole.dataset.nome      = editUserData.nome;
                btnRole.dataset.matricula = editUserData.matricula;
            }

            atualizarResumoEdicaoUsuario();
            const campoSalvo = editFieldAtual;
            btn.disabled = false;
            closeEditFieldModal();
            showToast(campoSalvo === 'nome' ? 'Nome atualizado com sucesso!' : 'Matrícula atualizada com sucesso!', 'success');
        } else {
            notice.className = 'perfil-notice erro';
            notice.textContent = data.erro || data.error || 'Erro ao salvar.';
        }
    })
    .catch(() => {
        notice.className = 'perfil-notice erro';
        notice.textContent = 'Falha de comunicação. Tente novamente.';
    })
    .finally(() => {
        btn.disabled = false;
        btn.textContent = 'Salvar';
    });
}

/* ── Modal Alterar perfil de acesso ──────────────── */
let roleUserId = null;
let roleOriginal = '';
const rotulosPerfisMap = { estudante: 'Aluno', laboratorista: 'Laboratorista', admin: 'Administrador' };
const rotulosNoticeMap = { estudante: 'Estudante', laboratorista: 'Laboratorista', admin: 'Admin' };
const formasLoginMap   = { google: 'Google', sigaa: 'SIGAA', teste: 'Teste', visitante: 'Visitante' };

function openRoleModal(trigger) {
    closeAllMenus();
    if (!trigger || !trigger.dataset) return;
    roleUserId   = Number(trigger.dataset.userId);
    roleOriginal = trigger.dataset.perfil || 'estudante';
    const formaRaw = (trigger.dataset.formaLogin || '').trim().toLowerCase();

    document.getElementById('roleUserName').textContent        = trigger.dataset.nome || '—';
    document.getElementById('roleUserMatricula').textContent   = trigger.dataset.matricula || 'Não informada';
    document.getElementById('roleUserEmail').textContent       = trigger.dataset.email || 'Não informado';
    document.getElementById('roleUserLoginMethod').textContent = formasLoginMap[formaRaw] || 'Ainda não acessou';

    const sel = document.getElementById('roleSelect');
    sel.value = roleOriginal;
    document.getElementById('btnSaveRole').disabled = true;
    document.getElementById('roleNotice').className = 'perfil-notice';
    document.getElementById('roleModal').classList.add('open');
    setTimeout(() => sel.focus(), 50);
}

document.getElementById('roleSelect').addEventListener('change', function () {
    document.getElementById('btnSaveRole').disabled = (this.value === roleOriginal);
});

function closeRoleModal() {
    if (document.getElementById('btnSaveRole').disabled && document.getElementById('btnSaveRole').textContent === 'Salvando…') return;
    document.getElementById('roleModal').classList.remove('open');
    roleUserId = null;
}

function saveRoleModal() {
    if (!roleUserId) return;
    const sel = document.getElementById('roleSelect');
    const novoPerfil = sel.value;
    if (!novoPerfil || novoPerfil === roleOriginal) return;

    const btn    = document.getElementById('btnSaveRole');
    const notice = document.getElementById('roleNotice');
    btn.disabled = true;
    btn.textContent = 'Salvando…';
    notice.className = 'perfil-notice';

    fetch('', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'X-CSRF-Token': csrfAvisos,
            'Accept': 'application/json'
        },
        body: new URLSearchParams({
            action: 'change_role',
            id_user: String(roleUserId),
            tipo_perfil: novoPerfil
        })
    })
    .then(r => r.json())
    .then(data => {
        if (data.ok) {
            const usuario = data.usuario || {};
            const perfilSalvo = usuario.tipo_perfil || novoPerfil;
            const subEl = document.querySelector('#sub-' + roleUserId + ' .user-role');
            if (subEl) subEl.textContent = rotulosPerfisMap[perfilSalvo] || 'Usuário';
            const btnRole = document.getElementById('btn-role-' + roleUserId);
            if (btnRole) {
                btnRole.dataset.perfil = perfilSalvo;
                if (usuario.forma_login !== undefined) btnRole.dataset.formaLogin = usuario.forma_login || '';
            }
            const btnNotice = document.getElementById('btn-notice-' + roleUserId);
            if (btnNotice) {
                btnNotice.dataset.funcao = rotulosNoticeMap[perfilSalvo] || 'Estudante';
                btnNotice.style.display = perfilSalvo === 'laboratorista' ? '' : 'none';
            }
            roleOriginal = perfilSalvo;
            btn.textContent = 'Salvar perfil';
            closeRoleModal();
            showToast('Perfil de acesso atualizado!', 'success');
        } else {
            notice.className = 'perfil-notice erro';
            notice.textContent = data.error || data.erro || 'Não foi possível alterar o perfil.';
            btn.disabled = false;
            btn.textContent = 'Salvar perfil';
        }
    })
    .catch(() => {
        notice.className = 'perfil-notice erro';
        notice.textContent = 'Falha de comunicação. Tente novamente.';
        btn.disabled = false;
        btn.textContent = 'Salvar perfil';
    });
}

/* ── Fechar modais com Escape ────────────────────── */
document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && !document.getElementById('removerUsuarioModal').open && (!window.recorteFotoPerfil || !recorteFotoPerfil.aberto())) {
        if (document.getElementById('editFieldModal').classList.contains('open')) {
            closeEditFieldModal();
            return;
        }
        if (document.getElementById('autoBlockModal').classList.contains('open')) closeAutoBlockModal();
        if (document.getElementById('editAvisoModal').classList.contains('open')) closeEditAvisoModal();
        if (document.getElementById('filterModal').classList.contains('open'))    fecharFiltroAvisos();
        if (document.getElementById('noticeModal').classList.contains('open'))    closeNoticeModal();
        if (document.getElementById('editModal').classList.contains('open'))      closeEditModal();
        if (document.getElementById('roleModal').classList.contains('open'))      closeRoleModal();
    }
});

document.getElementById('filterModal').addEventListener('keydown', e => {
    if (e.key !== 'Tab') return;
    const controles = Array.from(document.getElementById('avisosFilterForm').querySelectorAll('input[type="checkbox"], button'));
    const primeiro = controles[0];
    const ultimo = controles[controles.length - 1];
    if (e.shiftKey && document.activeElement === primeiro) { e.preventDefault(); ultimo.focus(); }
    else if (!e.shiftKey && document.activeElement === ultimo) { e.preventDefault(); primeiro.focus(); }
});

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

</body>
</html>
