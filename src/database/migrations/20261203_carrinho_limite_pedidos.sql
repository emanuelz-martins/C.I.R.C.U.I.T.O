-- Persiste os itens e as quantidades e fornece a configuração do limite de pedidos ativos.
CREATE TABLE IF NOT EXISTS Carrinho_Item (
    id_user INT NOT NULL,
    navegador CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    id_comp INT NOT NULL,
    quantidade INT UNSIGNED NOT NULL,
    PRIMARY KEY (id_user, navegador, id_comp),
    CONSTRAINT fk_carrinho_user FOREIGN KEY (id_user) REFERENCES Usuario (id_user) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_carrinho_comp FOREIGN KEY (id_comp) REFERENCES Componente (id_comp) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS Configuracao_Pedidos (
    id_configuracao TINYINT UNSIGNED NOT NULL,
    limite_ativos INT UNSIGNED NOT NULL DEFAULT 5,
    PRIMARY KEY (id_configuracao)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
