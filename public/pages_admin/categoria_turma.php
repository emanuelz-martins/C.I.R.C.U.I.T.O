<?php
require_once '../includes/auth_check.php';
checkAccess(['admin']);

negarAcesso(410, 'O cadastro e gerenciamento de turmas foi desativado.');
