-- ============================================================
--  FLUXO - 04_atualizar_banco_ja_importado.sql
--
--  Use SOMENTE se você já importou o 01 e o 02 ANTES desta versão
--  e não quer reimportar tudo. Ele faz dois ajustes que o site precisa:
--    0) (novo) acerta o nome de 3 equipamentos para ficar igual ao do site;
--    1) cria a coluna "cidade" (o perfil do site tem esse campo);
--    2) o CPF deixa de ser único (o site salva o CPF digitado no
--       pagamento, que pode ser o mesmo em duas contas de teste).
--
--  Se você preferir, é só reimportar o 01_estrutura.sql e o
--  02_dados_iniciais.sql desta pasta: já vêm com esses ajustes.
--
--  Rode na aba SQL do phpMyAdmin com o banco "fluxo" selecionado.
--  Rodar duas vezes dá erro "Duplicate column", é só ignorar.
-- ============================================================

USE `fluxo`;

ALTER TABLE `usuarios` ADD COLUMN `cidade` VARCHAR(80) NULL AFTER `cpf`;
ALTER TABLE `usuarios` DROP INDEX `uq_usuarios_cpf`;
ALTER TABLE `usuarios` ADD KEY `idx_usuarios_cpf` (`cpf`);

-- Nomes iguais aos exibidos no site (só maiúsculas/minúsculas mudam).
UPDATE `equipamentos` SET `nome` = 'Stand Up Paddle'    WHERE `slug` = 'sup';
UPDATE `equipamentos` SET `nome` = 'Bola de Futebol'    WHERE `slug` = 'bola';
UPDATE `equipamentos` SET `nome` = 'Barraca de Camping' WHERE `slug` = 'barraca';
