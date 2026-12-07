<?php
// Compatibilidade: encaminha o antigo endereço de Mandar Avisos para Gerenciar usuários.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require __DIR__ . '/gerenciar_usuarios.php';
    exit;
}

require_once __DIR__ . '/../includes/auth_check.php';
checkAccess(['admin']);

$qs = trim((string) ($_SERVER['QUERY_STRING'] ?? ''));
header('Location: gerenciar_usuarios.php' . ($qs !== '' ? '?' . $qs : ''));
exit;
