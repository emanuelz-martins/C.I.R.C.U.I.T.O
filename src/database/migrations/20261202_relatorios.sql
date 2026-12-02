-- Relatórios de estoque, empréstimos e gestão para bancos existentes.

CREATE TABLE IF NOT EXISTS Relatorio (
    id_relatorio    BIGINT       NOT NULL AUTO_INCREMENT,
    id_autor        INT              NULL,
    nome_autor      VARCHAR(150) NOT NULL,
    tipo            VARCHAR(20)  NOT NULL,
    chave_geracao   CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    filtros_json    TEXT         NOT NULL,
    conteudo_json   LONGTEXT     NOT NULL,
    total_registros INT UNSIGNED NOT NULL,
    criado_em       DATETIME     NOT NULL,
    enviado_em      DATETIME         NULL,
    lido            TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id_relatorio),
    UNIQUE KEY uq_relatorio_geracao (id_autor, chave_geracao),
    KEY idx_relatorio_autor_tipo (id_autor, tipo, id_relatorio),
    KEY idx_relatorio_recebidos (lido, enviado_em),
    CONSTRAINT fk_relatorio_autor FOREIGN KEY (id_autor) REFERENCES Usuario (id_user) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS Relatorio_Pedido (
    id_relatorio BIGINT NOT NULL,
    id_pedido    INT    NOT NULL,
    PRIMARY KEY (id_relatorio, id_pedido),
    KEY idx_relatorio_pedido (id_pedido, id_relatorio),
    CONSTRAINT fk_rp_relatorio FOREIGN KEY (id_relatorio) REFERENCES Relatorio (id_relatorio) ON DELETE CASCADE,
    CONSTRAINT fk_rp_pedido FOREIGN KEY (id_pedido) REFERENCES Pedido (id_pedido) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @sql = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Pedido' AND COLUMN_NAME = 'data_atualizacao'),
    'SELECT 1',
    'ALTER TABLE Pedido ADD COLUMN data_atualizacao DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Pedido' AND COLUMN_NAME = 'retirada_registrada_em'),
    'SELECT 1',
    'ALTER TABLE Pedido ADD COLUMN retirada_registrada_em DATETIME NULL'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Pedido' AND COLUMN_NAME = 'devolucao_registrada_em'),
    'SELECT 1',
    'ALTER TABLE Pedido ADD COLUMN devolucao_registrada_em DATETIME NULL'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
