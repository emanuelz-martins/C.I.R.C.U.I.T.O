<?php
declare(strict_types=1);

/*
 * Descrições de um item do catálogo.
 *
 * Cada componente armazena somente dois textos:
 *  - Componente.especificacoes: até 4 linhas curtas (uma por linha, separadas por "\n");
 *  - Componente.descricao: descrição completa (texto geral sobre o item).
 */

const ESPECIFICACOES_MAX_LINHAS = 4;
const ESPECIFICACAO_MAX_CARACTERES = 60;
const DESCRICAO_COMPLETA_MAX_CARACTERES = 1000;

/**
 * Garante que a coluna `especificacoes` exista na tabela `Componente`
 * (compatível com MySQL 8 no Alwaysdata e MariaDB no XAMPP).
 *
 * Antes dela, o cadastro gravava "[especificações]\n[descrição completa]" em `descricao`.
 * Na criação da coluna, itens antigos com múltiplas linhas cuja primeira linha caiba no
 * limite técnico têm a primeira linha movida para `especificacoes`; demais textos seguem
 * preservados integralmente em `descricao`.
 */
function garantirColunaEspecificacoes(PDO $pdo): void
{
    static $verificado = false;
    if ($verificado) {
        return;
    }

    $stmt = $pdo->prepare('
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tabela AND COLUMN_NAME = :coluna
    ');
    $stmt->execute(['tabela' => 'Componente', 'coluna' => 'especificacoes']);
    if ((int) $stmt->fetchColumn() > 0) {
        $verificado = true;
        return;
    }

    try {
        $pdo->exec('ALTER TABLE Componente ADD COLUMN especificacoes TEXT NULL AFTER descricao');
    } catch (PDOException $e) {
        $sqlState = (string) $e->getCode();
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        if ($sqlState !== '42S21' && $driverCode !== 1060) {
            throw $e;
        }
        $verificado = true;
        return;
    }

    $linhas = $pdo->query('SELECT id_comp, descricao FROM Componente WHERE especificacoes IS NULL')->fetchAll(PDO::FETCH_ASSOC);
    $update = $pdo->prepare('UPDATE Componente SET especificacoes = :especificacoes, descricao = :descricao WHERE id_comp = :id');
    foreach ($linhas as $linha) {
        $texto = str_replace(["\r\n", "\r"], "\n", trim((string) ($linha['descricao'] ?? '')));
        if ($texto !== '' && str_contains($texto, "\n")) {
            $partes = explode("\n", $texto, 2);
            $primeira = trim(preg_replace('/\s+/u', ' ', $partes[0] ?? '') ?? '');
            $restante = trim($partes[1] ?? '');
            if ($primeira !== '' && mb_strlen($primeira) <= ESPECIFICACAO_MAX_CARACTERES) {
                $update->execute([
                    'especificacoes' => $primeira,
                    'descricao' => $restante,
                    'id' => (int) $linha['id_comp'],
                ]);
                continue;
            }
        }
        $update->execute([
            'especificacoes' => '',
            'descricao' => $texto,
            'id' => (int) $linha['id_comp'],
        ]);
    }

    $verificado = true;
}

/** Converte o texto recebido (uma especificação por linha) em lista limpa. */
function especificacoesParaLista(?string $texto): array
{
    $texto = str_replace(["\r\n", "\r"], "\n", (string) $texto);
    $linhas = array_map(
        static fn (string $linha): string => trim(preg_replace('/\s+/u', ' ', $linha) ?? ''),
        explode("\n", $texto)
    );
    return array_values(array_filter($linhas, static fn (string $linha): bool => $linha !== ''));
}

/** Retorna a lista de erros das especificações (vazia quando válida). */
function validarEspecificacoes(array $linhas): array
{
    $erros = [];
    if (count($linhas) > ESPECIFICACOES_MAX_LINHAS) {
        $erros[] = 'Especificações técnicas aceitam no máximo ' . ESPECIFICACOES_MAX_LINHAS . ' linhas.';
    }
    foreach ($linhas as $indice => $linha) {
        if (mb_strlen($linha) > ESPECIFICACAO_MAX_CARACTERES) {
            $erros[] = sprintf(
                'A linha %d das especificações técnicas deve ter no máximo %d caracteres.',
                $indice + 1,
                ESPECIFICACAO_MAX_CARACTERES
            );
        }
    }
    return $erros;
}

/** Normaliza a descrição completa (quebras de linha uniformes e sem espaços nas pontas). */
function normalizarDescricaoCompleta(?string $texto): string
{
    return trim(str_replace(["\r\n", "\r"], "\n", (string) $texto));
}

/** Gera resumo de 1 linha para listagens (prioriza a descrição completa; se vazia, usa especificações). */
function resumoDescricaoComponente(?string $descricao, ?string $especificacoes, int $limite = 0): string
{
    $desc = trim(preg_replace('/\s+/u', ' ', (string) $descricao) ?? '');
    if ($desc === '') {
        $desc = implode(' · ', especificacoesParaLista($especificacoes));
    }
    if ($limite > 0 && mb_strlen($desc) > $limite) {
        return rtrim(mb_substr($desc, 0, $limite - 1)) . '…';
    }
    return $desc;
}
