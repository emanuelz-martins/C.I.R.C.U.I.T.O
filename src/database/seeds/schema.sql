-- ============================================================
--  C.I.R.C.U.I.T.O. – Modelo Físico MySQL
--  Gerado com base na Modelagem Lógica (Figura 5)
--  Estrutura consolidada: perfis, avisos, fixações, login Google e confirmação de e-mail.
--  Cria um banco vazio e atualiza as colunas desta versão em bancos existentes.
--  Não cadastra contas, não apaga dados e não altera perfis já atribuídos.
-- ============================================================

SET FOREIGN_KEY_CHECKS = 0;
SET NAMES utf8mb4;

-- ------------------------------------------------------------
-- Termo_Uso
-- (sem dependências externas, criado antes de Termo_Aceito)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Termo_Uso (
    id_termo   INT            NOT NULL AUTO_INCREMENT,
    versao     VARCHAR(20)    NOT NULL,
    texto      TEXT           NOT NULL,
    ativo      TINYINT(1)     NOT NULL DEFAULT 1,
    PRIMARY KEY (id_termo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Categoria
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Categoria (
    id_cat     INT            NOT NULL AUTO_INCREMENT,
    nome       VARCHAR(100)   NOT NULL,
    descricao  VARCHAR(255)       NULL,
    PRIMARY KEY (id_cat)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Usuário
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Usuario (
    id_user               INT            NOT NULL AUTO_INCREMENT,
    nome                  VARCHAR(150)   NOT NULL,
    login                 VARCHAR(100)   NOT NULL UNIQUE,
    hash_senha            VARCHAR(255)   NOT NULL,
    forma_login           VARCHAR(20)        NULL,
    google_sub            VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
    matricula             VARCHAR(50)        NULL,
    tipo_perfil           VARCHAR(30)    NOT NULL DEFAULT 'estudante',
    foto_perfil           TEXT               NULL,
    email                 VARCHAR(150)       NULL,
    email_verificado_em   DATETIME           NULL,
    nome_confirmado_em    DATETIME           NULL,
    email_versao          INT UNSIGNED   NOT NULL DEFAULT 0,
    cadastro_sigaa        TINYINT(1)     NOT NULL DEFAULT 0,
    turma                 VARCHAR(100)       NULL,
    descricao             TEXT               NULL,
    bloqueado             TINYINT(1)     NOT NULL DEFAULT 0,
    removido_em           DATETIME           NULL,
    pre_bloqueado_manual   TINYINT(1)     NOT NULL DEFAULT 0,
    pre_bloqueio_motivo    TEXT               NULL,
    pre_bloqueado_por_nome VARCHAR(150)       NULL,
    pre_bloqueado_por_tipo VARCHAR(30)        NULL,
    pre_bloqueado_em       DATETIME           NULL,
    preferencias_notific  VARCHAR(255)       NULL,
    PRIMARY KEY (id_user),
    UNIQUE KEY uq_usuario_google_sub (google_sub)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Termo_Aceito  (N:N entre Usuário e Termo_Uso)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Termo_Aceito (
    id_user     INT    NOT NULL,
    id_termo    INT    NOT NULL,
    data_aceite DATE   NOT NULL,
    PRIMARY KEY (id_user, id_termo),
    CONSTRAINT fk_ta_user  FOREIGN KEY (id_user)  REFERENCES Usuario   (id_user)  ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_ta_termo FOREIGN KEY (id_termo) REFERENCES Termo_Uso (id_termo) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Componente
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Componente (
    id_comp         INT            NOT NULL AUTO_INCREMENT,
    id_cat          INT            NOT NULL,
    nome            VARCHAR(150)   NOT NULL,
    qtd_disponivel  INT            NOT NULL DEFAULT 0,
    qtd_manutencao  INT            NOT NULL DEFAULT 0,
    qtd_indisponivel INT           NOT NULL DEFAULT 0,
    qtd_max_user    INT            NOT NULL DEFAULT 1,
    nivel_minimo    INT            NOT NULL DEFAULT 0,
    status_atual    VARCHAR(30)    NOT NULL DEFAULT 'disponivel',
    imagem_url      VARCHAR(255)       NULL,
    descricao       TEXT               NULL,
    especificacoes  TEXT               NULL,
    PRIMARY KEY (id_comp),
    CONSTRAINT fk_comp_cat FOREIGN KEY (id_cat) REFERENCES Categoria (id_cat) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Carrinho do estudante e limite de pedidos ativos
-- ------------------------------------------------------------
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

CREATE TABLE IF NOT EXISTS Retencao_Historicos (
    id_configuracao TINYINT UNSIGNED NOT NULL,
    ultima_limpeza DATETIME NOT NULL,
    PRIMARY KEY (id_configuracao)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO Retencao_Historicos (id_configuracao, ultima_limpeza) VALUES (1, '1970-01-02 00:00:00');

-- ------------------------------------------------------------
-- Movimentacao_Estoque
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Movimentacao_Estoque (
    id_mov    BIGINT         NOT NULL AUTO_INCREMENT,
    id_comp   INT            NOT NULL,
    id_user   INT            NOT NULL,
    tipo      VARCHAR(30)    NOT NULL,
    quantidade INT           NOT NULL,
    data      DATE           NOT NULL,
    motivo    VARCHAR(255)       NULL,
    PRIMARY KEY (id_mov),
    CONSTRAINT fk_mov_comp FOREIGN KEY (id_comp) REFERENCES Componente (id_comp) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_mov_user FOREIGN KEY (id_user) REFERENCES Usuario    (id_user) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Log_Auditoria
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Log_Auditoria (
    id_log          BIGINT         NOT NULL AUTO_INCREMENT,
    id_user         INT            NOT NULL,
    origem_ip       VARCHAR(45)        NULL,
    acao            VARCHAR(100)   NOT NULL,
    tabela_afetada  VARCHAR(100)       NULL,
    detalhes_json   TEXT               NULL,
    data_hora       DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_log),
    CONSTRAINT fk_log_user FOREIGN KEY (id_user) REFERENCES Usuario (id_user) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Notificacao
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Notificacao (
    id_not    INT            NOT NULL AUTO_INCREMENT,
    id_user   INT            NOT NULL,
    titulo    VARCHAR(150)   NOT NULL,
    mensagem  TEXT           NOT NULL,
    tipo      VARCHAR(20)    NOT NULL DEFAULT 'automatica',
    humor     VARCHAR(10)        NULL DEFAULT NULL,
    id_pedido INT                NULL,
    id_nota_atraso INT           NULL,
    id_remetente INT             NULL,
    requer_resposta TINYINT(1) NOT NULL DEFAULT 0,
    resposta_pendente TINYINT(1) NOT NULL DEFAULT 0,
    lida      TINYINT(1)     NOT NULL DEFAULT 0,
    data      DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_not),
    CONSTRAINT fk_not_user FOREIGN KEY (id_user) REFERENCES Usuario (id_user) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Pedido
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Pedido (
    id_pedido              INT            NOT NULL AUTO_INCREMENT,
    id_user                INT            NOT NULL,
    id_laboratorista_responsavel INT           NULL,
    nome_laboratorista_responsavel VARCHAR(150) NULL,
    fluxo_livre_laboratoristas TINYINT(1) NOT NULL DEFAULT 0,
    codigo_rastreio        VARCHAR(50)        NULL,
    status                 VARCHAR(30)    NOT NULL DEFAULT 'enviado',
    obs_laboratorista      TEXT               NULL,
    data_criacao           DATE           NOT NULL,
    data_atualizacao        DATETIME           NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    data_retirada_prevista DATE               NULL,
    data_retirada_real     DATE               NULL,
    data_devolucao_prevista DATE              NULL,
    data_devolucao_real    DATE               NULL,
    retirada_registrada_em  DATETIME           NULL,
    devolucao_registrada_em DATETIME           NULL,
    PRIMARY KEY (id_pedido),
    CONSTRAINT fk_ped_user FOREIGN KEY (id_user) REFERENCES Usuario (id_user) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Item_Pedido
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Item_Pedido (
    id_item          INT          NOT NULL AUTO_INCREMENT,
    id_pedido        INT          NOT NULL,
    id_comp          INT          NOT NULL,
    qtd_solicitada   INT          NOT NULL,
    qtd_aprovada     INT              NULL,
    estado_devolucao VARCHAR(30)      NULL,
    PRIMARY KEY (id_item),
    CONSTRAINT fk_ip_pedido FOREIGN KEY (id_pedido) REFERENCES Pedido     (id_pedido) ON DELETE CASCADE  ON UPDATE CASCADE,
    CONSTRAINT fk_ip_comp   FOREIGN KEY (id_comp)   REFERENCES Componente (id_comp)   ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Pedido_Historico: linha do tempo de atualizações de cada pedido
-- ------------------------------------------------------------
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

-- ------------------------------------------------------------
-- Relatórios emitidos e pedidos incluídos no envio ao administrador
-- ------------------------------------------------------------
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

CREATE TABLE IF NOT EXISTS Relatorio_Arquivado (
    id_relatorio BIGINT   NOT NULL,
    id_user      INT      NOT NULL,
    arquivado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_relatorio, id_user),
    KEY idx_ra_user_data (id_user, arquivado_em),
    CONSTRAINT fk_ra_relatorio FOREIGN KEY (id_relatorio) REFERENCES Relatorio (id_relatorio) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_ra_user      FOREIGN KEY (id_user)      REFERENCES Usuario   (id_user)      ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Ocorrencia
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Ocorrencia (
    id_ocorrencia  INT            NOT NULL AUTO_INCREMENT,
    id_item        INT            NOT NULL,
    tipo           VARCHAR(50)    NOT NULL,
    descricao      TEXT               NULL,
    custo_reposicao DECIMAL(10,2)     NULL,
    PRIMARY KEY (id_ocorrencia),
    CONSTRAINT fk_oc_item FOREIGN KEY (id_item) REFERENCES Item_Pedido (id_item) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Renovacao
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Renovacao (
    id_renovacao INT          NOT NULL AUTO_INCREMENT,
    id_pedido    INT          NOT NULL,
    nova_data    DATE         NOT NULL,
    status       VARCHAR(30)  NOT NULL DEFAULT 'pendente',
    motivo       TEXT             NULL,
    PRIMARY KEY (id_renovacao),
    CONSTRAINT fk_ren_pedido FOREIGN KEY (id_pedido) REFERENCES Pedido (id_pedido) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ------------------------------------------------------------
-- Turma: categorias de turmas criadas pelo administrador
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS Turma (
    id_turma  INT          NOT NULL AUTO_INCREMENT,
    nome      VARCHAR(100) NOT NULL,
    descricao VARCHAR(300) NULL,
    PRIMARY KEY (id_turma)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS Pedido_Atraso_Nota (
    id_nota INT NOT NULL AUTO_INCREMENT,
    id_pedido INT NOT NULL,
    id_user INT NOT NULL,
    id_laboratorista INT NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'aguardando-aluno',
    obrigatoria TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_nota),
    KEY idx_pan_pedido_status (id_pedido, status),
    KEY idx_pan_user_status (id_user, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS Pedido_Atraso_Mensagem (
    id_msg INT NOT NULL AUTO_INCREMENT,
    id_nota INT NOT NULL,
    autor_tipo VARCHAR(20) NOT NULL,
    mensagem TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_msg),
    KEY idx_pam_nota_data (id_nota, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Até três usuários fixados por administrador em Gerenciar Avisos.
CREATE TABLE IF NOT EXISTS Aviso_Usuario_Fixado (
    id_admin INT NOT NULL,
    posicao TINYINT UNSIGNED NOT NULL,
    id_user INT NOT NULL,
    PRIMARY KEY (id_admin, posicao),
    UNIQUE KEY uq_aviso_fixado_usuario (id_admin, id_user),
    CONSTRAINT chk_aviso_fixado_posicao CHECK (posicao BETWEEN 1 AND 3),
    CONSTRAINT fk_aviso_fixado_admin FOREIGN KEY (id_admin) REFERENCES Usuario (id_user) ON DELETE CASCADE,
    CONSTRAINT fk_aviso_fixado_usuario FOREIGN KEY (id_user) REFERENCES Usuario (id_user) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Atualização de instalações anteriores (reexecutável)
-- CREATE TABLE IF NOT EXISTS não acrescenta colunas a tabelas existentes.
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

-- As verificações abaixo funcionam em MySQL e MariaDB.
-- SIGAA mantém o CPF formatado em login. Não cria coluna cpf.
-- Google usa google_sub e um login técnico próprio.
-- ------------------------------------------------------------
ALTER TABLE Usuario ALTER COLUMN tipo_perfil SET DEFAULT 'estudante';

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Usuario' AND COLUMN_NAME = 'removido_em'),
    'SELECT 1',
    'ALTER TABLE Usuario ADD COLUMN removido_em DATETIME NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Usuario' AND COLUMN_NAME = 'forma_login'),
    'SELECT 1',
    'ALTER TABLE Usuario ADD COLUMN forma_login VARCHAR(20) NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Usuario' AND COLUMN_NAME = 'google_sub'),
    'SELECT 1',
    'ALTER TABLE Usuario ADD COLUMN google_sub VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Usuario' AND COLUMN_NAME = 'foto_perfil'),
    'SELECT 1',
    'ALTER TABLE Usuario ADD COLUMN foto_perfil TEXT NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Usuario' AND COLUMN_NAME = 'email'),
    'SELECT 1',
    'ALTER TABLE Usuario ADD COLUMN email VARCHAR(150) NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Usuario' AND COLUMN_NAME = 'turma'),
    'SELECT 1',
    'ALTER TABLE Usuario ADD COLUMN turma VARCHAR(100) NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Usuario' AND COLUMN_NAME = 'descricao'),
    'SELECT 1',
    'ALTER TABLE Usuario ADD COLUMN descricao TEXT NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Usuario' AND COLUMN_NAME = 'pre_bloqueado_manual'),
    'SELECT 1',
    'ALTER TABLE Usuario ADD COLUMN pre_bloqueado_manual TINYINT(1) NOT NULL DEFAULT 0'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Usuario' AND COLUMN_NAME = 'pre_bloqueio_motivo'),
    'SELECT 1',
    'ALTER TABLE Usuario ADD COLUMN pre_bloqueio_motivo TEXT NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Usuario' AND COLUMN_NAME = 'pre_bloqueado_por_nome'),
    'SELECT 1',
    'ALTER TABLE Usuario ADD COLUMN pre_bloqueado_por_nome VARCHAR(150) NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Usuario' AND COLUMN_NAME = 'pre_bloqueado_por_tipo'),
    'SELECT 1',
    'ALTER TABLE Usuario ADD COLUMN pre_bloqueado_por_tipo VARCHAR(30) NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Usuario' AND COLUMN_NAME = 'pre_bloqueado_em'),
    'SELECT 1',
    'ALTER TABLE Usuario ADD COLUMN pre_bloqueado_em DATETIME NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Notificacao' AND COLUMN_NAME = 'tipo'),
    'SELECT 1',
    'ALTER TABLE Notificacao ADD COLUMN tipo VARCHAR(20) NOT NULL DEFAULT ''automatica'''
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Notificacao' AND COLUMN_NAME = 'humor'),
    'SELECT 1',
    'ALTER TABLE Notificacao ADD COLUMN humor VARCHAR(10) NULL DEFAULT NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Notificacao' AND COLUMN_NAME = 'id_pedido'),
    'SELECT 1',
    'ALTER TABLE Notificacao ADD COLUMN id_pedido INT NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Notificacao' AND COLUMN_NAME = 'id_nota_atraso'),
    'SELECT 1',
    'ALTER TABLE Notificacao ADD COLUMN id_nota_atraso INT NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Notificacao' AND COLUMN_NAME = 'requer_resposta'),
    'SELECT 1',
    'ALTER TABLE Notificacao ADD COLUMN requer_resposta TINYINT(1) NOT NULL DEFAULT 0'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Notificacao' AND COLUMN_NAME = 'resposta_pendente'),
    'SELECT 1',
    'ALTER TABLE Notificacao ADD COLUMN resposta_pendente TINYINT(1) NOT NULL DEFAULT 0'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Notificacao' AND COLUMN_NAME = 'id_remetente'),
    'SELECT 1',
    'ALTER TABLE Notificacao ADD COLUMN id_remetente INT NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Pedido' AND COLUMN_NAME = 'id_laboratorista_responsavel'),
    'SELECT 1',
    'ALTER TABLE Pedido ADD COLUMN id_laboratorista_responsavel INT NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Pedido' AND COLUMN_NAME = 'nome_laboratorista_responsavel'),
    'SELECT 1',
    'ALTER TABLE Pedido ADD COLUMN nome_laboratorista_responsavel VARCHAR(150) NULL'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Pedido' AND COLUMN_NAME = 'fluxo_livre_laboratoristas'),
    'SELECT 1',
    'ALTER TABLE Pedido ADD COLUMN fluxo_livre_laboratoristas TINYINT(1) NOT NULL DEFAULT 0'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;
