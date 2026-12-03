<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/fpdf/fpdf.php';

/** Os indicadores usam o mesmo recorte salvo que alimenta as tabelas. */
function relatorioResumoPdf(string $tipo, array $secoes): array
{
    $linhas = $secoes[0]['linhas'] ?? [];
    return match ($tipo) {
        'estoque' => relatorioResumoEstoquePdf($linhas),
        'emprestimos' => relatorioResumoEmprestimosPdf($linhas),
        default => relatorioResumoGerencialPdf($secoes),
    };
}

function relatorioResumoEstoquePdf(array $linhas): array
{
    $saldos = array_fill_keys(['total', 'disponiveis', 'reservados', 'emprestados', 'manutencao', 'indisponiveis'], 0);
    $categorias = [];
    $semSaldo = [];
    foreach ($linhas as $item) {
        $categoria = $item['categoria'] ?? 'Sem categoria';
        $categorias[$categoria] ??= ['categoria' => $categoria, 'componentes' => 0] + $saldos;
        $categorias[$categoria]['componentes']++;
        foreach (array_keys($saldos) as $campo) {
            $categorias[$categoria][$campo] += (int) ($item[$campo] ?? 0);
        }
        if ((int) ($item['disponiveis'] ?? 0) === 0 || ($item['situacao'] ?? 'Disponível') !== 'Disponível') {
            $semSaldo[] = $item;
        }
    }
    foreach (array_keys($saldos) as $campo) {
        $saldos[$campo] = array_sum(array_column($categorias, $campo));
    }
    uasort($categorias, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);
    return [
        'cabecalho' => ['Acervo do laboratório', 'Posição do estoque no momento da emissão'],
        'indicadores' => [
            ['Componentes', count($linhas)], ['Unidades no inventário', $saldos['total']],
            ['Unidades aptas', $saldos['disponiveis'], 'verde'], ['Unidades reservadas', $saldos['reservados'], 'roxo'],
            ['Unidades emprestadas', $saldos['emprestados'], 'azul'],
            ['Unidades fora de uso', $saldos['manutencao'] + $saldos['indisponiveis'], 'vermelho'],
        ],
        'comparacao' => ['Estoque por categoria', 'Categorias com maior volume de unidades no inventário',
            [['Total de unidades', 'cinza'], ['Unidades aptas', 'verde']],
            array_map(static fn (array $c): array => [$c['categoria'], $c['total'], $c['disponiveis']], $categorias)],
        'distribuicao' => ['Composição do estoque', 'Distribuição das unidades por situação', [
            ['Aptas', $saldos['disponiveis'], 'verde'], ['Reservadas', $saldos['reservados'], 'roxo'],
            ['Emprestadas', $saldos['emprestados'], 'azul'], ['Em manutenção', $saldos['manutencao'], 'amarelo'],
            ['Indisponíveis', $saldos['indisponiveis'], 'vermelho'],
        ]],
        'nota' => relatorioNumeroPdf(count($semSaldo)) . ' de ' . relatorioNumeroPdf(count($linhas))
            . ' componentes estão sem unidades disponíveis para retirada.',
        'tabelas' => [
            ['titulo' => 'Totais por categoria', 'colunas' => [
                'categoria' => 'Categoria', 'componentes' => 'Itens', 'total' => 'Total', 'disponiveis' => 'Aptas',
                'reservados' => 'Reserv.', 'emprestados' => 'Emprést.', 'manutencao' => 'Manut.', 'indisponiveis' => 'Indisp.',
            ], 'linhas' => array_values($categorias)],
            ['titulo' => 'Componentes sem unidades disponíveis', 'colunas' => [
                'nome' => 'Componente', 'categoria' => 'Categoria', 'situacao' => 'Situação', 'total' => 'Unidades',
            ], 'linhas' => $semSaldo],
        ],
    ];
}

