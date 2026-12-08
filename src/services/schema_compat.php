<?php
declare(strict_types=1);

/**
 * Utilitário de evolução de schema compatível com MariaDB e MySQL 8
 * (evita ALTER TABLE ... ADD COLUMN IF NOT EXISTS, que falha em MySQL 8).
 */
function garantirColunasTabela(PDO $pdo, string $tabela, array $colunasDefinicoes): void
{
    static $cache = [];

    if (!preg_match('/^[A-Za-z0-9_]+$/', $tabela)) {
        throw new InvalidArgumentException('Nome de tabela inválido.');
    }

    if (!isset($cache[$tabela])) {
        $stmt = $pdo->prepare('
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tabela
        ');
        $stmt->execute(['tabela' => $tabela]);
        $cache[$tabela] = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }

    foreach ($colunasDefinicoes as $coluna => $definicao) {
        if (isset($cache[$tabela][$coluna])) {
            continue;
        }
        if (!preg_match('/^[A-Za-z0-9_]+$/', $coluna)) {
            continue;
        }
        try {
            $pdo->exec("ALTER TABLE `{$tabela}` ADD COLUMN `{$coluna}` {$definicao}");
        } catch (Throwable) {
            // Pode ter sido criada em paralelo por outra requisição.
        }
        $cache[$tabela][$coluna] = true;
    }
}
