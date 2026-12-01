<?php
/* ==========================================================
   FLUXO - NÚCLEO DA API (funções usadas por todos os arquivos)

   Compatível com PHP 7.4 ou mais novo (o XAMPP atual serve).
========================================================== */

date_default_timezone_set('America/Sao_Paulo');

// Erros nunca vão para a tela (iriam quebrar o JSON): ficam em api/_logs.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

$pastaLogs = __DIR__ . '/_logs';
if (!is_dir($pastaLogs)) {
    @mkdir($pastaLogs, 0775, true);
}
if (is_dir($pastaLogs) && is_writable($pastaLogs)) {
    ini_set('error_log', $pastaLogs . '/php-erros.log');
}

// Erro "esperado" das regras do negócio (ex.: sem estoque). Formato da mensagem: "codigo|texto".
// Não usa RuntimeException porque o PDOException também herda dela.
class RegraDeNegocio extends Exception
{
}

/* ---------- configuração ---------- */

function config(): array
{
    static $cfg = null;

    if ($cfg === null) {
        $cfg = require __DIR__ . '/config.php';
    }

    return $cfg;
}

function modoDev(): bool
{
    return !empty(config()['modo_dev']);
}

function agora(): string
{
    return date('Y-m-d H:i:s');
}

function hoje(): string
{
    return date('Y-m-d');
}

/* ---------- respostas JSON ---------- */

function responder(array $dados, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function falhar(string $codigo, string $mensagem, int $status = 400, array $extra = []): void
{
    responder(array_merge(['ok' => false, 'erro' => $codigo, 'mensagem' => $mensagem], $extra), $status);
}

function corpo(): array
{
    $bruto = file_get_contents('php://input');
    $dados = json_decode($bruto === false ? '' : $bruto, true);

    return is_array($dados) ? $dados : [];
}

// Só aceita POST vindo do próprio site (proteção contra envios de outros sites).
function exigirPost(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        falhar('metodo', 'Método não permitido.', 405);
    }

    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fluxo') {
        falhar('requisicao', 'Requisição inválida.', 403);
    }

    $origem = $_SERVER['HTTP_ORIGIN'] ?? '';

    if ($origem !== '') {
        $hostOrigem = parse_url($origem, PHP_URL_HOST);
        $hostSite = parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);

        if ($hostOrigem !== $hostSite) {
            falhar('origem', 'Origem não permitida.', 403);
        }
    }
}

/* ---------- banco de dados ---------- */

