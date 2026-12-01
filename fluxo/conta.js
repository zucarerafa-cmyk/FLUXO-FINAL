/* ==========================================
   FLUXO - CONTA, RESERVAS E FAVORITOS (compartilhado)

   Agora tudo fica no banco de dados MySQL. Este arquivo conversa
   com a API em PHP (pasta "api/") e é o único lugar do site que
   sabe disso: as páginas continuam usando window.FluxoAuth.

   Como funciona:
   - Ao abrir qualquer página, uma chamada a api/bootstrap.php traz
     quem está logado, as reservas e os favoritos dessa pessoa e o
     estoque. Esses dados ficam só na memória da página.
   - FluxoAuth.pronto é uma Promise que termina quando os dados
     chegaram; os scripts das páginas esperam por ela.
   - Para gravar (cadastrar, entrar, reservar...) cada função chama
     a API e devolve uma Promise com { ok: true/false, ... }.
   - O login é um cookie de sessão do servidor (PHP): a senha nunca
     fica salva no navegador.
========================================== */

(function () {
    "use strict";

    const API = "api/";

    const dados = {
        sessao: null,
        usuario: null,
        reservas: [],
        favoritos: []
    };

    /* ---------- armazenamento seguro (só para avisos entre páginas) ---------- */

    function ler(armazenamento, chave) {
        try {
            return armazenamento.getItem(chave);
        } catch (e) {
            return null;
        }
    }

    function gravar(armazenamento, chave, valor) {
        try {
            armazenamento.setItem(chave, valor);
            return true;
        } catch (e) {
            return false;
        }
    }

    function remover(armazenamento, chave) {
        try {
            armazenamento.removeItem(chave);
        } catch (e) {
            // sem problemas
        }
    }

    /* ---------- conversa com o servidor ---------- */

    // Nunca "quebra": sempre devolve um objeto { ok: true/false, ... }.
    function chamar(arquivo, corpo) {
        const opcoes = {
            method: "POST",
            credentials: "same-origin",
            headers: {
                "Content-Type": "application/json",
                "X-Requested-With": "fluxo"
            },
            body: JSON.stringify(corpo || {})
        };

        return fetch(API + arquivo, opcoes).then(function (resposta) {
            return resposta.json().catch(function () {
                return { ok: false, erro: "resposta_invalida" };
            }).then(function (json) {
                json.status = resposta.status;
                return json;
            });
        }).catch(function () {
            return {
                ok: false,
                erro: "rede",
                mensagem: "Não foi possível falar com o servidor. Confira se o Apache e o MySQL estão ligados."
            };
        });
    }

    function aplicarBootstrap(json) {
        dados.sessao = json.sessao || null;
        dados.usuario = json.usuario || null;
        dados.reservas = Array.isArray(json.reservas) ? json.reservas : [];
        dados.favoritos = Array.isArray(json.favoritos) ? json.favoritos : [];

        if (window.FluxoEstoque && window.FluxoEstoque.definirDados) {
            window.FluxoEstoque.definirDados(json.estoque || {});
        }
    }

    function limparDados() {
        dados.sessao = null;
        dados.usuario = null;
        dados.reservas = [];
        dados.favoritos = [];
    }

    /* ---------- aviso quando o servidor não responde ---------- */

    function mostrarAvisoServidor(texto) {
        if (document.getElementById("fluxo-aviso-servidor")) {
            return;
        }

        const aviso = document.createElement("div");
        aviso.id = "fluxo-aviso-servidor";
        aviso.setAttribute("role", "alert");
        aviso.style.cssText =
            "position:fixed;left:0;right:0;bottom:0;z-index:99999;padding:12px 16px;" +
            "background:#b42318;color:#fff;font:600 14px/1.4 Arial,sans-serif;text-align:center;";
        aviso.textContent = texto;
        document.body.appendChild(aviso);
    }

    function textoDeErroDoServidor(json) {
        if (window.location.protocol === "file:") {
            return "Abra o site pelo endereço http://localhost/fluxo/ (com Apache e MySQL ligados no XAMPP), " +
                   "e não clicando duas vezes no arquivo.";
        }

        if (json && json.erro === "banco_indisponivel") {
            return json.mensagem;
        }

        return "Servidor indisponível. Confira se o Apache e o MySQL estão ligados no XAMPP.";
    }

    /* ---------- carregamento inicial ---------- */

    // Evita o "piscar" dos botões Entrar/Cadastrar para quem já está logado.
    const estiloNavbar = document.createElement("style");
    estiloNavbar.textContent = ".acoes{visibility:hidden}";
    document.head.appendChild(estiloNavbar);

    const domPronto = new Promise(function (resolver) {
        if (document.readyState === "loading") {
            document.addEventListener("DOMContentLoaded", resolver);
        } else {
            resolver();
        }
    });

    const carregamento = fetch(API + "bootstrap.php", {
        credentials: "same-origin",
        cache: "no-store"
    }).then(function (resposta) {
        return resposta.json().catch(function () {
            return { ok: false, erro: "resposta_invalida" };
        });
    }).catch(function () {
        return { ok: false, erro: "rede" };
    });

    const pronto = Promise.all([carregamento, domPronto]).then(function (resultado) {
        const json = resultado[0];

        if (json && json.ok) {
            aplicarBootstrap(json);
        } else {
            limparDados();
            mostrarAvisoServidor(textoDeErroDoServidor(json));
        }

        atualizarNavbar();
        estiloNavbar.remove();
    });

    /* ---------- utilidades ---------- */

    function normalizarEmail(email) {
        return String(email).trim().toLowerCase();
    }

    function emailValido(email) {
        return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(String(email).trim());
    }

    // Só aceita voltar para páginas do próprio site (ex.: "reserva.html").
    function destinoSeguro(valor) {
        return /^[a-z0-9\-_]+\.html$/i.test(valor || "") ? valor : "index.html";
    }

    function copia(objeto) {
        return objeto ? JSON.parse(JSON.stringify(objeto)) : objeto;
    }

    /* ---------- leitura (usa os dados que já chegaram) ---------- */

    function sessaoAtual() {
        return dados.sessao ? copia(dados.sessao) : null;
    }

    // Só existe o usuário da sessão: a API nunca entrega dados de outras pessoas.
    function buscarUsuario(email) {
        if (dados.usuario && normalizarEmail(email) === dados.usuario.email) {
            return copia(dados.usuario);
        }

        return null;
    }

    function reservasDe(email) {
        if (dados.usuario && normalizarEmail(email) === dados.usuario.email) {
            return copia(dados.reservas);
        }

        return [];
    }

    function favoritosLista() {
        return dados.sessao ? dados.favoritos.slice() : [];
    }

    function favoritosDefinir(lista) {
        dados.favoritos = Array.isArray(lista) ? lista.slice() : [];
    }

    /* ---------- conta ---------- */

    function cadastrar(nome, email, senha) {
        return chamar("auth.php", {
            acao: "cadastrar",
            nome: nome,
            email: email,
            senha: senha
        });
    }

    function entrar(email, senha, lembrar) {
        return chamar("auth.php", {
            acao: "entrar",
            email: email,
            senha: senha,
            lembrar: Boolean(lembrar)
        }).then(function (resposta) {
            if (resposta.ok) {
                dados.sessao = resposta.sessao;
            }

            return resposta;
        });
    }

    function sair() {
        limparDados();
        return chamar("auth.php", { acao: "sair" });
    }

    // Campos aceitos: nome, telefone, cpf, cidade.
    function atualizarUsuario(campos) {
        return chamar("auth.php", Object.assign({ acao: "atualizar_perfil" }, campos))
            .then(function (resposta) {
                if (resposta.ok) {
                    dados.sessao = resposta.sessao;
                    dados.usuario = resposta.usuario;
                }

                return resposta;
            });
    }

    function alterarSenha(atual, nova) {
        return chamar("auth.php", { acao: "alterar_senha", atual: atual, nova: nova });
    }

    function excluirConta(senha) {
        return chamar("auth.php", { acao: "excluir_conta", senha: senha }).then(function (resposta) {
            if (resposta.ok) {
                limparDados();
            }

            return resposta;
        });
    }

    /* ---------- reservas ---------- */

    function criarReserva(reserva) {
        return chamar("reservas.php", Object.assign({ acao: "criar" }, reserva))
            .then(function (resposta) {
                if (resposta.ok && resposta.reserva) {
                    dados.reservas.unshift(resposta.reserva);
                }

                return resposta;
            });
    }

    function cancelarReserva(codigo) {
        return chamar("reservas.php", { acao: "cancelar", codigo: codigo })
            .then(function (resposta) {
                if (resposta.ok && resposta.reserva) {
                    dados.reservas = dados.reservas.map(function (r) {
                        return r.codigo === codigo ? resposta.reserva : r;
                    });
                }

                return resposta;
            });
    }

    /* ---------- favoritos ---------- */

    function alternarFavorito(id) {
        return chamar("favoritos.php", { id: id });
    }

    /* ---------- recuperação de senha ---------- */

    function solicitarRecuperacao(email) {
        return chamar("auth.php", { acao: "recuperar_solicitar", email: email });
    }

    // Devolve o e-mail da conta se o link ainda vale (ou null).
    function validarRecuperacao(codigo) {
        return chamar("auth.php", { acao: "recuperar_validar", codigo: codigo || "" })
            .then(function (resposta) {
                return resposta.ok && resposta.email ? resposta.email : null;
            });
    }

    // Troca a senha. Devolve true se deu certo.
    function redefinirSenha(codigo, novaSenha) {
        return chamar("auth.php", {
            acao: "recuperar_redefinir",
            codigo: codigo || "",
            nova: novaSenha
        }).then(function (resposta) {
            return Boolean(resposta.ok);
        });
    }

    /* ---------- navbar: mostra o nome da pessoa e "Sair" ---------- */

    function atualizarNavbar() {
        const sessao = sessaoAtual();
        const acoes = document.querySelector(".acoes");

        if (!sessao || !acoes) {
            return;
        }

        const primeiroNome = String(sessao.nome || "").trim().split(/\s+/)[0] || "você";

        acoes.textContent = "";

        // A saudação leva para a página de perfil da pessoa.
        const saudacao = document.createElement("a");
        saudacao.href = "perfil.html";
        saudacao.textContent = "Olá, " + primeiroNome;
        saudacao.title = "Ver meu perfil";
        saudacao.style.cssText =
            "color:#004aad;font-size:13px;font-weight:700;white-space:nowrap;" +
            "text-decoration:none;";

        const botaoSair = document.createElement("a");
        botaoSair.href = "login.html";
        botaoSair.className = "botao";
        botaoSair.textContent = "Sair";
        botaoSair.addEventListener("click", function (evento) {
            evento.preventDefault();
            sair().then(function () {
                window.location.href = "login.html";
            });
        });

        acoes.append(saudacao, botaoSair);
    }

    window.FluxoAuth = {
        pronto: pronto,

        sessaoAtual: sessaoAtual,
        buscarUsuario: buscarUsuario,
        reservasDe: reservasDe,
        favoritosLista: favoritosLista,
        favoritosDefinir: favoritosDefinir,

        cadastrar: cadastrar,
        entrar: entrar,
        sair: sair,
        atualizarUsuario: atualizarUsuario,
        alterarSenha: alterarSenha,
        excluirConta: excluirConta,

        criarReserva: criarReserva,
        cancelarReserva: cancelarReserva,
        alternarFavorito: alternarFavorito,

        solicitarRecuperacao: solicitarRecuperacao,
        validarRecuperacao: validarRecuperacao,
        redefinirSenha: redefinirSenha,

        emailValido: emailValido,
        normalizarEmail: normalizarEmail,
        destinoSeguro: destinoSeguro,

        // Avisos curtos entre uma página e outra (ex.: "conta criada").
        ler: ler,
        gravar: gravar,
        remover: remover
    };
})();
