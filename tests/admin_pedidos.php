<?php
declare(strict_types=1);

/** Integração local: consulta de pedidos por estudante e por responsável. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../src/config/database.php';
loadEnv(dirname(__DIR__) . '/.env');
$base = rtrim((string) env('APP_URL'), '/');
if (env('APP_ENV') !== 'local' || env('DB_PROFILE') !== 'xampp'
    || !in_array(env('DB_HOST'), ['localhost', '127.0.0.1'], true)
    || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Execute somente com a aplicação e o banco locais.');
}
$pdo = db(); $usuarios = []; $pedidos = []; $clientes = []; $checks = 0;
$prefixo = 'QA pedidos ' . bin2hex(random_bytes(5));
function conferirPedidos(bool $ok, string $descricao): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FALHOU: ' . $descricao);
    $checks++;
    echo 'OK: ' . $descricao . PHP_EOL;
}
function consultarPedidos(CurlHandle $c, string $url, ?array $post = null): array {
    global $base;
    if ($url === '/login.php' && $post !== null && !array_key_exists('csrf_login', $post)) {
        [, , $pagina] = consultarPedidos($c, '/login.php');
        preg_match('/name="csrf_login" value="([a-f0-9]+)"/', $pagina, $csrf);
        $post['csrf_login'] = $csrf[1] ?? '';
    }
    curl_setopt_array($c, [CURLOPT_URL => $base . $url, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
    if ($post === null) curl_setopt($c, CURLOPT_HTTPGET, true);
    else curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    $body = curl_exec($c);
    if ($body === false) throw new RuntimeException('Falha de conexão com a aplicação local.');
    return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), json_decode($body, true), $body];
}
try {
    foreach (['admin' => 'admin', 'aluno' => 'estudante', 'outro_aluno' => 'estudante', 'lab' => 'laboratorista', 'outro_lab' => 'laboratorista', 'lab_sem_pedidos' => 'laboratorista'] as $chave => $perfil) {
        $login = 'qa-pedidos-' . bin2hex(random_bytes(8)); $senha = bin2hex(random_bytes(16));
        $nome = $prefixo . ' ' . (in_array($chave, ['lab', 'outro_lab'], true) ? 'Laboratorista' : $chave);
        $pdo->prepare('INSERT INTO Usuario (nome, login, hash_senha, tipo_perfil) VALUES (?, ?, ?, ?)')
            ->execute([$nome, $login, password_hash($senha, PASSWORD_DEFAULT), $perfil]);
        $usuarios[$chave] = (int) $pdo->lastInsertId();
        if (!in_array($chave, ['admin', 'aluno', 'lab'], true)) continue;
        $c = curl_init(); $clientes[$chave] = $c;
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15]);
        [$status] = consultarPedidos($c, '/login.php', ['tipo_acesso' => 'teste', 'usuario' => $login, 'senha' => $senha]);
        conferirPedidos($status === 302, 'Login temporário de ' . $chave);
    }
    $novoPedido = function(string $aluno, ?string $lab, string $status, string $data, ?string $devolucao = null) use ($pdo, $usuarios, &$pedidos, $prefixo): int {
        $pdo->prepare('INSERT INTO Pedido (id_user, id_laboratorista_responsavel, nome_laboratorista_responsavel, status, data_criacao, data_devolucao_prevista) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$usuarios[$aluno], $lab ? $usuarios[$lab] : null, $lab ? $prefixo . ' Laboratorista' : null, $status, $data, $devolucao]);
        $id = (int) $pdo->lastInsertId(); $pedidos[] = $id; return $id;
    };
    $pendente = $novoPedido('aluno', 'lab', 'pendente', '2026-11-18', '2026-11-25');
    $ativo = $novoPedido('outro_aluno', 'lab', 'em-andamento', '2026-11-17', '2026-11-22');
    $outroLab = $novoPedido('aluno', 'outro_lab', 'finalizado', '2026-11-16');
    $semLab = $novoPedido('aluno', null, 'pendente', '2026-11-15');
    $finalizado = $novoPedido('aluno', 'lab', 'finalizado', '2026-11-14');
    $pedidoFeitoPeloLab = $novoPedido('lab', 'outro_lab', 'pendente', '2026-11-13');
    // A associação usa o ID mesmo após mudança de nome e diante de homônimos.
    $pdo->prepare('UPDATE Usuario SET nome = ? WHERE id_user = ?')->execute([$prefixo . ' Laboratorista atualizado', $usuarios['lab']]);
    $respostas = [];
    foreach (['lab', 'aluno', 'outro_lab', 'lab_sem_pedidos'] as $chave) {
        [$status, $json] = consultarPedidos($clientes['admin'], '/api/admin_pedidos_usuario.php?id_user=' . $usuarios[$chave]);
        conferirPedidos($status === 200 && $json['ok'] === true, 'Administrador consulta ' . $chave);
        $respostas[$chave] = $json;
    }
    $somenteAtendidos = static fn (array $resposta): array => array_values(array_filter(
        $resposta['pedidos'], static fn (array $pedido): bool => $pedido['atendido_pelo_laboratorista']
    ));
    $listaLab = $somenteAtendidos($respostas['lab']);
    conferirPedidos(array_map('intval', array_column($listaLab, 'id_pedido')) === [$pendente, $ativo, $finalizado], 'Lista somente os pedidos vinculados ao ID do responsável, em ordem');
    conferirPedidos(array_column($listaLab, 'status') === ['pendente', 'em-andamento', 'finalizado'], 'Inclui pendentes, em andamento e finalizados');
    conferirPedidos($listaLab[0]['nome_aluno'] === $prefixo . ' aluno' && $listaLab[1]['nome_aluno'] === $prefixo . ' outro_aluno', 'Identifica o aluno de cada pedido');
    conferirPedidos($listaLab[0]['data_criacao'] === '2026-11-18' && $listaLab[0]['data_devolucao_prevista'] === '2026-11-25', 'Retorna criação e devolução prevista');
    conferirPedidos($listaLab[2]['data_devolucao_prevista'] === null, 'Aceita pedido sem previsão de devolução');
    conferirPedidos(array_column($listaLab, 'tem_relatorio') === [false, false, false], 'Pedidos sem relatório enviado são exibidos como não entregues');
    conferirPedidos(array_map('intval', array_column($somenteAtendidos($respostas['outro_lab']), 'id_pedido')) === [$outroLab, $pedidoFeitoPeloLab], 'Não confunde responsáveis com o mesmo nome');
    conferirPedidos(array_map('intval', array_column($respostas['aluno']['pedidos'], 'id_pedido')) === [$pendente, $outroLab, $semLab, $finalizado], 'Mantém consulta de todos os pedidos do estudante');
    conferirPedidos($somenteAtendidos($respostas['lab_sem_pedidos']) === [], 'Laboratorista sem atuação continua sem atendimentos');
    foreach (['lab', 'outro_lab', 'lab_sem_pedidos'] as $chave) {
        $abertos = array_filter($respostas[$chave]['pedidos'], static fn (array $pedido): bool => $pedido['disponivel_para_todos']);
        conferirPedidos(in_array($semLab, array_map('intval', array_column($abertos, 'id_pedido')), true),
            'Pedido aguardando responsável aparece como aberto a todos para ' . $chave);
    }
    foreach (['aluno', 'lab'] as $perfil) {
        [$status] = consultarPedidos($clientes[$perfil], '/api/admin_pedidos_usuario.php?id_user=' . $usuarios['lab']);
        conferirPedidos($status === 403, 'Impede acesso à consulta administrativa por ' . $perfil);
    }
    [$status] = consultarPedidos($clientes['admin'], '/api/admin_pedidos_usuario.php?id_user=0');
    conferirPedidos($status === 400, 'Rejeita ID inválido');
    [$status] = consultarPedidos($clientes['admin'], '/api/admin_pedidos_usuario.php?id_user=2147483647');
    conferirPedidos($status === 404, 'Rejeita usuário inexistente');
    [$status, , $html] = consultarPedidos($clientes['admin'], '/pages_admin/dados_pedido.php');
    conferirPedidos($status === 200 && str_contains($html, 'id="pedidoPessoaHeader"') && str_contains($html, 'Devolução prevista'), 'Renderiza tabela com os novos campos');
    if (in_array('--preview', $argv, true)) {
        // Prévia visual descartável, somente com contas fictícias e respostas da API testada.
        // Preserva scripts com templates HTML durante a filtragem do DOM.
        $scripts = [];
        $html = preg_replace_callback('/<script\b[^>]*>[\s\S]*?<\/script>/i', static function(array $m) use (&$scripts): string {
            $chave = '<!--PREVIEW_SCRIPT_' . count($scripts) . '-->';
            $scripts[$chave] = $m[0];
            return $chave;
        }, $html);
        $dom = new DOMDocument();
        $anterior = libxml_use_internal_errors(true); $dom->loadHTML($html); libxml_clear_errors(); libxml_use_internal_errors($anterior);
        $xpath = new DOMXPath($dom);
        foreach ($xpath->query('//div[@class="user-row"]') as $row) {
            if (!str_starts_with($row->getAttribute('data-nome'), strtolower($prefixo))) $row->parentNode->removeChild($row);
        }
        foreach ($respostas as $chave => $json) {
            file_put_contents(dirname(__DIR__) . '/public/__codex_admin_pedidos_' . $usuarios[$chave] . '.json', json_encode($json));
        }
        $html = strtr($dom->saveHTML(), $scripts);
        $html = preg_replace('/<head>/', '<head><base href="' . $base . '/pages_admin/">', $html, 1);
        $html = str_replace("fetch('../api/admin_pedidos_usuario.php?id_user=' + userId)", "fetch('../__codex_admin_pedidos_' + userId + '.json')", $html);
        foreach (['claro', 'escuro'] as $tema) {
            $preview = str_replace('</body>', '<script>document.documentElement.setAttribute("data-tema","' . $tema . '");</script></body>', $html);
            file_put_contents(dirname(__DIR__) . '/public/__codex_admin_pedidos_' . $tema . '.html', $preview);
        }
        echo "Prévia local criada com contas fictícias.\n";
    }
    echo "OK: {$checks} verificações de consulta de pedidos.\n";
} finally {
    foreach ($pedidos as $id) $pdo->prepare('DELETE FROM Pedido WHERE id_pedido = ?')->execute([$id]);
    foreach ($usuarios as $id) {
        $pdo->prepare('DELETE FROM Log_Auditoria WHERE id_user = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM Usuario WHERE id_user = ?')->execute([$id]);
    }
    foreach ($clientes as $c) curl_close($c);
}