function relatorioResumoEmprestimosPdf(array $linhas): array
{
    $situacoes = [
        'retirada' => ['Antes da retirada', 0, 'amarelo'], 'devolucao' => ['Aguardando devolução', 0, 'azul'],
        'atraso' => ['Em atraso', 0, 'vermelho'], 'devolvido' => ['Devolvidos', 0, 'verde'],
        'encerrado' => ['Negados ou cancelados', 0, 'cinza'], 'outros' => ['Demais situações', 0, 'roxo'],
    ];
    $pedidos = $itens = $componentes = $devolucoesComPrazo = [];
    $pedidosRetirados = 0;
    foreach ($linhas as $linha) {
        $pedido = $linha['pedido'];
        $retirada = relatorioDiaPdf($linha['retirada'] ?? '');
        $devolucao = relatorioDiaPdf($linha['devolucao'] ?? '');
        if (!isset($pedidos[$pedido])) {
            $status = relatorioStatusPdf($linha);
            $grupo = match ($status) {
                'pendente', 'enviado', 'aprovado', 'em-separacao', 'pronto-para-retirada' => 'retirada',
                'em-andamento', 'renovacao-solicitada' => 'devolucao',
                'em-atendimento-lab' => $retirada ? 'devolucao' : 'retirada',
                'em-atraso' => 'atraso',
                'finalizado', 'devolvido' => 'devolvido',
                'negado', 'cancelado' => 'encerrado',
                default => 'outros',
            };
            $situacoes[$grupo][1]++;
            $pedidos[$pedido] = $linha;
            if ($grupo === 'devolvido') {
                $pedidos[$pedido]['situacao'] = 'Devolvido';
            }
            $pedidosRetirados += (int) ($retirada !== null);
            $prazo = relatorioDiaPdf($linha['prevista'] ?? '');
            if ($grupo === 'devolvido' && $prazo && $devolucao) {
                $devolucoesComPrazo[] = $devolucao <= $prazo;
            }
        }
        $itens[] = $linha;
        $nome = $linha['componente'] ?? '—';
        if ($nome === '' || $nome === '—') {
            continue;
        }
        $categoria = $linha['categoria'] ?? '—';
        $chave = $nome . "\x1F" . $categoria;
        $quantidade = (int) ($linha['quantidade'] ?? 0);
        $componentes[$chave] ??= ['componente' => $nome, 'categoria' => $categoria,
            'pedidos' => [], 'quantidade' => 0, 'retiradas' => 0, 'devolvidas' => 0];
        $componentes[$chave]['pedidos'][$pedido] = true;
        $componentes[$chave]['quantidade'] += $quantidade;
        $componentes[$chave]['retiradas'] += $retirada ? $quantidade : 0;
        $componentes[$chave]['devolvidas'] += $devolucao ? $quantidade : 0;
    }
    uasort($componentes, static fn (array $a, array $b): int => $b['quantidade'] <=> $a['quantidade']);
    foreach ($componentes as &$componente) {
        $componente['pedidos'] = count($componente['pedidos']);
    }
    unset($componente);
    $avaliados = count($devolucoesComPrazo);
    $pontuais = count(array_filter($devolucoesComPrazo));
    $pontualidade = $avaliados ? relatorioNumeroPdf($pontuais) . ' de ' . relatorioNumeroPdf($avaliados) : '—';
    return [
        'cabecalho' => ['Atividade dos empréstimos', 'Contagem por pedido e pelas unidades registradas nos itens'],
        'indicadores' => [
            ['Pedidos no recorte', count($pedidos)], ['Pedidos com retirada', $pedidosRetirados, 'azul'],
            ['Unidades retiradas', array_sum(array_column($componentes, 'retiradas')), 'azul'],
            ['Pedidos devolvidos', $situacoes['devolvido'][1], 'verde'], ['Pedidos em atraso', $situacoes['atraso'][1], 'vermelho'],
            ['Devoluções no prazo', $pontualidade, 'verde'],
        ],
        'comparacao' => ['Procura e retirada por componente', 'Itens com maior número de unidades registradas nos pedidos',
            [['Unidades nos pedidos', 'cinza'], ['Unidades retiradas', 'azul']],
            array_map(static fn (array $i): array => [$i['componente'], $i['quantidade'], $i['retiradas']], $componentes)],
        'distribuicao' => ['Pedidos por situação', 'Cada pedido é contado uma vez', $situacoes],
        'nota' => $avaliados
            ? 'Devoluções no prazo: ' . relatorioPercentualPdf($pontuais, $avaliados) . ' dos pedidos devolvidos com prazo e data de devolução registrados.'
            : 'A pontualidade pode ser calculada quando há pedidos devolvidos com prazo e data de devolução registrados.',
        'tabelas' => [
            ['titulo' => 'Movimentação por componente',
                'subtitulo' => 'Unidades registradas nos pedidos, nas retiradas e nas devoluções',
                'colunas' => ['componente' => 'Componente', 'categoria' => 'Categoria', 'pedidos' => 'Pedidos',
                    'quantidade' => 'Nos pedidos', 'retiradas' => 'Retiradas', 'devolvidas' => 'Devolvidas'],
                'linhas' => array_values($componentes)],
            ['titulo' => 'Pedidos do período', 'subtitulo' => 'Datas registradas e prazo de devolução de cada pedido',
                'colunas' => ['pedido' => 'ID', 'usuario' => 'Estudante', 'situacao' => 'Situação', 'atualizacao' => 'Atualizado',
                    'retirada' => 'Retirada', 'prevista' => 'Prazo', 'devolucao' => 'Devolução'],
                'linhas' => array_values($pedidos)],
            ['titulo' => 'Itens dos pedidos', 'subtitulo' => 'Componentes, quantidades e estado registrado na devolução',
                'colunas' => ['pedido' => 'ID', 'componente' => 'Componente', 'categoria' => 'Categoria',
                    'quantidade' => 'Qtd.', 'estado' => 'Estado na devolução'],
                'linhas' => $itens],
        ],
    ];
}

