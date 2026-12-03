-- Arquivamento individual de relatórios recebidos por administrador.
CREATE TABLE IF NOT EXISTS Relatorio_Arquivado (
    id_relatorio BIGINT   NOT NULL,
    id_user      INT      NOT NULL,
    arquivado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_relatorio, id_user),
    KEY idx_ra_user_data (id_user, arquivado_em),
    CONSTRAINT fk_ra_relatorio FOREIGN KEY (id_relatorio) REFERENCES Relatorio (id_relatorio) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_ra_user      FOREIGN KEY (id_user)      REFERENCES Usuario   (id_user)      ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
