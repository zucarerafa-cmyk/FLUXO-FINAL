-- ============================================================
--  FLUXO - 03_consultas_verificacao.sql
--  Rode estas consultas na aba "SQL" do phpMyAdmin (banco "fluxo")
--  para conferir se a importação deu certo.
--  O resultado esperado está no comentário de cada consulta.
-- ============================================================

USE `fluxo`;

-- 1) Quantidade de registros por tabela
--    esperado: categorias 4 | unidades_fisicas 4 | equipamentos 16 | equipamento_precos 64
--              estoque 64 | usuarios 12 | administradores 1 | reservas 67 | vendas 33
--              pagamentos 100 | atendimentos 26 | favoritos 35
SELECT 'categorias' AS tabela, COUNT(*) AS registros FROM categorias
UNION ALL SELECT 'unidades_fisicas', COUNT(*) FROM unidades_fisicas
UNION ALL SELECT 'equipamentos', COUNT(*) FROM equipamentos
UNION ALL SELECT 'equipamento_precos', COUNT(*) FROM equipamento_precos
UNION ALL SELECT 'estoque', COUNT(*) FROM estoque
UNION ALL SELECT 'usuarios', COUNT(*) FROM usuarios
UNION ALL SELECT 'administradores', COUNT(*) FROM administradores
UNION ALL SELECT 'reservas', COUNT(*) FROM reservas
UNION ALL SELECT 'vendas', COUNT(*) FROM vendas
UNION ALL SELECT 'pagamentos', COUNT(*) FROM pagamentos
UNION ALL SELECT 'atendimentos', COUNT(*) FROM atendimentos
UNION ALL SELECT 'favoritos', COUNT(*) FROM favoritos;

-- 2) Resumo por mês (6 meses, junho a novembro de 2026; 100 operações no total)
--    receita = só pagamentos aprovados; canceladas não entram.
SELECT * FROM vw_resumo_mensal ORDER BY mes;

-- 3) Status das operações e dos pagamentos
SELECT 'locacao' AS tipo, status, COUNT(*) AS qtd FROM reservas GROUP BY status
UNION ALL
SELECT 'venda', status, COUNT(*) FROM vendas GROUP BY status;

SELECT status, metodo, COUNT(*) AS qtd, SUM(valor) AS valor_total
FROM pagamentos GROUP BY status, metodo ORDER BY status, metodo;

-- 4) PROVA: cancelamentos não geram receita
--    esperado: 0 linhas
SELECT *
FROM vw_operacoes
WHERE status_operacao = 'cancelada' AND receita > 0;

--    esperado: receita 0.00 em todas as canceladas (e o valor que deixou de entrar)
SELECT COUNT(*) AS canceladas, SUM(valor_total) AS valor_cancelado, SUM(receita) AS receita_gerada
FROM vw_operacoes
WHERE status_operacao = 'cancelada';

-- 5) Receita, custo e lucro total
SELECT SUM(receita) AS receita,
       SUM(CASE WHEN receita > 0 THEN custo ELSE 0 END) AS custo,
       SUM(lucro) AS lucro
FROM vw_operacoes;

-- 6) Equipamentos mais alugados (sem contar reservas canceladas)
SELECT e.nome, SUM(ri.quantidade) AS unidades_alugadas, SUM(ri.total_item) AS faturamento_bruto
FROM reserva_itens ri
JOIN reservas r      ON r.id = ri.reserva_id AND r.status <> 'cancelada'
JOIN equipamentos e  ON e.id = ri.equipamento_id
GROUP BY e.id, e.nome
ORDER BY unidades_alugadas DESC, e.nome;

-- 7) Melhores clientes (receita aprovada)
SELECT u.nome, COUNT(*) AS operacoes, SUM(o.receita) AS total_gasto
FROM vw_operacoes o
JOIN usuarios u ON u.id = o.usuario_id
GROUP BY u.id, u.nome
ORDER BY total_gasto DESC;

-- 8) Estoque total de cada equipamento (soma das 4 unidades)
SELECT e.slug, e.nome, SUM(s.quantidade_locacao) AS frota_locacao, SUM(s.quantidade_venda) AS para_venda
FROM estoque s
JOIN equipamentos e ON e.id = s.equipamento_id
GROUP BY e.id, e.slug, e.nome
ORDER BY e.id;

-- 9) Disponibilidade de HOJE por equipamento (frota - reservas em andamento hoje)
--    Retirada e devolução contam como dia ocupado, igual ao estoque.js.
SELECT e.nome,
       SUM(s.quantidade_locacao) AS frota,
       COALESCE((SELECT SUM(ri.quantidade)
                 FROM reserva_itens ri
                 JOIN reservas r ON r.id = ri.reserva_id
                 WHERE ri.equipamento_id = e.id
                   AND r.status <> 'cancelada'
                   AND CURDATE() BETWEEN r.data_retirada AND r.data_devolucao), 0) AS ocupadas_hoje
FROM equipamentos e
JOIN estoque s ON s.equipamento_id = e.id
GROUP BY e.id, e.nome
ORDER BY e.id;

-- 10) Atendimentos por status e canal
SELECT status, canal, COUNT(*) AS qtd FROM atendimentos GROUP BY status, canal ORDER BY status, canal;
