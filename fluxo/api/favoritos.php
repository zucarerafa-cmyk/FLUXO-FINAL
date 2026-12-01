<?php
/* ==========================================================
   POST api/favoritos.php   { "id": "bicicleta" }
   Liga/desliga o favorito do equipamento para quem está logado.
========================================================== */

require __DIR__ . '/nucleo.php';

exigirPost();

$usuario = exigirLogin();
$dados = corpo();
$slug = (string) ($dados['id'] ?? '');
$pdo = db();

$st = $pdo->prepare('SELECT id FROM equipamentos WHERE slug = :s AND ativo = 1');
$st->execute([':s' => $slug]);
$equipamento = $st->fetch();

if (!$equipamento) {
    falhar('equipamento', 'Equipamento não encontrado.', 404);
}

$uid = (int) $usuario['id'];
$eid = (int) $equipamento['id'];

$st = $pdo->prepare('SELECT 1 FROM favoritos WHERE usuario_id = :u AND equipamento_id = :e');
$st->execute([':u' => $uid, ':e' => $eid]);

if ($st->fetch()) {
    $pdo->prepare('DELETE FROM favoritos WHERE usuario_id = :u AND equipamento_id = :e')
        ->execute([':u' => $uid, ':e' => $eid]);
    $ativo = false;
} else {
    $pdo->prepare('INSERT INTO favoritos (usuario_id, equipamento_id, criado_em) VALUES (:u, :e, :c)')
        ->execute([':u' => $uid, ':e' => $eid, ':c' => agora()]);
    $ativo = true;
}

responder(['ok' => true, 'ativo' => $ativo, 'favoritos' => favoritosDoUsuario($pdo, $uid)]);
