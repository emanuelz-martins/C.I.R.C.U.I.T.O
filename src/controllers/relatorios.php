<?php
declare(strict_types=1);

require_once __DIR__ . '/../services/relatorios.php';

header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');
$autor = (int) $_SESSION['auth_user']['id'];
$admin = $_SESSION['auth_user']['perfil'] === 'admin';
$tiposLab = array_intersect_key(RELATORIO_TIPOS, array_flip(['estoque', 'emprestimos']));
$tipos = $tiposLab;
$view = $_GET['view'] ?? ($admin ? 'recebidos' : 'gerar');
$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$tipo = $_GET['tipo'] ?? ($view === 'gerar' ? 'estoque' : '');
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$pagina = filter_var($_GET['pagina'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]) ?: 1;
$origemRaw = (string) ($_GET['origem'] ?? '');
$origem = $admin
    ? (in_array($origemRaw, ['recebidos', 'arquivados', 'historico'], true) ? $origemRaw : 'recebidos')
    : 'historico';
$csrf = $_SESSION['csrf_relatorios'] ??= bin2hex(random_bytes(32));
$url = static fn (string $destino, array $parametros = []): string => '?' . http_build_query(['view' => $destino] + $parametros);

if (!in_array($metodo, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    negarAcesso(405, 'Método não permitido.');
}
if ($admin && $view === 'gerar') {
    negarAcesso(403, 'A geração de relatórios é exclusiva do laboratorista.');
}
if (!$admin && in_array($view, ['recebidos', 'arquivados'], true)) {
    negarAcesso(403, 'Você não tem permissão para acessar esta página.');
}
$viewsPermitidas = $admin
    ? ['recebidos', 'arquivados', 'historico', 'detalhe', 'exportar']
    : ['gerar', 'historico', 'detalhe', 'exportar'];
if (!in_array($view, $viewsPermitidas, true)) {
    negarAcesso(404, 'Página indisponível.');
}
if (!is_string($tipo)) {
    negarAcesso(404, 'Tipo de relatório indisponível.');
}
if ($admin && $view === 'historico') {
    $tipo = '';
} elseif (($tipo !== '' && !isset($tipos[$tipo])) || ($view === 'gerar' && $tipo === '')) {
    negarAcesso(404, 'Tipo de relatório indisponível.');
}

$registro = null;
$conteudo = null;
$erro = '';
$historico = [];
$opcoes = [];
$entrada = $metodo === 'POST' && $view === 'gerar' ? $_POST : $_GET;
$chave = $metodo === 'POST' ? ($_POST['chave'] ?? '') : bin2hex(random_bytes(16));

try {
    $pdo = db();
    if ($metodo === 'POST') {
        $token = $_POST['csrf'] ?? '';
        if (!is_string($token) || !hash_equals($csrf, $token)) {
            negarAcesso(403, 'Esta solicitação expirou. Volte e tente novamente.');
        }
        $acao = (string) ($_POST['acao'] ?? '');

        if ($view === 'gerar' && $acao === 'gerar') {
            if ($admin) {
                negarAcesso(403, 'A geração de relatórios é exclusiva do laboratorista.');
            }
            if (!is_string($chave) || !preg_match('/^[0-9a-f]{32}$/D', $chave)) {
                negarAcesso(400, 'Atualize a página e tente gerar o relatório novamente.');
            }
            $id = relatorioGeradoPelaChave($pdo, $autor, $chave);
            if ($id === null) {
                $opcoes = relatorioOpcoes($pdo, $tipo);
                [$filtros, $rotulos] = relatorioFiltros($tipo, $_POST, $opcoes, relatorioAgora());
                $id = relatorioGerar($pdo, $autor, $_SESSION['auth_user']['nome'], $tipo, $chave, $filtros, $rotulos);
            }
            header('Location: ' . $url('detalhe', ['id' => $id]), true, 303);
            exit;
        }

        if ($acao === 'excluir' && in_array($view, ['historico', 'detalhe'], true)) {
            if ($admin) {
                negarAcesso(403, 'Administradores não excluem relatórios.');
            }
            $idExcluir = filter_var($_POST['id'] ?? $id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
            $statusExclusao = $idExcluir ? relatorioExcluirStatus($pdo, $idExcluir, $autor) : 'nao_encontrado';
            if ($statusExclusao === 'ja_enviado') {
                negarAcesso(403, 'Relatórios já enviados não podem ser excluídos.');
            }
            if ($statusExclusao !== 'ok') {
                negarAcesso(404, 'Relatório indisponível.');
            }
            header('Location: ' . $url('historico', $tipo !== '' ? ['tipo' => $tipo] : []), true, 303);
            exit;
        }

        if (in_array($acao, ['arquivar', 'desarquivar'], true) && in_array($view, ['recebidos', 'arquivados', 'detalhe'], true)) {
            if (!$admin) {
                negarAcesso(403, 'Somente administradores podem arquivar relatórios.');
            }
            $idAlvo = filter_var($_POST['id'] ?? $id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
            $arquivar = $acao === 'arquivar';
            if (!$idAlvo || !relatorioArquivar($pdo, $idAlvo, $autor, $arquivar)) {
                negarAcesso(404, 'Relatório indisponível para arquivamento.');
            }
            if ($view === 'detalhe') {
                header('Location: ' . $url('detalhe', ['id' => $idAlvo, 'origem' => $arquivar ? 'arquivados' : 'recebidos']), true, 303);
            } else {
                header('Location: ' . $url($view, $tipo !== '' ? ['tipo' => $tipo] : []), true, 303);
            }
            exit;
        }

        if ($view !== 'detalhe' || ($admin ? $acao !== 'marcar' : $acao !== 'enviar')) {
            negarAcesso(403, 'Você não tem permissão para esta ação.');
        }
        if (!$id || !relatorioDefinirEnvio($pdo, $id, $autor, $admin)) {
            negarAcesso(404, 'Relatório indisponível.');
        }
        header('Location: ' . $url('detalhe', ['id' => $id, 'origem' => $origem]), true, 303);
        exit;
    }

    if ($view === 'gerar') {
        $opcoes = relatorioOpcoes($pdo, $tipo);
    } elseif (in_array($view, ['historico', 'recebidos', 'arquivados'], true)) {
        $historico = relatorioHistorico($pdo, $autor, $view, $tipo, $pagina, $admin);
        if ($metodo === 'GET' && !$admin) {
            relatorioAuditar($pdo, $autor, 'relatorio_listado', ['lista' => $view, 'tipo' => $tipo, 'pagina' => $pagina]);
        }
    } else {
        $registro = $id ? relatorioConsultar($pdo, $id, $autor, $admin) : null;
        if (!$registro) {
            negarAcesso(404, 'Relatório indisponível.');
        }
        $tipo = $registro['tipo'];
        $conteudo = json_decode($registro['conteudo_json'], true, 512, JSON_THROW_ON_ERROR);
        if ($view === 'exportar') {
            $formato = $_GET['formato'] ?? '';
            if (!in_array($formato, ['pdf', 'csv'], true)) {
                negarAcesso(400, 'Escolha PDF ou CSV.');
            }
            require_once __DIR__ . '/../services/relatorios_exportacao.php';
            $arquivo = $formato === 'pdf' ? relatorioPdf($registro, $conteudo) : relatorioCsv($registro, $conteudo);
            if ($metodo === 'GET') {
                relatorioAuditar($pdo, $autor, 'relatorio_exportado', ['id' => $id, 'formato' => $formato]);
            }
            $nome = 'circuito-' . $tipo . '-' . $id . '.' . $formato;
            header('X-Content-Type-Options: nosniff');
            header('Content-Type: ' . ($formato === 'pdf' ? 'application/pdf' : 'text/csv; charset=UTF-8'));
            header('Content-Disposition: attachment; filename="' . $nome . '"');
            header('Content-Length: ' . strlen($arquivo));
            if ($metodo !== 'HEAD') {
                echo $arquivo;
            }
            exit;
        }
        if ($metodo === 'GET') {
            relatorioAuditar($pdo, $autor, 'relatorio_consultado', ['id' => $id, 'pagina' => $pagina]);
        }
    }
} catch (DomainException $ex) {
    http_response_code(422);
    $erro = $ex->getMessage();
} catch (Throwable $ex) {
    error_log('Relatórios: ' . $ex::class . ' (' . $ex->getCode() . ') em ' . basename($ex->getFile()) . ':' . $ex->getLine());
    http_response_code(503);
    $erro = 'Não foi possível concluir a operação. Tente novamente em instantes.';
    if ($view === 'exportar') {
        negarAcesso(503, $erro);
    }
}

$page_title = match ($view) {
    'gerar' => RELATORIO_TIPOS[$tipo] ?? 'Relatório',
    'detalhe' => RELATORIO_TIPOS[$tipo] ?? 'Relatório',
    'arquivados' => 'Relatórios arquivados',
    'historico' => $admin ? 'Histórico gerencial' : 'Relatórios gerados',
    default => 'Relatórios recebidos',
};
require __DIR__ . '/../views/relatorios.php';
