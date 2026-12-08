<?php
require_once '../includes/auth_check.php';
checkAccess(['admin']);

header('Location: ../pages_laboratorista/cadastrar_categoria.php', true, 302);
exit;
