<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/fpdf/fpdf.php';

function relatorioLegenda(array $conteudo): string
{
    $filtros = [];
    foreach ($conteudo['filtros'] as $nome => $valor) {
        $filtros[] = $nome . ': ' . $valor;
    }
    if ($conteudo['anonimo']) {
        $filtros[] = 'Dados anonimizados';
    }
    return implode(' · ', $filtros);
}

function relatorioCsvCampo(string|int $valor): string|int
{
    if (is_string($valor) && preg_match('/^(?:[\t\r\n]|[\x00-\x20\p{Z}\x{FEFF}]*[=+@−－＋＠-])/u', $valor)) {
        return "'" . $valor;
    }
    return $valor;
}

function relatorioCsv(array $registro, array $conteudo): string
{
    $arquivo = fopen('php://temp', 'w+b');
    if ($arquivo === false) {
        throw new RuntimeException('Não foi possível criar o CSV.');
    }
    try {
        fwrite($arquivo, "\xEF\xBB\xBF");
        $escrever = static function (array $linha) use ($arquivo): void {
            fputcsv($arquivo, array_map('relatorioCsvCampo', $linha), ';', '"', '', "\r\n");
        };
        $escrever([RELATORIO_TIPOS[$registro['tipo']], '#' . $registro['id_relatorio']]);
        $escrever([RELATORIO_CAMPUS, 'Gerado em', relatorioData($registro['criado_em'], true)]);
        foreach ($conteudo['filtros'] as $nome => $valor) {
            $escrever([$nome, $valor]);
        }
        if ($conteudo['anonimo']) {
            $escrever(['Dados anonimizados']);
        }
        foreach ($conteudo['secoes'] as $secao) {
            $escrever([]);
            $escrever([$secao['titulo']]);
            $escrever(array_values($secao['colunas']));
            foreach ($secao['linhas'] as $linha) {
                $escrever(array_map(static fn (string $campo) => $linha[$campo], array_keys($secao['colunas'])));
            }
        }
        rewind($arquivo);
        $csv = stream_get_contents($arquivo);
        if ($csv === false) {
            throw new RuntimeException('Não foi possível ler o CSV.');
        }
        return $csv;
    } finally {
        fclose($arquivo);
    }
}

final class RelatorioPdf extends FPDF
{
    public function Footer(): void
    {
        $this->SetY(-12);
        $this->SetFont('Helvetica', '', 8);
        $this->SetTextColor(85, 85, 85);
        $this->Cell(0, 5, relatorioPdfTexto('C.I.R.C.U.I.T.O. · Página ' . $this->PageNo() . '/{nb}'), 0, 0, 'R');
    }

    /** Divide pelo espaço anterior quando possível e preserva termos maiores que uma coluna. */
    public function quebrar(string $texto, float $largura): array
    {
        $restante = relatorioPdfTexto($texto);
        $linhas = [];
        while ($this->GetStringWidth($restante) > $largura) {
            $limite = 1;
            while ($this->GetStringWidth(substr($restante, 0, $limite + 1)) <= $largura) {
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

    public function linha(array $larguras, array $textos, bool $cabecalho): void
    {
        $altura = 4.3 * max(array_map('count', $textos)) + 3;
        $x = $this->GetX();
        $y = $this->GetY();
        $this->SetFillColor(235, 237, 240);
        $this->SetDrawColor(212, 216, 221);
        $this->SetTextColor(24, 24, 27);
        foreach ($larguras as $i => $largura) {
            $this->Rect($x, $y, $largura, $altura, $cabecalho ? 'DF' : 'D');
            foreach ($textos[$i] as $j => $linha) {
                $this->SetXY($x + 1, $y + 1.5 + $j * 4.3);
                $this->Cell($largura - 2, 4.3, $linha);
            }
            $x += $largura;
        }
        $this->SetY($y + $altura);
    }
}

function relatorioPdfTexto(string $valor): string
{
    $texto = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $valor) ?? '';
    return mb_convert_encoding(trim($texto), 'Windows-1252', 'UTF-8');
}

function relatorioPdf(array $registro, array $conteudo): string
{
    $pdf = new RelatorioPdf('L', 'mm', 'A4');
    $pdf->SetMargins(13, 12);
    $pdf->SetAutoPageBreak(false);
    $pdf->AliasNbPages();
    $titulo = RELATORIO_TIPOS[$registro['tipo']];
    $pdf->SetTitle($titulo, true);
    $pdf->AddPage();
    $pdf->SetFont('Helvetica', 'B', 18);
    $pdf->Cell(0, 9, relatorioPdfTexto($titulo . ' #' . $registro['id_relatorio']), 0, 1);
    $pdf->SetFont('Helvetica', '', 10);
    $pdf->Cell(0, 6, relatorioPdfTexto(RELATORIO_CAMPUS . ' · Gerado em ' . relatorioData($registro['criado_em'], true)), 0, 1);
    $legenda = relatorioLegenda($conteudo);
    if ($legenda !== '') {
        $pdf->MultiCell(0, 5, relatorioPdfTexto($legenda));
    }

    $pesos = ['id_comp' => .65, 'pedido' => .7, 'quantidade' => .7, 'nome' => 2.1, 'usuario' => 1.65,
        'componente' => 1.85, 'categoria' => 1.25, 'situacao' => 1.15, 'retirada' => 1.1, 'devolucao' => 1.1, 'estado' => 1.15];
    $espacoUtil = $pdf->GetPageWidth() - 26;
    $fimPagina = $pdf->GetPageHeight() - 17;
    foreach ($conteudo['secoes'] as $secao) {
        $chaves = array_keys($secao['colunas']);
        $proporcoes = array_map(static fn (string $chave): float => $pesos[$chave] ?? 1.0, $chaves);
        $soma = array_sum($proporcoes);
        $larguras = array_map(static fn (float $peso): float => $peso / $soma * $espacoUtil, $proporcoes);
        $cabecalho = static function () use ($pdf, $secao, $larguras): void {
            $pdf->SetFont('Helvetica', 'B', 11);
            $pdf->Cell(0, 8, relatorioPdfTexto($secao['titulo']), 0, 1);
            $pdf->SetFont('Helvetica', 'B', 8.5);
            $rotulos = [];
            foreach (array_values($secao['colunas']) as $i => $rotulo) {
                $rotulos[] = $pdf->quebrar($rotulo, $larguras[$i] - 4);
            }
            $pdf->linha($larguras, $rotulos, true);
            $pdf->SetFont('Helvetica', '', 8.5);
        };
        $pdf->Ln(4);
        if ($pdf->GetY() + 36 > $fimPagina) {
            $pdf->AddPage();
        }
        $cabecalho();
        if (!$secao['linhas']) {
            $pdf->Cell(0, 8, relatorioPdfTexto('Nenhum registro encontrado.'), 0, 1);
        }
        foreach ($secao['linhas'] as $linha) {
            $celulas = [];
            foreach ($chaves as $i => $chave) {
                $celulas[] = $pdf->quebrar((string) $linha[$chave], $larguras[$i] - 4);
            }
            if ($pdf->GetY() + 4.3 * max(array_map('count', $celulas)) + 3 > $fimPagina) {
                $pdf->AddPage();
                $cabecalho();
            }
            $pdf->linha($larguras, $celulas, false);
        }
    }
    return $pdf->Output('S');
}