-- Amplia URLs de foto sem truncar ou substituir valores existentes.
ALTER TABLE Usuario MODIFY COLUMN foto_perfil TEXT NULL;

SET @circuito_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Usuario' AND INDEX_NAME = 'uq_usuario_google_sub'),
    'SELECT 1',
    'ALTER TABLE Usuario ADD UNIQUE KEY uq_usuario_google_sub (google_sub)'
);
PREPARE circuito_stmt FROM @circuito_ddl;
EXECUTE circuito_stmt;
DEALLOCATE PREPARE circuito_stmt;

-- Alinha descrições longas dos itens com a estrutura utilizada no servidor.
-- Amplia a capacidade do campo e preserva os valores existentes.
ALTER TABLE Componente MODIFY COLUMN descricao TEXT NULL;

-- Especificações técnicas (até 4 linhas) separadas da descrição completa (20261207)
SET @circuito_precisa_especificacoes = NOT EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Componente' AND COLUMN_NAME = 'especificacoes');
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

-- Estoque por unidade: colunas de manutenção e indisponibilidade (20261202)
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

-- Confirmação segura de e-mail (20261124)
-- Execute no banco da aplicação ANTES de publicar o código de confirmação de e-mail.
-- Pode executar novamente. Preserva usuários, senhas, pedidos e perfis.
-- Endereços antigos NÃO são considerados verificados automaticamente.
SET NAMES utf8mb4;