function relatorioResumoGerencialPdf(array $secoes): array
{
    $resumo = $secoes[0]['linhas'][0] ?? [];
    $grupos = $secoes[1]['linhas'] ?? [];
    usort($grupos, static fn (array $a, array $b): int => max($b['unidades_retiradas'], $b['unidades_devolvidas'])
        <=> max($a['unidades_retiradas'], $a['unidades_devolvidas']));
    $movimentos = $secoes[2]['linhas'] ?? null;
    return [
        'cabecalho' => ['Pedidos e movimentações', 'Totais registrados no período selecionado'],
        'indicadores' => [
            ['Pedidos no recorte', (int) ($resumo['reservas'] ?? 0)], ['Devoluções', (int) ($resumo['devolucoes'] ?? 0), 'verde'],
            ['Pendências', (int) ($resumo['pendencias'] ?? 0), 'amarelo'], ['Usuários ativos', (int) ($resumo['ativos'] ?? 0)],
            ['Unidades retiradas', (int) ($resumo['unidades_retiradas'] ?? 0), 'azul'],
            ['Unidades devolvidas', (int) ($resumo['unidades_devolvidas'] ?? 0), 'verde'],
        ],
        'comparacao' => ['Retiradas e devoluções por grupo', 'Grupos com maior volume de movimentação',
            [['Unidades retiradas', 'azul'], ['Unidades devolvidas', 'verde']],
            array_map(static fn (array $g): array => [$g['grupo'], (int) $g['unidades_retiradas'], (int) $g['unidades_devolvidas']], $grupos)],
        'nota' => $movimentos === null ? '' : relatorioNumeroPdf(array_sum(array_column($movimentos, 'movimentos')))
            . ' movimentações de estoque no recorte, em ' . relatorioNumeroPdf(count(array_unique(array_column($movimentos, 'categoria'))))
            . ' categorias.',
        'tabelas' => array_slice($secoes, 1),
    ];
}

function relatorioNumeroPdf(int $numero): string
{
    return number_format($numero, 0, ',', '.');
}

function relatorioPercentualPdf(int $parcela, int $total): string
{
    return $total === 0 ? '0%' : str_replace(',0%', '%', number_format(100 * $parcela / $total, 1, ',', '.') . '%');
}

function relatorioStatusPdf(array $linha): string
{
    return $linha['status'] ?? match ($linha['situacao'] ?? '') {
        'Aguardando devolução', 'Devolução pendente' => 'em-andamento',
        default => array_search($linha['situacao'] ?? '', RELATORIO_STATUS_PEDIDO, true) ?: '',
    };
}

function relatorioDiaPdf(string $valor): ?DateTimeImmutable
{
    $dia = substr($valor, 0, 10);
    $data = DateTimeImmutable::createFromFormat('!d/m/Y', $dia);
    return $data && $data->format('d/m/Y') === $dia ? $data : null;
}

final class RelatorioPdf extends FPDF
{
    // Neutros do tema claro e cores semânticas de public/assets/css/tema.css.
    private const TEXTO = [20, 20, 20];
    private const MUTED = [89, 89, 89];
    private const BORDA = [217, 217, 217];
    private const FUNDO = [245, 245, 245];
    private const BRANCO = [255, 255, 255];
    private const CORES = [
        'verde' => [22, 101, 52], 'azul' => [30, 64, 175], 'amarelo' => [146, 64, 14],
        'vermelho' => [153, 27, 27], 'roxo' => [107, 33, 168], 'cinza' => [89, 89, 89],
    ];
    private const MARGEM = 14;
    private const LARGURA = 182;
    private const FIM = 280;

