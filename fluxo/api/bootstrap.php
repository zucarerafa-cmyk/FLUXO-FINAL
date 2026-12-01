<?php
/* ==========================================================
   GET api/bootstrap.php
   Tudo o que a página precisa ao abrir: quem está logado,
   as reservas e os favoritos dessa pessoa e o estoque.
========================================================== */

require __DIR__ . '/nucleo.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    falhar('metodo', 'Método não permitido.', 405);
}

$pdo = db();
sincronizarStatus($pdo);

$usuario = usuarioLogado();

$resposta = [
    'ok'      => true,
    'sessao'  => null,
    'usuario' => null,
    'reservas'  => [],
    'favoritos' => [],
    'estoque' => [
        'frota'     => frotaPorSlug($pdo),
        'ocupacoes' => ocupacoes($pdo),
    ],
];

if ($usuario) {
    $resposta['sessao'] = ['nome' => $usuario['nome'], 'email' => $usuario['email']];
    $resposta['usuario'] = usuarioParaCliente($usuario);
    $resposta['reservas'] = reservasDoUsuario($pdo, (int) $usuario['id'], $usuario['email']);
    $resposta['favoritos'] = favoritosDoUsuario($pdo, (int) $usuario['id']);
}

responder($resposta);
