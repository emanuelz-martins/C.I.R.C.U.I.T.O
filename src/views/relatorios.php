<?php
require __DIR__ . '/../../public/includes/header.php';

$h = static fn ($valor): string => htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$campo = static fn (string $chave, string $padrao = ''): string =>
    is_string($entrada[$chave] ?? null) ? $entrada[$chave] : $padrao;
$select = static function (string $nome, string $rotulo, array $opcoes, string $selecionado, ?string $todos = null) use ($h): void {
    ?>
    <label class="report-field">
        <span><?= $h($rotulo) ?></span>
        <select name="<?= $h($nome) ?>">
            <?php if ($todos !== null): ?><option value=""><?= $h($todos) ?></option><?php endif; ?>
            <?php foreach ($opcoes as $valor => $texto): ?>
                <option value="<?= $h($valor) ?>" <?= (string) $valor === $selecionado ? 'selected' : '' ?>><?= $h($texto) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php
};
$dashboard = './index.php';
$voltar = $admin ? $dashboard : './relatorio_geral.php';
if ($view === 'detalhe') {
    $voltar = $url($origem, !$admin && $origem === 'historico' && $tipo !== '' ? ['tipo' => $tipo] : []);
}
$atalhos = [];
if ($admin) {
    $atalhos[] = ['Recebidos', 'recebidos', [], ''];
    $atalhos[] = ['Histórico gerencial', 'historico', [], 'Relatórios gerenciais consolidados emitidos em versões anteriores (somente leitura)'];
} else {
    foreach ($tipos as $chaveTipo => $nomeTipo) {
        $atalhos[] = [match ($chaveTipo) {
            'estoque' => 'Estoque', 'emprestimos' => 'Empréstimos', default => 'Gerencial',
        }, 'gerar', ['tipo' => $chaveTipo], ''];
    }
    $atalhos[] = ['Gerados', 'historico', [], ''];
}
$quantidade = static function (array $relatorio): string {
    $total = (int) $relatorio['total_registros'];
    return $total . ($relatorio['tipo'] === 'estoque'
        ? ($total === 1 ? ' componente' : ' componentes')
        : ($total === 1 ? ' pedido' : ' pedidos'));
};
$paginacao = static function (string $destino, array $parametros, bool $proxima) use ($h, $url, $pagina): void {
    if (!$proxima && $pagina === 1) {
        return;
    }
    ?>
    <nav class="report-pagination" aria-label="Paginação dos resultados">
        <?php if ($pagina > 1): ?>
            <a class="report-btn" href="<?= $h($url($destino, $parametros + ['pagina' => $pagina - 1])) ?>">Anterior</a>
        <?php endif; ?>
        <span>Página <?= $pagina ?></span>
        <?php if ($proxima): ?>
            <a class="report-btn" href="<?= $h($url($destino, $parametros + ['pagina' => $pagina + 1])) ?>">Próxima</a>
        <?php endif; ?>
    </nav>
    <?php
};
$tabela = static function (array $colunas, array $linhas, string $nome) use ($h): void {
    ?>
    <div class="report-table-scroll" role="region" tabindex="0" aria-label="<?= $h($nome) ?>">
        <table class="report-table">
            <thead><tr>
                <?php foreach ($colunas as $rotulo): ?><th scope="col"><?= $h($rotulo) ?></th><?php endforeach; ?>
            </tr></thead>
            <tbody>
                <?php foreach ($linhas as $linha): ?>
                    <tr><?php foreach ($colunas as $chaveColuna => $rotulo): ?>
                        <td><?= $h($linha[$chaveColuna]) ?></td>
                    <?php endforeach; ?></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
};
?>
    <link rel="stylesheet" href="<?= $h($basePath . '/assets/css/relatorios.css?v=5') ?>">