    public function __construct(
        private string $titulo,
        private string $referencia,
        private string $emissao,
        private string $periodo
    ) {
        parent::__construct('P', 'mm', 'A4');
        $this->SetMargins(self::MARGEM, 11);
        $this->SetAutoPageBreak(false);
        $this->AliasNbPages();
        $this->SetTitle($titulo . ' ' . $referencia, true);
        $this->SetAuthor('C.I.R.C.U.I.T.O.', true);
    }

    public function Header(): void
    {
        $this->retangulo(0, 0, $this->GetPageWidth(), $this->PageNo() === 1 ? 2.2 : 1.1, self::TEXTO);
        if ($this->PageNo() > 1) {
            $this->fonte('B', 9);
            $this->texto(self::MARGEM, 7.5, 103, 5, 'C.I.R.C.U.I.T.O.  /  ' . $this->titulo);
            $this->fonte('', 8, self::MUTED);
            $recorte = $this->referencia . ($this->periodo ? '  ·  ' . $this->periodo : '');
            $this->texto(119, 7.5, 77, 5, $recorte, 'R');
            $this->linhaHorizontal(15);
            $this->SetY(21);
            return;
        }

        $marca = __DIR__ . '/../../public/assets/img/sempre/email-simbolo.png';
        if (is_file($marca)) {
            $this->Image($marca, self::MARGEM + 7.8, 10.8, 13.8);
        }
        $this->fonte('B', 8.3);
        $this->texto(self::MARGEM, 25.5, 29, 5, 'C.I.R.C.U.I.T.O.', 'C');
        $this->fonte('B', 20);
        $this->texto(40, 10, 130, 11, $this->titulo, 'C');
        $this->fonte('', 8.7, self::MUTED);
        $this->texto(40, 23, 130, 5, RELATORIO_CAMPUS, 'C');
        $this->painel(174, 11, 22, 17);
        $this->fonte('B', 7, self::MUTED);
        $this->texto(174, 12.2, 22, 5, 'RELATÓRIO', 'C');
        $this->fonte('B', 10);
        $this->texto(174, 17, 22, 8, $this->referencia, 'C');
        $this->linhaHorizontal(35);
        $this->SetY(39);
    }

    public function Footer(): void
    {
        $this->linhaHorizontal(284);
        $this->fonte('', 7.8, self::MUTED);
        $this->texto(self::MARGEM, 286, 133, 5, 'C.I.R.C.U.I.T.O.  ·  Emitido em ' . $this->emissao);
        $this->fonte('B', 7.8);
        $this->texto(150, 286, 46, 5, 'Página ' . $this->PageNo() . ' de {nb}', 'R');
    }

    public function abrirResumo(array $registro, array $conteudo, array $resumo): void
    {
        $this->metadados($registro, $conteudo);
        $this->reservarEspaco(58);
        $this->secao(...$resumo['cabecalho']);
        $this->indicadores($resumo['indicadores']);
        $this->comparacao($resumo['comparacao']);
        if (isset($resumo['distribuicao'])) {
            $this->distribuicao($resumo['distribuicao']);
        }
        if ($resumo['nota'] !== '') {
            $this->nota($resumo['nota']);
        }
    }

    private function metadados(array $registro, array $conteudo): void
    {
        $filtros = $conteudo['filtros'] ?? [];
        unset($filtros['De'], $filtros['Até']);
        $recorte = relatorioLegenda(['filtros' => $filtros, 'anonimo' => $conteudo['anonimo'] ?? false]);
        $autor = trim((string) ($registro['nome_autor'] ?? ''));
        $direita = [$this->emissao];
        if ($autor !== '' && empty($conteudo['anonimo'])) {
            $direita[] = 'Emitido por ' . $autor;
        }
        if (!empty($registro['enviado_em'])) {
            $direita[] = 'Enviado em ' . relatorioData($registro['enviado_em'], true);
        }

        $y = $this->GetY();
        $metade = self::LARGURA / 2;
        $this->fonte('', 8.3, self::MUTED);
        $linhasEsq = $this->quebrar($recorte ?: 'Sem filtros adicionais', $metade - 11);
        $linhasDir = array_merge(...array_map(fn (string $linha): array => $this->quebrar($linha, $metade - 11), $direita));
        $altura = 12 + 4 * max(count($linhasEsq), count($linhasDir));
        $this->painel(self::MARGEM, $y, self::LARGURA, $altura);
        $this->fonte('B', 9);
        $this->texto(self::MARGEM + 4, $y + 2.8, $metade - 8, 5, $this->periodo ? 'Período  ·  ' . $this->periodo : 'Recorte do relatório');
        $this->texto(self::MARGEM + $metade + 4, $y + 2.8, $metade - 8, 5, 'Emissão');
        $this->fonte('', 8.3, self::MUTED);
        $this->linhasTexto(self::MARGEM + 4, $y + 9, $metade - 8, $linhasEsq);
        $this->linhasTexto(self::MARGEM + $metade + 4, $y + 9, $metade - 8, $linhasDir);
        $this->SetY($y + $altura + 8);
    }

