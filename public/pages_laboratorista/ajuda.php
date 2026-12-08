<?php
require_once '../includes/auth_check.php';
checkAccess(['laboratorista', 'admin']);

negarAcesso(410, 'Esta página foi descontinuada.');
