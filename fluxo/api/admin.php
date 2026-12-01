<?php
/* ==========================================================
   POST api/admin.php   { "acao": "...", ... }

   API do painel administrativo (admin.html). Só funciona para
   quem entrou com uma conta da tabela "administradores".

   Ações: entrar, sair, sessao, painel, reservas_listar, reserva_detalhe, reserva_acao,
          estoque_listar, estoque_salvar, clientes_listar, cliente_detalhe,
          cliente_status, financeiro, operacoes_listar, pagamento_acao,
          opcoes, venda_criar, venda_acao
========================================================== */

require __DIR__ . '/nucleo.php';

exigirPost();

$dados = corpo();
$acao = (string) ($dados['acao'] ?? '');
$pdo = db();

/* ============================================================
   FUNÇÕES AUXILIARES
============================================================ */

function adminParaCliente(array $a): array
{
    return ['nome' => $a['nome'], 'email' => $a['email'], 'cargo' => $a['cargo']];
}

function numeroInt($valor, int $min, int $max): int
{
    $n = (int) $valor;

    return max($min, min($max, $n));
}

// Período do filtro: datas "de" e "ate" ou um atalho (30d, 90d, 6m, 12m, tudo).
function resolverPeriodo(array $dados): array
{
    $de = $dados['de'] ?? '';
    $ate = $dados['ate'] ?? '';

    if (dataValida($de) && dataValida($ate) && $de <= $ate) {
        return [$de, $ate];
    }

    $hoje = hoje();

    switch ((string) ($dados['periodo'] ?? '6m')) {
        case '30d':
            return [date('Y-m-d', strtotime($hoje . ' -29 days')), $hoje];
        case '90d':
            return [date('Y-m-d', strtotime($hoje . ' -89 days')), $hoje];
        case '12m':
            return [date('Y-m-01', strtotime($hoje . ' first day of -11 months')), $hoje];
        case 'tudo':
            return ['2000-01-01', '2099-12-31'];
        case '6m':
        default:
            return [date('Y-m-01', strtotime($hoje . ' first day of -5 months')), $hoje];
    }
}

// Texto para LIKE sem deixar "%" e "_" digitados virarem curinga.
function padraoLike(string $busca): string
{
    return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($busca)) . '%';
}

function paginacao(array $dados, int $padrao = 15): array
{
    $pagina = numeroInt($dados['pagina'] ?? 1, 1, 100000);
    $por = numeroInt($dados['por_pagina'] ?? $padrao, 5, 100);

    return [$pagina, $por, ($pagina - 1) * $por];
}

function dinheiro($valor): float
{
    return round((float) $valor, 2);
}

/* ---------- reservas ---------- */

// Linhas de reservas já com cliente, unidades, pagamento e itens.
function reservasAdmin(PDO $pdo, string $where, array $params, string $limite = ''): array
{
    $sql = "SELECT r.id, r.codigo, r.status, r.data_retirada, r.data_devolucao, r.dias, r.subtotal,
                   r.taxa_servico, r.desconto, r.total, r.custo_operacional, r.criada_em, r.cancelada_em,
                   u.id AS cliente_id, u.nome AS cliente, u.email AS email, u.telefone AS telefone,
                   ur.nome AS un_retirada, ud.nome AS un_devolucao,
                   p.metodo AS pag_metodo, p.status AS pag_status, p.codigo_transacao AS pag_transacao,
                   p.pago_em AS pag_pago_em, p.estornado_em AS pag_estornado_em
              FROM reservas r
              JOIN usuarios u ON u.id = r.usuario_id
              JOIN unidades_fisicas ur ON ur.id = r.unidade_retirada_id
              JOIN unidades_fisicas ud ON ud.id = r.unidade_devolucao_id
              LEFT JOIN pagamentos p ON p.reserva_id = r.id
             WHERE $where
             ORDER BY r.criada_em DESC, r.id DESC $limite";

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $linhas = $st->fetchAll();

    if (!$linhas) {
        return [];
    }

    $ids = array_map(function ($l) {
        return (int) $l['id'];
    }, $linhas);
    $marcas = implode(',', array_fill(0, count($ids), '?'));

    $st = $pdo->prepare(
        "SELECT i.reserva_id, e.nome, i.quantidade, i.preco_dia, i.total_item
           FROM reserva_itens i
           JOIN equipamentos e ON e.id = i.equipamento_id
          WHERE i.reserva_id IN ($marcas)
          ORDER BY i.id"
    );
    $st->execute($ids);

    $itens = [];

    foreach ($st->fetchAll() as $i) {
        $itens[(int) $i['reserva_id']][] = [
            'nome'       => $i['nome'],
            'quantidade' => (int) $i['quantidade'],
            'preco_dia'  => dinheiro($i['preco_dia']),
            'total'      => dinheiro($i['total_item']),
        ];
    }

    $saida = [];

    foreach ($linhas as $l) {
        $total = dinheiro($l['total']);
        $custo = dinheiro($l['custo_operacional']);
        $pago = $l['pag_status'] === 'aprovado';

        $saida[] = [
            'id'          => (int) $l['id'],
            'codigo'      => $l['codigo'],
            'status'      => $l['status'],
            'retirada'    => $l['data_retirada'],
            'devolucao'   => $l['data_devolucao'],
            'dias'        => (int) $l['dias'],
            'subtotal'    => dinheiro($l['subtotal']),
            'taxa'        => dinheiro($l['taxa_servico']),
            'desconto'    => dinheiro($l['desconto']),
            'total'       => $total,
            'custo'       => $custo,
            'lucro'       => $pago ? round($total - $custo, 2) : 0.0,
            'criada_em'   => $l['criada_em'],
            'cancelada_em' => $l['cancelada_em'],
            'cliente'     => ['id' => (int) $l['cliente_id'], 'nome' => $l['cliente'],
                              'email' => $l['email'], 'telefone' => $l['telefone']],
            'un_retirada' => $l['un_retirada'],
            'un_devolucao' => $l['un_devolucao'],
            'pagamento'   => [
                'metodo'     => $l['pag_metodo'],
                'status'     => $l['pag_status'],
                'transacao'  => $l['pag_transacao'],
                'pago_em'    => $l['pag_pago_em'],
                'estornado_em' => $l['pag_estornado_em'],
            ],
            'itens'       => $itens[(int) $l['id']] ?? [],
        ];
    }

    return $saida;
}

/* ---------- financeiro ---------- */

