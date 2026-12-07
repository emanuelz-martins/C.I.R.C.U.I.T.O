-- Estoque por unidade: colunas qtd_manutencao e qtd_indisponivel em Componente
-- Idempotente: seguro para reexecução em bancos locais (XAMPP) e produção (Alwaysdata).
SET NAMES utf8mb4;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Componente' AND COLUMN_NAME = 'qtd_manutencao'),
    'SELECT 1',
    'ALTER TABLE Componente ADD COLUMN qtd_manutencao INT NOT NULL DEFAULT 0 AFTER qtd_disponivel'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Componente' AND COLUMN_NAME = 'qtd_indisponivel'),
    'SELECT 1',
    'ALTER TABLE Componente ADD COLUMN qtd_indisponivel INT NOT NULL DEFAULT 0 AFTER qtd_manutencao'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;