    private function indicadores(array $indicadores): void
    {
        $largura = (self::LARGURA - 8) / 3;
        $y = $this->GetY();
        foreach ($indicadores as $i => $indicador) {
            [$rotulo, $valor] = $indicador;
            $x = self::MARGEM + ($i % 3) * ($largura + 4);
            $topo = $y + intdiv($i, 3) * 21;
            $this->painel($x, $topo, $largura, 17.5);
            $this->fonte('', 8.2, self::MUTED);
            $this->texto($x + 3.5, $topo + 2.4, $largura - 7, 4.5, $rotulo);
            $this->fonte('B', 16.5, self::CORES[$indicador[2] ?? ''] ?? self::TEXTO);
            $this->texto($x + 3.5, $topo + 7.3, $largura - 7, 8, is_int($valor) ? relatorioNumeroPdf($valor) : $valor);
        }
        $this->SetY($y + ceil(count($indicadores) / 3) * 21 + 4);
    }

    private function comparacao(array $painel): void
    {
        [$titulo, $subtitulo, $series, $valores] = $painel;
        $valores = array_filter($valores, static fn (array $linha): bool => $linha[1] > 0 || $linha[2] > 0);
        $amostra = array_slice($valores, 0, 8);
        if (count($valores) > count($amostra)) {
            $subtitulo .= ' · 8 maiores';
        }
        $this->reservarEspaco(27 + 8 * count($amostra));
        $this->secao($titulo, $subtitulo);
        $y = $this->GetY();
        if (!$amostra) {
            $this->fonte('', 8.5, self::MUTED);
            $this->texto(self::MARGEM, $y, self::LARGURA, 6, 'Sem unidades registradas para comparar.');
            $this->SetY($y + 12);
            return;
        }

        $maximo = max(max(array_column($amostra, 1)), max(array_column($amostra, 2)));
        $x = self::MARGEM;
        $larguraRotulo = 69;
        $larguraSerie = (self::LARGURA - $larguraRotulo) / 2;
        $cores = [];
        foreach ($series as $i => [$rotulo, $cor]) {
            $cores[$i] = self::CORES[$cor];
            $this->fonte('B', 8.2, $cores[$i]);
            $this->texto($x + $larguraRotulo + $i * $larguraSerie + 1, $y, $larguraSerie - 2, 5.5, $rotulo);
        }
        $y += 7;
        foreach ($amostra as [$nome, $a, $b]) {
            $this->linhaHorizontal($y);
            $this->fonte('', 8.5);
            $this->texto($x, $y, $larguraRotulo - 3, 8, $this->encurtar((string) $nome, $larguraRotulo - 5));
            foreach ([$a, $b] as $i => $valor) {
                $inicio = $x + $larguraRotulo + $i * $larguraSerie;
                $larguraBarra = $larguraSerie - 17;
                $this->retangulo($inicio + 2, $y + 2.6, $larguraBarra, 2.8, self::FUNDO);
                if ($valor > 0) {
                    $this->retangulo($inicio + 2, $y + 2.6, $larguraBarra * $valor / $maximo, 2.8, $cores[$i]);
                }
                $this->fonte('B', 8.3);
                $this->texto($inicio + $larguraBarra + 3, $y, 12, 8, relatorioNumeroPdf($valor), 'R');
            }
            $y += 8;
        }
        $this->linhaHorizontal($y);
        $this->SetY($y + 8);
    }