// A "receita" só existe quando o pagamento está aprovado (vw_operacoes cuida disso).
function resumoFinanceiro(PDO $pdo, string $de, string $ate): array
{
    $p = [':de' => $de, ':ate' => $ate];

    $st = $pdo->prepare(
        "SELECT COUNT(*) AS operacoes,
                COALESCE(SUM(CASE WHEN tipo = 'locacao' THEN 1 ELSE 0 END), 0) AS locacoes,
                COALESCE(SUM(CASE WHEN tipo = 'venda' THEN 1 ELSE 0 END), 0) AS vendas,
                COALESCE(SUM(CASE WHEN status_operacao = 'cancelada' THEN 1 ELSE 0 END), 0) AS canceladas,
                COALESCE(SUM(CASE WHEN receita > 0 THEN 1 ELSE 0 END), 0) AS pagas,
                COALESCE(SUM(receita), 0) AS receita,
                COALESCE(SUM(CASE WHEN receita > 0 THEN custo ELSE 0 END), 0) AS custo,
                COALESCE(SUM(lucro), 0) AS lucro,
                COALESCE(SUM(CASE WHEN status_pagamento = 'pendente' AND status_operacao <> 'cancelada'
                                  THEN valor_total ELSE 0 END), 0) AS a_receber,
                COALESCE(SUM(CASE WHEN status_operacao = 'cancelada' OR status_pagamento = 'estornado'
                                  THEN valor_total ELSE 0 END), 0) AS nao_gerou_receita,
                COALESCE(SUM(CASE WHEN tipo = 'locacao' THEN receita ELSE 0 END), 0) AS receita_locacoes,
                COALESCE(SUM(CASE WHEN tipo = 'venda' THEN receita ELSE 0 END), 0) AS receita_vendas
           FROM vw_operacoes
          WHERE data_operacao BETWEEN :de AND :ate"
    );
    $st->execute($p);
    $k = $st->fetch();

    $receita = dinheiro($k['receita']);
    $lucro = dinheiro($k['lucro']);
    $pagas = (int) $k['pagas'];

    $resumo = [
        'operacoes'         => (int) $k['operacoes'],
        'locacoes'          => (int) $k['locacoes'],
        'vendas'            => (int) $k['vendas'],
        'canceladas'        => (int) $k['canceladas'],
        'pagas'             => $pagas,
        'receita'           => $receita,
        'custo'             => dinheiro($k['custo']),
        'lucro'             => $lucro,
        'margem'            => $receita > 0 ? round($lucro / $receita * 100, 1) : 0.0,
        'ticket_medio'      => $pagas > 0 ? round($receita / $pagas, 2) : 0.0,
        'a_receber'         => dinheiro($k['a_receber']),
        'nao_gerou_receita' => dinheiro($k['nao_gerou_receita']),
        'receita_locacoes'  => dinheiro($k['receita_locacoes']),
        'receita_vendas'    => dinheiro($k['receita_vendas']),
    ];

    // Mês a mês
    $st = $pdo->prepare(
        "SELECT DATE_FORMAT(data_operacao, '%Y-%m') AS mes,
                COUNT(*) AS operacoes,
                COALESCE(SUM(CASE WHEN status_operacao = 'cancelada' THEN 1 ELSE 0 END), 0) AS canceladas,
                COALESCE(SUM(receita), 0) AS receita,
                COALESCE(SUM(CASE WHEN receita > 0 THEN custo ELSE 0 END), 0) AS custo,
                COALESCE(SUM(lucro), 0) AS lucro,
                COALESCE(SUM(CASE WHEN status_operacao = 'cancelada' THEN valor_total ELSE 0 END), 0) AS cancelado
           FROM vw_operacoes
          WHERE data_operacao BETWEEN :de AND :ate
          GROUP BY DATE_FORMAT(data_operacao, '%Y-%m')
          ORDER BY mes"
    );
    $st->execute($p);

    $mensal = [];

    foreach ($st->fetchAll() as $m) {
        $mensal[] = [
            'mes'        => $m['mes'],
            'operacoes'  => (int) $m['operacoes'],
            'canceladas' => (int) $m['canceladas'],
            'receita'    => dinheiro($m['receita']),
            'custo'      => dinheiro($m['custo']),
            'lucro'      => dinheiro($m['lucro']),
            'cancelado'  => dinheiro($m['cancelado']),
        ];
    }

    // Por forma de pagamento (só o que foi pago)
    $st = $pdo->prepare(
        "SELECT metodo_pagamento AS metodo, COUNT(*) AS operacoes, COALESCE(SUM(receita), 0) AS receita
           FROM vw_operacoes
          WHERE data_operacao BETWEEN :de AND :ate AND receita > 0
          GROUP BY metodo_pagamento
          ORDER BY receita DESC"
    );
    $st->execute($p);

    $metodos = [];

    foreach ($st->fetchAll() as $m) {
        $metodos[] = ['metodo' => $m['metodo'], 'operacoes' => (int) $m['operacoes'],
                      'receita' => dinheiro($m['receita'])];
    }

    // Por categoria (itens das locações pagas, sem a taxa de serviço)
    $st = $pdo->prepare(
        "SELECT c.nome AS categoria, COALESCE(SUM(ri.total_item), 0) AS receita, COALESCE(SUM(ri.quantidade), 0) AS unidades
           FROM reserva_itens ri
           JOIN reservas r ON r.id = ri.reserva_id
           JOIN pagamentos p ON p.reserva_id = r.id AND p.status = 'aprovado'
           JOIN equipamentos e ON e.id = ri.equipamento_id
           JOIN categorias c ON c.id = e.categoria_id
          WHERE DATE(r.criada_em) BETWEEN :de AND :ate
          GROUP BY c.id, c.nome
          ORDER BY receita DESC"
    );
    $st->execute($p);

    $categorias = [];

    foreach ($st->fetchAll() as $c) {
        $categorias[] = ['categoria' => $c['categoria'], 'receita' => dinheiro($c['receita']),
                         'unidades' => (int) $c['unidades']];
    }

    // Equipamentos que mais faturam
    $st = $pdo->prepare(
        "SELECT e.nome AS nome, COALESCE(SUM(ri.quantidade), 0) AS unidades, COALESCE(SUM(ri.total_item), 0) AS receita
           FROM reserva_itens ri
           JOIN reservas r ON r.id = ri.reserva_id
           JOIN pagamentos p ON p.reserva_id = r.id AND p.status = 'aprovado'
           JOIN equipamentos e ON e.id = ri.equipamento_id
          WHERE DATE(r.criada_em) BETWEEN :de AND :ate
          GROUP BY e.id, e.nome
          ORDER BY receita DESC
          LIMIT 8"
    );
    $st->execute($p);

    $top = [];

    foreach ($st->fetchAll() as $t) {
        $top[] = ['nome' => $t['nome'], 'unidades' => (int) $t['unidades'], 'receita' => dinheiro($t['receita'])];
    }

    return [
        'periodo'    => ['de' => $de, 'ate' => $ate],
        'resumo'     => $resumo,
        'mensal'     => $mensal,
        'metodos'    => $metodos,
        'categorias' => $categorias,
        'top'        => $top,
    ];
}