</head>
<body>
<nav class="navbar report-navbar" aria-label="Menu principal">
    <a href="<?= $h($dashboard) ?>" class="nav-logo">C.I.R.C.U.I.T.O.</a>
    <div class="nav-actions">
        <details class="nav-user report-profile">
            <summary class="nav-user-btn">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                    <circle cx="12" cy="7" r="4"/><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                </svg>
                <div class="greeting"><span>Bem vindo,</span><strong><?= $h($usuario_nome) ?>!</strong></div>
            </summary>
            <div class="dropdown" role="menu">
                <?php require __DIR__ . '/../../public/includes/menu_perfil.php'; ?>
                <?php if (!$admin): ?>
                    <?php $notificacoesPerfil = './notificacao.php'; require __DIR__ . '/../../public/includes/menu_notificacoes.php'; ?>
                <?php endif; ?>
                <a href="../logout.php" role="menuitem">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                        <polyline points="16 17 21 12 16 7"/>
                        <line x1="21" y1="12" x2="9" y2="12"/>
                    </svg>
                    Logout
                </a>
            </div>
        </details>
    </div>
</nav>

<main class="reports">
    <div class="report-nav-bar">
        <nav class="report-switch" data-animated-switch="<?= $admin ? 'relatorios-admin' : 'relatorios-lab' ?>" aria-label="Relatórios">
            <span class="report-switch-thumb" aria-hidden="true"></span>
            <?php foreach ($atalhos as [$texto, $destino, $parametros, $dica]): ?>
                <?php $ativo = $view === $destino && ($destino !== 'gerar' || $parametros['tipo'] === $tipo); ?>
                <a href="<?= $h($url($destino, $parametros)) ?>"<?= $ativo ? ' aria-current="page"' : '' ?><?= $dica !== '' ? ' title="' . $h($dica) . '"' : '' ?>><?= $h($texto) ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if ($admin): ?>
            <a class="report-archive-btn" href="<?= $h($url('arquivados')) ?>"<?= $view === 'arquivados' ? ' aria-current="page"' : '' ?> data-tooltip="Relatórios arquivados" aria-label="Relatórios arquivados">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>
                </svg>
            </a>
        <?php endif; ?>
    </div>

    <header class="report-heading">
        <div>
            <h1><?= $h($page_title) ?><?= $registro ? ' #' . (int) $registro['id_relatorio'] : '' ?></h1>
            <?php if ($view === 'gerar'): ?>
                <p><?= $h(RELATORIO_CAMPUS) ?></p>
            <?php elseif ($admin && $view === 'historico'): ?>
                <p>Consulta somente leitura dos relatórios gerenciais consolidados emitidos em versões anteriores.</p>
            <?php elseif ($admin && $view === 'arquivados'): ?>
                <p>Relatórios arquivados apenas na sua conta de administrador.</p>
            <?php endif; ?>
        </div>
        <a class="report-back" href="<?= $h($voltar) ?>" aria-label="Voltar" title="Voltar">
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
        </a>
    </header>

    <?php if ($erro !== ''): ?><p class="report-error" role="alert"><?= $h($erro) ?></p><?php endif; ?>

    <?php if ($view === 'gerar' && !$admin): ?>
        <form class="report-panel report-filters" method="post" action="<?= $h($url('gerar', ['tipo' => $tipo])) ?>">
            <input type="hidden" name="acao" value="gerar">
            <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
            <input type="hidden" name="chave" value="<?= $h($chave) ?>">
            <div class="report-filter-grid">
                <?php if ($tipo !== 'estoque'): ?>
                    <?php $select('periodo', 'Período da última atualização', ['7' => 'Últimos 7 dias', '30' => 'Últimos 30 dias'], $campo('periodo'), 'Definir datas'); ?>
                    <label class="report-field"><span>De</span><input type="date" name="de" value="<?= $h($campo('de')) ?>"></label>
                    <label class="report-field"><span>Até</span><input type="date" name="ate" value="<?= $h($campo('ate')) ?>"></label>
                <?php endif; ?>
                <?php $select('categoria', 'Categoria', $opcoes['categoria'] ?? [], $campo('categoria'), 'Todas as categorias'); ?>
                <?php if ($tipo === 'estoque'): ?>
                    <?php $select('disponibilidade', 'Disponibilidade', RELATORIO_DISPONIBILIDADE, $campo('disponibilidade'), 'Todas'); ?>
                    <?php $select('status', 'Status do item', RELATORIO_STATUS_ESTOQUE, $campo('status'), 'Todos os status'); ?>
                <?php else: ?>
                    <?php $select('usuario', 'Estudante', $opcoes['usuario'] ?? [], $campo('usuario'), 'Todos os estudantes'); ?>
                    <?php $select('item', 'Componente', $opcoes['item'] ?? [], $campo('item'), 'Todos os componentes'); ?>
                    <?php $select('status', 'Status do pedido', RELATORIO_STATUS_PEDIDO, $campo('status'), 'Todos os status'); ?>
                    <?php $select('status_item', 'Status atual do componente', RELATORIO_STATUS_ESTOQUE, $campo('status_item'), 'Todos os status'); ?>
                <?php endif; ?>
            </div>
            <div class="report-actions">
                <a class="report-btn" href="<?= $h($url('gerar', ['tipo' => $tipo])) ?>">Limpar filtros</a>
                <button class="report-btn report-primary" type="submit">Gerar relatório</button>
            </div>
        </form>
        <?php if ($tipo !== 'estoque'): ?>
            <?php $hojeFiltro = relatorioAgora(); ?>
            <script>
                const filtrosRelatorio = document.querySelector('.report-filters').elements;
                const periodosRelatorio = <?= json_encode([
                    '7' => $hojeFiltro->modify('-6 days')->format('Y-m-d'),
                    '30' => $hojeFiltro->modify('-29 days')->format('Y-m-d'),
                    'hoje' => $hojeFiltro->format('Y-m-d'),
                ], JSON_THROW_ON_ERROR) ?>;
                let datasPersonalizadas = [filtrosRelatorio.de.value, filtrosRelatorio.ate.value];
                const atualizarDatasRelatorio = () => {
                    const periodo = filtrosRelatorio.periodo.value;
                    if (!filtrosRelatorio.de.disabled) {
                        datasPersonalizadas = [filtrosRelatorio.de.value, filtrosRelatorio.ate.value];
                    }
                    filtrosRelatorio.de.value = periodo ? periodosRelatorio[periodo] : datasPersonalizadas[0];
                    filtrosRelatorio.ate.value = periodo ? periodosRelatorio.hoje : datasPersonalizadas[1];
                    filtrosRelatorio.de.disabled = periodo !== '';
                    filtrosRelatorio.ate.disabled = periodo !== '';
                };
                filtrosRelatorio.periodo.addEventListener('change', atualizarDatasRelatorio);
                atualizarDatasRelatorio();
            </script>
        <?php endif; ?>
    <?php elseif (in_array($view, ['recebidos', 'arquivados', 'historico'], true)): ?>
        <?php if (!($admin && $view === 'historico')): ?>
            <form class="report-list-filter" method="get">
                <input type="hidden" name="view" value="<?= $h($view) ?>">
                <?php $select('tipo', 'Tipo de relatório', $tipos, $tipo, 'Todos os tipos'); ?>
                <button class="report-btn" type="submit">Filtrar</button>
            </form>
        <?php endif; ?>
        <?php if (!$historico && $erro === ''): ?>
            <p class="report-panel report-empty"><?= match ($view) {
                'recebidos' => $tipo === '' ? 'Nenhum relatório recebido.' : 'Nenhum relatório encontrado.',
                'arquivados' => 'Nenhum relatório arquivado.',
                default => $admin ? 'Nenhum relatório gerencial no histórico.' : 'Nenhum relatório encontrado.',
            } ?></p>
        <?php endif; ?>
        <div class="report-list">
            <?php foreach (array_slice($historico, 0, RELATORIOS_POR_PAGINA) as $item):
                $itemId = (int) $item['id_relatorio'];
                $itemEnviado = $item['enviado_em'] !== null;
                $itemLido = (int) $item['lido'] !== 0;
                $itemEhGerencial = $item['tipo'] === 'gerencial';
                $tituloItem = (RELATORIO_TIPOS[$item['tipo']] ?? 'Relatório') . ' #' . $itemId;
            ?>
                <?php if ($view === 'recebidos'): ?>
                    <div class="report-list-row report-panel">
                        <a class="report-list-link" href="<?= $h($url('detalhe', ['id' => $itemId, 'origem' => 'recebidos'])) ?>">
                            <strong><?= $h($tituloItem) ?></strong>
                            <small><?= $h($item['nome_autor'] . ' · ' . $quantidade($item) . ' · ' . relatorioData($item['enviado_em'], true)) ?></small>
                        </a>
                        <div class="report-list-meta">
                            <span class="report-badge" data-status="<?= $itemLido ? 'finalizado' : 'em-andamento' ?>">
                                <?= $itemLido ? 'Visto' : 'Novo' ?>
                            </span>
                            <form method="post" action="<?= $h($url('recebidos', $tipo !== '' ? ['tipo' => $tipo] : [])) ?>">
                                <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                                <input type="hidden" name="acao" value="arquivar">
                                <input type="hidden" name="id" value="<?= $itemId ?>">
                                <button class="report-btn-action" type="submit" title="Arquivar relatório" aria-label="Arquivar relatório #<?= $itemId ?>">
                                    Arquivar
                                </button>
                            </form>
                        </div>
                    </div>
                <?php elseif ($view === 'arquivados'): ?>
                    <div class="report-list-row report-panel">
                        <a class="report-list-link" href="<?= $h($url('detalhe', ['id' => $itemId, 'origem' => 'arquivados'])) ?>">
                            <strong><?= $h($tituloItem) ?></strong>
                            <small><?= $h($item['nome_autor'] . ' · ' . $quantidade($item) . ' · Arquivado em ' . relatorioData($item['arquivado_em'] ?? $item['enviado_em'], true)) ?></small>
                        </a>
                        <div class="report-list-meta">
                            <a class="report-btn-action" href="<?= $h($url('exportar', ['id' => $itemId, 'formato' => 'pdf'])) ?>">PDF</a>
                            <a class="report-btn-action" href="<?= $h($url('exportar', ['id' => $itemId, 'formato' => 'csv'])) ?>">CSV</a>
                            <form method="post" action="<?= $h($url('arquivados', $tipo !== '' ? ['tipo' => $tipo] : [])) ?>">
                                <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                                <input type="hidden" name="acao" value="desarquivar">
                                <input type="hidden" name="id" value="<?= $itemId ?>">
                                <button class="report-btn-action" type="submit" title="Desarquivar relatório" aria-label="Desarquivar relatório #<?= $itemId ?>">
                                    Desarquivar
                                </button>
                            </form>
                        </div>
                    </div>
                <?php elseif ($admin): ?>
                    <div class="report-list-row report-panel">
                        <a class="report-list-link" href="<?= $h($url('detalhe', ['id' => $itemId, 'origem' => 'historico'])) ?>">
                            <strong><?= $h($tituloItem) ?></strong>
                            <small><?= $h($item['nome_autor'] . ' · ' . $quantidade($item) . ' · ' . relatorioData($item['criado_em'], true)) ?></small>
                        </a>
                        <div class="report-list-meta">
                            <a class="report-btn-action" href="<?= $h($url('exportar', ['id' => $itemId, 'formato' => 'pdf'])) ?>">PDF</a>
                            <a class="report-btn-action" href="<?= $h($url('exportar', ['id' => $itemId, 'formato' => 'csv'])) ?>">CSV</a>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="report-list-row report-panel">
                        <a class="report-list-link" href="<?= $h($url('detalhe', ['id' => $itemId, 'origem' => 'historico'])) ?>">
                            <strong><?= $h($tituloItem) ?></strong>
                            <small><?= $h($quantidade($item)) ?> · <?= $h(relatorioData($item['criado_em'], true)) ?></small>
                        </a>
                        <div class="report-list-meta">
                            <?php if ($itemEnviado): ?>
                                <span class="report-badge" data-status="<?= $itemLido ? 'finalizado' : 'enviado-verde' ?>">
                                    <?= $itemLido ? 'Visto' : 'Enviado' ?>
                                </span>
                            <?php else: ?>
                                <?php if (!$itemEhGerencial): ?>
                                    <span class="report-badge" data-status="nao-enviado">Não enviado</span>
                                <?php endif; ?>
                                <form method="post" action="<?= $h($url('historico', $tipo !== '' ? ['tipo' => $tipo] : [])) ?>" onsubmit="return confirm('Tem certeza que deseja excluir este relatório não enviado?');">
                                    <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                                    <input type="hidden" name="acao" value="excluir">
                                    <input type="hidden" name="id" value="<?= $itemId ?>">
                                    <button class="report-btn-delete" type="submit" title="Excluir relatório não enviado" aria-label="Excluir relatório #<?= $itemId ?>">
                                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <polyline points="3 6 5 6 21 6"/>
                                            <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>
                                            <path d="M10 11v6"/><path d="M14 11v6"/>
                                            <path d="M9 6V4h6v2"/>
                                        </svg>
                                        <span>Excluir</span>
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <?php $paginacao($view, $tipo !== '' ? ['tipo' => $tipo] : [], count($historico) > RELATORIOS_POR_PAGINA); ?>
    <?php elseif ($registro && $conteudo): ?>
        <?php
        $enviado = $registro['enviado_em'] !== null;
        $visto = (int) $registro['lido'] !== 0;
        $arquivadoPorMim = !empty($registro['arquivado_em']);
        $podeExcluirDetalhe = !$admin && !$enviado && (int) ($registro['id_autor'] ?? 0) === $autor;
        $filtrosSalvos = json_decode($registro['filtros_json'], true, 512, JSON_THROW_ON_ERROR);
        ?>
        <section class="report-panel report-toolbar" aria-label="Ações do relatório">
            <div>
                <p><strong><?= $h($registro['nome_autor']) ?></strong> · <?= $h(relatorioData($registro['criado_em'], true)) ?> · <?= $h($quantidade($registro)) ?></p>
                <?php if ($enviado): ?>
                    <p class="report-sent">Enviado em <?= $h(relatorioData($registro['enviado_em'], true)) ?>
                        <span class="report-badge" data-status="<?= $visto ? 'finalizado' : 'enviado-verde' ?>"><?= $visto ? 'Visto' : 'Enviado' ?></span>
                        <?php if ($admin && $arquivadoPorMim): ?>
                            <span class="report-badge" data-status="pendente">Arquivado</span>
                        <?php endif; ?>
                    </p>
                <?php elseif ($registro['tipo'] !== 'gerencial'): ?>
                    <p class="report-sent">
                        <span class="report-badge" data-status="nao-enviado">Não enviado</span>
                    </p>
                <?php endif; ?>
            </div>
            <div class="report-actions">
                <a class="report-btn" href="<?= $h($url('exportar', ['id' => $id, 'formato' => 'pdf'])) ?>">Baixar PDF</a>
                <a class="report-btn" href="<?= $h($url('exportar', ['id' => $id, 'formato' => 'csv'])) ?>">Baixar CSV</a>
                <?php if ($admin && $enviado): ?>
                    <form method="post" action="<?= $h($url('detalhe', ['id' => $id, 'origem' => $origem])) ?>">
                        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                        <input type="hidden" name="acao" value="<?= $arquivadoPorMim ? 'desarquivar' : 'arquivar' ?>">
                        <input type="hidden" name="id" value="<?= (int) $id ?>">
                        <button class="report-btn" type="submit"><?= $arquivadoPorMim ? 'Desarquivar' : 'Arquivar' ?></button>
                    </form>
                <?php endif; ?>
                <?php if ($podeExcluirDetalhe): ?>
                    <form method="post" action="<?= $h($url('detalhe', ['id' => $id, 'origem' => $origem])) ?>" onsubmit="return confirm('Tem certeza que deseja excluir este relatório não enviado?');">
                        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                        <input type="hidden" name="acao" value="excluir">
                        <input type="hidden" name="id" value="<?= (int) $id ?>">
                        <button class="report-btn report-danger" type="submit">Excluir</button>
                    </form>
                <?php endif; ?>
                <?php if ((!$admin && !$enviado && (int) $registro['total_registros'] > 0) || ($admin && $enviado && !$visto)): ?>
                    <form method="post" action="<?= $h($url('detalhe', ['id' => $id, 'origem' => $origem])) ?>">
                        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                        <input type="hidden" name="acao" value="<?= $admin ? 'marcar' : 'enviar' ?>">
                        <button class="report-btn report-primary" type="submit"><?= $admin ? 'Marcar como visto' : 'Enviar ao administrador' ?></button>
                    </form>
                <?php endif; ?>
            </div>
        </section>

        <div class="report-applied">
            <div>
                <?php foreach ($conteudo['filtros'] as $rotulo => $valor): ?>
                    <span><strong><?= $h($rotulo) ?></strong> <?= $h($valor) ?></span>
                <?php endforeach; ?>
                <?php if ($conteudo['anonimo']): ?><span>Dados anonimizados</span><?php endif; ?>
            </div>
            <?php if (!$admin): ?>
                <a href="<?= $h($url('gerar', ['tipo' => $tipo] + $filtrosSalvos)) ?>">Alterar filtros</a>
            <?php endif; ?>
        </div>

        <?php foreach ($conteudo['secoes'] as $indice => $secao): ?>
            <section class="report-section" aria-labelledby="relatorio-secao-<?= (int) $indice ?>">
                <h2 id="relatorio-secao-<?= (int) $indice ?>"><?= $h($secao['titulo']) ?></h2>
                <?php if (!$secao['linhas']): ?>
                    <p class="report-panel report-empty">Nenhum registro encontrado.</p>
                <?php elseif ($tipo === 'emprestimos'): ?>
                    <?php require __DIR__ . '/relatorios_emprestimos.php'; ?>
                <?php elseif ($tipo === 'gerencial' && $indice === 0): ?>
                    <dl class="report-metrics">
                        <?php foreach ($secao['colunas'] as $chaveDado => $rotulo): ?>
                            <div class="report-panel"><dt><?= $h($rotulo) ?></dt><dd><?= $h($secao['linhas'][0][$chaveDado]) ?></dd></div>
                        <?php endforeach; ?>
                    </dl>
                <?php else: ?>
                    <?php $linhas = $tipo === 'estoque'
                        ? array_slice($secao['linhas'], ($pagina - 1) * RELATORIOS_POR_PAGINA, RELATORIOS_POR_PAGINA) : $secao['linhas']; ?>
                    <?php if ($linhas): ?>
                        <?php $tabela($secao['colunas'], $linhas, $secao['titulo']); ?>
                    <?php else: ?><p class="report-panel report-empty">Nenhum registro nesta página.</p><?php endif; ?>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
        <?php if ($tipo !== 'gerencial'): ?>
            <?php $paginacao('detalhe', ['id' => $id, 'origem' => $origem], (int) $registro['total_registros'] > $pagina * RELATORIOS_POR_PAGINA); ?>
        <?php endif; ?>
    <?php endif; ?>
</main>
</body>
</html>