    private function distribuicao(array $painel): void
    {
        [$titulo, $subtitulo, $valores] = $painel;
        $total = array_sum(array_column($valores, 1));
        $valores = array_values(array_filter($valores, static fn (array $v): bool => $v[1] > 0));
        $this->reservarEspaco(30 + 5.8 * ceil(count($valores) / 2));
        $this->secao($titulo, $subtitulo);
        $x = self::MARGEM;
        $y = $this->GetY();
        if (!$total) {
            $this->fonte('', 8.5, self::MUTED);
            $this->texto($x, $y, self::LARGURA, 6, 'Nenhum registro neste recorte.');
            $this->SetY($y + 12);
            return;
        }

        $posicao = $x;
        foreach ($valores as [, $valor, $cor]) {
            $segmento = self::LARGURA * $valor / $total;
            $this->retangulo($posicao, $y, $segmento, 5.5, self::CORES[$cor]);
            if ($segmento >= 13) {
                $this->fonte('B', 7.5, self::BRANCO);
                $this->texto($posicao, $y, $segmento, 5.5, relatorioPercentualPdf($valor, $total), 'C');
            }
            $posicao += $segmento;
        }
        $y += 9;
        foreach ($valores as $i => [$rotulo, $valor, $cor]) {
            $inicio = $x + ($i % 2) * self::LARGURA / 2;
            $linhaY = $y + intdiv($i, 2) * 5.8;
            $this->retangulo($inicio, $linhaY + 1.2, 2.4, 2.4, self::CORES[$cor]);
            $this->fonte('', 8.4);
            $this->texto($inicio + 3.8, $linhaY, self::LARGURA / 2 - 5, 5,
                $rotulo . '  ·  ' . relatorioNumeroPdf($valor) . ' (' . relatorioPercentualPdf($valor, $total) . ')');
        }
        $this->SetY($y + 5.8 * ceil(count($valores) / 2) + 4);
    }

    private function nota(string $texto): void
    {
        $this->fonte('', 8.5, self::MUTED);
        $linhas = $this->quebrar($texto, self::LARGURA - 11);
        $altura = 6 + 4 * count($linhas);
        $this->reservarEspaco($altura);
        $y = $this->GetY();
        $this->painel(self::MARGEM, $y, self::LARGURA, $altura);
        $this->linhasTexto(self::MARGEM + 4, $y + 3, self::LARGURA - 8, $linhas);
        $this->SetY($y + $altura + 4);
    }

    private function linhasTexto(float $x, float $y, float $largura, array $linhas): void
    {
        foreach ($linhas as $i => $linha) {
            $this->SetXY($x, $y + 4 * $i);
            $this->Cell($largura, 4, $linha);
        }
    }

    private function reservarEspaco(float $altura): void
    {
        if ($this->GetY() + $altura > self::FIM) {
            $this->AddPage();
        }
    }

