<?php
declare(strict_types=1);

/**
 * Teste de integração local do fluxo de atraso:
 * - Template HTML/texto de e-mail automático de bloqueio por atraso
 * - Disparo automático e deduplicação (sem spam)
 * - Tratamento de estudante sem e-mail cadastrado
 * - Desbloqueio automático após devolução (finalizar)
 * - Endpoints HTTP (pedido_atraso_nota.php e acessar.php)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

ob_start();
require_once __DIR__ . '/../src/config/database.php';
require_once __DIR__ . '/../src/services/atraso_email.php';
require_once __DIR__ . '/../src/services/sessao.php';
require_once __DIR__ . '/../public/includes/pre_bloqueio_aluno.php';

loadEnv(dirname(__DIR__) . '/.env');
$base = rtrim((string) env('APP_URL'), '/');
if (
    env('APP_ENV') !== 'local'
    || env('DB_PROFILE') !== 'xampp'
    || emailTransporte() !== 'local'
    || !in_array(env('DB_HOST'), ['localhost', '127.0.0.1'], true)
    || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)
) {
    throw new RuntimeException('Execute somente no ambiente XAMPP com MAIL_TRANSPORT=local.');
}

$pdo = db();
$checks = 0;
$usuariosCriados = [];
$pedidosCriados = [];
$compCriado = 0;
$catCriada = 0;
$sessoesCriadas = [];
$clientes = [];
$prefix = 'atraso-teste-' . bin2hex(random_bytes(5));

function atrasoOk(bool $cond, string $desc): void
{
    global $checks;
    if (!$cond) {
        throw new RuntimeException('FALHOU: ' . $desc);
    }
    $checks++;
    echo "OK: {$desc}\n";
}

function criarClienteSessao(array $usuario): array
{
    global $clientes, $sessoesCriadas, $base;
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    session_id('');
    iniciarSessaoSegura();
    $_SESSION = [];
    criarSessaoUsuario($usuario, 'teste');
    $csrf = $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
    $sid = session_id();
    $sessoesCriadas[] = $sid;
    session_write_close();

    $c = curl_init();
    curl_setopt_array($c, [
        CURLOPT_COOKIEFILE => '',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
    ]);
    curl_setopt($c, CURLOPT_COOKIELIST, parse_url($base, PHP_URL_HOST) . "\tFALSE\t/\tFALSE\t0\tPHPSESSID\t{$sid}");
    $clientes[] = $c;
    return [$c, $csrf];
}

function requisitarHttp(CurlHandle $c, string $path, ?array $post = null, ?string $csrf = null): array
{
    global $base;
    $headers = ['Accept: application/json'];
    if ($csrf !== null && $csrf !== '') {
        $headers[] = 'X-CSRF-Token: ' . $csrf;
    }
    curl_setopt_array($c, [
        CURLOPT_URL => $base . $path,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($post === null) {
        curl_setopt($c, CURLOPT_HTTPGET, true);
    } else {
        curl_setopt_array($c, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($post),
        ]);
    }
    $body = curl_exec($c);
    if ($body === false) {
        throw new RuntimeException('Falha HTTP: ' . curl_error($c));
    }
    if (preg_match('/<b>(Warning|Fatal error|Notice)|Uncaught .*Exception/', $body)) {
        throw new RuntimeException('Erro PHP detectado na resposta de ' . $path);
    }
    return [
        'status' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE),
        'body' => $body,
        'json' => json_decode($body, true),
    ];
}

function contarEmailsCaixa(string $dest): array
{
    $encontrados = [];
    foreach (glob(emailDiretorioLocal() . '/*.json') ?: [] as $arquivo) {
        $payload = json_decode((string) file_get_contents($arquivo), true);
        if (is_array($payload) && ($payload['para'] ?? '') === $dest) {
            $payload['_arquivo'] = $arquivo;
            $encontrados[] = $payload;
        }
    }
    return $encontrados;
}

$emailAluno1 = $prefix . '-a1@example.invalid';
$emailAluno2 = $prefix . '-a2@example.invalid';

try {
    /* 1. Verifica template HTML e texto */
    $assuntoTpl = emailAssuntoPedidoAtrasado('042');
    atrasoOk(str_contains($assuntoTpl, 'Pedido #042') && !str_contains($assuntoTpl, '– C.I.R.C.U.I.T.O.'), 'Assunto do e-mail de atraso formatado sem traço');

    $textoTpl = emailTextoPedidoAtrasado([
        'nome' => 'Maria Clara Silva',
        'numero_pedido' => '042',
        'data_devolucao' => '01/12/2026',
        'dias_atraso' => 7,
        'itens' => [['nome' => 'Placa Uno R3', 'qtd' => 2]],
    ]);
    atrasoOk(
        str_contains($textoTpl, 'Olá, Maria')
        && str_contains($textoTpl, 'Pedido #042')
        && str_contains($textoTpl, 'bloqueada automaticamente')
        && str_contains($textoTpl, 'desbloqueio acontecerá automaticamente')
        && str_contains($textoTpl, 'Placa Uno R3 (2 un.)'),
        'Texto plano do e-mail contém dados do pedido, bloqueio e regra de desbloqueio'
    );

    $htmlTpl = emailHtmlPedidoAtrasado([
        'nome' => 'Maria Clara Silva',
        'numero_pedido' => '042',
        'data_devolucao' => '01/12/2026',
        'dias_atraso' => 7,
        'itens' => [['nome' => 'Placa Uno R3', 'qtd' => 2]],
    ]);
    atrasoOk(
        str_contains($htmlTpl, 'cid:circuito-logo')
        && str_contains($htmlTpl, 'cid:circuito-simbolo')
        && str_contains($htmlTpl, '#dc2626')
        && str_contains($htmlTpl, 'Devolução em atraso')
        && str_contains($htmlTpl, 'Bloqueio automático ativo até a devolução')
        && str_contains($htmlTpl, 'Placa Uno R3'),
        'Template HTML profissional renderizado com branding, destaque vermelho e aviso de bloqueio'
    );

    /* 2. Fixtures temporárias no banco */
    $hash = password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
    $criarUsuario = static function (string $nome, string $perfil, ?string $email) use ($pdo, $hash, $prefix, &$usuariosCriados): array {
        $login = $prefix . '-' . count($usuariosCriados);
        $pdo->prepare('INSERT INTO Usuario (nome, login, hash_senha, email, tipo_perfil) VALUES (?, ?, ?, ?, ?)')
            ->execute([$nome, $login, $hash, $email, $perfil]);
        $id = (int) $pdo->lastInsertId();
        $usuariosCriados[] = $id;
        return ['id_user' => $id, 'nome' => $nome, 'login' => $login, 'email' => $email, 'tipo_perfil' => $perfil, 'bloqueado' => 0];
    };

    $lab = $criarUsuario('Lab Teste Atraso', 'laboratorista', $prefix . '-lab@example.invalid');
    $alunoComEmail = $criarUsuario('Estudante Atrasado Um', 'estudante', $emailAluno1);
    $alunoSemEmail = $criarUsuario('Estudante Sem Email', 'estudante', null);
    $alunoSync = $criarUsuario('Estudante Atrasado Dois', 'estudante', $emailAluno2);

    $pdo->prepare('INSERT INTO Categoria (nome) VALUES (?)')->execute(['Cat Teste ' . $prefix]);
    $catCriada = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO Componente (nome, id_cat, qtd_disponivel, nivel_minimo, status_atual) VALUES (?, ?, 8, 1, "disponivel")')
        ->execute(['Sensor Teste ' . $prefix, $catCriada]);
    $compCriado = (int) $pdo->lastInsertId();

    $tz = new DateTimeZone('America/Sao_Paulo');
    $hoje = new DateTimeImmutable('today', $tz);
    $retPassada = $hoje->modify('-12 days')->format('Y-m-d');
    $devPassada = $hoje->modify('-5 days')->format('Y-m-d');

    $pedidoCols = atrasoListarColunas($pdo, 'Pedido');
    $statusCol = in_array('status_pedido', $pedidoCols, true) ? 'status_pedido' : 'status';
    $dataCriacaoCol = in_array('data_criacao', $pedidoCols, true) ? 'data_criacao' : 'data';

    $criarPedidoAtrasado = static function (int $idUser, int $idLab) use ($pdo, $compCriado, $retPassada, $devPassada, $statusCol, $dataCriacaoCol, &$pedidosCriados): int {
        $pdo->prepare("
            INSERT INTO Pedido (
                id_user, {$statusCol}, {$dataCriacaoCol}, data_retirada_prevista, data_devolucao_prevista,
                data_retirada_real, obs_laboratorista, id_laboratorista_responsavel, fluxo_livre_laboratoristas
            ) VALUES (?, 'em-andamento', NOW(), ?, ?, ?, ?, ?, 0)
        ")->execute([
            $idUser,
            $retPassada,
            $devPassada,
            $retPassada,
            'Prazo solicitado pelo estudante: 7 dias. Motivo do pedido: Projeto de bancada para validação automatizada.',
            $idLab,
        ]);
        $pid = (int) $pdo->lastInsertId();
        $pedidosCriados[] = $pid;
        $pdo->prepare('INSERT INTO Item_Pedido (id_pedido, id_comp, qtd_solicitada, qtd_aprovada) VALUES (?, ?, 2, 2)')
            ->execute([$pid, $compCriado]);
        return $pid;
    };

    $pidEmail = $criarPedidoAtrasado($alunoComEmail['id_user'], $lab['id_user']);
    $pidSemEmail = $criarPedidoAtrasado($alunoSemEmail['id_user'], $lab['id_user']);
    $pidSync = $criarPedidoAtrasado($alunoSync['id_user'], $lab['id_user']);

    /* 3. Disparo automático + deduplicação via serviço */
    $res1 = atrasoProcessarPedido($pdo, $pidEmail, $lab['id_user'], false);
    atrasoOk($res1['ok'] === true && $res1['atrasado'] === true && $res1['dias_atraso'] === 5, 'Calcula atraso de 5 dias corretamente');
    atrasoOk(($res1['email']['status'] ?? '') === 'enviado' && ($res1['email']['enviado'] ?? false) === true, 'Dispara e-mail automático de bloqueio por atraso');

    $emailsEnviados = contarEmailsCaixa($emailAluno1);
    atrasoOk(count($emailsEnviados) === 1, 'Exatamente 1 e-mail salvo na caixa local para o pedido atrasado');
    atrasoOk(
        str_contains((string) ($emailsEnviados[0]['html'] ?? ''), 'Bloqueio automático ativo até a devolução')
        && in_array('circuito-logo', $emailsEnviados[0]['imagens'] ?? [], true),
        'E-mail salvo inclui HTML profissional e imagens embutidas (CID)'
    );

    $res2 = atrasoProcessarPedido($pdo, $pidEmail, $lab['id_user'], false);
    atrasoOk(count(contarEmailsCaixa($emailAluno1)) === 1, 'Segunda consulta não reenvia e-mail duplicado');

    $qtdNotifs = (int) $pdo->query("SELECT COUNT(*) FROM Notificacao WHERE id_pedido = {$pidEmail}")->fetchColumn();
    atrasoOk($qtdNotifs === 1, 'Cria exatamente 1 notificação interna automática para o pedido atrasado');

    /* 4. Estudante sem e-mail cadastrado */
    $resSemEmail = atrasoProcessarPedido($pdo, $pidSemEmail, $lab['id_user'], false);
    atrasoOk($resSemEmail['ok'] === true && ($resSemEmail['email']['status'] ?? '') === 'sem_email', 'Trata estudante sem e-mail cadastrado com status sem_email');
    $qtdNotifSemEmail = (int) $pdo->query("SELECT COUNT(*) FROM Notificacao WHERE id_pedido = {$pidSemEmail}")->fetchColumn();
    atrasoOk($qtdNotifSemEmail === 1, 'Estudante sem e-mail ainda recebe a notificação interna de bloqueio');

    /* 5. Disparo automático via aluno_pre_bloqueio_status e desbloqueio ao devolver */
    $preAntes = aluno_pre_bloqueio_status($pdo, $alunoSync['id_user']);
    atrasoOk($preAntes['pre_bloqueado'] === true && $preAntes['dias_atraso'] === 5, 'Pré-bloqueio identifica aluno em atraso automaticamente');
    atrasoOk(count(contarEmailsCaixa($emailAluno2)) === 1, 'Pré-bloqueio dispara e-mail automático de atraso para o aluno');

    $pdo->prepare("UPDATE Pedido SET {$statusCol} = 'finalizado', data_devolucao_real = ? WHERE id_pedido = ?")
        ->execute([$hoje->format('Y-m-d'), $pidSync]);
    atrasoResolverPorPedido($pdo, $pidSync);
    $preDepois = aluno_pre_bloqueio_status($pdo, $alunoSync['id_user']);
    atrasoOk($preDepois['pre_bloqueado'] === false, 'Devolução do pedido desbloqueia automaticamente a conta do estudante');

    /* 6. Endpoints HTTP e UI reorganizada em acessar.php */
    [$cLab, $csrfLab] = criarClienteSessao($lab);
    [$cAluno, $csrfAluno] = criarClienteSessao($alunoComEmail);

    $rApiLab = requisitarHttp($cLab, '/api/pedido_atraso_nota.php?acao=buscar&id_pedido=' . $pidEmail);
    atrasoOk($rApiLab['status'] === 200 && ($rApiLab['json']['ok'] ?? false) === true && ($rApiLab['json']['email']['status'] ?? '') === 'enviado', 'API buscar retorna dados do e-mail automático enviado para o laboratorista');

    $rApiAluno = requisitarHttp($cAluno, '/api/pedido_atraso_nota.php?acao=buscar&id_pedido=' . $pidEmail);
    atrasoOk($rApiAluno['status'] === 403, 'Estudante não tem permissão para consultar API de atraso do laboratorista');

    $rSyncSemCsrf = requisitarHttp($cLab, '/api/pedido_atraso_nota.php', ['acao' => 'sincronizar_atrasos']);
    atrasoOk($rSyncSemCsrf['status'] === 403, 'sincronizar_atrasos exige token CSRF');

    $rSyncComCsrf = requisitarHttp($cLab, '/api/pedido_atraso_nota.php', ['acao' => 'sincronizar_atrasos'], $csrfLab);
    atrasoOk($rSyncComCsrf['status'] === 200 && ($rSyncComCsrf['json']['ok'] ?? false) === true, 'sincronizar_atrasos executa com sucesso para laboratorista autenticado');

    $rAcessar = requisitarHttp($cLab, '/pages_laboratorista/acessar.php');
    $htmlAcessar = $rAcessar['body'];
    atrasoOk($rAcessar['status'] === 200, 'Página acessar.php responde HTTP 200');
    atrasoOk(
        str_contains($htmlAcessar, 'id="tabBtnGeral"')
        && str_contains($htmlAcessar, 'id="tabBtnDescricao"')
        && str_contains($htmlAcessar, 'id="tabBtnAgenda"')
        && str_contains($htmlAcessar, 'class="nota-fiscal-lab"'),
        'Pop-up de detalhes do pedido exibe as 3 chaves (Geral com Nota Fiscal, Descrição e Agenda)'
    );
    atrasoOk(
        str_contains($htmlAcessar, 'class="btn-em-atraso"')
        && !str_contains($htmlAcessar, 'Ver aviso de atraso')
        && !str_contains($htmlAcessar, 'Pedido dentro do prazo'),
        'Botão atualizado para Em atraso e opções antigas removidas'
    );

    echo "SUCESSO: {$checks} verificações concluídas.\n";
} finally {
    foreach ($clientes as $c) {
        curl_close($c);
    }
    foreach ($sessoesCriadas as $sid) {
        $sessFile = session_save_path() . '/sess_' . $sid;
        if (is_file($sessFile)) {
            @unlink($sessFile);
        }
    }
    foreach ([$emailAluno1, $emailAluno2] as $destLimpar) {
        foreach (contarEmailsCaixa($destLimpar) as $itemMail) {
            if (!empty($itemMail['_arquivo']) && is_file($itemMail['_arquivo'])) {
                @unlink($itemMail['_arquivo']);
            }
        }
    }
    if ($pedidosCriados !== []) {
        $inPed = implode(',', array_map('intval', $pedidosCriados));
        try {
            $notasIds = $pdo->query("SELECT id_nota FROM Pedido_Atraso_Nota WHERE id_pedido IN ({$inPed})")->fetchAll(PDO::FETCH_COLUMN);
            if ($notasIds !== []) {
                $inNotas = implode(',', array_map('intval', $notasIds));
                $pdo->exec("DELETE FROM Pedido_Atraso_Mensagem WHERE id_nota IN ({$inNotas})");
                $pdo->exec("DELETE FROM Pedido_Atraso_Nota WHERE id_nota IN ({$inNotas})");
            }
        } catch (Throwable) {}
        try { $pdo->exec("DELETE FROM Notificacao WHERE id_pedido IN ({$inPed})"); } catch (Throwable) {}
        try { $pdo->exec("DELETE FROM Item_Pedido WHERE id_pedido IN ({$inPed})"); } catch (Throwable) {}
        try { $pdo->exec("DELETE FROM Pedido_Historico WHERE id_pedido IN ({$inPed})"); } catch (Throwable) {}
        try { $pdo->exec("DELETE FROM Pedido WHERE id_pedido IN ({$inPed})"); } catch (Throwable) {}
    }
    if ($compCriado > 0) {
        try { $pdo->exec("DELETE FROM Componente WHERE id_comp = {$compCriado}"); } catch (Throwable) {}
    }
    if ($catCriada > 0) {
        try { $pdo->exec("DELETE FROM Categoria WHERE id_cat = {$catCriada}"); } catch (Throwable) {}
    }
    if ($usuariosCriados !== []) {
        $inUsers = implode(',', array_map('intval', $usuariosCriados));
        try { $pdo->exec("DELETE FROM Notificacao WHERE id_user IN ({$inUsers})"); } catch (Throwable) {}
        try { $pdo->exec("DELETE FROM Usuario WHERE id_user IN ({$inUsers})"); } catch (Throwable) {}
    }
}
