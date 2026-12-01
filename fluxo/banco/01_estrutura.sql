-- ============================================================
--  FLUXO - Locadora de Equipamentos Esportivos
--  01_estrutura.sql  |  Estrutura do banco (MySQL 5.7+ / 8.x / MariaDB 10.3+)
--
--  Como importar no phpMyAdmin:
--    1) Abra o phpMyAdmin SEM selecionar nenhum banco;
--    2) Aba "Importar" > escolha este arquivo > "Importar";
--    3) Depois importe o 02_dados_iniciais.sql da mesma forma.
--  O script cria o banco "fluxo" e pode ser importado de novo
--  quando quiser: ele apaga e recria as tabelas (e os dados).
-- ============================================================

CREATE DATABASE IF NOT EXISTS `fluxo`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `fluxo`;

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP VIEW  IF EXISTS `vw_resumo_mensal`;
DROP VIEW  IF EXISTS `vw_operacoes`;
DROP TABLE IF EXISTS `atendimentos`;
DROP TABLE IF EXISTS `favoritos`;
DROP TABLE IF EXISTS `pagamentos`;
DROP TABLE IF EXISTS `venda_itens`;
DROP TABLE IF EXISTS `vendas`;
DROP TABLE IF EXISTS `reserva_itens`;
DROP TABLE IF EXISTS `reservas`;
DROP TABLE IF EXISTS `recuperacoes_senha`;
DROP TABLE IF EXISTS `estoque`;
DROP TABLE IF EXISTS `equipamento_precos`;
DROP TABLE IF EXISTS `equipamentos`;
DROP TABLE IF EXISTS `categorias`;
DROP TABLE IF EXISTS `unidades_fisicas`;
DROP TABLE IF EXISTS `administradores`;
DROP TABLE IF EXISTS `usuarios`;

SET FOREIGN_KEY_CHECKS = 1;

-- ------------------------------------------------------------
--  PESSOAS
-- ------------------------------------------------------------