    public function tabela(array $secao): void
    {
        $chaves = array_keys($secao['colunas']);
        $pesos = ['id_comp' => .72, 'pedido' => .9, 'usuario' => 3, 'nome' => 2.9, 'componente' => 2.7,
            'categoria' => 2.23, 'grupo' => 2.6, 'situacao' => 1.7, 'quantidade' => .95, 'estado' => 2,
            'atualizacao' => 1.3, 'retirada' => 1.4, 'prevista' => 1.3, 'devolucao' => 1.4];
        $proporcoes = array_map(static fn ($chave) => $pesos[$chave] ?? 1, $chaves);
        $soma = array_sum($proporcoes);
        $larguras = array_map(static fn ($peso) => self::LARGURA * $peso / $soma, $proporcoes);
        $inventario = isset($secao['colunas']['id_comp']);
        $rotulos = $inventario ? ['id_comp' => 'ID', 'total' => 'Total', 'disponiveis' => 'Aptas', 'reservados' => 'Res.',
            'emprestados' => 'Emp.', 'manutencao' => 'Manut.', 'indisponiveis' => 'Indisp.'] : [];
        if ($inventario) {
            $secao['subtitulo'] = 'Res. Reservadas  ·  Emp. Emprestadas  ·  Manut. Em manutenção  ·  Indisp. Indisponíveis';
        }
        $titulos = array_map(static fn (string $chave) => $rotulos[$chave] ?? $secao['colunas'][$chave], $chaves);
        $cabecalho = $this->celulas($titulos, $larguras, true);
        $linhas = $secao['linhas'];
        $camposNumericos = ['quantidade', 'total', 'disponiveis', 'reservados', 'emprestados', 'manutencao', 'indisponiveis',
            'reservas', 'devolucoes', 'pendencias', 'ativos', 'unidades_retiradas', 'unidades_devolvidas', 'movimentos',
            'componentes', 'pedidos', 'retiradas', 'devolvidas'];
        $numericos = array_map(static fn (string $chave): bool => in_array($chave, $camposNumericos, true), $chaves);
        $inicio = function (bool $continuacao = false) use ($secao, $larguras, $cabecalho, $linhas, $numericos): void {
            $n = count($linhas);
            $total = relatorioNumeroPdf($n) . ($n === 1 ? ' registro' : ' registros');
            $this->secao($secao['titulo'], $secao['subtitulo'] ?? '', $continuacao ? $total . '  ·  Continuação' : $total);
            $this->linhaTabela($larguras, $cabecalho, $numericos, true);
        };
        $valoresTabela = static function (array $linha) use ($chaves): array {
            if (isset($linha['pedido']) && relatorioStatusPdf($linha) === 'finalizado') {
                $linha['situacao'] = 'Devolvido';
            }
            if (isset($linha['id_comp'])) {
                $linha['id_comp'] = (string) $linha['id_comp'];
            }
            return array_map(static fn ($chave) => $linha[$chave] ?? '', $chaves);
        };
        $primeira = $this->celulas($valoresTabela($linhas[0]), $larguras, false);
        $this->reservarEspaco(14 + $this->alturaTabela($cabecalho) + min(22, $this->alturaTabela($primeira)) + (count($linhas) > 1 ? 7 : 0));
        $inicio();
        foreach ($linhas as $indice => $linha) {
            $valores = $valoresTabela($linha);
            $celulas = $this->celulas($valores, $larguras, false);
            $corStatus = match ($linha['situacao'] ?? '') {
                'Disponível', 'Devolvido', 'Finalizado' => 'verde',
                'Indisponível', 'Em atraso', 'Negado', 'Cancelado' => 'vermelho',
                'Em manutenção', 'Pendente', 'Pronto para retirada' => 'amarelo',
                'Em separação', 'Renovação solicitada' => 'roxo',
                'Em andamento', 'Aguardando devolução', 'Devolução pendente', 'Aprovado' => 'azul',
                default => null,
            };
            $cores = $corStatus === null ? [] : ['situacao' => self::CORES[$corStatus]];
            $cores = array_map(static fn (string $chave) => $cores[$chave] ?? self::TEXTO, $chaves);
            if ($indice > 0 && $this->GetY() + $this->alturaTabela($celulas) > self::FIM) {
                $this->AddPage();
                $inicio(true);
            }
            while ($this->GetY() + $this->alturaTabela($celulas) > self::FIM) {
                $limite = (int) floor((self::FIM - $this->GetY() - 2.7) / 4);
                $parte = array_map(static fn (array $celula): array => array_slice($celula, 0, $limite), $celulas);
                $this->linhaTabela($larguras, $parte, $numericos, false, $indice % 2 !== 0, $cores);
                $celulas = array_map(static fn (array $celula): array => array_slice($celula, $limite), $celulas);
                $this->AddPage();
                $inicio(true);
            }
            $this->linhaTabela($larguras, $celulas, $numericos, false, $indice % 2 !== 0, $cores);
        }
        $this->Ln(8);
    }

    private function celulas(array $textos, array $larguras, bool $cabecalho): array
    {
        $this->fonte($cabecalho ? 'B' : '', 8);
        return array_map(fn ($valor, $largura) => $this->quebrar(is_int($valor) ? relatorioNumeroPdf($valor) : (string) $valor, $largura - 3.6), $textos, $larguras);
    }

    private function alturaTabela(array $textos): float
    {
        return 4 * max(array_map('count', $textos)) + 2.7;
    }

    private function linhaTabela(array $larguras, array $textos, array $numericos, bool $cabecalho, bool $alternada = false, array $cores = []): void
    {
        $altura = $this->alturaTabela($textos);
        $x = self::MARGEM;
        $y = $this->GetY();
        $fundo = $cabecalho ? self::TEXTO : ($alternada ? self::FUNDO : self::BRANCO);
        $this->retangulo($x, $y, self::LARGURA, $altura, $fundo);
        $this->fonte($cabecalho ? 'B' : '', 8);
        foreach ($larguras as $i => $largura) {
            $this->SetTextColor(...($cabecalho ? self::BRANCO : ($cores[$i] ?? self::TEXTO)));
            foreach ($textos[$i] as $j => $linha) {
                $deslocamento = ($altura - count($textos[$i]) * 4) / 2;
                $this->SetXY($x + .9, $y + $deslocamento + $j * 4);
                $this->Cell($largura - 1.8, 4, $linha, 0, 0, empty($numericos[$i]) ? 'L' : 'R');
            }
            $x += $largura;
        }
        $this->linhaHorizontal($y + $altura);
        $this->SetY($y + $altura);
    }