// Lista de operações (locações + vendas) com cliente.
function operacoesAdmin(PDO $pdo, string $where, array $params, string $limite = ''): array
{
    $st = $pdo->prepare(
        "SELECT o.tipo, o.operacao_id, o.codigo, o.data_operacao, o.status_operacao, o.valor_total, o.custo,
                o.metodo_pagamento, o.status_pagamento, o.receita, o.lucro, u.nome AS cliente
           FROM vw_operacoes o
           JOIN usuarios u ON u.id = o.usuario_id
          WHERE $where
          ORDER BY o.data_operacao DESC, o.operacao_id DESC, o.tipo $limite"
    );
    $st->execute($params);

    $saida = [];

    foreach ($st->fetchAll() as $o) {
        $saida[] = [
            'tipo'       => $o['tipo'],
            'id'         => (int) $o['operacao_id'],
            'codigo'     => $o['codigo'],
            'data'       => $o['data_operacao'],
            'cliente'    => $o['cliente'],
            'status'     => $o['status_operacao'],
            'total'      => dinheiro($o['valor_total']),
            'custo'      => dinheiro($o['custo']),
            'metodo'     => $o['metodo_pagamento'],
            'pagamento'  => $o['status_pagamento'],
            'receita'    => dinheiro($o['receita']),
            'lucro'      => dinheiro($o['lucro']),
        ];
    }

    return $saida;
}

/* ---------- estoque ---------- */

// Maior número de unidades de um equipamento reservadas num mesmo dia, de hoje em diante.
function picoDeUso(PDO $pdo, int $equipamentoId): int
{
    $st = $pdo->prepare(
        "SELECT r.data_retirada AS ini, r.data_devolucao AS fim, i.quantidade AS qtd
           FROM reserva_itens i
           JOIN reservas r ON r.id = i.reserva_id AND r.status NOT IN ('cancelada', 'concluida')
          WHERE i.equipamento_id = :e AND r.data_devolucao >= :h"
    );
    $st->execute([':e' => $equipamentoId, ':h' => hoje()]);
    $linhas = $st->fetchAll();

    $porDia = [];

    foreach ($linhas as $l) {
        $dia = max($l['ini'], hoje());

        while ($dia <= $l['fim']) {
            $porDia[$dia] = ($porDia[$dia] ?? 0) + (int) $l['qtd'];
            $dia = date('Y-m-d', strtotime($dia . ' +1 day'));
        }
    }

    return $porDia ? max($porDia) : 0;
}

/* ============================================================
   LOGIN DO ADMINISTRADOR
============================================================ */

if ($acao === 'entrar') {
    iniciarSessao();

    $email = normalizarEmail($dados['email'] ?? '');
    $senha = (string) ($dados['senha'] ?? '');

    $bloqueio = (int) ($_SESSION['admin_bloqueado_ate'] ?? 0);

    if ($bloqueio > time()) {
        falhar('muitas_tentativas', 'Muitas tentativas. Aguarde ' . ($bloqueio - time()) . ' segundos.', 429);
    }

    $st = $pdo->prepare('SELECT * FROM administradores WHERE email = :e AND ativo = 1');
    $st->execute([':e' => $email]);
    $a = $st->fetch();

    if (!$a || !conferirSenha($senha, $email, $a['senha_hash'])) {
        $_SESSION['admin_falhas'] = (int) ($_SESSION['admin_falhas'] ?? 0) + 1;

        if ($_SESSION['admin_falhas'] >= 5) {
            $_SESSION['admin_falhas'] = 0;
            $_SESSION['admin_bloqueado_ate'] = time() + 60;
        }

        falhar('credenciais', 'E-mail ou senha incorretos.', 401);
    }

    if (precisaAtualizarHash($a['senha_hash'])) {
        $pdo->prepare('UPDATE administradores SET senha_hash = :h WHERE id = :id')
            ->execute([':h' => password_hash($senha, PASSWORD_DEFAULT), ':id' => $a['id']]);
    }

    session_regenerate_id(true);
    $_SESSION = ['admin_id' => (int) $a['id']];
    enviarCookieSessao(false);

    responder(['ok' => true, 'admin' => adminParaCliente($a)]);
}

if ($acao === 'sair') {
    encerrarSessao();
    responder(['ok' => true]);
}

if ($acao === 'sessao') {
    $a = adminLogado();
    responder(['ok' => true, 'admin' => $a ? adminParaCliente($a) : null]);
}

// A partir daqui, só administrador.
$admin = exigirAdmin();
sincronizarStatus($pdo);

