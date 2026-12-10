SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Usuario' AND COLUMN_NAME = 'removido_em'),
    'SELECT 1',
    'ALTER TABLE Usuario ADD COLUMN removido_em DATETIME NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

CREATE TABLE IF NOT EXISTS Retencao_Historicos (
    id_configuracao TINYINT UNSIGNED NOT NULL,
    ultima_limpeza DATETIME NOT NULL,
    PRIMARY KEY (id_configuracao)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO Retencao_Historicos (id_configuracao, ultima_limpeza) VALUES (1, '1970-01-02 00:00:00');
