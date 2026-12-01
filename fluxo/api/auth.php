<?php
/* ==========================================================
   POST api/auth.php   { "acao": "...", ... }

   Ações: cadastrar, entrar, sair, atualizar_perfil, alterar_senha,
          excluir_conta, recuperar_solicitar, recuperar_validar,
          recuperar_redefinir
========================================================== */

require __DIR__ . '/nucleo.php';

exigirPost();

$dados = corpo();
$acao = (string) ($dados['acao'] ?? '');
$pdo = db();

switch ($acao) {

    /* ---------------- criar conta ---------------- */
    case 'cadastrar':
        $nome = limparNome((string) ($dados['nome'] ?? ''));
        $email = normalizarEmail($dados['email'] ?? '');
        $senha = (string) ($dados['senha'] ?? '');

        if (!nomeValido($nome)) {
            falhar('nome', 'Informe seu nome completo.');
        }
        if (!emailValido($email)) {
            falhar('email', 'Informe um e-mail válido.');
        }
        if (!senhaForte($senha)) {
            falhar('senha', 'A senha deve ter 8 caracteres ou mais, com letras e números.');
        }

        $st = $pdo->prepare('SELECT 1 FROM usuarios WHERE email = :e');
        $st->execute([':e' => $email]);

        if ($st->fetch()) {
            falhar('email_existente', 'Este e-mail já está cadastrado. Tente entrar na sua conta.', 409);
        }

        try {
            $pdo->prepare(
                'INSERT INTO usuarios (nome, email, senha_hash, criado_em)
                 VALUES (:n, :e, :s, :c)'
            )->execute([
                ':n' => $nome,
                ':e' => $email,
                ':s' => password_hash($senha, PASSWORD_DEFAULT),
                ':c' => agora(),
            ]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                falhar('email_existente', 'Este e-mail já está cadastrado. Tente entrar na sua conta.', 409);
            }
            throw $e;
        }

        responder(['ok' => true, 'email' => $email]);
        break;

    /* ---------------- login ---------------- */
    case 'entrar':
        iniciarSessao();

        $email = normalizarEmail($dados['email'] ?? '');
        $senha = (string) ($dados['senha'] ?? '');
        $lembrar = !empty($dados['lembrar']);

        // Depois de 5 erros seguidos, espera 30 segundos.
        $bloqueio = (int) ($_SESSION['bloqueado_ate'] ?? 0);

        if ($bloqueio > time()) {
            falhar(
                'muitas_tentativas',
                'Muitas tentativas. Aguarde ' . ($bloqueio - time()) . ' segundos e tente de novo.',
                429
            );
        }

        $st = $pdo->prepare('SELECT * FROM usuarios WHERE email = :e AND ativo = 1');
        $st->execute([':e' => $email]);
        $u = $st->fetch();

        // Mesmo sem conta, confere um hash falso: o tempo de resposta não revela se o e-mail existe.
        $hashFalso = '$2y$10$usesomesillystringforsaltgvZkCbV4zGZ3Z9mTq7mZ3p8o5c7qJ1u6';
        $ok = $u
            ? conferirSenha($senha, $email, $u['senha_hash'])
            : (password_verify($senha, $hashFalso) && false);

        if (!$ok) {
            $_SESSION['falhas'] = (int) ($_SESSION['falhas'] ?? 0) + 1;

            if ($_SESSION['falhas'] >= 5) {
                $_SESSION['falhas'] = 0;
                $_SESSION['bloqueado_ate'] = time() + 30;
            }

            falhar('credenciais', 'E-mail ou senha incorretos.', 401);
        }

        // Guarda o hash novo (o do PHP) no lugar do hash antigo do site.
        if (precisaAtualizarHash($u['senha_hash'])) {
            $pdo->prepare('UPDATE usuarios SET senha_hash = :h WHERE id = :id')
                ->execute([':h' => password_hash($senha, PASSWORD_DEFAULT), ':id' => $u['id']]);
        }

        session_regenerate_id(true);
        $_SESSION = [
            'uid'     => (int) $u['id'],
            'lembrar' => $lembrar,
        ];
        enviarCookieSessao($lembrar);

        responder([
            'ok'     => true,
            'sessao' => ['nome' => $u['nome'], 'email' => $u['email']],
        ]);
        break;

    /* ---------------- sair ---------------- */
    case 'sair':
        encerrarSessao();
        responder(['ok' => true]);
        break;

    /* ---------------- editar perfil ---------------- */
    case 'atualizar_perfil':
        $u = exigirLogin();
        $campos = [];
        $params = [':id' => $u['id']];

        if (array_key_exists('nome', $dados)) {
            $nome = limparNome((string) $dados['nome']);

            if (!nomeValido($nome)) {
                falhar('nome', 'Informe seu nome completo.');
            }

            $campos[] = 'nome = :nome';
            $params[':nome'] = $nome;
        }

        if (array_key_exists('telefone', $dados)) {
            $tel = trim((string) $dados['telefone']);

            if (strlen($tel) > 20) {
                falhar('telefone', 'Telefone inválido.');
            }

            $campos[] = 'telefone = :tel';
            $params[':tel'] = $tel === '' ? null : $tel;
        }

        if (array_key_exists('cpf', $dados)) {
            $cpf = trim((string) $dados['cpf']);

            if (strlen($cpf) > 14) {
                falhar('cpf', 'CPF inválido.');
            }

            $campos[] = 'cpf = :cpf';
            $params[':cpf'] = $cpf === '' ? null : $cpf;
        }

        if (array_key_exists('cidade', $dados)) {
            $cidade = limparNome((string) $dados['cidade']);

            if (strlen($cidade) > 80) {
                falhar('cidade', 'Cidade muito longa.');
            }

            $campos[] = 'cidade = :cidade';
            $params[':cidade'] = $cidade === '' ? null : $cidade;
        }

        if ($campos) {
            $pdo->prepare('UPDATE usuarios SET ' . implode(', ', $campos) . ' WHERE id = :id')
                ->execute($params);
        }

        $st = $pdo->prepare('SELECT * FROM usuarios WHERE id = :id');
        $st->execute([':id' => $u['id']]);
        $novo = $st->fetch();

        responder([
            'ok'      => true,
            'sessao'  => ['nome' => $novo['nome'], 'email' => $novo['email']],
            'usuario' => usuarioParaCliente($novo),
        ]);
        break;

    /* ---------------- trocar senha ---------------- */
    case 'alterar_senha':
        $u = exigirLogin();
        $atual = (string) ($dados['atual'] ?? '');
        $nova = (string) ($dados['nova'] ?? '');

        if (!conferirSenha($atual, $u['email'], $u['senha_hash'])) {
            falhar('senha_atual', 'Senha atual incorreta.', 403);
        }
        if (!senhaForte($nova)) {
            falhar('senha', 'A senha deve ter 8 caracteres ou mais, com letras e números.');
        }

        $pdo->prepare('UPDATE usuarios SET senha_hash = :h WHERE id = :id')
            ->execute([':h' => password_hash($nova, PASSWORD_DEFAULT), ':id' => $u['id']]);

        session_regenerate_id(true);
        enviarCookieSessao(!empty($_SESSION['lembrar']));

        responder(['ok' => true]);
        break;

    /* ---------------- excluir conta ---------------- */
    case 'excluir_conta':
        $u = exigirLogin();
        $senha = (string) ($dados['senha'] ?? '');

        if (!conferirSenha($senha, $u['email'], $u['senha_hash'])) {
            falhar('senha_atual', 'Senha incorreta.', 403);
        }

        sincronizarStatus($pdo);

        $st = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE usuario_id = :u AND status = 'em_andamento'");
        $st->execute([':u' => $u['id']]);

        if ((int) $st->fetchColumn() > 0) {
            falhar(
                'reserva_em_andamento',
                'Você tem equipamentos em uso. Devolva-os antes de excluir a conta.',
                409
            );
        }

        $pdo->beginTransaction();

        // Reservas futuras são canceladas (e estornadas): os equipamentos voltam ao estoque.
        $st = $pdo->prepare("SELECT id FROM reservas WHERE usuario_id = :u AND status = 'agendada'");
        $st->execute([':u' => $u['id']]);

        foreach ($st->fetchAll() as $r) {
            cancelarReservaNoBanco($pdo, (int) $r['id']);
        }

        $pdo->prepare('DELETE FROM favoritos WHERE usuario_id = :u')->execute([':u' => $u['id']]);
        $pdo->prepare('DELETE FROM recuperacoes_senha WHERE usuario_id = :u')->execute([':u' => $u['id']]);

        // O histórico de vendas, reservas e pagamentos continua no banco (é registro
        // financeiro), mas sem nenhum dado pessoal: a conta é anonimizada.
        $pdo->prepare(
            "UPDATE usuarios
                SET nome = 'Conta excluída', email = :e, senha_hash = :h,
                    telefone = NULL, cpf = NULL, cidade = NULL, ativo = 0
              WHERE id = :id"
        )->execute([
            ':e'  => 'excluido-' . $u['id'] . '@removido.invalid',
            ':h'  => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
            ':id' => $u['id'],
        ]);

        $pdo->commit();
        encerrarSessao();

        responder(['ok' => true]);
        break;

    /* ---------------- recuperação de senha ---------------- */
    case 'recuperar_solicitar':
        iniciarSessao();

        $email = normalizarEmail($dados['email'] ?? '');

        if (!emailValido($email)) {
            falhar('email', 'Informe um e-mail válido.');
        }

        $cfgRec = config()['recuperacao'];
        $intervalo = (int) $cfgRec['intervalo_segundos'];
        $minutos = (int) $cfgRec['validade_minutos'];

        // Intervalo entre pedidos (vale para qualquer e-mail, exista a conta ou não).
        $ultimo = (int) ($_SESSION['recuperacao_envios'][$email] ?? 0);
        $espera = $ultimo + $intervalo - time();

        if ($espera > 0) {
            falhar(
                'aguarde',
                'Você já pediu um e-mail há pouco. Aguarde ' . $espera . ' segundos para pedir outro.',
                429,
                ['espera' => $espera]
            );
        }

        // Sem envio configurado, avisa antes (igual para todo e-mail).
        if (!emailConfigurado() && !(modoDev() && chamadaLocal())) {
            falhar(
                'nao_configurado',
                'O envio de e-mails ainda não foi configurado neste site. Fale com a FLUXO pelo WhatsApp ou e-mail.',
                503
            );
        }

        $_SESSION['recuperacao_envios'][$email] = time();

        $st = $pdo->prepare('SELECT * FROM usuarios WHERE email = :e AND ativo = 1');
        $st->execute([':e' => $email]);
        $u = $st->fetch();

        $resposta = ['ok' => true];

        // A resposta é a mesma exista a conta ou não, para não revelar quem está cadastrado.
        if ($u) {
            $codigo = bin2hex(random_bytes(24));
            $hash = hash('sha256', $codigo);

            $pdo->prepare('DELETE FROM recuperacoes_senha WHERE usuario_id = :u')
                ->execute([':u' => $u['id']]);
            $pdo->prepare(
                'INSERT INTO recuperacoes_senha (usuario_id, codigo_hash, criado_em, expira_em)
                 VALUES (:u, :h, :c, :x)'
            )->execute([
                ':u' => $u['id'],
                ':h' => $hash,
                ':c' => agora(),
                ':x' => date('Y-m-d H:i:s', time() + $minutos * 60),
            ]);

            $link = urlBase() . '/redefinir-senha.html?codigo=' . $codigo;
            $via = enviarEmailRecuperacao($u, $link, $minutos);

            if ($via === null) {
                falhar('falha_envio', 'Não conseguimos enviar o e-mail agora. Tente novamente em instantes.', 502);
            }

            // Só no modo de estudo (localhost) o link também volta na resposta,
            // para você testar a tela sem precisar configurar e-mail.
            if ($via === 'log' && modoDev() && chamadaLocal()) {
                $resposta['link_dev'] = $link;
            }
        }

        responder($resposta);
        break;

    case 'recuperar_validar':
        $codigo = (string) ($dados['codigo'] ?? '');

        if (!preg_match('/^[0-9a-f]{48}$/', $codigo)) {
            responder(['ok' => true, 'email' => null]);
        }

        $st = $pdo->prepare(
            'SELECT u.email FROM recuperacoes_senha r
               JOIN usuarios u ON u.id = r.usuario_id
              WHERE r.codigo_hash = :h AND r.usado_em IS NULL
                AND r.expira_em >= :agora AND u.ativo = 1'
        );
        $st->execute([':h' => hash('sha256', $codigo), ':agora' => agora()]);
        $linha = $st->fetch();

        responder(['ok' => true, 'email' => $linha ? $linha['email'] : null]);
        break;

    case 'recuperar_redefinir':
        $codigo = (string) ($dados['codigo'] ?? '');
        $nova = (string) ($dados['nova'] ?? '');

        if (!senhaForte($nova)) {
            falhar('senha', 'A senha deve ter 8 caracteres ou mais, com letras e números.');
        }

        if (!preg_match('/^[0-9a-f]{48}$/', $codigo)) {
            falhar('link_invalido', 'Link inválido ou vencido.', 410);
        }

        $st = $pdo->prepare(
            'SELECT r.id, r.usuario_id, u.email FROM recuperacoes_senha r
               JOIN usuarios u ON u.id = r.usuario_id
              WHERE r.codigo_hash = :h AND r.usado_em IS NULL
                AND r.expira_em >= :agora AND u.ativo = 1'
        );
        $st->execute([':h' => hash('sha256', $codigo), ':agora' => agora()]);
        $linha = $st->fetch();

        if (!$linha) {
            falhar('link_invalido', 'Link inválido ou vencido.', 410);
        }

        $pdo->beginTransaction();
        $pdo->prepare('UPDATE usuarios SET senha_hash = :h WHERE id = :id')
            ->execute([':h' => password_hash($nova, PASSWORD_DEFAULT), ':id' => $linha['usuario_id']]);
        $pdo->prepare('DELETE FROM recuperacoes_senha WHERE usuario_id = :u')
            ->execute([':u' => $linha['usuario_id']]);
        $pdo->commit();

        responder(['ok' => true, 'email' => $linha['email']]);
        break;

    default:
        falhar('acao', 'Ação desconhecida.', 400);
}
