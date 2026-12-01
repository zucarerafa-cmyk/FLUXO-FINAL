<?php
/* ==========================================================
   GET api/admin_exportar.php?tipo=reservas|clientes|financeiro
   Baixa uma planilha CSV (abre direto no Excel em português).
   Só para administrador logado.
========================================================== */

require __DIR__ . '/nucleo.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    falhar('metodo', 'Método não permitido.', 405);
}

exigirAdmin();

$pdo = db();
sincronizarStatus($pdo);

$tipo = (string) ($_GET['tipo'] ?? '');

function numeroBr($valor): string
{
    return number_format((float) $valor, 2, ',', '');
}

// Evita que uma célula comece com = + - @ (o Excel trataria como fórmula).
function celula($valor): string
{
    $texto = (string) $valor;

    // Números negativos (ex.: -12,50) são valores, não fórmulas.
    if (preg_match('/^-?\d+(,\d+)?$/', $texto)) {
        return $texto;
    }

    if ($texto !== '' && strpos('=+-@', $texto[0]) !== false) {
        $texto = "'" . $texto;
    }

    return $texto;
}

function linhaCsv($saida, array $campos): void
{
    fputcsv($saida, array_map('celula', $campos), ';');
}

$periodo = [
    'de'      => $_GET['de'] ?? '',
    'ate'     => $_GET['ate'] ?? '',
    'periodo' => $_GET['periodo'] ?? 'tudo',
];

$deData = dataValida($_GET['de'] ?? '') ? $_GET['de'] : '2000-01-01';
$ateData = dataValida($_GET['ate'] ?? '') ? $_GET['ate'] : '2099-12-31';

if ($tipo === 'reservas') {
    $nome = 'reservas';
    $cabecalho = ['Código', 'Criada em', 'Cliente', 'E-mail', 'Equipamentos', 'Retirada', 'Devolução', 'Dias',
                  'Unidade retirada', 'Unidade devolução', 'Total (R$)', 'Custo (R$)', 'Pagamento', 'Status pagamento', 'Status'];

    $st = $pdo->prepare(
        "SELECT r.id, r.codigo, r.criada_em, u.nome AS cliente, u.email, r.data_retirada, r.data_devolucao, r.dias,
                ur.nome AS un_ret, ud.nome AS un_dev, r.total, r.custo_operacional, p.metodo, p.status AS pag_status, r.status
           FROM reservas r
           JOIN usuarios u ON u.id = r.usuario_id
           JOIN unidades_fisicas ur ON ur.id = r.unidade_retirada_id
           JOIN unidades_fisicas ud ON ud.id = r.unidade_devolucao_id
           LEFT JOIN pagamentos p ON p.reserva_id = r.id
          WHERE DATE(r.criada_em) BETWEEN :de AND :ate
          ORDER BY r.criada_em DESC, r.id DESC"
    );
    $st->execute([':de' => $deData, ':ate' => $ateData]);
    $linhas = $st->fetchAll();

    $itens = [];

    foreach ($pdo->query(
        'SELECT i.reserva_id, e.nome, i.quantidade FROM reserva_itens i JOIN equipamentos e ON e.id = i.equipamento_id ORDER BY i.id'
    )->fetchAll() as $i) {
        $itens[(int) $i['reserva_id']][] = $i['nome'] . ((int) $i['quantidade'] > 1 ? ' (' . (int) $i['quantidade'] . 'x)' : '');
    }
} elseif ($tipo === 'clientes') {
    $nome = 'clientes';
    $cabecalho = ['Nome', 'E-mail', 'Telefone', 'CPF', 'Cidade', 'Cadastro', 'Situação', 'Reservas', 'Vendas', 'Total gasto (R$)'];

    $linhas = $pdo->query(
        "SELECT u.nome, u.email, u.telefone, u.cpf, u.cidade, u.criado_em, u.ativo,
                (SELECT COUNT(*) FROM reservas r WHERE r.usuario_id = u.id) AS n_reservas,
                (SELECT COUNT(*) FROM vendas v WHERE v.usuario_id = u.id) AS n_vendas,
                (SELECT COALESCE(SUM(o.receita), 0) FROM vw_operacoes o WHERE o.usuario_id = u.id) AS gasto
           FROM usuarios u
          WHERE u.email NOT LIKE 'excluido-%'
          ORDER BY u.nome"
    )->fetchAll();
} elseif ($tipo === 'financeiro') {
    $nome = 'financeiro';
    $cabecalho = ['Tipo', 'Código', 'Data', 'Cliente', 'Status', 'Pagamento', 'Forma', 'Valor (R$)', 'Custo (R$)', 'Receita (R$)', 'Lucro (R$)'];

    $st = $pdo->prepare(
        "SELECT o.tipo, o.codigo, o.data_operacao, u.nome AS cliente, o.status_operacao, o.status_pagamento,
                o.metodo_pagamento, o.valor_total, o.custo, o.receita, o.lucro
           FROM vw_operacoes o
           JOIN usuarios u ON u.id = o.usuario_id
          WHERE o.data_operacao BETWEEN :de AND :ate
          ORDER BY o.data_operacao DESC, o.operacao_id DESC"
    );
    $st->execute([':de' => $deData, ':ate' => $ateData]);
    $linhas = $st->fetchAll();
} else {
    falhar('tipo', 'Tipo de planilha desconhecido.', 400);
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="fluxo-' . $nome . '-' . date('Y-m-d') . '.csv"');
header('Cache-Control: no-store');

$saida = fopen('php://output', 'w');
fwrite($saida, "\xEF\xBB\xBF"); // para o Excel entender os acentos
linhaCsv($saida, $cabecalho);

foreach ($linhas as $l) {
    if ($tipo === 'reservas') {
        linhaCsv($saida, [
            $l['codigo'], $l['criada_em'], $l['cliente'], $l['email'],
            implode(', ', $itens[(int) $l['id']] ?? []),
            $l['data_retirada'], $l['data_devolucao'], $l['dias'], $l['un_ret'], $l['un_dev'],
            numeroBr($l['total']), numeroBr($l['custo_operacional']), $l['metodo'], $l['pag_status'], $l['status'],
        ]);
    } elseif ($tipo === 'clientes') {
        linhaCsv($saida, [
            $l['nome'], $l['email'], $l['telefone'], $l['cpf'], $l['cidade'], $l['criado_em'],
            (int) $l['ativo'] === 1 ? 'Ativo' : 'Bloqueado', $l['n_reservas'], $l['n_vendas'], numeroBr($l['gasto']),
        ]);
    } else {
        linhaCsv($saida, [
            $l['tipo'] === 'locacao' ? 'Locação' : 'Venda', $l['codigo'], $l['data_operacao'], $l['cliente'],
            $l['status_operacao'], $l['status_pagamento'], $l['metodo_pagamento'],
            numeroBr($l['valor_total']), numeroBr($l['custo']), numeroBr($l['receita']), numeroBr($l['lucro']),
        ]);
    }
}

fclose($saida);