function db(): PDO
{
    static $pdo = null;

    if ($pdo !== null) {
        return $pdo;
    }

    $c = config()['db'];
    $dsn = 'mysql:host=' . $c['host'] . ';port=' . $c['porta'] .
           ';dbname=' . $c['banco'] . ';charset=utf8mb4';

    $pdo = new PDO($dsn, $c['usuario'], $c['senha'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    return $pdo;
}

// Qualquer erro inesperado vira uma resposta JSON (e fica no log).
function tratarExcecao($e): void
{
    error_log('[FLUXO] ' . get_class($e) . ': ' . $e->getMessage() .
              ' em ' . basename($e->getFile()) . ':' . $e->getLine());

    $extra = modoDev() ? ['detalhe' => $e->getMessage()] : [];

    if ($e instanceof PDOException && in_array((int) $e->getCode(), [1049, 2002, 1045], true)) {
        falhar(
            'banco_indisponivel',
            'Não foi possível conectar ao banco de dados. Confira se o MySQL está ligado no XAMPP e se o banco "fluxo" foi importado.',
            503,
            $extra
        );
    }

    falhar('erro_interno', 'Algo deu errado no servidor. Tente novamente.', 500, $extra);
}

set_exception_handler('tratarExcecao');

/* ---------- sessão (cookie do servidor) ---------- */

function enviarCookieSessao(bool $lembrar): void
{
    setcookie(session_name(), session_id(), [
        'expires'  => $lembrar ? time() + 30 * 24 * 3600 : 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function iniciarSessao(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $pasta = __DIR__ . '/_sessoes';

    if (!is_dir($pasta)) {
        @mkdir($pasta, 0775, true);
    }

    if (is_dir($pasta) && is_writable($pasta)) {
        session_save_path($pasta);
    }

    // "Lembrar-me" dura 30 dias: o servidor também precisa guardar a sessão esse tempo.
    ini_set('session.gc_maxlifetime', (string) (30 * 24 * 3600));
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_name('FLUXOSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    // Quem marcou "lembrar-me" renova o prazo do cookie a cada visita.
    if (!empty($_SESSION['lembrar']) && !empty($_SESSION['uid'])) {
        enviarCookieSessao(true);
    }
}

function encerrarSessao(): void
{
    iniciarSessao();
    $_SESSION = [];

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }

    setcookie('FLUXOSESSID', '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/* ---------- usuários e senhas ---------- */

function normalizarEmail($email): string
{
    return strtolower(trim((string) $email));
}

function emailValido(string $email): bool
{
    return (bool) preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/', $email) && strlen($email) <= 150;
}

function nomeValido(string $nome): bool
{
    $nome = trim(preg_replace('/\s+/', ' ', $nome));

    return strlen($nome) >= 5 && count(explode(' ', $nome)) >= 2 && strlen($nome) <= 120;
}

function senhaForte(string $senha): bool
{
    return strlen($senha) >= 8 && strlen($senha) <= 200 &&
           preg_match('/[A-Za-z]/', $senha) && preg_match('/\d/', $senha);
}

function limparNome(string $nome): string
{
    return trim(preg_replace('/\s+/', ' ', $nome));
}

// Aceita o hash antigo do site ("h-" + SHA-256) e o hash novo do PHP.
function conferirSenha(string $senha, string $email, string $hash): bool
{
    if (substr($hash, 0, 2) === 'h-') {
        $calculado = 'h-' . hash('sha256', 'fluxo:' . normalizarEmail($email) . ':' . $senha);

        return hash_equals($hash, $calculado);
    }

    return password_verify($senha, $hash);
}

function precisaAtualizarHash(string $hash): bool
{
    return substr($hash, 0, 2) === 'h-' || password_needs_rehash($hash, PASSWORD_DEFAULT);
}

function usuarioLogado(): ?array
{
    // Visitante sem cookie de sessão: não cria sessão à toa.
    if (empty($_COOKIE['FLUXOSESSID']) && session_status() !== PHP_SESSION_ACTIVE) {
        return null;
    }

    iniciarSessao();

    $id = (int) ($_SESSION['uid'] ?? 0);

    if ($id <= 0) {
        return null;
    }

    $st = db()->prepare('SELECT * FROM usuarios WHERE id = :id AND ativo = 1');
    $st->execute([':id' => $id]);
    $u = $st->fetch();

    if (!$u) {
        encerrarSessao();
        return null;
    }

    return $u;
}

function exigirLogin(): array
{
    $u = usuarioLogado();

    if (!$u) {
        falhar('nao_logado', 'Entre na sua conta para continuar.', 401);
    }

    return $u;
}

function usuarioParaCliente(array $u): array
{
    return [
        'nome'     => $u['nome'],
        'email'    => $u['email'],
        'telefone' => $u['telefone'] ?? '',
        'cpf'      => $u['cpf'] ?? '',
        'cidade'   => $u['cidade'] ?? '',
        'criadoEm' => date('c', strtotime($u['criado_em'])),
    ];
}

/* ---------- administrador (painel admin.html) ---------- */

function adminLogado(): ?array
{
    // Sem cookie de sessão não há ninguém logado: não cria sessão à toa.
    if (empty($_COOKIE['FLUXOSESSID']) && session_status() !== PHP_SESSION_ACTIVE) {
        return null;
    }

    iniciarSessao();

    $id = (int) ($_SESSION['admin_id'] ?? 0);

    if ($id <= 0) {
        return null;
    }

    $st = db()->prepare('SELECT * FROM administradores WHERE id = :id AND ativo = 1');
    $st->execute([':id' => $id]);
    $a = $st->fetch();

    if (!$a) {
        unset($_SESSION['admin_id']);
        return null;
    }

    return $a;
}

function exigirAdmin(): array
{
    $a = adminLogado();

    if (!$a) {
        falhar('nao_admin', 'Entre como administrador para continuar.', 401);
    }

    return $a;
}

/* ---------- reservas ---------- */

// Atualiza o status pelas datas (agendada -> em andamento -> concluída).
function sincronizarStatus(PDO $pdo): void
{
    $h = hoje();

    $pdo->prepare(
        "UPDATE reservas SET status = 'em_andamento'
          WHERE status = 'agendada' AND data_retirada <= :h"
    )->execute([':h' => $h]);

    $pdo->prepare(
        "UPDATE reservas SET status = 'concluida'
          WHERE status IN ('agendada', 'em_andamento') AND data_devolucao < :h"
    )->execute([':h' => $h]);
}

// Devolve as reservas no mesmo formato que o site já usava no localStorage.
function reservasDoUsuario(PDO $pdo, int $uid, string $email, ?string $codigo = null): array
{
    $sql = "SELECT r.*, ur.nome AS un_retirada, ud.nome AS un_devolucao, p.metodo AS metodo
              FROM reservas r
              JOIN unidades_fisicas ur ON ur.id = r.unidade_retirada_id
              JOIN unidades_fisicas ud ON ud.id = r.unidade_devolucao_id
              LEFT JOIN pagamentos p ON p.reserva_id = r.id
             WHERE r.usuario_id = :u";
    $params = [':u' => $uid];

    if ($codigo !== null) {
        $sql .= ' AND r.codigo = :c';
        $params[':c'] = $codigo;
    }

    $sql .= ' ORDER BY r.criada_em DESC, r.id DESC';

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $reservas = $st->fetchAll();

    if (!$reservas) {
        return [];
    }

    $ids = array_map(function ($r) {
        return (int) $r['id'];
    }, $reservas);
    $marcas = implode(',', array_fill(0, count($ids), '?'));

    $st = $pdo->prepare(
        "SELECT i.reserva_id, e.slug, e.nome, i.quantidade, i.total_item
           FROM reserva_itens i
           JOIN equipamentos e ON e.id = i.equipamento_id
          WHERE i.reserva_id IN ($marcas)
          ORDER BY i.id"
    );
    $st->execute($ids);

    $itensPorReserva = [];

    foreach ($st->fetchAll() as $i) {
        $qtd = (int) $i['quantidade'];
        $itensPorReserva[(int) $i['reserva_id']][] = [
            'id'    => $i['slug'],
            'nome'  => $i['nome'] . ($qtd > 1 ? ' (' . $qtd . 'x)' : ''),
            'total' => (float) $i['total_item'],
        ];
    }

    $saida = [];

    foreach ($reservas as $r) {
        $cancelada = $r['status'] === 'cancelada';

        $saida[] = [
            'codigo'           => $r['codigo'],
            'metodo'           => $r['metodo'],
            'email'            => $email,
            'dias'             => (int) $r['dias'],
            'retirada'         => $r['data_retirada'],
            'devolucao'        => $r['data_devolucao'],
            'unidadeRetirada'  => $r['un_retirada'],
            'unidadeDevolucao' => $r['un_devolucao'],
            'total'            => (float) $r['total'],
            'itens'            => $itensPorReserva[(int) $r['id']] ?? [],
            'criadoEm'         => date('c', strtotime($r['criada_em'])),
            'cancelada'        => $cancelada,
            'canceladaEm'      => $cancelada && $r['cancelada_em']
                ? date('c', strtotime($r['cancelada_em']))
                : null,
        ];
    }

    return $saida;
}

// Cancela a reserva e acerta o pagamento: o que foi pago é estornado
// e o que ainda estava pendente é cancelado. Nunca vira receita.
function cancelarReservaNoBanco(PDO $pdo, int $reservaId): void
{
    $agora = agora();

    $pdo->prepare(
        "UPDATE reservas SET status = 'cancelada', cancelada_em = :a, custo_operacional = 0
          WHERE id = :id AND status <> 'cancelada'"
    )->execute([':a' => $agora, ':id' => $reservaId]);

    $pdo->prepare(
        "UPDATE pagamentos SET status = 'estornado', estornado_em = :a
          WHERE reserva_id = :id AND status = 'aprovado'"
    )->execute([':a' => $agora, ':id' => $reservaId]);

    $pdo->prepare(
        "UPDATE pagamentos SET status = 'cancelado'
          WHERE reserva_id = :id AND status = 'pendente'"
    )->execute([':id' => $reservaId]);
}

/* ---------- estoque ---------- */

// Quantas unidades de cada equipamento existem (soma das 4 unidades físicas).
function frotaPorSlug(PDO $pdo): array
{
    $linhas = $pdo->query(
        "SELECT e.slug, COALESCE(SUM(s.quantidade_locacao), 0) AS frota
           FROM equipamentos e
           LEFT JOIN estoque s ON s.equipamento_id = e.id
          WHERE e.ativo = 1
          GROUP BY e.id, e.slug"
    )->fetchAll();

    $frota = [];

    foreach ($linhas as $l) {
        $frota[$l['slug']] = (int) $l['frota'];
    }

    return $frota;
}

// Reservas que ainda ocupam estoque (sem nenhum dado pessoal).
function ocupacoes(PDO $pdo): array
{
    $st = $pdo->prepare(
        "SELECT e.slug, r.data_retirada AS inicio, r.data_devolucao AS fim, i.quantidade AS qtd
           FROM reserva_itens i
           JOIN reservas r ON r.id = i.reserva_id AND r.status NOT IN ('cancelada', 'concluida')
           JOIN equipamentos e ON e.id = i.equipamento_id
          WHERE r.data_devolucao >= :h
          ORDER BY r.data_retirada"
    );
    $st->execute([':h' => hoje()]);

    $mapa = [];

    foreach ($st->fetchAll() as $l) {
        $mapa[$l['slug']][] = [
            'inicio' => $l['inicio'],
            'fim'    => $l['fim'],
            'qtd'    => (int) $l['qtd'],
        ];
    }

    return $mapa;
}

function favoritosDoUsuario(PDO $pdo, int $uid): array
{
    $st = $pdo->prepare(
        'SELECT e.slug FROM favoritos f
           JOIN equipamentos e ON e.id = f.equipamento_id
          WHERE f.usuario_id = :u ORDER BY f.criado_em, e.id'
    );
    $st->execute([':u' => $uid]);

    return array_map(function ($l) {
        return $l['slug'];
    }, $st->fetchAll());
}

/* ---------- datas ---------- */

function dataValida($valor): bool
{
    if (!is_string($valor) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valor, $m)) {
        return false;
    }

    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

function diasEntre(string $inicio, string $fim): int
{
    $a = new DateTime($inicio);
    $b = new DateTime($fim);

    return (int) $a->diff($b)->format('%r%a');
}

/* ---------- link e e-mail de recuperação ---------- */

function urlBase(): string
{
    $base = rtrim((string) (config()['url_base'] ?? ''), '/');

    if ($base !== '') {
        return $base;
    }

    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $pasta = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/api/x.php'))), '/');

    return ($https ? 'https://' : 'http://') . $host . $pasta;
}

function emailConfigurado(): bool
{
    $e = config()['email'];
    $j = $e['emailjs'];

    return (!empty($j['service_id']) && !empty($j['template_id']) &&
            !empty($j['public_key']) && !empty($j['private_key'])) ||
           !empty($e['usar_mail_php']);
}

function chamadaLocal(): bool
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';

    return $ip === '127.0.0.1' || $ip === '::1';
}

// Devolve "emailjs", "mail" ou "log" (modo de estudo) quando deu certo; null se falhou.
function enviarEmailRecuperacao(array $usuario, string $link, int $minutos): ?string
{
    $cfg = config()['email'];
    $j = $cfg['emailjs'];
    $primeiroNome = explode(' ', trim($usuario['nome']))[0];

    if (!empty($j['service_id']) && !empty($j['template_id']) &&
        !empty($j['public_key']) && !empty($j['private_key']) && function_exists('curl_init')) {

        $corpo = json_encode([
            'service_id'      => $j['service_id'],
            'template_id'     => $j['template_id'],
            'user_id'         => $j['public_key'],
            'accessToken'     => $j['private_key'],
            'template_params' => [
                'to_email'         => $usuario['email'],
                'to_name'          => $primeiroNome,
                'reset_link'       => $link,
                'validade_minutos' => $minutos,
            ],
        ]);

        $ch = curl_init('https://api.emailjs.com/api/v1.0/email/send');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => $corpo,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
        ]);
        curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($http >= 200 && $http < 300) {
            return 'emailjs';
        }

        error_log('[FLUXO] EmailJS respondeu HTTP ' . $http);
    }

    if (!empty($cfg['usar_mail_php'])) {
        $texto = "Olá, {$primeiroNome}!\r\n\r\nClique no link para criar uma nova senha " .
                 "(vale por {$minutos} minutos):\r\n{$link}\r\n\r\nSe não foi você, ignore este e-mail.";

        if (@mail($usuario['email'], 'Redefinição de senha - FLUXO', $texto, 'From: ' . $cfg['remetente'])) {
            return 'mail';
        }
    }

    if (modoDev() && chamadaLocal()) {
        $pasta = __DIR__ . '/_emails';

        if (!is_dir($pasta)) {
            @mkdir($pasta, 0775, true);
        }

        @file_put_contents(
            $pasta . '/recuperacao.log',
            '[' . agora() . '] ' . $usuario['email'] . ' -> ' . $link . "\n",
            FILE_APPEND
        );

        return 'log';
    }

    return null;
}
