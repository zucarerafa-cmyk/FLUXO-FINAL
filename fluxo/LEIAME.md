# FLUXO – site conectado ao banco de dados MySQL + painel administrativo

Tudo o que antes ficava no localStorage (contas, login, reservas, favoritos,
estoque, recuperação de senha) agora fica no banco **fluxo** (MySQL), por meio
de uma API em PHP (pasta `api/`). O design do site não foi alterado.

## Como rodar no XAMPP

1. No **XAMPP Control Panel**, clique em **Start** em **Apache** e **MySQL**.
2. Copie a pasta **fluxo** deste zip para `C:\xampp\htdocs\` (fica `C:\xampp\htdocs\fluxo`).
3. Banco de dados no phpMyAdmin (`http://localhost/phpmyadmin`):
   - **Banco novo:** aba **Importar** (sem selecionar banco) e importe
     `banco/01_estrutura.sql` e depois `banco/02_dados_iniciais.sql`.
   - **Banco que você já importou antes:** na aba **SQL** do banco `fluxo`, rode o
     `banco/04_atualizar_banco_ja_importado.sql` (acrescenta a coluna "cidade" e
     acerta 3 nomes). Ou, se preferir, reimporte o 01 e o 02 (apaga e recria tudo).
4. Abra **http://localhost/fluxo/** (não abra o `index.html` clicando duas vezes:
   sem o Apache o site não consegue falar com o banco).

Contas de teste (já estão no banco): `ana.souza@example.com` / `Fluxo@123`
(e as outras 11 contas de clientes, mesma senha). Administrador do banco:
`admin@example.com` / `Admin@123`. Você também pode criar uma conta nova em "Cadastrar".

Se o MySQL do XAMPP tiver senha, ajuste `api/config.php`.

## O que mudou

| Arquivo | Mudança |
|---|---|
| `api/` (novo) | API em PHP: `auth.php` (cadastro, login, perfil, senha, excluir conta, recuperar senha), `reservas.php` (criar/cancelar), `favoritos.php`, `bootstrap.php` (dados da página), `nucleo.php` (funções comuns), `config.php` (configurações) |
| `conta.js` | Reescrito: conversa com a API em vez do localStorage |
| `estoque.js` | Estoque e ocupação vêm do banco (tabela `estoque` e reservas) |
| `extras.js` | Favoritos gravados no banco |
| `cadastro.js`, `login.js`, `redefinir-senha.js`, `perfil.js`, `pagamento.js`, `reserva-concluida.js`, `reserva.js`, `produto.js`, `produtos.js` | Passaram a esperar os dados do servidor e a gravar pela API |
| `produtos.html`, `reserva.html` | Preço da barraca de R$ 60 para **R$ 40/dia** (igual à página do produto, ao perfil e ao banco) |
| `login.html`, `email-config.js` | `email-config.js` foi removido: a configuração de e-mail agora fica em `api/config.php` |
| `admin.html`, `admin.css`, `admin.js` (novos) | Painel administrativo |
| `api/admin.php`, `api/admin_exportar.php` (novos) | API do painel e exportação em CSV |
| `banco/` (novo) | Os SQLs de estrutura, dados, verificação e atualização |

## Painel administrativo

Abra **http://localhost/fluxo/admin.html** (o endereço não aparece nos menus do site, de
propósito). Entre com `admin@example.com` / `Admin@123` (o administrador que já está no banco).
Só quem está na tabela `administradores` consegue entrar; a API confere isso em toda ação.

| Aba | O que tem |
|---|---|
| **Visão geral** | Receita, lucro, custos, a receber, ticket médio, gráfico por mês, formas de pagamento, reservas por status, mais alugados, agenda de hoje (retiradas/devoluções) e últimas reservas. Filtro por período (30 dias a "tudo" ou datas livres). |
| **Reservas** | Lista com busca (código, cliente, e-mail), filtros (status, pagamento, datas) e paginação. Em cada reserva: detalhes completos e as ações **marcar retirada**, **concluir devolução**, **cancelar** (estorna o pagamento), **confirmar pagamento** e **estornar**. Exporta CSV. |
| **Estoque** | Frota por equipamento, em uso hoje e disponível hoje. **Editar** as quantidades por unidade (aluguel, venda, mínimo), o custo de compra e o preço de venda. O sistema recusa uma frota menor do que as reservas já feitas exigem. |
| **Clientes** | Lista com busca, total gasto, reservas e compras. Detalhes do cliente e **bloquear/reativar** a conta (quem está bloqueado não consegue entrar nem reservar). Exporta CSV. |
| **Financeiro** | Resultado mês a mês, locações x vendas, formas de pagamento, receita por categoria, equipamentos que mais faturam, **pagamentos pendentes** (com botão confirmar), **cancelamentos e estornos** (nunca contam como receita) e todas as movimentações. **Registrar venda** no balcão e **cancelar venda** (devolve ao estoque). Exporta CSV. |

Regras do financeiro: **receita = pagamentos com status "aprovado"**. Cancelado, estornado,
recusado e pendente nunca entram na receita; o pendente aparece em "a receber".

Notas:
- Quando uma devolução é concluída antes do prazo, os equipamentos voltam a ficar disponíveis.
- Os preços da diária **não** são editáveis no painel: eles aparecem também nas páginas do site
  (HTML) e o servidor confere que os dois batem. Para mudar um preço, altere as duas coisas.
- Antes de publicar o site, troque a senha do administrador e ponha `'modo_dev' => false`
  em `api/config.php`.

## Regras importantes (feitas no servidor, não no navegador)

- **Estoque e preço são conferidos no servidor** na hora de reservar: o navegador
  não consegue forçar um preço nem reservar além do estoque. Duas pessoas reservando
  o mesmo item ao mesmo tempo ficam em fila (sem estourar o estoque).
- **Senhas** ficam com `password_hash` do PHP. As contas de teste do banco usam o hash
  antigo do site e são convertidas automaticamente no primeiro login.
- **Pagamento:** o site simula a cobrança. Cartão e Pix entram como *aprovados*;
  boleto fica *pendente* (só vira receita quando pago). Os dados do cartão
  **nunca** são enviados ao servidor.
- **Cancelar reserva** (só as agendadas): o pagamento aprovado vira *estornado* e o
  pendente vira *cancelado*. Cancelamento nunca gera receita.
- **Excluir conta:** os dados pessoais são apagados (conta anonimizada) e as reservas
  futuras são canceladas; o histórico financeiro continua no banco, sem identificação.
- **Login:** cookie de sessão do PHP (30 dias se marcar "Lembrar-me").

## Recuperação de senha (e-mail)

O e-mail agora é enviado pelo **servidor** (o código nunca passa pelo navegador).
Para enviar de verdade, configure o EmailJS em `api/config.php` (veja os comentários
lá). Sem configurar, em `localhost` o link aparece na própria mensagem da tela (modo de
estudo) e fica gravado em `api/_emails/recuperacao.log`. Em um site publicado,
coloque `'modo_dev' => false`.

## O que continua no navegador

- A escolha de tema claro/escuro (`localStorage`) e dados temporários da reserva em
  andamento entre uma página e outra (`sessionStorage`). Nada disso é dado de negócio.

## O que o site ainda não usa do banco

A tabela **atendimentos** existe e tem dados, mas ainda não tem tela (nem no site, nem no painel).
