<?php
require_once __DIR__ . '/../includes/auth_check.php';
checkAccess(['estudante', 'laboratorista', 'admin']);
require_once __DIR__ . '/../includes/perfil_pessoal.php';
require_once __DIR__ . '/../../src/services/foto_perfil.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'erro' => 'Método não permitido.']);
    exit;
}

validarCsrfPerfilPessoal();

// A conta editada vem da sessão, nunca de um ID enviado pelo navegador.
$id_usuario = (int) ($_SESSION['auth_user']['id'] ?? 0);
if (!$id_usuario) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'erro' => 'Sessão inválida.']);
    exit;
}

foreach (['nome', 'email', 'matricula', 'descricao', 'turma'] as $campo) {
    if (isset($_POST[$campo]) && !is_string($_POST[$campo])) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'erro' => 'Dados do perfil inválidos.']);
        exit;
    }
}

try {
    $pdo = db();

    /* Verificar quais colunas existem */
    $stmt = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t');
    $stmt->execute(['t' => 'Usuario']);
    $cols = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $sets   = [];
    $params = ['id' => $id_usuario];
    $googleStmt = $pdo->prepare('SELECT email FROM Usuario WHERE id_user = ?');
    $googleStmt->execute([$id_usuario]);
    $emailAtual = (string) ($googleStmt->fetchColumn() ?: '');
    if (array_key_exists('email', $_POST) && trim($_POST['email']) !== $emailAtual) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'erro' => 'Use a opção de confirmar ou trocar e-mail da conta.']);
        exit;
    }

    if (array_key_exists('nome', $_POST)) {
        $nome = trim($_POST['nome']);
        if ($nome === '' || mb_strlen($nome, 'UTF-8') > 150) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'erro' => 'Informe seu nome completo, com até 150 caracteres.']);
            exit;
        }
        $sets[] = 'nome = :nome';
        if (contaNomeValido($nome)) $sets[] = 'nome_confirmado_em = UTC_TIMESTAMP()';
        $params['nome'] = $nome;
    }
    if (array_key_exists('matricula', $_POST)) {
        $matricula = trim($_POST['matricula']);
        if (mb_strlen($matricula, 'UTF-8') > 50) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'erro' => 'A matrícula deve ter até 50 caracteres.']);
            exit;
        }
        $sets[] = 'matricula = :matricula';
        $params['matricula'] = $matricula ?: null;
    }
    if (array_key_exists('turma', $_POST) && in_array('turma', $cols, true)) {
        $sets[] = 'turma = :turma';
        $params['turma'] = trim($_POST['turma'] ?? '') ?: null;
    }
    if (array_key_exists('descricao', $_POST) && in_array('descricao', $cols, true)) {
        // Normaliza quebras de linha para contar como o campo exibido no navegador.
        $descricao = str_replace(["\r\n", "\r"], "\n", $_POST['descricao']);
        if (mb_strlen($descricao, 'UTF-8') > PERFIL_DESCRICAO_LIMITE) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'erro' => 'A descrição deve ter até ' . PERFIL_DESCRICAO_LIMITE . ' caracteres.']);
            exit;
        }
        $sets[] = 'descricao = :descricao';
        $params['descricao'] = trim($descricao) ?: null;
    }

    $foto = fotoPerfilUpload($_FILES['foto'] ?? null);
    $nova_foto = atualizarPerfilComFoto($pdo, $id_usuario, $sets, $params, $foto);

    /* Atualiza sessão com nova foto */
    if ($nova_foto) {
        $_SESSION['auth_user']['foto_perfil'] = $nova_foto;
    }

    $dadosStmt = $pdo->prepare('SELECT nome, email, matricula, descricao FROM Usuario WHERE id_user = ?');
    $dadosStmt->execute([$id_usuario]);
    $perfilSalvo = $dadosStmt->fetch(PDO::FETCH_ASSOC);
    $_SESSION['auth_user']['nome'] = $perfilSalvo['nome'];

    echo json_encode(['ok' => true, 'foto' => $nova_foto, 'perfil' => $perfilSalvo]);

} catch (DomainException $erro) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'erro' => $erro->getMessage()]);
} catch (Throwable) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => 'Não foi possível salvar seu perfil. Tente novamente.']);
}
