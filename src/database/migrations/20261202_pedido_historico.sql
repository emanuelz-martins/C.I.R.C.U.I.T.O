-- Histórico detalhado de atualizações de pedidos (data, descrição do evento e responsável).

CREATE TABLE IF NOT EXISTS Pedido_Historico (
    id_historico INT          NOT NULL AUTO_INCREMENT,
    id_pedido    INT          NOT NULL,
    status       VARCHAR(30)  NOT NULL,
    descricao    TEXT         NOT NULL,
    id_ator      INT              NULL,
    nome_ator    VARCHAR(150)     NULL,
    papel_ator   VARCHAR(30)      NULL,
    criado_em    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_historico),
    KEY idx_ph_pedido_data (id_pedido, criado_em, id_historico),
    CONSTRAINT fk_ph_pedido FOREIGN KEY (id_pedido) REFERENCES Pedido (id_pedido) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_ph_ator   FOREIGN KEY (id_ator)   REFERENCES Usuario (id_user)  ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
