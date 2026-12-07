-- Separa as descrições de cada item em dois campos:
--   especificacoes -> até 4 linhas curtas (máx. 60 caracteres por linha, separadas por "\n");
--   descricao      -> descrição completa (texto geral do item).
-- Compatível com MySQL 8 (Alwaysdata) e MariaDB (XAMPP) e seguro para reexecução.
SET @circuito_precisa_especificacoes = NOT EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Componente' AND COLUMN_NAME = 'especificacoes'
);

SET @circuito_ddl = IF(
    @circuito_precisa_especificacoes,
    'ALTER TABLE Componente ADD COLUMN especificacoes TEXT NULL AFTER descricao',
    'SELECT 1'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

UPDATE Componente
SET especificacoes = IF(
        LOCATE('\n', TRIM(REPLACE(COALESCE(descricao, ''), '\r', ''))) > 0
        AND CHAR_LENGTH(TRIM(SUBSTRING_INDEX(TRIM(REPLACE(COALESCE(descricao, ''), '\r', '')), '\n', 1))) <= 60,
        TRIM(SUBSTRING_INDEX(TRIM(REPLACE(COALESCE(descricao, ''), '\r', '')), '\n', 1)),
        ''
    ),
    descricao = IF(
        LOCATE('\n', TRIM(REPLACE(COALESCE(descricao, ''), '\r', ''))) > 0
        AND CHAR_LENGTH(TRIM(SUBSTRING_INDEX(TRIM(REPLACE(COALESCE(descricao, ''), '\r', '')), '\n', 1))) <= 60,
        TRIM(SUBSTRING(
            TRIM(REPLACE(COALESCE(descricao, ''), '\r', '')),
            LOCATE('\n', TRIM(REPLACE(COALESCE(descricao, ''), '\r', ''))) + 1
        )),
        TRIM(REPLACE(COALESCE(descricao, ''), '\r', ''))
    )
WHERE @circuito_precisa_especificacoes = 1 AND especificacoes IS NULL;