    private function secao(string $titulo, string $subtitulo = '', string $nota = ''): void
    {
        $y = $this->GetY();
        $this->retangulo(self::MARGEM, $y + .5, 1.2, $subtitulo ? 9.8 : 5.6, self::TEXTO);
        $this->fonte('B', 13);
        $this->texto(self::MARGEM + 3.3, $y, 135, 6.5, $titulo);
        $this->fonte('', 8.2, self::MUTED);
        $this->texto(144, $y + .8, 52, 5, $nota, 'R');
        if ($subtitulo !== '') {
            $this->texto(self::MARGEM + 3.3, $y + 6.5, self::LARGURA - 4, 4, $subtitulo);
        }
        $this->SetY($y + ($subtitulo ? 13 : 9));
    }

    private function painel(float $x, float $y, float $largura, float $altura): void
    {
        $this->SetFillColor(...self::FUNDO);
        $this->SetDrawColor(...self::BORDA);
        $this->SetLineWidth(.18);
        $this->Rect($x, $y, $largura, $altura, 'DF');
    }

    private function retangulo(float $x, float $y, float $largura, float $altura, array $cor): void
    {
        $this->SetFillColor(...$cor);
        $this->Rect($x, $y, $largura, $altura, 'F');
    }

    private function linhaHorizontal(float $y, float $x = self::MARGEM, float $largura = self::LARGURA): void
    {
        $this->SetDrawColor(...self::BORDA);
        $this->SetLineWidth(.18);
        $this->Line($x, $y, $x + $largura, $y);
    }

    private function fonte(string $estilo, float $tamanho, array $cor = self::TEXTO): void
    {
        $this->SetFont('Helvetica', $estilo, $tamanho);
        $this->SetTextColor(...$cor);
    }

    private function texto(float $x, float $y, float $w, float $h, string $texto, string $alinhar = 'L'): void
    {
        $this->SetXY($x, $y);
        $this->Cell($w, $h, self::codificar($texto), 0, 0, $alinhar);
    }

    private function quebrar(string $texto, float $largura): array
    {
        $restante = self::codificar($texto);
        $linhas = [];
        while ($this->GetStringWidth($restante) > $largura) {
            $limite = 1;
            while ($limite < strlen($restante) && $this->GetStringWidth(substr($restante, 0, $limite + 1)) <= $largura) {
                $limite++;
            }
            $espaco = strrpos(substr($restante, 0, $limite + 1), ' ');
            $corte = $espaco ?: $limite;
            $linhas[] = substr($restante, 0, $corte);
            $restante = ltrim(substr($restante, $corte));
        }
        $linhas[] = $restante;
        return $linhas;
    }

    private function encurtar(string $texto, float $largura): string
    {
        if ($this->GetStringWidth(self::codificar($texto)) <= $largura) {
            return $texto;
        }
        $linha = $this->quebrar($texto, $largura - $this->GetStringWidth(self::codificar('…')))[0];
        return mb_convert_encoding($linha, 'UTF-8', 'Windows-1252') . '…';
    }

    private static function codificar(string $texto): string
    {
        return mb_convert_encoding(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $texto) ?? ''), 'Windows-1252', 'UTF-8');
    }
}

function relatorioPdf(array $registro, array $conteudo): string
{
    $tipo = $registro['tipo'];
    $filtros = $conteudo['filtros'] ?? [];
    $de = $filtros['De'] ?? '';
    $ate = $filtros['Até'] ?? '';
    $periodo = match (true) {
        $de !== '' && $ate !== '' => $de . ' a ' . $ate,
        $de !== '' => 'Desde ' . $de,
        $ate !== '' => 'Até ' . $ate,
        default => '',
    };
    $resumo = relatorioResumoPdf($tipo, $conteudo['secoes']);
    $pdf = new RelatorioPdf(RELATORIO_TIPOS[$tipo], '#' . (int) $registro['id_relatorio'],
        relatorioData($registro['criado_em'], true), $periodo);
    $pdf->AddPage();
    $pdf->abrirResumo($registro, $conteudo, $resumo);
    $tabelas = array_merge($resumo['tabelas'], match ($tipo) {
        'estoque' => $conteudo['secoes'],
        'emprestimos' => array_slice($conteudo['secoes'], 1),
        default => [],
    });
    foreach ($tabelas as $secao) {
        if ($secao['linhas']) {
            $pdf->tabela($secao);
        }
    }
    return $pdf->Output('S');
}