-- Clientes do site (antes: localStorage "fluxoUsuarios").
CREATE TABLE `usuarios` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nome`          VARCHAR(120) NOT NULL,
  `email`         VARCHAR(150) NOT NULL,
  `senha_hash`    VARCHAR(100) NOT NULL,
  `telefone`      VARCHAR(20)  NULL,
  `cpf`           VARCHAR(14)  NULL,
  `cidade`        VARCHAR(80)  NULL,
  `ativo`         TINYINT(1)   NOT NULL DEFAULT 1,
  `criado_em`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_usuarios_email` (`email`),
  KEY `idx_usuarios_cpf` (`cpf`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Equipe da FLUXO que opera o painel e responde atendimentos.
CREATE TABLE `administradores` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nome`          VARCHAR(120) NOT NULL,
  `email`         VARCHAR(150) NOT NULL,
  `senha_hash`    VARCHAR(100) NOT NULL,
  `cargo`         VARCHAR(60)  NOT NULL DEFAULT 'Administrador',
  `ativo`         TINYINT(1)   NOT NULL DEFAULT 1,
  `criado_em`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_administradores_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Códigos de "esqueci minha senha" (antes: localStorage "fluxoRecuperacao").
-- Guarda só o hash do código enviado por e-mail, nunca o código.
CREATE TABLE `recuperacoes_senha` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `usuario_id`    INT UNSIGNED NOT NULL,
  `codigo_hash`   VARCHAR(100) NOT NULL,
  `criado_em`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expira_em`     DATETIME     NOT NULL,
  `usado_em`      DATETIME     NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_recuperacao_codigo` (`codigo_hash`),
  KEY `idx_recuperacao_usuario` (`usuario_id`),
  CONSTRAINT `fk_recuperacao_usuario` FOREIGN KEY (`usuario_id`)
    REFERENCES `usuarios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  CATÁLOGO, UNIDADES FÍSICAS E ESTOQUE
-- ------------------------------------------------------------

CREATE TABLE `categorias` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug`          VARCHAR(30)  NOT NULL,
  `nome`          VARCHAR(60)  NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_categorias_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lojas onde o cliente retira e devolve (as "Unidades" da página de reserva).
CREATE TABLE `unidades_fisicas` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nome`          VARCHAR(60)  NOT NULL,
  `endereco`      VARCHAR(150) NOT NULL,
  `cidade`        VARCHAR(60)  NOT NULL DEFAULT 'São Paulo',
  `estado`        CHAR(2)      NOT NULL DEFAULT 'SP',
  `ativa`         TINYINT(1)   NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_unidades_nome` (`nome`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "slug" é o id usado nas URLs do site (produto.html?item=raquete).
-- preco_venda NULL = o equipamento só é alugado, não é vendido.
CREATE TABLE `equipamentos` (
  `id`              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `slug`            VARCHAR(30)   NOT NULL,
  `nome`            VARCHAR(100)  NOT NULL,
  `categoria_id`    INT UNSIGNED  NOT NULL,
  `descricao`       TEXT          NULL,
  `imagem`          VARCHAR(100)  NULL,
  `selo`            VARCHAR(30)   NULL,
  `nota`            DECIMAL(2,1)  NOT NULL DEFAULT 0.0,
  `avaliacoes`      INT UNSIGNED  NOT NULL DEFAULT 0,
  `custo_aquisicao` DECIMAL(10,2) NOT NULL,
  `preco_venda`     DECIMAL(10,2) NULL,
  `ativo`           TINYINT(1)    NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_equipamentos_slug` (`slug`),
  KEY `idx_equipamentos_categoria` (`categoria_id`),
  CONSTRAINT `fk_equipamentos_categoria` FOREIGN KEY (`categoria_id`)
    REFERENCES `categorias` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Diária por período de aluguel (1, 3, 7 e 15 dias), como na página do produto.
CREATE TABLE `equipamento_precos` (
  `equipamento_id` INT UNSIGNED  NOT NULL,
  `dias`           SMALLINT      NOT NULL,
  `valor_diaria`   DECIMAL(10,2) NOT NULL,
  PRIMARY KEY (`equipamento_id`, `dias`),
  CONSTRAINT `fk_precos_equipamento` FOREIGN KEY (`equipamento_id`)
    REFERENCES `equipamentos` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Quantas unidades de cada equipamento existem em cada loja.
--   quantidade_locacao = frota de aluguel (o "UNIDADES" do estoque.js)
--   quantidade_venda   = unidades disponíveis para venda (já descontadas as vendidas)
CREATE TABLE `estoque` (
  `equipamento_id`     INT UNSIGNED NOT NULL,
  `unidade_id`         INT UNSIGNED NOT NULL,
  `quantidade_locacao` INT UNSIGNED NOT NULL DEFAULT 0,
  `quantidade_venda`   INT UNSIGNED NOT NULL DEFAULT 0,
  `estoque_minimo`     INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`equipamento_id`, `unidade_id`),
  KEY `idx_estoque_unidade` (`unidade_id`),
  CONSTRAINT `fk_estoque_equipamento` FOREIGN KEY (`equipamento_id`)
    REFERENCES `equipamentos` (`id`),
  CONSTRAINT `fk_estoque_unidade` FOREIGN KEY (`unidade_id`)
    REFERENCES `unidades_fisicas` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  LOCAÇÕES (antes: localStorage "fluxoReservas")
-- ------------------------------------------------------------

-- total = subtotal + taxa_servico - desconto
-- custo_operacional = limpeza, manutenção, depreciação e logística (0 se cancelada)
CREATE TABLE `reservas` (
  `id`                    INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `codigo`                VARCHAR(20)   NOT NULL,
  `usuario_id`            INT UNSIGNED  NOT NULL,
  `unidade_retirada_id`   INT UNSIGNED  NOT NULL,
  `unidade_devolucao_id`  INT UNSIGNED  NOT NULL,
  `data_retirada`         DATE          NOT NULL,
  `data_devolucao`        DATE          NOT NULL,
  `dias`                  SMALLINT      NOT NULL,
  `subtotal`              DECIMAL(10,2) NOT NULL,
  `taxa_servico`          DECIMAL(10,2) NOT NULL DEFAULT 10.00,
  `desconto`              DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `total`                 DECIMAL(10,2) NOT NULL,
  `custo_operacional`     DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `status`                ENUM('agendada','em_andamento','concluida','cancelada') NOT NULL DEFAULT 'agendada',
  `criada_em`             DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `cancelada_em`          DATETIME      NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_reservas_codigo` (`codigo`),
  KEY `idx_reservas_usuario` (`usuario_id`),
  KEY `idx_reservas_status` (`status`),
  KEY `idx_reservas_datas` (`data_retirada`, `data_devolucao`),
  KEY `idx_reservas_un_retirada` (`unidade_retirada_id`),
  KEY `idx_reservas_un_devolucao` (`unidade_devolucao_id`),
  CONSTRAINT `fk_reservas_usuario` FOREIGN KEY (`usuario_id`)
    REFERENCES `usuarios` (`id`),
  CONSTRAINT `fk_reservas_un_retirada` FOREIGN KEY (`unidade_retirada_id`)
    REFERENCES `unidades_fisicas` (`id`),
  CONSTRAINT `fk_reservas_un_devolucao` FOREIGN KEY (`unidade_devolucao_id`)
    REFERENCES `unidades_fisicas` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- total_item = preco_dia x quantidade x dias (dias vem da reserva)
CREATE TABLE `reserva_itens` (
  `id`             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `reserva_id`     INT UNSIGNED  NOT NULL,
  `equipamento_id` INT UNSIGNED  NOT NULL,
  `quantidade`     SMALLINT      NOT NULL DEFAULT 1,
  `preco_dia`      DECIMAL(10,2) NOT NULL,
  `total_item`     DECIMAL(10,2) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_reserva_item` (`reserva_id`, `equipamento_id`),
  KEY `idx_reserva_itens_equip` (`equipamento_id`),
  CONSTRAINT `fk_reserva_itens_reserva` FOREIGN KEY (`reserva_id`)
    REFERENCES `reservas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_reserva_itens_equip` FOREIGN KEY (`equipamento_id`)
    REFERENCES `equipamentos` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  VENDAS
-- ------------------------------------------------------------

-- total = subtotal - desconto
-- custo_total = soma (custo unitário x quantidade) dos itens (0 se cancelada)
CREATE TABLE `vendas` (
  `id`            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `codigo`        VARCHAR(20)   NOT NULL,
  `usuario_id`    INT UNSIGNED  NOT NULL,
  `unidade_id`    INT UNSIGNED  NOT NULL,
  `subtotal`      DECIMAL(10,2) NOT NULL,
  `desconto`      DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `total`         DECIMAL(10,2) NOT NULL,
  `custo_total`   DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `status`        ENUM('pendente','concluida','cancelada') NOT NULL DEFAULT 'pendente',
  `criada_em`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `cancelada_em`  DATETIME      NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vendas_codigo` (`codigo`),
  KEY `idx_vendas_usuario` (`usuario_id`),
  KEY `idx_vendas_unidade` (`unidade_id`),
  KEY `idx_vendas_status` (`status`),
  CONSTRAINT `fk_vendas_usuario` FOREIGN KEY (`usuario_id`)
    REFERENCES `usuarios` (`id`),
  CONSTRAINT `fk_vendas_unidade` FOREIGN KEY (`unidade_id`)
    REFERENCES `unidades_fisicas` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `venda_itens` (
  `id`             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `venda_id`       INT UNSIGNED  NOT NULL,
  `equipamento_id` INT UNSIGNED  NOT NULL,
  `quantidade`     SMALLINT      NOT NULL DEFAULT 1,
  `preco_unitario` DECIMAL(10,2) NOT NULL,
  `custo_unitario` DECIMAL(10,2) NOT NULL,
  `total_item`     DECIMAL(10,2) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_venda_item` (`venda_id`, `equipamento_id`),
  KEY `idx_venda_itens_equip` (`equipamento_id`),
  CONSTRAINT `fk_venda_itens_venda` FOREIGN KEY (`venda_id`)
    REFERENCES `vendas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_venda_itens_equip` FOREIGN KEY (`equipamento_id`)
    REFERENCES `equipamentos` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  PAGAMENTOS
--  Cada pagamento pertence a UMA reserva OU a UMA venda
--  (o outro campo fica NULL). Só status 'aprovado' conta como receita:
--    pendente  = aguardando (boleto/pix ainda não pago)
--    recusado  = cartão recusado
--    cancelado = cobrança cancelada antes de ser paga
--    estornado = foi pago e depois devolvido ao cliente
-- ------------------------------------------------------------
CREATE TABLE `pagamentos` (
  `id`                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `reserva_id`        INT UNSIGNED  NULL,
  `venda_id`          INT UNSIGNED  NULL,
  `metodo`            ENUM('cartao','pix','boleto') NOT NULL,
  `valor`             DECIMAL(10,2) NOT NULL,
  `status`            ENUM('pendente','aprovado','recusado','cancelado','estornado') NOT NULL DEFAULT 'pendente',
  `codigo_transacao`  VARCHAR(40)   NOT NULL,
  `criado_em`         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `pago_em`           DATETIME      NULL,
  `estornado_em`      DATETIME      NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pagamentos_transacao` (`codigo_transacao`),
  UNIQUE KEY `uq_pagamentos_reserva` (`reserva_id`),
  UNIQUE KEY `uq_pagamentos_venda` (`venda_id`),
  KEY `idx_pagamentos_status` (`status`),
  CONSTRAINT `fk_pagamentos_reserva` FOREIGN KEY (`reserva_id`)
    REFERENCES `reservas` (`id`),
  CONSTRAINT `fk_pagamentos_venda` FOREIGN KEY (`venda_id`)
    REFERENCES `vendas` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  FAVORITOS (antes: localStorage "fluxoFavoritos:<email>")
-- ------------------------------------------------------------
CREATE TABLE `favoritos` (
  `usuario_id`     INT UNSIGNED NOT NULL,
  `equipamento_id` INT UNSIGNED NOT NULL,
  `criado_em`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`usuario_id`, `equipamento_id`),
  KEY `idx_favoritos_equip` (`equipamento_id`),
  CONSTRAINT `fk_favoritos_usuario` FOREIGN KEY (`usuario_id`)
    REFERENCES `usuarios` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_favoritos_equip` FOREIGN KEY (`equipamento_id`)
    REFERENCES `equipamentos` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  ATENDIMENTOS (suporte ao cliente)
--  Pode estar ligado a uma reserva ou venda (opcional) e a um
--  administrador responsável (NULL enquanto ninguém assumiu).
-- ------------------------------------------------------------
CREATE TABLE `atendimentos` (
  `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `protocolo`        VARCHAR(20)  NOT NULL,
  `usuario_id`       INT UNSIGNED NOT NULL,
  `administrador_id` INT UNSIGNED NULL,
  `reserva_id`       INT UNSIGNED NULL,
  `venda_id`         INT UNSIGNED NULL,
  `assunto`          VARCHAR(150) NOT NULL,
  `descricao`        TEXT         NOT NULL,
  `resposta`         TEXT         NULL,
  `canal`            ENUM('chat','email','telefone','whatsapp') NOT NULL DEFAULT 'chat',
  `prioridade`       ENUM('baixa','media','alta') NOT NULL DEFAULT 'media',
  `status`           ENUM('aberto','em_andamento','resolvido','fechado') NOT NULL DEFAULT 'aberto',
  `aberto_em`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `resolvido_em`     DATETIME     NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_atendimentos_protocolo` (`protocolo`),
  KEY `idx_atendimentos_usuario` (`usuario_id`),
  KEY `idx_atendimentos_admin` (`administrador_id`),
  KEY `idx_atendimentos_reserva` (`reserva_id`),
  KEY `idx_atendimentos_venda` (`venda_id`),
  KEY `idx_atendimentos_status` (`status`),
  CONSTRAINT `fk_atendimentos_usuario` FOREIGN KEY (`usuario_id`)
    REFERENCES `usuarios` (`id`),
  CONSTRAINT `fk_atendimentos_admin` FOREIGN KEY (`administrador_id`)
    REFERENCES `administradores` (`id`),
  CONSTRAINT `fk_atendimentos_reserva` FOREIGN KEY (`reserva_id`)
    REFERENCES `reservas` (`id`),
  CONSTRAINT `fk_atendimentos_venda` FOREIGN KEY (`venda_id`)
    REFERENCES `vendas` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  VISÕES PARA RELATÓRIOS
--  receita = total da operação SOMENTE se o pagamento está 'aprovado'.
--  Cancelada, recusada, estornada ou pendente => receita 0.
--  lucro   = receita - custo (só quando há receita).
-- ------------------------------------------------------------
CREATE VIEW `vw_operacoes` AS
SELECT
  'locacao'                        AS tipo,
  r.id                             AS operacao_id,
  r.codigo                         AS codigo,
  r.usuario_id                     AS usuario_id,
  DATE(r.criada_em)                AS data_operacao,
  r.status                         AS status_operacao,
  r.total                          AS valor_total,
  r.custo_operacional              AS custo,
  p.metodo                         AS metodo_pagamento,
  p.status                         AS status_pagamento,
  CASE WHEN p.status = 'aprovado' THEN r.total ELSE 0 END                      AS receita,
  CASE WHEN p.status = 'aprovado' THEN r.total - r.custo_operacional ELSE 0 END AS lucro
FROM reservas r
LEFT JOIN pagamentos p ON p.reserva_id = r.id
UNION ALL
SELECT
  'venda'                          AS tipo,
  v.id                             AS operacao_id,
  v.codigo                         AS codigo,
  v.usuario_id                     AS usuario_id,
  DATE(v.criada_em)                AS data_operacao,
  v.status                         AS status_operacao,
  v.total                          AS valor_total,
  v.custo_total                    AS custo,
  p.metodo                         AS metodo_pagamento,
  p.status                         AS status_pagamento,
  CASE WHEN p.status = 'aprovado' THEN v.total ELSE 0 END                      AS receita,
  CASE WHEN p.status = 'aprovado' THEN v.total - v.custo_total ELSE 0 END       AS lucro
FROM vendas v
LEFT JOIN pagamentos p ON p.venda_id = v.id;

CREATE VIEW `vw_resumo_mensal` AS
SELECT
  DATE_FORMAT(data_operacao, '%Y-%m')                                  AS mes,
  COUNT(*)                                                             AS operacoes,
  SUM(CASE WHEN tipo = 'locacao' THEN 1 ELSE 0 END)                    AS locacoes,
  SUM(CASE WHEN tipo = 'venda' THEN 1 ELSE 0 END)                      AS vendas,
  SUM(CASE WHEN status_operacao = 'cancelada' THEN 1 ELSE 0 END)       AS canceladas,
  SUM(receita)                                                         AS receita,
  SUM(CASE WHEN receita > 0 THEN custo ELSE 0 END)                     AS custos,
  SUM(lucro)                                                           AS lucro
FROM vw_operacoes
GROUP BY DATE_FORMAT(data_operacao, '%Y-%m');