SET @circuito_email_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='Usuario' AND COLUMN_NAME='email_verificado_em'),
    'SELECT 1', 'ALTER TABLE Usuario ADD COLUMN email_verificado_em DATETIME NULL'
);
PREPARE circuito_email_stmt FROM @circuito_email_ddl;
EXECUTE circuito_email_stmt;
DEALLOCATE PREPARE circuito_email_stmt;

SET @circuito_email_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='Usuario' AND COLUMN_NAME='nome_confirmado_em'),
    'SELECT 1', 'ALTER TABLE Usuario ADD COLUMN nome_confirmado_em DATETIME NULL'
);
PREPARE circuito_email_stmt FROM @circuito_email_ddl;
EXECUTE circuito_email_stmt;
DEALLOCATE PREPARE circuito_email_stmt;

SET @circuito_email_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='Usuario' AND COLUMN_NAME='email_versao'),
    'SELECT 1', 'ALTER TABLE Usuario ADD COLUMN email_versao INT UNSIGNED NOT NULL DEFAULT 0'
);
PREPARE circuito_email_stmt FROM @circuito_email_ddl;
EXECUTE circuito_email_stmt;
DEALLOCATE PREPARE circuito_email_stmt;

SET @circuito_email_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='Usuario' AND COLUMN_NAME='cadastro_sigaa'),
    'SELECT 1', 'ALTER TABLE Usuario ADD COLUMN cadastro_sigaa TINYINT(1) NOT NULL DEFAULT 0'
);
PREPARE circuito_email_stmt FROM @circuito_email_ddl;
EXECUTE circuito_email_stmt;
DEALLOCATE PREPARE circuito_email_stmt;

-- Mantém a exigência mesmo se a conta tiver uma sessão local de teste aberta.
UPDATE Usuario SET cadastro_sigaa=1 WHERE forma_login='sigaa' AND cadastro_sigaa=0;

CREATE TABLE IF NOT EXISTS Email_Verificacao (
    id_user          INT NOT NULL,
    desafio          CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    sessao_hash      CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    email_anterior   VARCHAR(150) NULL,
    versao_anterior  INT UNSIGNED NOT NULL,
    email_novo       VARCHAR(150) NOT NULL,
    nome_confirmado  VARCHAR(150) NULL,
    codigo_hash      CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expira_em        BIGINT UNSIGNED NOT NULL COMMENT 'Unix timestamp UTC',
    tentativas       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    criado_em        BIGINT UNSIGNED NOT NULL COMMENT 'Unix timestamp UTC',
    PRIMARY KEY (id_user),
    CONSTRAINT fk_email_verificacao_usuario FOREIGN KEY (id_user) REFERENCES Usuario(id_user) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS Email_Limite (
    chave           CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    janela          BIGINT UNSIGNED NOT NULL,
    usos            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    atualizado_em   BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (chave),
    KEY idx_email_limite_atualizado (atualizado_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
