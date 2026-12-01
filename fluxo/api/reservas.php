<?php
/* ==========================================================
   POST api/reservas.php   { "acao": "criar" | "cancelar", ... }

   criar:    grava a reserva + itens + pagamento (estoque e preços
             são conferidos AQUI, no servidor, não no navegador).
   cancelar: cancela uma reserva AGENDADA da própria pessoa.
========================================================== */

require __DIR__ . '/nucleo.php';

exigirPost();

$usuario = exigirLogin();
$dados = corpo();
$acao = (string) ($dados['acao'] ?? '');
$pdo = db();
$uid = (int) $usuario['id'];

sincronizarStatus($pdo);

/* ============================================================
   CRIAR RESERVA
============================================================ */
if ($acao === 'criar') {

    $cfg = config();
    $taxa = (float) $cfg['taxa_servico'];
    $qtdMaxima = (int) $cfg['quantidade_maxima'];

    $retirada = $dados['retirada'] ?? '';
    $devolucao = $dados['devolucao'] ?? '';
    $metodo = (string) ($dados['metodo'] ?? '');

    if (!dataValida($retirada) || !dataValida($devolucao)) {
        falhar('datas', 'Datas inválidas.');
    }
    if ($retirada < hoje()) {
        falhar('data_passada', 'A data de retirada já passou. Escolha outras datas.');
    }

    $dias = diasEntre($retirada, $devolucao);

    if ($dias < 1 || $dias > 365) {
        falhar('datas', 'A devolução deve ser depois da retirada.');
    }
    if (!in_array($metodo, ['cartao', 'pix', 'boleto'], true)) {
        falhar('metodo', 'Escolha uma forma de pagamento.');
    }

    // Unidades de retirada e devolução (o site manda o nome).
    $unidades = [];

    foreach ($pdo->query('SELECT id, nome FROM unidades_fisicas WHERE ativa = 1')->fetchAll() as $un) {
        $unidades[$un['nome']] = (int) $un['id'];
    }

    $nomeRet = (string) ($dados['unidadeRetirada'] ?? '');
    $nomeDev = (string) ($dados['unidadeDevolucao'] ?? '');

    if (!isset($unidades[$nomeRet]) || !isset($unidades[$nomeDev])) {
        falhar('unidade', 'Escolha as unidades de retirada e devolução.');
    }

    // Itens: { id, quantidade, precoDia }
    $itensRecebidos = $dados['itens'] ?? [];

    if (!is_array($itensRecebidos) || !$itensRecebidos || count($itensRecebidos) > 20) {
        falhar('itens', 'Selecione pelo menos um equipamento.');
    }

    foreach ($itensRecebidos as $item) {
        if (!is_array($item)) {
            falhar('itens', 'Itens inválidos na reserva.');
        }
    }

    $pdo->beginTransaction();

    try {
        $slugs = [];

        foreach ($itensRecebidos as $item) {
            $slugs[] = (string) ($item['id'] ?? '');
        }

        $slugs = array_values(array_unique($slugs));
        $marcas = implode(',', array_fill(0, count($slugs), '?'));

        // FOR UPDATE: duas pessoas reservando o mesmo item ao mesmo tempo ficam em fila.
        $st = $pdo->prepare(
            "SELECT id, slug, nome, custo_aquisicao FROM equipamentos
              WHERE ativo = 1 AND slug IN ($marcas) FOR UPDATE"
        );
        $st->execute($slugs);

        $equipamentos = [];

        foreach ($st->fetchAll() as $e) {
            $equipamentos[$e['slug']] = $e;
        }

        $frota = frotaPorSlug($pdo);
        $linhas = [];
        $usados = [];
        $subtotal = 0.0;
        $custo = 12.0; // logística da operação

        foreach ($itensRecebidos as $item) {
            $slug = (string) ($item['id'] ?? '');
            $qtd = (int) ($item['quantidade'] ?? 1);
            $precoDia = round((float) ($item['precoDia'] ?? 0), 2);

            if (!isset($equipamentos[$slug]) || isset($usados[$slug])) {
                throw new RegraDeNegocio('itens|Equipamento inválido na reserva.');
            }

            $usados[$slug] = true;
            $eq = $equipamentos[$slug];
            $limite = min($qtdMaxima, $frota[$slug] ?? 0);

            if ($qtd < 1 || $qtd > $limite) {
                throw new RegraDeNegocio('quantidade|Quantidade indisponível para ' . $eq['nome'] . '.');
            }

            // O preço da diária precisa ser um dos preços cadastrados no banco.
            $st = $pdo->prepare('SELECT valor_diaria FROM equipamento_precos WHERE equipamento_id = :e');
            $st->execute([':e' => $eq['id']]);
            $precoValido = false;

            foreach ($st->fetchAll() as $p) {
                if (abs((float) $p['valor_diaria'] - $precoDia) < 0.005) {
                    $precoValido = true;
                }
            }

            if (!$precoValido) {
                throw new RegraDeNegocio('preco|O preço de ' . $eq['nome'] . ' mudou. Volte e refaça a reserva.');
            }

            // Estoque: dia a dia, retirada e devolução contam como dia ocupado.
            $st = $pdo->prepare(
                "SELECT r.data_retirada AS ini, r.data_devolucao AS fim, i.quantidade AS qtd
                   FROM reserva_itens i
                   JOIN reservas r ON r.id = i.reserva_id AND r.status NOT IN ('cancelada', 'concluida')
                  WHERE i.equipamento_id = :e
                    AND r.data_retirada <= :dev AND r.data_devolucao >= :ret"
            );
            $st->execute([':e' => $eq['id'], ':dev' => $devolucao, ':ret' => $retirada]);
            $existentes = $st->fetchAll();

            for ($dia = $retirada; $dia <= $devolucao; $dia = date('Y-m-d', strtotime($dia . ' +1 day'))) {
                $emUso = 0;

                foreach ($existentes as $x) {
                    if ($dia >= $x['ini'] && $dia <= $x['fim']) {
                        $emUso += (int) $x['qtd'];
                    }
                }

                if ($emUso + $qtd > ($frota[$slug] ?? 0)) {
                    throw new RegraDeNegocio(
                        'sem_estoque|' . $eq['nome'] . ' não tem unidades suficientes nesse período. Escolha outras datas.'
                    );
                }
            }

            $totalItem = round($precoDia * $qtd * $dias, 2);
            $subtotal += $totalItem;

            // Custo estimado: limpeza + depreciação/manutenção por dia de uso.
            $custo += $qtd * (8.0 + ((float) $eq['custo_aquisicao'] / 150.0) * $dias);

            $linhas[] = [
                'equipamento_id' => (int) $eq['id'],
                'quantidade'     => $qtd,
                'preco_dia'      => $precoDia,
                'total_item'     => $totalItem,
            ];
        }

        $subtotal = round($subtotal, 2);
        $total = round($subtotal + $taxa, 2);
        $custo = round($custo, 2);
        $status = $retirada <= hoje() ? 'em_andamento' : 'agendada';

        // Código único no formato FLX-AAMMDD-0000.
        $codigo = null;

        for ($i = 0; $i < 20 && $codigo === null; $i++) {
            $tentativa = 'FLX-' . date('ymd') . '-' . random_int(1000, 9999);
            $st = $pdo->prepare('SELECT 1 FROM reservas WHERE codigo = :c');
            $st->execute([':c' => $tentativa]);

            if (!$st->fetch()) {
                $codigo = $tentativa;
            }
        }

        if ($codigo === null) {
            throw new RegraDeNegocio('codigo|Não foi possível gerar o código da reserva. Tente de novo.');
        }

        $agora = agora();

        $pdo->prepare(
            "INSERT INTO reservas
               (codigo, usuario_id, unidade_retirada_id, unidade_devolucao_id, data_retirada, data_devolucao,
                dias, subtotal, taxa_servico, desconto, total, custo_operacional, status, criada_em)
             VALUES (:cod, :u, :ur, :ud, :ret, :dev, :dias, :sub, :taxa, 0, :total, :custo, :status, :criada)"
        )->execute([
            ':cod'    => $codigo,
            ':u'      => $uid,
            ':ur'     => $unidades[$nomeRet],
            ':ud'     => $unidades[$nomeDev],
            ':ret'    => $retirada,
            ':dev'    => $devolucao,
            ':dias'   => $dias,
            ':sub'    => $subtotal,
            ':taxa'   => $taxa,
            ':total'  => $total,
            ':custo'  => $custo,
            ':status' => $status,
            ':criada' => $agora,
        ]);

        $reservaId = (int) $pdo->lastInsertId();

        $insItem = $pdo->prepare(
            'INSERT INTO reserva_itens (reserva_id, equipamento_id, quantidade, preco_dia, total_item)
             VALUES (:r, :e, :q, :p, :t)'
        );

        foreach ($linhas as $l) {
            $insItem->execute([
                ':r' => $reservaId,
                ':e' => $l['equipamento_id'],
                ':q' => $l['quantidade'],
                ':p' => $l['preco_dia'],
                ':t' => $l['total_item'],
            ]);
        }

        // Pagamento. O site simula a cobrança: cartão e Pix entram como aprovados;
        // o boleto fica pendente (só vira receita quando for pago).
        // Os dados do cartão NUNCA vêm para o servidor.
        $aprovado = $metodo !== 'boleto';

        $pdo->prepare(
            'INSERT INTO pagamentos (reserva_id, metodo, valor, status, codigo_transacao, criado_em, pago_em)
             VALUES (:r, :m, :v, :s, :t, :c, :p)'
        )->execute([
            ':r' => $reservaId,
            ':m' => $metodo,
            ':v' => $total,
            ':s' => $aprovado ? 'aprovado' : 'pendente',
            ':t' => strtoupper(substr($metodo, 0, 3)) . '-' . date('Ymd') . '-' . random_int(100000, 999999) .
                    '-' . $reservaId,
            ':c' => $agora,
            ':p' => $aprovado ? $agora : null,
        ]);

        // Telefone e CPF do titular ficam na conta para preencher da próxima vez.
        $campos = [];
        $params = [':id' => $uid];

        foreach (['telefone' => 20, 'cpf' => 14] as $campo => $max) {
            if (isset($dados[$campo]) && is_string($dados[$campo])) {
                $valor = trim($dados[$campo]);

                if ($valor !== '' && strlen($valor) <= $max) {
                    $campos[] = $campo . ' = :' . $campo;
                    $params[':' . $campo] = $valor;
                }
            }
        }

        if ($campos) {
            $pdo->prepare('UPDATE usuarios SET ' . implode(', ', $campos) . ' WHERE id = :id')
                ->execute($params);
        }

        $pdo->commit();
    } catch (RegraDeNegocio $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $partes = explode('|', $e->getMessage(), 2);
        falhar($partes[0], $partes[1] ?? 'Não foi possível concluir a reserva.', 409);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }

    $reservas = reservasDoUsuario($pdo, $uid, $usuario['email'], $codigo);

    responder([
        'ok'      => true,
        'reserva' => $reservas[0] ?? null,
    ]);
}

/* ============================================================
   CANCELAR RESERVA (só as agendadas)
============================================================ */
if ($acao === 'cancelar') {
    $codigo = (string) ($dados['codigo'] ?? '');

    $st = $pdo->prepare('SELECT id, status FROM reservas WHERE codigo = :c AND usuario_id = :u');
    $st->execute([':c' => $codigo, ':u' => $uid]);
    $r = $st->fetch();

    if (!$r) {
        falhar('reserva', 'Reserva não encontrada.', 404);
    }
    if ($r['status'] === 'cancelada') {
        falhar('ja_cancelada', 'Esta reserva já foi cancelada.', 409);
    }
    if ($r['status'] !== 'agendada') {
        falhar('nao_cancelavel', 'Só é possível cancelar reservas agendadas.', 409);
    }

    $pdo->beginTransaction();
    cancelarReservaNoBanco($pdo, (int) $r['id']);
    $pdo->commit();

    $reservas = reservasDoUsuario($pdo, $uid, $usuario['email'], $codigo);

    responder(['ok' => true, 'reserva' => $reservas[0] ?? null]);
}

falhar('acao', 'Ação desconhecida.', 400);
