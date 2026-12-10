<?php
declare(strict_types=1);

/** Integração local com contas temporárias; não altera contas reais. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../src/services/sessao.php';
require_once __DIR__ . '/../src/services/notificacoes.php';
loadEnv(dirname(__DIR__) . '/.env');
$base = rtrim((string) env('APP_URL'), '/');
if (env('APP_ENV') !== 'local' || env('DB_PROFILE') !== 'xampp'
    || !in_array(env('DB_HOST'), ['localhost', '127.0.0.1'], true)
    || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Execute somente com a aplicação e o banco locais.');
}
$pdo = db(); $usuarios = []; $clientes = []; $sessoes = []; $checks = 0;
function conferir(bool $ok, string $descricao): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FALHOU: ' . $descricao);
    $checks++;
}
function pedir(CurlHandle $cliente, string $caminho, ?array $post = null, ?string $csrf = null): array {
    global $base;
    $headers = ['Accept: application/json'];
    if ($csrf !== null && $csrf !== '') {
        $headers[] = 'X-CSRF-Token: ' . $csrf;
    }
    curl_setopt_array($cliente, [CURLOPT_URL => $base . $caminho, CURLOPT_HTTPHEADER => $headers]);
    if ($post === null) curl_setopt($cliente, CURLOPT_HTTPGET, true);
    else curl_setopt_array($cliente, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    $corpo = curl_exec($cliente);
    if ($corpo === false) throw new RuntimeException('Falha na conexão local.');
    return [curl_getinfo($cliente, CURLINFO_RESPONSE_CODE), json_decode($corpo, true), $corpo];
}
function extrairCsrf(CurlHandle $cliente, string $caminho): string {
    [$status, , $html] = pedir($cliente, $caminho);
    conferir($status === 200 && preg_match('/<meta name="csrf-token" content="([a-f0-9]{64})"/', $html, $m) === 1, 'Página expõe meta csrf-token: ' . $caminho);
    return $m[1];
}
try {
    foreach (['estudante', 'estudante', 'laboratorista'] as $perfil) {
        $login = 'teste-notificacoes-' . bin2hex(random_bytes(8));
        $pdo->prepare('INSERT INTO Usuario (nome, login, hash_senha, tipo_perfil) VALUES (?, ?, ?, ?)')
            ->execute(['Verificação de notificações', $login, password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT), $perfil]);
        $idUsuario = (int) $pdo->lastInsertId();
        $usuarios[] = $idUsuario;
        session_id('');
        iniciarSessaoSegura();
        criarSessaoUsuario(contaUsuario($pdo, $idUsuario), 'teste');
        $sid = session_id();
        $sessoes[] = $sid;
        session_write_close();
        $c = curl_init(); $clientes[] = $c;
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15]);
        curl_setopt($c, CURLOPT_COOKIELIST, parse_url($base, PHP_URL_HOST) . "\tFALSE\t/\tFALSE\t0\t" . session_name() . "\t" . $sid);
        [$status] = pedir($c, '/api/notificacoes_resumo.php');
        conferir($status === 200, 'Sessão temporária de ' . $perfil);
    }
    $inserir = function(int $usuario, string $tipo, bool $lida = false, string $mensagem = 'Mensagem de teste') use ($pdo): int {
        $pdo->prepare('INSERT INTO Notificacao (id_user, titulo, mensagem, tipo, lida) VALUES (?, ?, ?, ?, ?)')
            ->execute([$usuario, 'Notificação de verificação', $mensagem, $tipo, (int) $lida]);
        return (int) $pdo->lastInsertId();
    };
    $aviso = $inserir($usuarios[0], 'aviso', false, 'Admin Nome de teste te enviou: Olá!');
    $pedido = $inserir($usuarios[0], 'pedido_aprovado');
    $inserir($usuarios[0], 'aviso', true);
    $outro = $inserir($usuarios[1], 'aviso_adm');
    $inserir($usuarios[2], 'aviso_adm');
    $inserir($usuarios[2], 'pedido_aprovado');
    $novoPedidoLab = $inserir($usuarios[2], NOTIFICACAO_NOVO_PEDIDO_LAB);
    [$status, $data] = pedir($clientes[0], '/api/notificacoes_resumo.php');
    conferir($status === 200 && $data['resumo'] === ['total' => 2, 'avisos' => 1, 'pedidos' => 1], 'Conta somente notificações próprias não lidas');
    [$status, $data] = pedir($clientes[2], '/api/notificacoes_resumo.php');
    conferir($status === 200 && $data['resumo'] === ['total' => 2, 'avisos' => 1, 'pedidos' => 1], 'Laboratorista conta avisos e novos pedidos em grupos separados');
    [$status] = pedir($clientes[0], '/api/notificacoes_resumo.php', []);
    conferir($status === 405, 'Resumo permite somente leitura');
    $csrfAluno = extrairCsrf($clientes[0], '/pages_aluno/notificacoes.php');
    $csrfLab   = extrairCsrf($clientes[2], '/pages_laboratorista/notificacao.php');

    [$status] = pedir($clientes[0], '/api/notificacao_action.php', ['acao' => 'marcar_lida', 'id' => $aviso]);
    conferir($status === 403, 'Exige token CSRF em notificacao_action.php');
    [$status] = pedir($clientes[2], '/api/notificacao_lab_action.php', ['acao' => 'marcar_todas_lidas']);
    conferir($status === 403, 'Exige token CSRF em notificacao_lab_action.php');

    foreach (['marcar_lida', 'excluir'] as $acao) {
        [$status] = pedir($clientes[0], '/api/notificacao_action.php', ['acao' => $acao, 'id' => $outro], $csrfAluno);
        conferir($status === 404, 'Impede ação em notificação de outra conta');
    }
    [$status, $data] = pedir($clientes[0], '/api/notificacao_action.php', ['acao' => 'marcar_lida', 'id' => $aviso], $csrfAluno);
    conferir($status === 200 && $data['resumo'] === ['total' => 1, 'avisos' => 0, 'pedidos' => 1], 'Leitura reduz contagem sem apagar mensagem');
    [$status, $data] = pedir($clientes[0], '/api/notificacao_action.php', ['acao' => 'marcar_lida', 'id' => $aviso], $csrfAluno);
    conferir($status === 200 && $data['resumo']['total'] === 1, 'Leitura repetida não reduz contagem novamente');
    [$status, $data] = pedir($clientes[0], '/api/notificacao_action.php', ['acao' => 'excluir', 'id' => $pedido], $csrfAluno);
    conferir($status === 200 && $data['resumo']['total'] === 0, 'Exclusão de não lida atualiza contagem');
    conferir((int) $pdo->query('SELECT lida FROM Notificacao WHERE id_not = ' . $outro)->fetchColumn() === 0, 'Outra conta permanece intacta');

    // Leitura automática por aba/grupo (somente IDs visíveis e somente a aba aberta)
    $avisoAuto = $inserir($usuarios[0], 'aviso');
    $pedAuto1 = $inserir($usuarios[0], 'pedido_aprovado');
    $pedAuto2 = $inserir($usuarios[0], 'pedido_aprovado');
    [$status] = pedir($clientes[0], '/api/notificacao_action.php', ['acao' => 'marcar_grupo_lidas', 'grupo' => 'invalido'], $csrfAluno);
    conferir($status === 400, 'Recusa grupo inválido na marcação automática');
    [$status, $data] = pedir($clientes[0], '/api/notificacao_action.php', ['acao' => 'marcar_grupo_lidas', 'grupo' => 'avisos', 'ids' => $avisoAuto . ',' . $outro . ',' . $pedAuto1], $csrfAluno);
    conferir($status === 200 && $data['marcadas'] === 1 && $data['resumo'] === ['total' => 2, 'avisos' => 0, 'pedidos' => 2], 'Marcação automática da aba avisos lê somente avisos da própria conta');
    [$status, $data] = pedir($clientes[0], '/api/notificacao_action.php', ['acao' => 'marcar_grupo_lidas', 'grupo' => 'pedidos', 'ids' => (string) $pedAuto1], $csrfAluno);
    conferir($status === 200 && $data['marcadas'] === 1 && $data['resumo'] === ['total' => 1, 'avisos' => 0, 'pedidos' => 1], 'Marcação automática respeita os IDs visíveis e preserva notificação recém-chegada');
    [$status, $data] = pedir($clientes[0], '/api/notificacao_action.php', ['acao' => 'marcar_grupo_lidas', 'grupo' => 'pedidos', 'ids' => (string) $pedAuto2], $csrfAluno);
    conferir($status === 200 && $data['marcadas'] === 1 && $data['resumo'] === ['total' => 0, 'avisos' => 0, 'pedidos' => 0], 'Marcação automática conclui leitura da aba pedidos');
    conferir((int) $pdo->query('SELECT lida FROM Notificacao WHERE id_not = ' . $outro)->fetchColumn() === 0, 'Marcação automática não altera notificações de outra conta');

    // Leitura automática no painel do laboratorista
    [$status, $data] = pedir($clientes[2], '/api/notificacao_lab_action.php', ['acao' => 'marcar_todas_lidas'], $csrfLab);
    conferir($status === 200 && $data['marcadas'] === 1 && $data['resumo'] === ['total' => 1, 'avisos' => 0, 'pedidos' => 1], 'Ler avisos preserva novos pedidos não lidos');
    [$status, $data] = pedir($clientes[2], '/api/notificacao_lab_action.php', ['acao' => 'marcar_todas_lidas', 'grupo' => 'novos_pedidos', 'ids' => (string) $novoPedidoLab], $csrfLab);
    conferir($status === 200 && $data['marcadas'] === 1 && $data['resumo']['total'] === 0, 'A aba de novos pedidos marca o pedido que foi exibido');

    $antiga = separarRemetenteNotificacao('Admin Nome completo te enviou: Olá, estudante!');
    conferir($antiga === ['remetente' => 'Admin Nome completo te enviou:', 'mensagem' => 'Olá, estudante!'], 'Separa remetente de avisos antigos');
    $nova = separarRemetenteNotificacao("Laboratorista Nome completo te enviou:\n\nOlá!\nSegunda linha.");
    conferir($nova['mensagem'] === "Olá!\nSegunda linha.", 'Preserva quebras na mensagem');
    conferir(separarRemetenteNotificacao('Seu pedido foi aprovado.')['remetente'] === '', 'Preserva mensagens automáticas');
    // Botão de e-mail do laboratorista nas notificações do aluno (com e-mail e sem e-mail)
    require_once __DIR__ . '/../src/services/schema_compat.php';
    garantirColunasTabela($pdo, 'Notificacao', ['id_remetente' => 'INT NULL']);
    $nomeLabComum = 'Lab Contato ' . bin2hex(random_bytes(6));
    $pdo->prepare('UPDATE Usuario SET nome = ?, email = ? WHERE id_user = ?')->execute([$nomeLabComum, 'lab-contato@iffar.edu.br', $usuarios[2]]);
    $pdo->prepare('INSERT INTO Usuario (nome, login, hash_senha, tipo_perfil, email) VALUES (?, ?, ?, ?, ?)')
        ->execute([$nomeLabComum, 'teste-lab-email-' . bin2hex(random_bytes(6)), password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), 'laboratorista', 'lab+segundo@iffar.edu.br']);
    $idSegundoLab = (int) $pdo->lastInsertId();
    $usuarios[] = $idSegundoLab;
    $loginLabSemEmail = 'teste-lab-sem-email-' . bin2hex(random_bytes(6));
    $pdo->prepare('INSERT INTO Usuario (nome, login, hash_senha, tipo_perfil, email) VALUES (?, ?, ?, ?, NULL)')
        ->execute(['Lab Sem Email', $loginLabSemEmail, password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), 'laboratorista']);
    $idLabSemEmail = (int) $pdo->lastInsertId();
    $usuarios[] = $idLabSemEmail;

    $inserirAvisoLab = $pdo->prepare('INSERT INTO Notificacao (id_user, id_remetente, titulo, mensagem, tipo, lida) VALUES (?, ?, ?, ?, ?, 1)');
    $inserirAvisoLab->execute([$usuarios[0], $usuarios[2], 'Aviso Lab Com Email', "Laboratorista $nomeLabComum te enviou:\n\nMensagem com e-mail.", 'aviso']);
    $idAvisoPrimeiro = (int) $pdo->lastInsertId();
    $inserirAvisoLab->execute([$usuarios[0], $idSegundoLab, "Retirada & devolução\nAmanhã", 'Mensagem do segundo laboratorista.', 'aviso']);
    $idAvisoSegundo = (int) $pdo->lastInsertId();
    $inserirAvisoLab->execute([$usuarios[0], null, 'Aviso antigo sem remetente', "Laboratorista $nomeLabComum te enviou:\n\nMensagem antiga.", 'aviso']);
    $idAvisoAmbiguo = (int) $pdo->lastInsertId();
    $inserirAvisoLab->execute([$usuarios[0], $idLabSemEmail, 'Aviso Lab Sem Email', "Laboratorista Lab Sem Email te enviou:\n\nMensagem sem e-mail.", 'aviso']);
    $idAvisoSemEmail = (int) $pdo->lastInsertId();

    // Renderização real de todas as entradas que agora mostram o contador.
    foreach (['/index.php', '/perfil.php', '/pages_aluno/notificacoes.php', '/pages_aluno/carrinho.php', '/pages_aluno/verpedidos.php', '/pages_aluno/arquivados.php'] as $url) {
        [$status, , $html] = pedir($clientes[0], $url);
        conferir($status === 200 && str_contains($html, 'data-notificacoes-link') && !str_contains($html, 'Fatal error'), 'Renderiza menu de notificações em ' . $url);
        if ($url === '/pages_aluno/notificacoes.php') {
            conferir(!str_contains($html, 'data-acao="marcar_lida"') && str_contains($html, 'data-notif-id='), 'Tela do aluno remove botão manual de leitura e expõe IDs para leitura automática');
            $cartao = static function (int $id) use ($html): string {
                preg_match('/<article\b[^>]*id="notif-' . $id . '"[^>]*>.*?<\/article>/s', $html, $matches);
                return $matches[0] ?? '';
            };
            conferir(str_contains($cartao($idAvisoPrimeiro), 'data-notif-email="lab-contato@iffar.edu.br"'), 'Primeiro aviso aponta para o seu remetente');
            conferir(str_contains($cartao($idAvisoSegundo), 'data-notif-email="lab+segundo@iffar.edu.br"')
                && str_contains($cartao($idAvisoSegundo), 'mailto:lab%2Bsegundo@iffar.edu.br?subject=' . rawurlencode('Re: Retirada & devolução Amanhã (C.I.R.C.U.I.T.O.)')), 'Segundo aviso usa o destinatário certo e codifica o endereço e o assunto');
            conferir(str_contains($html, 'data-notif-email-dialog') && str_contains($html, 'data-notif-email-gmail') && str_contains($html, 'data-notif-email-app'), 'Tela oferece as opções de composição por e-mail');
            conferir(str_contains($cartao($idAvisoAmbiguo), 'Não foi possível identificar o e-mail deste laboratorista.') && !str_contains($cartao($idAvisoAmbiguo), 'mailto:'), 'Aviso legado sem ID não escolhe entre homônimos');
            conferir(str_contains($cartao($idAvisoSemEmail), 'btn-email-lab-indisponivel') && str_contains($cartao($idAvisoSemEmail), 'Este laboratorista não possui e-mail cadastrado. Entre em contato com a CTI.'), 'Botão cinza orienta quando o laboratorista não possui e-mail');
        }
    }
    [$status, , $htmlLab] = pedir($clientes[2], '/pages_laboratorista/notificacao.php');
    conferir($status === 200 && str_contains($htmlLab, 'marcar_todas_lidas') && !str_contains($htmlLab, 'Marcar como lida') && !str_contains($htmlLab, 'Fatal error'), 'Tela do laboratorista usa leitura automática sem botão manual');
    echo "OK: {$checks} verificações de notificações.\n";
} finally {
    foreach ($usuarios as $id) {
        $pdo->prepare('DELETE FROM Notificacao WHERE id_user = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM Log_Auditoria WHERE id_user = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM Usuario WHERE id_user = ?')->execute([$id]);
    }
    foreach ($clientes as $c) curl_close($c);
    foreach ($sessoes as $sid) {
        $arquivoSessao = rtrim(session_save_path() ?: sys_get_temp_dir(), '/\\') . '/sess_' . $sid;
        if (is_file($arquivoSessao)) unlink($arquivoSessao);
    }
}
