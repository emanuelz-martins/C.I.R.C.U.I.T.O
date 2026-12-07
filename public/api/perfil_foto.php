<?php
require_once __DIR__ . '/../includes/auth_check.php';
checkAccess(['estudante', 'laboratorista', 'admin']);
require_once __DIR__ . '/../includes/perfil_pessoal.php';
require_once __DIR__ . '/../../src/services/foto_perfil.php';
require_once __DIR__ . '/../../src/services/auditoria_admin.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'erro' => 'Método não permitido.']);
    exit;
}

validarCsrfPerfilPessoal();

try {
    $foto = fotoPerfilUpload($_FILES['foto'] ?? null);
    if ($foto === null) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'erro' => 'Nenhum arquivo enviado.']);
        exit;
    }
    // O ID da sessão evita que a troca de avatar altere o perfil de outra conta.
    $pdoFoto = db();
    $url = atualizarPerfilComFoto($pdoFoto, (int) $_SESSION['auth_user']['id'], [], [], $foto);
    $_SESSION['auth_user']['foto_perfil'] = $url;
    registrarAuditoriaSeAdmin($pdoFoto, 'perfil_foto_atualizada', 'Usuario');
    echo json_encode(['ok' => true, 'url' => $url]);
} catch (DomainException $erro) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'erro' => $erro->getMessage()]);
} catch (Throwable) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => 'Não foi possível salvar a foto. Tente novamente.']);
}