switch ($acao) {

    /* ============================================================
       VISÃO GERAL
    ============================================================ */
    case 'painel':
        list($de, $ate) = resolverPeriodo($dados);
        $fin = resumoFinanceiro($pdo, $de, $ate);
        $h = hoje();

        // Reservas por status no período
        $st = $pdo->prepare(
            'SELECT status, COUNT(*) AS qtd FROM reservas
              WHERE DATE(criada_em) BETWEEN :de AND :ate GROUP BY status'
        );
        $st->execute([':de' => $de, ':ate' => $ate]);

        $status = ['agendada' => 0, 'em_andamento' => 0, 'concluida' => 0, 'cancelada' => 0];

        foreach ($st->fetchAll() as $s) {
            $status[$s['status']] = (int) $s['qtd'];
        }

        // Agenda de hoje (não depende do período)
        $st = $pdo->prepare(
            "SELECT
               COALESCE(SUM(CASE WHEN data_retirada = :h1 AND status <> 'cancelada' THEN 1 ELSE 0 END), 0) AS retiradas,
               COALESCE(SUM(CASE WHEN data_devolucao = :h2 AND status <> 'cancelada' THEN 1 ELSE 0 END), 0) AS devolucoes,
               COALESCE(SUM(CASE WHEN status = 'em_andamento' THEN 1 ELSE 0 END), 0) AS em_andamento,
               COALESCE(SUM(CASE WHEN status = 'agendada' THEN 1 ELSE 0 END), 0) AS agendadas
             FROM reservas"
        );
        $st->execute([':h1' => $h, ':h2' => $h]);
        $agenda = $st->fetch();

        $st = $pdo->query("SELECT COUNT(*) FROM usuarios WHERE ativo = 1 AND email NOT LIKE 'excluido-%'");
        $clientes = (int) $st->fetchColumn();

        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM usuarios WHERE DATE(criado_em) BETWEEN :de AND :ate AND email NOT LIKE 'excluido-%'"
        );
        $st->execute([':de' => $de, ':ate' => $ate]);
        $novos = (int) $st->fetchColumn();

        $recentes = reservasAdmin($pdo, '1 = 1', [], 'LIMIT 6');

        responder([
            'ok'        => true,
            'financeiro' => $fin,
            'status'    => $status,
            'agenda'    => [
                'retiradas'    => (int) $agenda['retiradas'],
                'devolucoes'   => (int) $agenda['devolucoes'],
                'em_andamento' => (int) $agenda['em_andamento'],
                'agendadas'    => (int) $agenda['agendadas'],
            ],
            'clientes'  => ['total' => $clientes, 'novos' => $novos],
            'recentes'  => $recentes,
        ]);
        break;

    /* ============================================================
       RESERVAS
    ============================================================ */
    case 'reservas_listar':
        $where = ['1 = 1'];
        $params = [];
        $statusFiltro = (string) ($dados['status'] ?? '');
        $pagFiltro = (string) ($dados['pagamento'] ?? '');
        $busca = trim((string) ($dados['busca'] ?? ''));
        $agendaFiltro = (string) ($dados['agenda'] ?? '');

        if (in_array($statusFiltro, ['agendada', 'em_andamento', 'concluida', 'cancelada'], true)) {
            $where[] = 'r.status = :st';
            $params[':st'] = $statusFiltro;
        }

        if (in_array($pagFiltro, ['pendente', 'aprovado', 'recusado', 'cancelado', 'estornado'], true)) {
            $where[] = 'p.status = :ps';
            $params[':ps'] = $pagFiltro;
        }

        if ($busca !== '') {
            $like = padraoLike($busca);
            $where[] = "(r.codigo LIKE :b1 ESCAPE '!' OR u.nome LIKE :b2 ESCAPE '!' OR u.email LIKE :b3 ESCAPE '!')";
            $params[':b1'] = $like;
            $params[':b2'] = $like;
            $params[':b3'] = $like;
        }

        if (dataValida($dados['de'] ?? '')) {
            $where[] = 'DATE(r.criada_em) >= :de';
            $params[':de'] = $dados['de'];
        }

        if (dataValida($dados['ate'] ?? '')) {
            $where[] = 'DATE(r.criada_em) <= :ate';
            $params[':ate'] = $dados['ate'];
        }

        if ($agendaFiltro === 'retiradas_hoje') {
            $where[] = "r.data_retirada = :hr AND r.status <> 'cancelada'";
            $params[':hr'] = hoje();
        } elseif ($agendaFiltro === 'devolucoes_hoje') {
            $where[] = "r.data_devolucao = :hd AND r.status <> 'cancelada'";
            $params[':hd'] = hoje();
        }

        $condicao = implode(' AND ', $where);

        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM reservas r
               JOIN usuarios u ON u.id = r.usuario_id
               LEFT JOIN pagamentos p ON p.reserva_id = r.id
              WHERE $condicao"
        );
        $st->execute($params);
        $total = (int) $st->fetchColumn();

        list($pagina, $por, $offset) = paginacao($dados);
        $linhas = reservasAdmin($pdo, $condicao, $params, 'LIMIT ' . $por . ' OFFSET ' . $offset);

        $contagens = ['agendada' => 0, 'em_andamento' => 0, 'concluida' => 0, 'cancelada' => 0];

        foreach ($pdo->query('SELECT status, COUNT(*) AS qtd FROM reservas GROUP BY status')->fetchAll() as $c) {
            $contagens[$c['status']] = (int) $c['qtd'];
        }

        responder([
            'ok'        => true,
            'reservas'  => $linhas,
            'total'     => $total,
            'pagina'    => $pagina,
            'por_pagina' => $por,
            'contagens' => $contagens,
        ]);
        break;

    case 'reserva_detalhe':
        $linhas = reservasAdmin($pdo, 'r.id = :id', [':id' => (int) ($dados['id'] ?? 0)]);

        if (!$linhas) {
            falhar('reserva', 'Reserva não encontrada.', 404);
        }

        responder(['ok' => true, 'reserva' => $linhas[0]]);
        break;

    case 'reserva_acao':
        $id = (int) ($dados['id'] ?? 0);
        $tarefa = (string) ($dados['tarefa'] ?? '');

        $st = $pdo->prepare('SELECT id, status FROM reservas WHERE id = :id');
        $st->execute([':id' => $id]);
        $r = $st->fetch();

        if (!$r) {
            falhar('reserva', 'Reserva não encontrada.', 404);
        }

        if ($tarefa === 'retirar') {
            if ($r['status'] !== 'agendada') {
                falhar('status', 'Só reservas agendadas podem ser marcadas como retiradas.', 409);
            }

            $pdo->prepare("UPDATE reservas SET status = 'em_andamento' WHERE id = :id")->execute([':id' => $id]);
        } elseif ($tarefa === 'concluir') {
            if ($r['status'] !== 'em_andamento') {
                falhar('status', 'Só reservas em andamento podem ser concluídas.', 409);
            }

            $pdo->prepare("UPDATE reservas SET status = 'concluida' WHERE id = :id")->execute([':id' => $id]);
        } elseif ($tarefa === 'cancelar') {
            if ($r['status'] !== 'agendada') {
                falhar('status', 'Só reservas agendadas podem ser canceladas.', 409);
            }

            $pdo->beginTransaction();
            cancelarReservaNoBanco($pdo, $id);
            $pdo->commit();
        } else {
            falhar('tarefa', 'Ação desconhecida.', 400);
        }

        $linhas = reservasAdmin($pdo, 'r.id = :id', [':id' => $id]);
        responder(['ok' => true, 'reserva' => $linhas[0] ?? null]);
        break;

    /* ============================================================
       ESTOQUE
    ============================================================ */
    case 'estoque_listar':
        $unidades = [];

        foreach ($pdo->query('SELECT id, nome FROM unidades_fisicas WHERE ativa = 1 ORDER BY id')->fetchAll() as $u) {
            $unidades[] = ['id' => (int) $u['id'], 'nome' => $u['nome']];
        }

        $st = $pdo->prepare(
            "SELECT i.equipamento_id, COALESCE(SUM(i.quantidade), 0) AS qtd
               FROM reserva_itens i
               JOIN reservas r ON r.id = i.reserva_id AND r.status NOT IN ('cancelada', 'concluida')
              WHERE r.data_retirada <= :h1 AND r.data_devolucao >= :h2
              GROUP BY i.equipamento_id"
        );
        $st->execute([':h1' => hoje(), ':h2' => hoje()]);

        $emUso = [];

        foreach ($st->fetchAll() as $l) {
            $emUso[(int) $l['equipamento_id']] = (int) $l['qtd'];
        }

        $porUnidade = [];

        foreach ($pdo->query(
            'SELECT equipamento_id, unidade_id, quantidade_locacao, quantidade_venda, estoque_minimo FROM estoque'
        )->fetchAll() as $l) {
            $porUnidade[(int) $l['equipamento_id']][(int) $l['unidade_id']] = [
                'unidade_id' => (int) $l['unidade_id'],
                'locacao'    => (int) $l['quantidade_locacao'],
                'venda'      => (int) $l['quantidade_venda'],
                'minimo'     => (int) $l['estoque_minimo'],
            ];
        }

        $equipamentos = [];
        $resumo = ['frota' => 0, 'em_uso' => 0, 'disponivel' => 0, 'esgotados' => 0, 'para_venda' => 0];

        $lista = $pdo->query(
            'SELECT e.id, e.slug, e.nome, e.imagem, e.custo_aquisicao, e.preco_venda, c.nome AS categoria
               FROM equipamentos e
               JOIN categorias c ON c.id = e.categoria_id
              WHERE e.ativo = 1
              ORDER BY c.nome, e.nome'
        )->fetchAll();

        foreach ($lista as $e) {
            $eid = (int) $e['id'];
            $linhasUn = [];
            $frota = 0;
            $venda = 0;

            foreach ($unidades as $u) {
                $x = $porUnidade[$eid][$u['id']] ?? ['unidade_id' => $u['id'], 'locacao' => 0, 'venda' => 0, 'minimo' => 0];
                $linhasUn[] = $x;
                $frota += $x['locacao'];
                $venda += $x['venda'];
            }

            $uso = $emUso[$eid] ?? 0;
            $disp = max(0, $frota - $uso);

            $resumo['frota'] += $frota;
            $resumo['em_uso'] += $uso;
            $resumo['disponivel'] += $disp;
            $resumo['para_venda'] += $venda;

            if ($frota > 0 && $disp === 0) {
                $resumo['esgotados']++;
            }

            $equipamentos[] = [
                'id'              => $eid,
                'slug'            => $e['slug'],
                'nome'            => $e['nome'],
                'imagem'          => $e['imagem'],
                'categoria'       => $e['categoria'],
                'custo_aquisicao' => dinheiro($e['custo_aquisicao']),
                'preco_venda'     => $e['preco_venda'] === null ? null : dinheiro($e['preco_venda']),
                'frota'           => $frota,
                'em_uso'          => $uso,
                'disponivel'      => $disp,
                'para_venda'      => $venda,
                'unidades'        => $linhasUn,
            ];
        }

        responder(['ok' => true, 'unidades' => $unidades, 'equipamentos' => $equipamentos, 'resumo' => $resumo]);
        break;

    case 'estoque_salvar':
        $eid = (int) ($dados['equipamento_id'] ?? 0);
        $linhasEnvio = $dados['unidades'] ?? [];

        $st = $pdo->prepare('SELECT id, nome FROM equipamentos WHERE id = :id AND ativo = 1');
        $st->execute([':id' => $eid]);
        $eq = $st->fetch();

        if (!$eq) {
            falhar('equipamento', 'Equipamento não encontrado.', 404);
        }
        if (!is_array($linhasEnvio) || !$linhasEnvio) {
            falhar('unidades', 'Informe as quantidades por unidade.');
        }

        $idsUnidades = [];

        foreach ($pdo->query('SELECT id FROM unidades_fisicas WHERE ativa = 1')->fetchAll() as $u) {
            $idsUnidades[(int) $u['id']] = true;
        }

        $novoTotal = 0;
        $limpas = [];

        foreach ($linhasEnvio as $l) {
            if (!is_array($l) || !isset($idsUnidades[(int) ($l['unidade_id'] ?? 0)])) {
                falhar('unidades', 'Unidade inválida.');
            }

            foreach (['locacao', 'minimo'] as $campo) {
                if (!isset($l[$campo]) || !is_numeric($l[$campo]) || $l[$campo] < 0 || $l[$campo] > 9999 ||
                    (int) $l[$campo] != $l[$campo]) {
                    falhar('quantidade', 'As quantidades devem ser números inteiros de 0 a 9999.');
                }
            }

            $limpas[] = [(int) $l['unidade_id'], (int) $l['locacao'], (int) $l['minimo']];
            $novoTotal += (int) $l['locacao'];
        }

        // Não deixa a frota ficar menor do que as reservas já feitas exigem.
        $pico = picoDeUso($pdo, $eid);

        if ($novoTotal < $pico) {
            falhar(
                'estoque_em_uso',
                'Há reservas que precisam de ' . $pico . ' unidades de ' . $eq['nome'] .
                ' no mesmo dia. A frota não pode ficar abaixo disso.',
                409
            );
        }

        $custo = $dados['custo_aquisicao'] ?? null;

        if (!is_numeric($custo) || $custo < 0 || $custo > 1000000) {
            falhar('custo', 'Informe um custo de aquisição válido.');
        }
        $pdo->beginTransaction();

        $up = $pdo->prepare(
            'INSERT INTO estoque (equipamento_id, unidade_id, quantidade_locacao, quantidade_venda, estoque_minimo)
             VALUES (:e, :u, :l, 0, :m)
             ON DUPLICATE KEY UPDATE quantidade_locacao = VALUES(quantidade_locacao),
                                     estoque_minimo = VALUES(estoque_minimo)'
        );

        foreach ($limpas as $l) {
            $up->execute([':e' => $eid, ':u' => $l[0], ':l' => $l[1], ':m' => $l[2]]);
        }

        $pdo->prepare('UPDATE equipamentos SET custo_aquisicao = :c WHERE id = :id')
            ->execute([
                ':c'  => round((float) $custo, 2),
                ':id' => $eid,
            ]);

        $pdo->commit();

        responder(['ok' => true]);
        break;

    /* ============================================================
       CLIENTES
    ============================================================ */
    case 'clientes_listar':
        $where = ["u.email NOT LIKE 'excluido-%'"];
        $params = [];
        $busca = trim((string) ($dados['busca'] ?? ''));
        $situacao = (string) ($dados['situacao'] ?? '');

        if ($busca !== '') {
            $like = padraoLike($busca);
            $where[] = "(u.nome LIKE :b1 ESCAPE '!' OR u.email LIKE :b2 ESCAPE '!' OR u.telefone LIKE :b3 ESCAPE '!' OR u.cpf LIKE :b4 ESCAPE '!')";
            $params[':b1'] = $like;
            $params[':b2'] = $like;
            $params[':b3'] = $like;
            $params[':b4'] = $like;
        }

        if ($situacao === 'ativos') {
            $where[] = 'u.ativo = 1';
        } elseif ($situacao === 'bloqueados') {
            $where[] = 'u.ativo = 0';
        }

        $condicao = implode(' AND ', $where);

        $st = $pdo->prepare("SELECT COUNT(*) FROM usuarios u WHERE $condicao");
        $st->execute($params);
        $total = (int) $st->fetchColumn();

        list($pagina, $por, $offset) = paginacao($dados);

        $st = $pdo->prepare(
            "SELECT u.id, u.nome, u.email, u.telefone, u.cpf, u.cidade, u.ativo, u.criado_em,
                    (SELECT COUNT(*) FROM reservas r WHERE r.usuario_id = u.id) AS n_reservas,
                    (SELECT COUNT(*) FROM vendas v WHERE v.usuario_id = u.id) AS n_vendas,
                    (SELECT COALESCE(SUM(p.valor), 0) FROM pagamentos p
                       JOIN reservas r ON r.id = p.reserva_id
                      WHERE r.usuario_id = u.id AND p.status = 'aprovado') AS gasto_reservas,
                    (SELECT COALESCE(SUM(p.valor), 0) FROM pagamentos p
                       JOIN vendas v ON v.id = p.venda_id
                      WHERE v.usuario_id = u.id AND p.status = 'aprovado') AS gasto_vendas,
                    (SELECT MAX(r.criada_em) FROM reservas r WHERE r.usuario_id = u.id) AS ultima_reserva
               FROM usuarios u
              WHERE $condicao
              ORDER BY u.criado_em DESC, u.id DESC
              LIMIT $por OFFSET $offset"
        );
        $st->execute($params);

        $clientes = [];

        foreach ($st->fetchAll() as $c) {
            $clientes[] = [
                'id'             => (int) $c['id'],
                'nome'           => $c['nome'],
                'email'          => $c['email'],
                'telefone'       => $c['telefone'],
                'cpf'            => $c['cpf'],
                'cidade'         => $c['cidade'],
                'ativo'          => (int) $c['ativo'] === 1,
                'criado_em'      => $c['criado_em'],
                'reservas'       => (int) $c['n_reservas'],
                'vendas'         => (int) $c['n_vendas'],
                'gasto'          => dinheiro($c['gasto_reservas'] + $c['gasto_vendas']),
                'ultima_reserva' => $c['ultima_reserva'],
            ];
        }

        $st = $pdo->query(
            "SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN ativo = 1 THEN 1 ELSE 0 END), 0) AS ativos
               FROM usuarios WHERE email NOT LIKE 'excluido-%'"
        );
        $resumo = $st->fetch();

        responder([
            'ok'        => true,
            'clientes'  => $clientes,
            'total'     => $total,
            'pagina'    => $pagina,
            'por_pagina' => $por,
            'resumo'    => ['total' => (int) $resumo['total'], 'ativos' => (int) $resumo['ativos']],
        ]);
        break;

    case 'cliente_detalhe':
        $id = (int) ($dados['id'] ?? 0);

        $st = $pdo->prepare('SELECT * FROM usuarios WHERE id = :id');
        $st->execute([':id' => $id]);
        $u = $st->fetch();

        if (!$u) {
            falhar('cliente', 'Cliente não encontrado.', 404);
        }

        $reservas = reservasAdmin($pdo, 'r.usuario_id = :u', [':u' => $id], 'LIMIT 50');

        $st = $pdo->prepare(
            "SELECT o.codigo, o.data_operacao, o.status_operacao, o.valor_total, o.status_pagamento
               FROM vw_operacoes o WHERE o.usuario_id = :u AND o.tipo = 'venda'
              ORDER BY o.data_operacao DESC, o.operacao_id DESC LIMIT 50"
        );
        $st->execute([':u' => $id]);

        $vendas = [];

        foreach ($st->fetchAll() as $v) {
            $vendas[] = [
                'codigo'    => $v['codigo'],
                'data'      => $v['data_operacao'],
                'status'    => $v['status_operacao'],
                'total'     => dinheiro($v['valor_total']),
                'pagamento' => $v['status_pagamento'],
            ];
        }

        $st = $pdo->prepare(
            "SELECT COALESCE(SUM(receita), 0) FROM vw_operacoes WHERE usuario_id = :u"
        );
        $st->execute([':u' => $id]);
        $gasto = dinheiro($st->fetchColumn());

        responder([
            'ok'       => true,
            'cliente'  => [
                'id'        => (int) $u['id'],
                'nome'      => $u['nome'],
                'email'     => $u['email'],
                'telefone'  => $u['telefone'],
                'cpf'       => $u['cpf'],
                'cidade'    => $u['cidade'],
                'ativo'     => (int) $u['ativo'] === 1,
                'criado_em' => $u['criado_em'],
                'gasto'     => $gasto,
            ],
            'reservas' => $reservas,
            'vendas'   => $vendas,
        ]);
        break;

    case 'cliente_status':
        $id = (int) ($dados['id'] ?? 0);
        $ativo = !empty($dados['ativo']) ? 1 : 0;

        $st = $pdo->prepare("SELECT id FROM usuarios WHERE id = :id AND email NOT LIKE 'excluido-%'");
        $st->execute([':id' => $id]);

        if (!$st->fetch()) {
            falhar('cliente', 'Cliente não encontrado.', 404);
        }

        $pdo->prepare('UPDATE usuarios SET ativo = :a WHERE id = :id')->execute([':a' => $ativo, ':id' => $id]);

        responder(['ok' => true, 'ativo' => $ativo === 1]);
        break;

    /* ============================================================
       FINANCEIRO
    ============================================================ */
    case 'financeiro':
        list($de, $ate) = resolverPeriodo($dados);
        $fin = resumoFinanceiro($pdo, $de, $ate);

        $pendentes = operacoesAdmin(
            $pdo,
            "o.status_pagamento = 'pendente' AND o.status_operacao <> 'cancelada'",
            [],
            'LIMIT 50'
        );

        $perdas = operacoesAdmin(
            $pdo,
            "(o.status_operacao = 'cancelada' OR o.status_pagamento = 'estornado') AND o.data_operacao BETWEEN :de AND :ate",
            [':de' => $de, ':ate' => $ate],
            'LIMIT 50'
        );

        $fin['ok'] = true;
        $fin['pendentes'] = $pendentes;
        $fin['perdas'] = $perdas;

        responder($fin);
        break;

    case 'operacoes_listar':
        list($de, $ate) = resolverPeriodo($dados);
        $where = ['o.data_operacao BETWEEN :de AND :ate'];
        $params = [':de' => $de, ':ate' => $ate];

        $tipo = (string) ($dados['tipo'] ?? '');
        $pag = (string) ($dados['pagamento'] ?? '');
        $busca = trim((string) ($dados['busca'] ?? ''));

        if (in_array($tipo, ['locacao', 'venda'], true)) {
            $where[] = 'o.tipo = :tp';
            $params[':tp'] = $tipo;
        }

        if (in_array($pag, ['pendente', 'aprovado', 'recusado', 'cancelado', 'estornado'], true)) {
            $where[] = 'o.status_pagamento = :ps';
            $params[':ps'] = $pag;
        }

        if ($busca !== '') {
            $like = padraoLike($busca);
            $where[] = "(o.codigo LIKE :b1 ESCAPE '!' OR u.nome LIKE :b2 ESCAPE '!')";
            $params[':b1'] = $like;
            $params[':b2'] = $like;
        }

        $condicao = implode(' AND ', $where);

        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM vw_operacoes o JOIN usuarios u ON u.id = o.usuario_id WHERE $condicao"
        );
        $st->execute($params);
        $total = (int) $st->fetchColumn();

        list($pagina, $por, $offset) = paginacao($dados);

        responder([
            'ok'         => true,
            'operacoes'  => operacoesAdmin($pdo, $condicao, $params, 'LIMIT ' . $por . ' OFFSET ' . $offset),
            'total'      => $total,
            'pagina'     => $pagina,
            'por_pagina' => $por,
        ]);
        break;

    case 'pagamento_acao':
        $tipo = (string) ($dados['tipo'] ?? '');
        $id = (int) ($dados['id'] ?? 0);
        $tarefa = (string) ($dados['tarefa'] ?? '');

        if (!in_array($tipo, ['reserva', 'venda'], true)) {
            falhar('tipo', 'Tipo de operação inválido.');
        }

        $coluna = $tipo === 'reserva' ? 'reserva_id' : 'venda_id';
        $tabela = $tipo === 'reserva' ? 'reservas' : 'vendas';

        $st = $pdo->prepare("SELECT id, status FROM pagamentos WHERE $coluna = :id");
        $st->execute([':id' => $id]);
        $pg = $st->fetch();

        $st = $pdo->prepare("SELECT status FROM $tabela WHERE id = :id");
        $st->execute([':id' => $id]);
        $op = $st->fetch();

        if (!$pg || !$op) {
            falhar('pagamento', 'Pagamento não encontrado.', 404);
        }

        $agoraTexto = agora();

        if ($tarefa === 'aprovar') {
            if ($pg['status'] !== 'pendente') {
                falhar('status', 'Só pagamentos pendentes podem ser confirmados.', 409);
            }
            if ($op['status'] === 'cancelada') {
                falhar('status', 'Esta operação foi cancelada e não pode gerar receita.', 409);
            }

            $pdo->beginTransaction();
            $pdo->prepare("UPDATE pagamentos SET status = 'aprovado', pago_em = :a WHERE id = :id")
                ->execute([':a' => $agoraTexto, ':id' => $pg['id']]);

            if ($tipo === 'venda') {
                $pdo->prepare("UPDATE vendas SET status = 'concluida' WHERE id = :id AND status = 'pendente'")
                    ->execute([':id' => $id]);
            }

            $pdo->commit();
        } elseif ($tarefa === 'estornar') {
            if ($pg['status'] !== 'aprovado') {
                falhar('status', 'Só pagamentos aprovados podem ser estornados.', 409);
            }

            $pdo->prepare("UPDATE pagamentos SET status = 'estornado', estornado_em = :a WHERE id = :id")
                ->execute([':a' => $agoraTexto, ':id' => $pg['id']]);
        } else {
            falhar('tarefa', 'Ação desconhecida.', 400);
        }

        responder(['ok' => true]);
        break;

    /* ============================================================
       VENDAS (balcão)
    ============================================================ */
    case 'opcoes':
        $clientes = [];

        foreach ($pdo->query(
            "SELECT id, nome, email FROM usuarios WHERE ativo = 1 AND email NOT LIKE 'excluido-%' ORDER BY nome"
        )->fetchAll() as $c) {
            $clientes[] = ['id' => (int) $c['id'], 'nome' => $c['nome'], 'email' => $c['email']];
        }

        $unidades = [];

        foreach ($pdo->query('SELECT id, nome FROM unidades_fisicas WHERE ativa = 1 ORDER BY id')->fetchAll() as $u) {
            $unidades[] = ['id' => (int) $u['id'], 'nome' => $u['nome']];
        }

        $estoque = [];

        foreach ($pdo->query('SELECT equipamento_id, unidade_id, quantidade_venda FROM estoque')->fetchAll() as $l) {
            $estoque[(int) $l['equipamento_id']][(int) $l['unidade_id']] = (int) $l['quantidade_venda'];
        }

        $vendaveis = [];

        foreach ($pdo->query(
            'SELECT id, nome, preco_venda FROM equipamentos WHERE ativo = 1 AND preco_venda IS NOT NULL ORDER BY nome'
        )->fetchAll() as $e) {
            $eid = (int) $e['id'];
            $vendaveis[] = [
                'id'      => $eid,
                'nome'    => $e['nome'],
                'preco'   => dinheiro($e['preco_venda']),
                'estoque' => (object) ($estoque[$eid] ?? []),
            ];
        }

        responder(['ok' => true, 'clientes' => $clientes, 'unidades' => $unidades, 'vendaveis' => $vendaveis]);
        break;

    case 'venda_criar':
        $clienteId = (int) ($dados['cliente_id'] ?? 0);
        $unidadeId = (int) ($dados['unidade_id'] ?? 0);
        $metodo = (string) ($dados['metodo'] ?? '');
        $pago = !empty($dados['pago']);
        $desconto = round((float) ($dados['desconto'] ?? 0), 2);
        $itensEnvio = $dados['itens'] ?? [];

        if (!in_array($metodo, ['cartao', 'pix', 'boleto'], true)) {
            falhar('metodo', 'Escolha a forma de pagamento.');
        }
        if (!is_array($itensEnvio) || !$itensEnvio || count($itensEnvio) > 20) {
            falhar('itens', 'Adicione pelo menos um equipamento à venda.');
        }
        if ($desconto < 0) {
            falhar('desconto', 'O desconto não pode ser negativo.');
        }

        $st = $pdo->prepare("SELECT id FROM usuarios WHERE id = :id AND ativo = 1 AND email NOT LIKE 'excluido-%'");
        $st->execute([':id' => $clienteId]);

        if (!$st->fetch()) {
            falhar('cliente', 'Escolha um cliente.');
        }

        $st = $pdo->prepare('SELECT id FROM unidades_fisicas WHERE id = :id AND ativa = 1');
        $st->execute([':id' => $unidadeId]);

        if (!$st->fetch()) {
            falhar('unidade', 'Escolha a unidade da venda.');
        }

        $pdo->beginTransaction();

        try {
            $linhas = [];
            $vistos = [];
            $subtotal = 0.0;
            $custoTotal = 0.0;

            foreach ($itensEnvio as $item) {
                $eid = (int) ($item['equipamento_id'] ?? 0);
                $qtd = (int) ($item['quantidade'] ?? 0);

                if ($qtd < 1 || $qtd > 999 || isset($vistos[$eid])) {
                    throw new RegraDeNegocio('itens|Itens da venda inválidos.');
                }

                $vistos[$eid] = true;

                $st = $pdo->prepare(
                    'SELECT e.id, e.nome, e.custo_aquisicao, e.preco_venda, s.quantidade_venda
                       FROM equipamentos e
                       JOIN estoque s ON s.equipamento_id = e.id AND s.unidade_id = :u
                      WHERE e.id = :e AND e.ativo = 1 AND e.preco_venda IS NOT NULL
                        FOR UPDATE'
                );
                $st->execute([':u' => $unidadeId, ':e' => $eid]);
                $e = $st->fetch();

                if (!$e) {
                    throw new RegraDeNegocio('itens|Um dos equipamentos não está à venda nesta unidade.');
                }
                if ((int) $e['quantidade_venda'] < $qtd) {
                    throw new RegraDeNegocio(
                        'estoque|Estoque insuficiente de ' . $e['nome'] . ' nesta unidade (disponível: ' .
                        (int) $e['quantidade_venda'] . ').'
                    );
                }

                $preco = dinheiro($e['preco_venda']);
                $custoUn = dinheiro($e['custo_aquisicao']);
                $totalItem = round($preco * $qtd, 2);
                $subtotal += $totalItem;
                $custoTotal += $custoUn * $qtd;

                $linhas[] = [$eid, $qtd, $preco, $custoUn, $totalItem];
            }

            $subtotal = round($subtotal, 2);

            if ($desconto > $subtotal) {
                throw new RegraDeNegocio('desconto|O desconto não pode ser maior que o valor da venda.');
            }

            $total = round($subtotal - $desconto, 2);
            $custoTotal = round($custoTotal, 2);
            $agoraTexto = agora();

            $codigo = null;

            for ($i = 0; $i < 20 && $codigo === null; $i++) {
                $tentativa = 'VND-' . date('ymd') . '-' . random_int(1000, 9999);
                $st = $pdo->prepare('SELECT 1 FROM vendas WHERE codigo = :c');
                $st->execute([':c' => $tentativa]);

                if (!$st->fetch()) {
                    $codigo = $tentativa;
                }
            }

            if ($codigo === null) {
                throw new RegraDeNegocio('codigo|Não foi possível gerar o código da venda. Tente de novo.');
            }

            $pdo->prepare(
                'INSERT INTO vendas (codigo, usuario_id, unidade_id, subtotal, desconto, total, custo_total, status, criada_em)
                 VALUES (:c, :u, :un, :s, :d, :t, :ct, :st, :cr)'
            )->execute([
                ':c'  => $codigo,
                ':u'  => $clienteId,
                ':un' => $unidadeId,
                ':s'  => $subtotal,
                ':d'  => $desconto,
                ':t'  => $total,
                ':ct' => $custoTotal,
                ':st' => $pago ? 'concluida' : 'pendente',
                ':cr' => $agoraTexto,
            ]);

            $vendaId = (int) $pdo->lastInsertId();

            $insItem = $pdo->prepare(
                'INSERT INTO venda_itens (venda_id, equipamento_id, quantidade, preco_unitario, custo_unitario, total_item)
                 VALUES (:v, :e, :q, :p, :c, :t)'
            );
            $baixa = $pdo->prepare(
                'UPDATE estoque SET quantidade_venda = quantidade_venda - :q
                  WHERE equipamento_id = :e AND unidade_id = :u'
            );

            foreach ($linhas as $l) {
                $insItem->execute([':v' => $vendaId, ':e' => $l[0], ':q' => $l[1], ':p' => $l[2], ':c' => $l[3], ':t' => $l[4]]);
                $baixa->execute([':q' => $l[1], ':e' => $l[0], ':u' => $unidadeId]);
            }

            $pdo->prepare(
                'INSERT INTO pagamentos (venda_id, metodo, valor, status, codigo_transacao, criado_em, pago_em)
                 VALUES (:v, :m, :val, :s, :t, :c, :p)'
            )->execute([
                ':v'   => $vendaId,
                ':m'   => $metodo,
                ':val' => $total,
                ':s'   => $pago ? 'aprovado' : 'pendente',
                ':t'   => strtoupper(substr($metodo, 0, 3)) . '-' . date('Ymd') . '-' . random_int(100000, 999999) . '-V' . $vendaId,
                ':c'   => $agoraTexto,
                ':p'   => $pago ? $agoraTexto : null,
            ]);

            $pdo->commit();
        } catch (RegraDeNegocio $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $partes = explode('|', $e->getMessage(), 2);
            falhar($partes[0], $partes[1] ?? 'Não foi possível registrar a venda.', 409);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }

        responder(['ok' => true, 'codigo' => $codigo, 'total' => $total]);
        break;

    case 'venda_acao':
        $id = (int) ($dados['id'] ?? 0);
        $tarefa = (string) ($dados['tarefa'] ?? '');

        if ($tarefa !== 'cancelar') {
            falhar('tarefa', 'Ação desconhecida.', 400);
        }

        $st = $pdo->prepare('SELECT id, status, unidade_id FROM vendas WHERE id = :id');
        $st->execute([':id' => $id]);
        $v = $st->fetch();

        if (!$v) {
            falhar('venda', 'Venda não encontrada.', 404);
        }
        if ($v['status'] === 'cancelada') {
            falhar('status', 'Esta venda já foi cancelada.', 409);
        }

        $pdo->beginTransaction();

        $agoraTexto = agora();

        $pdo->prepare("UPDATE vendas SET status = 'cancelada', cancelada_em = :a, custo_total = 0 WHERE id = :id")
            ->execute([':a' => $agoraTexto, ':id' => $id]);

        // Os equipamentos voltam para o estoque de venda da unidade.
        $st = $pdo->prepare('SELECT equipamento_id, quantidade FROM venda_itens WHERE venda_id = :id');
        $st->execute([':id' => $id]);
        $devolve = $pdo->prepare(
            'UPDATE estoque SET quantidade_venda = quantidade_venda + :q
              WHERE equipamento_id = :e AND unidade_id = :u'
        );

        foreach ($st->fetchAll() as $i) {
            $devolve->execute([':q' => (int) $i['quantidade'], ':e' => $i['equipamento_id'], ':u' => $v['unidade_id']]);
        }

        $pdo->prepare("UPDATE pagamentos SET status = 'estornado', estornado_em = :a WHERE venda_id = :id AND status = 'aprovado'")
            ->execute([':a' => $agoraTexto, ':id' => $id]);
        $pdo->prepare("UPDATE pagamentos SET status = 'cancelado' WHERE venda_id = :id AND status = 'pendente'")
            ->execute([':id' => $id]);

        $pdo->commit();

        responder(['ok' => true]);
        break;

    default:
        falhar('acao', 'Ação desconhecida.', 400);
}
