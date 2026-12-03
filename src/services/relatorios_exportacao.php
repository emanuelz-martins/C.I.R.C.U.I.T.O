<?php
declare(strict_types=1);

require_once __DIR__ . '/relatorios_pdf.php';

function relatorioLegenda(array $conteudo): string
{
    $filtros = [];
    foreach ($conteudo['filtros'] ?? [] as $nome => $valor) {
        $filtros[] = $nome . ': ' . $valor;
    }
    if (!empty($conteudo['anonimo'])) {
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
