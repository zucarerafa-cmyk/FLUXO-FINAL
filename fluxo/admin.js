/* ==========================================
   FLUXO - PAINEL ADMINISTRATIVO

   Tudo vem do banco de dados pela API (api/admin.php).
   Este arquivo só desenha as telas e chama a API quando alguém
   clica em um botão. Nada é guardado no navegador.
========================================== */

document.addEventListener("DOMContentLoaded", function () {
    "use strict";

    const API = "api/admin.php";

    const $ = function (id) {
        return document.getElementById(id);
    };

    const estado = {
        admin: null,
        aba: "visao",
        periodo: "6m",
        de: "",
        ate: "",
        reservas: { pagina: 1, status: "", busca: "", pagamento: "", de: "", ate: "", agenda: "" },
        clientes: { pagina: 1, busca: "", situacao: "" },
        fin: { pagina: 1, busca: "", tipo: "", pagamento: "" },
        estoque: [],
        estoqueUnidades: [],
        opcoesVenda: null
    };

    /* ==========================================
       UTILIDADES
    ========================================== */

    function esc(valor) {
        return String(valor === null || valor === undefined ? "" : valor)
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#39;");
    }

    const formatoMoeda = new Intl.NumberFormat("pt-BR", { style: "currency", currency: "BRL" });

    function brl(valor) {
        return formatoMoeda.format(Number(valor) || 0);
    }

    function inteiro(valor) {
        return new Intl.NumberFormat("pt-BR").format(Number(valor) || 0);
    }

    function dataBR(texto) {
        const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(texto || "");
        return m ? m[3] + "/" + m[2] + "/" + m[1] : "—";
    }

    function dataHoraBR(texto) {
        const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(texto || "");
        return m ? m[3] + "/" + m[2] + "/" + m[1] + " " + m[4] + ":" + m[5] : "—";
    }

    const MESES = ["jan", "fev", "mar", "abr", "mai", "jun", "jul", "ago", "set", "out", "nov", "dez"];

    function rotuloMes(texto) {
        const m = /^(\d{4})-(\d{2})$/.exec(texto || "");
        return m ? MESES[Number(m[2]) - 1] + "/" + m[1].slice(2) : texto;
    }

    function debounce(funcao, espera) {
        let relogio = null;

        return function () {
            const args = arguments;
            clearTimeout(relogio);
            relogio = setTimeout(function () {
                funcao.apply(null, args);
            }, espera);
        };
    }

    const STATUS_RESERVA = {
        agendada: { texto: "Agendada", cor: "azul" },
        em_andamento: { texto: "Em andamento", cor: "verde" },
        concluida: { texto: "Concluída", cor: "" },
        cancelada: { texto: "Cancelada", cor: "vermelho" }
    };

    const STATUS_VENDA = {
        pendente: { texto: "Pendente", cor: "amarelo" },
        concluida: { texto: "Concluída", cor: "" },
        cancelada: { texto: "Cancelada", cor: "vermelho" }
    };

    const STATUS_PAGAMENTO = {
        aprovado: { texto: "Aprovado", cor: "verde" },
        pendente: { texto: "Pendente", cor: "amarelo" },
        estornado: { texto: "Estornado", cor: "vermelho" },
        cancelado: { texto: "Cancelado", cor: "" },
        recusado: { texto: "Recusado", cor: "vermelho" }
    };

    const METODOS = { cartao: "Cartão", pix: "Pix", boleto: "Boleto" };

    function selo(mapa, chave) {
        const info = mapa[chave] || { texto: chave || "—", cor: "" };
        return '<span class="ad-selo ' + info.cor + '">' + esc(info.texto) + "</span>";
    }

    function seloOperacao(tipo, status) {
        return selo(tipo === "venda" ? STATUS_VENDA : STATUS_RESERVA, status);
    }

    function nomeMetodo(chave) {
        return METODOS[chave] || chave || "—";
    }

    function vazio(texto) {
        return '<div class="ad-vazio">' + esc(texto) + "</div>";
    }

    function carregando(texto) {
        return '<div class="ad-carregando">' + esc(texto || "Carregando...") + "</div>";
    }

    function erroBloco(texto) {
        return '<div class="ad-erro-bloco" role="alert">' + esc(texto) + "</div>";
    }

    /* ==========================================
       CONVERSA COM A API
    ========================================== */

    // Nunca "quebra": sempre devolve { ok: true/false, ... }.
    function api(acao, dados) {
        return fetch(API, {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/json", "X-Requested-With": "fluxo" },
            body: JSON.stringify(Object.assign({ acao: acao }, dados || {}))
        }).then(function (resposta) {
            return resposta.json().catch(function () {
                return { ok: false, erro: "resposta_invalida", mensagem: "O servidor respondeu algo inesperado." };
            });
        }).then(function (json) {
            if (json && json.erro === "nao_admin" && estado.admin) {
                estado.admin = null;
                mostrarLogin("Sua sessão expirou. Entre novamente.");
            }

            return json;
        }).catch(function () {
            return {
                ok: false,
                erro: "rede",
                mensagem: "Não foi possível falar com o servidor. Confira se o Apache e o MySQL estão ligados."
            };
        });
    }

    /* ==========================================
       AVISO RÁPIDO E JANELAS
    ========================================== */

    let relogioToast = null;

    function toast(texto, erro) {
        const caixa = $("ad-toast");

        caixa.textContent = texto;
        caixa.classList.toggle("erro", Boolean(erro));
        caixa.hidden = false;

        clearTimeout(relogioToast);
        relogioToast = setTimeout(function () {
            caixa.hidden = true;
        }, erro ? 6000 : 3200);
    }

    let aoFecharModal = null;

    function abrirModal(titulo, subtitulo, html, opcoes) {
        const caixa = $("ad-modal-caixa");

        $("ad-modal-titulo").textContent = titulo;
        $("ad-modal-sub").textContent = subtitulo || "";
        $("ad-modal-sub").hidden = !subtitulo;
        $("ad-modal-corpo").innerHTML = html;
        caixa.classList.toggle("estreita", Boolean(opcoes && opcoes.estreita));
        $("ad-modal").hidden = false;
        document.body.style.overflow = "hidden";
        $("ad-modal-fechar").focus();
        aoFecharModal = opcoes && opcoes.aoFechar ? opcoes.aoFechar : null;
    }

    function fecharModal() {
        $("ad-modal").hidden = true;
        $("ad-modal-corpo").innerHTML = "";
        document.body.style.overflow = "";

        if (aoFecharModal) {
            const f = aoFecharModal;
            aoFecharModal = null;
            f();
        }
    }

    // Janela de confirmação (devolve uma Promise com true/false).
    function confirmar(titulo, texto, rotulo, perigo) {
        return new Promise(function (resolver) {
            const fundo = document.createElement("div");

            fundo.className = "ad-modal";
            fundo.style.zIndex = "5500";
            fundo.innerHTML =
                '<div class="ad-modal-caixa estreita" role="alertdialog" aria-modal="true">' +
                '<div class="ad-modal-topo"><div><h3>' + esc(titulo) + "</h3><p>" + esc(texto) + "</p></div></div>" +
                '<div class="ad-modal-rodape" style="margin-top:6px;border-top:none;padding-top:0;">' +
                '<button class="ad-botao-sec" type="button" data-r="nao">Voltar</button>' +
                '<button class="ad-botao ' + (perigo ? "perigo" : "") + '" type="button" data-r="sim">' + esc(rotulo || "Confirmar") + "</button>" +
                "</div></div>";

            function terminar(valor) {
                document.removeEventListener("keydown", aoTeclar, true);
                fundo.remove();
                resolver(valor);
            }

            function aoTeclar(evento) {
                if (evento.key === "Escape") {
                    evento.stopPropagation();
                    terminar(false);
                }
            }

            fundo.addEventListener("click", function (evento) {
                const alvo = evento.target.closest("[data-r]");

                if (alvo) {
                    terminar(alvo.getAttribute("data-r") === "sim");
                } else if (evento.target === fundo) {
                    terminar(false);
                }
            });

            document.addEventListener("keydown", aoTeclar, true);
            document.body.appendChild(fundo);
            fundo.querySelector('[data-r="nao"]').focus();
        });
    }

    $("ad-modal-fechar").addEventListener("click", fecharModal);

    $("ad-modal").addEventListener("mousedown", function (evento) {
        if (evento.target === $("ad-modal")) {
            fecharModal();
        }
    });

    document.addEventListener("keydown", function (evento) {
        if (evento.key === "Escape" && !$("ad-modal").hidden) {
            fecharModal();
        }
    });

    /* ==========================================
       GRÁFICOS (SVG feito aqui mesmo, sem bibliotecas)
    ========================================== */

    const COR_RECEITA = "#00bd70";
    const COR_CUSTO = "#9db8e8";
    const COR_LUCRO = "#004aad";
    const CORES_FATIAS = ["#00bd70", "#004aad", "#f5a623", "#9db8e8", "#c0262d", "#7a8699"];

    function graficoMensal(mensal) {
        if (!mensal.length) {
            return vazio("Nenhuma movimentação neste período.");
        }

        const largura = 640;
        const altura = 270;
        const mEsq = 58;
        const mDir = 10;
        const mTopo = 12;
        const mBase = 34;
        const areaL = largura - mEsq - mDir;
        const areaA = altura - mTopo - mBase;

        let maximo = 0;

        mensal.forEach(function (m) {
            maximo = Math.max(maximo, m.receita, m.custo, m.lucro);
        });

        // Arredonda o topo da escala para um número "redondo".
        const passo = Math.pow(10, Math.floor(Math.log10(maximo || 1)));
        let topo = Math.ceil((maximo || 1) / passo) * passo;

        if (topo / passo < 2) {
            topo = 2 * passo;
        }

        let grade = "";

        for (let i = 0; i <= 4; i++) {
            const valor = (topo / 4) * i;
            const y = mTopo + areaA - (valor / topo) * areaA;

            grade += '<line class="linha-grade" x1="' + mEsq + '" x2="' + (largura - mDir) + '" y1="' + y + '" y2="' + y + '"/>' +
                '<text x="' + (mEsq - 8) + '" y="' + (y + 4) + '" text-anchor="end">' +
                esc(formatoMoeda.format(valor).replace(/\s/g, " ").replace(",00", "")) + "</text>";
        }

        const larguraGrupo = areaL / mensal.length;
        const larguraBarra = Math.min(22, (larguraGrupo - 10) / 3);
        const passoRotulo = Math.ceil(mensal.length / 12);
        let barras = "";

        mensal.forEach(function (m, i) {
            const x0 = mEsq + larguraGrupo * i + (larguraGrupo - larguraBarra * 3) / 2;
            const series = [
                [m.receita, COR_RECEITA, "Receita"],
                [m.custo, COR_CUSTO, "Custos"],
                [Math.max(0, m.lucro), COR_LUCRO, "Lucro"]
            ];

            series.forEach(function (s, j) {
                const h = (s[0] / topo) * areaA;

                barras += '<rect x="' + (x0 + larguraBarra * j) + '" y="' + (mTopo + areaA - h) + '" width="' +
                    (larguraBarra - 2) + '" height="' + Math.max(h, 0) + '" rx="3" fill="' + s[1] + '">' +
                    "<title>" + esc(rotuloMes(m.mes) + " - " + s[2] + ": " + brl(j === 2 ? m.lucro : s[0])) + "</title></rect>";
            });

            if (i % passoRotulo === 0) {
                barras += '<text x="' + (mEsq + larguraGrupo * i + larguraGrupo / 2) + '" y="' + (altura - 12) +
                    '" text-anchor="middle">' + esc(rotuloMes(m.mes)) + "</text>";
            }
        });

        return '<div class="ad-grafico"><svg viewBox="0 0 ' + largura + " " + altura +
            '" role="img" aria-label="Receita, custos e lucro por mês">' + grade + barras + "</svg></div>" +
            '<div class="ad-legenda">' +
            '<span><i style="background:' + COR_RECEITA + '"></i>Receita</span>' +
            '<span><i style="background:' + COR_CUSTO + '"></i>Custos</span>' +
            '<span><i style="background:' + COR_LUCRO + '"></i>Lucro</span></div>';
    }

    function rosca(itens, textoCentro) {
        const total = itens.reduce(function (soma, i) {
            return soma + i.valor;
        }, 0);

        if (!total) {
            return vazio("Sem pagamentos aprovados neste período.");
        }

        const raio = 54;
        const circ = 2 * Math.PI * raio;
        let deslocamento = 0;
        let fatias = "";
        let legenda = "";

        itens.forEach(function (item, i) {
            const cor = CORES_FATIAS[i % CORES_FATIAS.length];
            const parte = (item.valor / total) * circ;

            fatias += '<circle cx="75" cy="75" r="' + raio + '" fill="none" stroke="' + cor + '" stroke-width="22" ' +
                'stroke-dasharray="' + parte + " " + (circ - parte) + '" stroke-dashoffset="' + (-deslocamento) +
                '" transform="rotate(-90 75 75)"><title>' + esc(item.rotulo + ": " + item.texto) + "</title></circle>";
            deslocamento += parte;

            legenda += '<li><span><i style="background:' + cor + '"></i>' + esc(item.rotulo) + "</span><strong>" +
                esc(item.texto) + "</strong></li>";
        });

        return '<div class="ad-rosca"><svg viewBox="0 0 150 150" role="img" aria-label="' + esc(textoCentro) + '">' +
            '<circle cx="75" cy="75" r="' + raio + '" fill="none" stroke="#eef0f4" stroke-width="22"/>' + fatias +
            '<text x="75" y="72" text-anchor="middle" style="font-size:11px">Total</text>' +
            '<text x="75" y="88" text-anchor="middle" style="font-size:12px;font-weight:700;fill:#111827">' +
            esc(textoCentro) + "</text></svg><ul>" + legenda + "</ul></div>";
    }

    function ranking(itens) {
        if (!itens.length) {
            return vazio("Sem dados neste período.");
        }

        const maximo = Math.max.apply(null, itens.map(function (i) {
            return i.valor;
        })) || 1;

        return '<ul class="ad-ranking">' + itens.map(function (i) {
            const cor = i.cor ? ' style="width:' + Math.max(3, (i.valor / maximo) * 100) + "%;background:" + i.cor + '"'
                : ' style="width:' + Math.max(3, (i.valor / maximo) * 100) + '%"';

            return '<li><div class="ad-ranking-topo"><strong>' + esc(i.rotulo) + "</strong><span>" + esc(i.texto) +
                '</span></div><div class="ad-ranking-barra"><i' + cor + "></i></div></li>";
        }).join("") + "</ul>";
    }

    /* ==========================================
       PAGINAÇÃO
    ========================================== */

    function desenharPaginacao(idContainer, info, aoMudar) {
        const el = $(idContainer);
        const total = info.total || 0;
        const porPagina = info.por_pagina || 15;
        const paginas = Math.max(1, Math.ceil(total / porPagina));
        const atual = Math.min(info.pagina || 1, paginas);

        if (!total) {
            el.innerHTML = "";
            return;
        }

        const de = (atual - 1) * porPagina + 1;
        const ate = Math.min(total, atual * porPagina);

        el.innerHTML =
            "<span>Mostrando " + inteiro(de) + "–" + inteiro(ate) + " de " + inteiro(total) + "</span>" +
            '<div class="ad-paginacao-botoes">' +
            '<button class="ad-botao-sec pequeno" type="button" data-pg="-1"' + (atual <= 1 ? " disabled" : "") + ">Anterior</button>" +
            "<span>Página " + atual + " de " + paginas + "</span>" +
            '<button class="ad-botao-sec pequeno" type="button" data-pg="1"' + (atual >= paginas ? " disabled" : "") + ">Próxima</button>" +
            "</div>";

        el.onclick = function (evento) {
            const botao = evento.target.closest("[data-pg]");

            if (botao && !botao.disabled) {
                aoMudar(atual + Number(botao.getAttribute("data-pg")));
            }
        };
    }

    /* ==========================================
       ENTRAR / SAIR
    ========================================== */

    function mostrarLogin(aviso) {
        $("ad-painel").hidden = true;
        $("ad-login").hidden = false;
        $("ad-navbar-acoes").innerHTML = '<a href="index.html" class="botao">Ver o site</a>';

        const caixa = $("ad-login-erro");

        caixa.textContent = aviso || "";
        caixa.hidden = !aviso;
        $("ad-senha").value = "";
    }

    function mostrarPainel() {
        $("ad-login").hidden = true;
        $("ad-painel").hidden = false;

        const primeiro = String(estado.admin.nome || "").trim().split(/\s+/)[0] || "Admin";
        const area = $("ad-navbar-acoes");

        area.innerHTML = '<span class="ad-chip-admin">Olá, ' + esc(primeiro) + '</span>' +
            '<a href="login.html" class="botao" id="ad-sair">Sair</a>';

        $("ad-sair").addEventListener("click", function (evento) {
            evento.preventDefault();
            api("sair").then(function () {
                estado.admin = null;
                mostrarLogin("");
            });
        });

        irParaAba(abaDaUrl(), true);
    }

    $("ad-form-login").addEventListener("submit", function (evento) {
        evento.preventDefault();

        const botao = $("ad-botao-entrar");
        const email = $("ad-email").value.trim();
        const senha = $("ad-senha").value;

        if (!email || !senha) {
            $("ad-login-erro").textContent = "Informe o e-mail e a senha.";
            $("ad-login-erro").hidden = false;
            return;
        }

        botao.disabled = true;
        botao.textContent = "Entrando...";

        api("entrar", { email: email, senha: senha }).then(function (resposta) {
            botao.disabled = false;
            botao.textContent = "Entrar";

            if (!resposta.ok) {
                $("ad-login-erro").textContent = resposta.mensagem || "Não foi possível entrar agora.";
                $("ad-login-erro").hidden = false;
                $("ad-senha").value = "";
                $("ad-senha").focus();
                return;
            }

            estado.admin = resposta.admin;
            mostrarPainel();
        });
    });

    /* ==========================================
       ABAS E PERÍODO
    ========================================== */

    const ABAS = ["visao", "reservas", "estoque", "clientes", "financeiro"];

    function abaDaUrl() {
        const nome = (window.location.hash || "").replace("#", "");

        return ABAS.indexOf(nome) !== -1 ? nome : "visao";
    }

    function irParaAba(aba, forcar) {
        if (ABAS.indexOf(aba) === -1) {
            return;
        }

        estado.aba = aba;

        ABAS.forEach(function (nome) {
            $("sec-" + nome).hidden = nome !== aba;
        });

        document.querySelectorAll(".ad-aba").forEach(function (botao) {
            botao.classList.toggle("ativa", botao.getAttribute("data-aba") === aba);
        });

        $("ad-barra-periodo").hidden = aba !== "visao" && aba !== "financeiro";

        if (window.location.hash !== "#" + aba) {
            history.replaceState(null, "", "#" + aba);
        }

        carregarAba(aba, forcar);
    }

    $("ad-abas").addEventListener("click", function (evento) {
        const botao = evento.target.closest("[data-aba]");

        if (botao) {
            irParaAba(botao.getAttribute("data-aba"), true);
        }
    });

    window.addEventListener("hashchange", function () {
        if (estado.admin) {
            irParaAba(abaDaUrl(), true);
        }
    });

    function dadosDoPeriodo() {
        if (estado.periodo === "custom" && estado.de && estado.ate) {
            return { de: estado.de, ate: estado.ate };
        }

        return { periodo: estado.periodo === "custom" ? "6m" : estado.periodo };
    }

    function textoDoPeriodo(periodo) {
        if (!periodo) {
            return "";
        }

        if (periodo.de === "2000-01-01") {
            return "Todo o histórico";
        }

        return dataBR(periodo.de) + " a " + dataBR(periodo.ate);
    }

    $("ad-periodos").addEventListener("click", function (evento) {
        const botao = evento.target.closest("[data-periodo]");

        if (!botao) {
            return;
        }

        estado.periodo = botao.getAttribute("data-periodo");

        document.querySelectorAll("#ad-periodos .ad-filtro").forEach(function (b) {
            b.classList.toggle("ativo", b === botao);
        });

        $("ad-periodo-datas").hidden = estado.periodo !== "custom";

        if (estado.periodo !== "custom") {
            recarregarPeriodo();
        } else {
            $("ad-periodo-de").focus();
        }
    });

    $("ad-periodo-aplicar").addEventListener("click", function () {
        const de = $("ad-periodo-de").value;
        const ate = $("ad-periodo-ate").value;

        if (!de || !ate || de > ate) {
            toast("Escolha uma data inicial anterior à data final.", true);
            return;
        }

        estado.de = de;
        estado.ate = ate;
        recarregarPeriodo();
    });

    function recarregarPeriodo() {
        estado.fin.pagina = 1;
        carregarAba(estado.aba, true);
    }

    document.addEventListener("click", function (evento) {
        const ir = evento.target.closest("[data-ir-aba]");

        if (ir) {
            irParaAba(ir.getAttribute("data-ir-aba"), true);
        }
    });

    $("ad-atualizar").addEventListener("click", function () {
        carregarAba(estado.aba, true);
    });

    function marcarAtualizado() {
        const agora = new Date();

        $("ad-atualizado").textContent = "Atualizado às " +
            String(agora.getHours()).padStart(2, "0") + ":" + String(agora.getMinutes()).padStart(2, "0");
    }

    function carregarAba(aba, forcar) {
        if (!forcar) {
            return;
        }

        if (aba === "visao") {
            carregarVisao();
        } else if (aba === "reservas") {
            carregarReservas();
        } else if (aba === "estoque") {
            carregarEstoque();
        } else if (aba === "clientes") {
            carregarClientes();
        } else if (aba === "financeiro") {
            carregarFinanceiro();
        }
    }

    /* ==========================================
       VISÃO GERAL
    ========================================== */

    function cartaoKpi(icone, cor, valor, rotulo) {
        return '<div class="ad-kpi"><div class="ad-kpi-icone ' + cor + '"><svg viewBox="0 0 24 24" aria-hidden="true">' +
            icone + "</svg></div><div><strong>" + esc(valor) + "</strong><span>" + esc(rotulo) + "</span></div></div>";
    }

    const ICONES = {
        dinheiro: '<path d="M12 2v20M17 6.5C17 4.6 14.8 3.5 12 3.5S7 4.9 7 7c0 4.4 10 2.6 10 7 0 2.1-2.2 3.5-5 3.5s-5-1.1-5-3"/>',
        grafico: '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>',
        caixa: '<path d="M21 8l-9-5-9 5 9 5 9-5z"/><path d="M3 8v8l9 5 9-5V8"/>',
        relogio: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        calendario: '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M8 2v4M16 2v4M3 10h18"/>',
        pessoas: '<circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-7 7-7s7 3 7 7"/>',
        etiqueta: '<path d="M3 12V3h9l9 9-9 9-9-9z"/><circle cx="8" cy="8" r="1.5"/>',
        x: '<circle cx="12" cy="12" r="9"/><path d="M15 9l-6 6M9 9l6 6"/>'
    };

    function carregarVisao() {
        $("visao-kpis").innerHTML = carregando();
        ["visao-grafico-mensal", "visao-metodos", "visao-status", "visao-top", "visao-recentes"].forEach(function (id) {
            $(id).innerHTML = "";
        });
        $("visao-agenda").innerHTML = "";

        api("painel", dadosDoPeriodo()).then(function (r) {
            if (!r.ok) {
                $("visao-kpis").innerHTML = erroBloco(r.mensagem || "Não foi possível carregar o painel.");
                return;
            }

            const f = r.financeiro;
            const k = f.resumo;

            $("ad-periodo-texto").textContent = textoDoPeriodo(f.periodo);

            $("visao-kpis").innerHTML =
                cartaoKpi(ICONES.dinheiro, "", brl(k.receita), "Receita (pagamentos aprovados)") +
                cartaoKpi(ICONES.grafico, "azul", brl(k.lucro), "Lucro (" + String(k.margem).replace(".", ",") + "% da receita)") +
                cartaoKpi(ICONES.etiqueta, "azul", brl(k.custo), "Custos das operações pagas") +
                cartaoKpi(ICONES.relogio, "amarelo", brl(k.a_receber), "A receber (pagamentos pendentes)") +
                cartaoKpi(ICONES.calendario, "", inteiro(k.locacoes) + " / " + inteiro(k.vendas), "Locações / vendas no período") +
                cartaoKpi(ICONES.dinheiro, "azul", brl(k.ticket_medio), "Ticket médio") +
                cartaoKpi(ICONES.pessoas, "", inteiro(r.clientes.total), inteiro(r.clientes.novos) + " novos no período") +
                cartaoKpi(ICONES.x, "vermelho", brl(k.nao_gerou_receita), inteiro(k.canceladas) + " canceladas (sem receita)");

            $("visao-grafico-mensal").innerHTML = graficoMensal(f.mensal);

            const a = r.agenda;

            $("visao-agenda").innerHTML =
                '<button type="button" data-agenda="retiradas_hoje"><strong>' + inteiro(a.retiradas) + "</strong><span>Retiradas hoje</span></button>" +
                '<button type="button" data-agenda="devolucoes_hoje"><strong>' + inteiro(a.devolucoes) + "</strong><span>Devoluções hoje</span></button>" +
                '<button type="button" data-agenda="em_andamento"><strong>' + inteiro(a.em_andamento) + "</strong><span>Em andamento</span></button>" +
                '<button type="button" data-agenda="agendada"><strong>' + inteiro(a.agendadas) + "</strong><span>Agendadas</span></button>";

            $("visao-metodos").innerHTML = rosca(f.metodos.map(function (m) {
                return { rotulo: nomeMetodo(m.metodo), valor: m.receita, texto: brl(m.receita) };
            }), brl(k.receita));

            const coresStatus = { agendada: "#004aad", em_andamento: "#00bd70", concluida: "#7a8699", cancelada: "#c0262d" };

            $("visao-status").innerHTML = ranking(Object.keys(r.status).map(function (s) {
                return { rotulo: STATUS_RESERVA[s].texto, valor: r.status[s], texto: inteiro(r.status[s]), cor: coresStatus[s] };
            }));

            $("visao-top").innerHTML = ranking(f.top.slice(0, 6).map(function (t) {
                return { rotulo: t.nome, valor: t.unidades, texto: inteiro(t.unidades) + " un. · " + brl(t.receita) };
            }));

            $("visao-recentes").innerHTML = tabelaReservas(r.recentes, true);
            marcarAtualizado();
        });
    }

    $("visao-agenda").addEventListener("click", function (evento) {
        const botao = evento.target.closest("[data-agenda]");

        if (!botao) {
            return;
        }

        const tipo = botao.getAttribute("data-agenda");

        estado.reservas = { pagina: 1, status: "", busca: "", pagamento: "", de: "", ate: "", agenda: "" };

        if (tipo === "retiradas_hoje" || tipo === "devolucoes_hoje") {
            estado.reservas.agenda = tipo;
        } else {
            estado.reservas.status = tipo;
        }

        sincronizarFiltrosReservas();
        irParaAba("reservas", true);
    });

    /* ==========================================
       RESERVAS
    ========================================== */

    function sincronizarFiltrosReservas() {
        const f = estado.reservas;

        $("reservas-busca").value = f.busca;
        $("reservas-pagamento").value = f.pagamento;
        $("reservas-de").value = f.de;
        $("reservas-ate").value = f.ate;

        document.querySelectorAll("#reservas-status .ad-filtro").forEach(function (b) {
            b.classList.toggle("ativo", b.getAttribute("data-status") === f.status);
        });
    }

    function celulaItens(itens) {
        return itens.map(function (i) {
            return i.nome + (i.quantidade > 1 ? " (" + i.quantidade + "x)" : "");
        }).join(", ");
    }

    function tabelaReservas(reservas, resumida) {
        if (!reservas.length) {
            return vazio("Nenhuma reserva encontrada.");
        }

        const linhas = reservas.map(function (r) {
            return "<tr>" +
                '<td><span class="ad-codigo">' + esc(r.codigo) + "</span><br><span class=\"ad-texto-suave\">" + esc(dataBR(r.criada_em)) + "</span></td>" +
                '<td class="ad-celula-nome"><strong>' + esc(r.cliente.nome) + "</strong><span>" + esc(r.cliente.email) + "</span></td>" +
                (resumida ? "" : '<td><div class="ad-mini-lista">' + esc(celulaItens(r.itens)) + "</div></td>") +
                "<td>" + esc(dataBR(r.retirada)) + " → " + esc(dataBR(r.devolucao)) +
                '<br><span class="ad-texto-suave">' + r.dias + (r.dias === 1 ? " dia" : " dias") + "</span></td>" +
                '<td class="num">' + esc(brl(r.total)) + "</td>" +
                "<td>" + selo(STATUS_PAGAMENTO, r.pagamento.status) +
                '<br><span class="ad-texto-suave">' + esc(nomeMetodo(r.pagamento.metodo)) + "</span></td>" +
                "<td>" + selo(STATUS_RESERVA, r.status) + "</td>" +
                '<td class="num"><button class="ad-botao-sec pequeno" type="button" data-acao="reserva-detalhe" data-id="' + r.id + '">Detalhes</button></td>' +
                "</tr>";
        }).join("");

        return '<div class="ad-tabela-caixa"><table class="ad-tabela"><thead><tr>' +
            "<th>Reserva</th><th>Cliente</th>" + (resumida ? "" : "<th>Equipamentos</th>") +
            "<th>Período</th><th class=\"num\">Total</th><th>Pagamento</th><th>Status</th><th></th>" +
            "</tr></thead><tbody>" + linhas + "</tbody></table></div>";
    }

    function carregarReservas() {
        const f = estado.reservas;

        $("reservas-tabela").innerHTML = carregando();

        // O link de exportar leva o mesmo filtro de datas.
        const parametros = new URLSearchParams({ tipo: "reservas" });

        if (f.de) {
            parametros.set("de", f.de);
        }
        if (f.ate) {
            parametros.set("ate", f.ate);
        }

        $("reservas-exportar").href = "api/admin_exportar.php?" + parametros.toString();

        api("reservas_listar", f).then(function (r) {
            if (!r.ok) {
                $("reservas-tabela").innerHTML = erroBloco(r.mensagem || "Não foi possível carregar as reservas.");
                return;
            }

            const c = r.contagens;
            const total = c.agendada + c.em_andamento + c.concluida + c.cancelada;
            const contas = { total: total, agendada: c.agendada, em_andamento: c.em_andamento, concluida: c.concluida, cancelada: c.cancelada };

            document.querySelectorAll("#reservas-status [data-conta]").forEach(function (el) {
                el.textContent = inteiro(contas[el.getAttribute("data-conta")]);
            });

            const aviso = f.agenda === "retiradas_hoje" ? "Mostrando só as retiradas de hoje."
                : f.agenda === "devolucoes_hoje" ? "Mostrando só as devoluções de hoje." : "";

            $("reservas-tabela").innerHTML = (aviso ? '<p class="ad-texto-suave" style="margin-bottom:10px;">' + esc(aviso) + "</p>" : "") +
                tabelaReservas(r.reservas, false);

            desenharPaginacao("reservas-paginacao", r, function (pagina) {
                estado.reservas.pagina = pagina;
                carregarReservas();
            });

            marcarAtualizado();
        });
    }

    $("reservas-status").addEventListener("click", function (evento) {
        const botao = evento.target.closest("[data-status]");

        if (!botao) {
            return;
        }

        estado.reservas.status = botao.getAttribute("data-status");
        estado.reservas.agenda = "";
        estado.reservas.pagina = 1;
        sincronizarFiltrosReservas();
        carregarReservas();
    });

    $("reservas-busca").addEventListener("input", debounce(function () {
        estado.reservas.busca = $("reservas-busca").value.trim();
        estado.reservas.pagina = 1;
        carregarReservas();
    }, 350));

    ["reservas-pagamento", "reservas-de", "reservas-ate"].forEach(function (id) {
        $(id).addEventListener("change", function () {
            estado.reservas.pagamento = $("reservas-pagamento").value;
            estado.reservas.de = $("reservas-de").value;
            estado.reservas.ate = $("reservas-ate").value;
            estado.reservas.pagina = 1;
            carregarReservas();
        });
    });

    $("reservas-limpar").addEventListener("click", function () {
        estado.reservas = { pagina: 1, status: "", busca: "", pagamento: "", de: "", ate: "", agenda: "" };
        sincronizarFiltrosReservas();
        carregarReservas();
    });

    function htmlDetalheReserva(r) {
        const itens = r.itens.map(function (i) {
            return "<tr><td>" + esc(i.nome) + '</td><td class="num">' + i.quantidade + '</td><td class="num">' + esc(brl(i.preco_dia)) +
                '</td><td class="num">' + esc(brl(i.total)) + "</td></tr>";
        }).join("");

        const pagou = r.pagamento.status === "aprovado";
        const botoes = [];

        if (r.status === "agendada") {
            botoes.push('<button class="ad-botao-sec" type="button" data-acao="res-retirar" data-id="' + r.id + '">Marcar como retirada</button>');
        }
        if (r.status === "em_andamento") {
            botoes.push('<button class="ad-botao" type="button" data-acao="res-concluir" data-id="' + r.id + '">Concluir devolução</button>');
        }
        if (r.pagamento.status === "pendente" && r.status !== "cancelada") {
            botoes.push('<button class="ad-botao" type="button" data-acao="pag-aprovar" data-tipo="reserva" data-id="' + r.id + '">Confirmar pagamento</button>');
        }
        if (pagou) {
            botoes.push('<button class="ad-botao-sec perigo" type="button" data-acao="pag-estornar" data-tipo="reserva" data-id="' + r.id + '">Estornar pagamento</button>');
        }
        if (r.status === "agendada") {
            botoes.push('<button class="ad-botao perigo" type="button" data-acao="res-cancelar" data-id="' + r.id + '">Cancelar reserva</button>');
        }

        return '<div class="ad-dl">' +
            "<div><span>Status</span><strong>" + selo(STATUS_RESERVA, r.status) + "</strong></div>" +
            "<div><span>Pagamento</span><strong>" + selo(STATUS_PAGAMENTO, r.pagamento.status) + " " + esc(nomeMetodo(r.pagamento.metodo)) + "</strong></div>" +
            "<div><span>Cliente</span><strong>" + esc(r.cliente.nome) + "</strong></div>" +
            "<div><span>Contato</span><strong>" + esc(r.cliente.email) + (r.cliente.telefone ? "<br>" + esc(r.cliente.telefone) : "") + "</strong></div>" +
            "<div><span>Retirada</span><strong>" + esc(dataBR(r.retirada)) + " · " + esc(r.un_retirada) + "</strong></div>" +
            "<div><span>Devolução</span><strong>" + esc(dataBR(r.devolucao)) + " · " + esc(r.un_devolucao) + "</strong></div>" +
            "<div><span>Reserva feita em</span><strong>" + esc(dataHoraBR(r.criada_em)) + "</strong></div>" +
            "<div><span>" + (r.status === "cancelada" ? "Cancelada em" : "Pago em") + "</span><strong>" +
            esc(r.status === "cancelada" ? dataHoraBR(r.cancelada_em) : dataHoraBR(r.pagamento.pago_em)) + "</strong></div>" +
            "</div>" +
            '<h4 class="ad-subtitulo">Equipamentos</h4>' +
            '<div class="ad-tabela-caixa"><table class="ad-tabela"><thead><tr><th>Item</th><th class="num">Qtd.</th><th class="num">Diária</th><th class="num">Total (' +
            r.dias + (r.dias === 1 ? " dia" : " dias") + ")</th></tr></thead><tbody>" + itens + "</tbody></table></div>" +
            '<div class="ad-resumo-valores">' +
            "<div><span>Subtotal</span><span>" + esc(brl(r.subtotal)) + "</span></div>" +
            "<div><span>Taxa de serviço</span><span>" + esc(brl(r.taxa)) + "</span></div>" +
            (r.desconto > 0 ? "<div><span>Desconto</span><span>- " + esc(brl(r.desconto)) + "</span></div>" : "") +
            '<div class="total"><span>Total</span><span>' + esc(brl(r.total)) + "</span></div>" +
            "<div><span>Custo da operação</span><span>" + esc(brl(r.custo)) + "</span></div>" +
            "<div><span>Lucro (só se o pagamento está aprovado)</span><span class=\"" + (pagou ? "ad-positivo" : "") + '">' + esc(brl(r.lucro)) + "</span></div>" +
            "</div>" +
            (r.pagamento.transacao ? '<p class="ad-texto-suave" style="margin-top:10px;">Transação: ' + esc(r.pagamento.transacao) + "</p>" : "") +
            (botoes.length ? '<div class="ad-modal-rodape">' + botoes.join("") + "</div>" : "");
    }

    function mostrarReservaNaJanela(r) {
        abrirModal("Reserva " + r.codigo, "Feita por " + r.cliente.nome, htmlDetalheReserva(r));
    }

    // Abre a janela de detalhes de qualquer reserva (da lista, de um cliente ou das movimentações).
    function abrirReserva(id) {
        abrirModal("Reserva", "", carregando());

        api("reserva_detalhe", { id: id }).then(function (r) {
            if (!r.ok || !r.reserva) {
                $("ad-modal-corpo").innerHTML = erroBloco(r.mensagem || "Não foi possível carregar esta reserva.");
                return;
            }

            mostrarReservaNaJanela(r.reserva);
        });
    }

    /* ==========================================
       ESTOQUE
    ========================================== */

    function carregarEstoque() {
        $("estoque-tabela").innerHTML = carregando();
        $("estoque-kpis").innerHTML = "";

        api("estoque_listar").then(function (r) {
            if (!r.ok) {
                $("estoque-tabela").innerHTML = erroBloco(r.mensagem || "Não foi possível carregar o estoque.");
                return;
            }

            estado.estoque = r.equipamentos;
            estado.estoqueUnidades = r.unidades;

            const s = r.resumo;

            $("estoque-kpis").innerHTML =
                cartaoKpi(ICONES.caixa, "", inteiro(s.frota), "Unidades na frota de aluguel") +
                cartaoKpi(ICONES.calendario, "azul", inteiro(s.em_uso), "Em uso hoje") +
                cartaoKpi(ICONES.dinheiro, "", inteiro(s.disponivel), "Disponíveis hoje") +
                cartaoKpi(ICONES.etiqueta, s.esgotados ? "vermelho" : "amarelo", inteiro(s.esgotados),
                    "Equipamentos esgotados hoje · " + inteiro(s.para_venda) + " unidades à venda");

            desenharEstoque();
            marcarAtualizado();
        });
    }

    function desenharEstoque() {
        const busca = $("estoque-busca").value.trim().toLowerCase();
        const lista = estado.estoque.filter(function (e) {
            return !busca || (e.nome + " " + e.categoria).toLowerCase().indexOf(busca) !== -1;
        });

        if (!lista.length) {
            $("estoque-tabela").innerHTML = vazio("Nenhum equipamento encontrado.");
            return;
        }

        const linhas = lista.map(function (e) {
            const pct = e.frota ? Math.round((e.em_uso / e.frota) * 100) : 0;
            const classeBarra = pct >= 100 ? "cheia" : pct >= 60 ? "media" : "";
            const seloDisp = e.frota === 0 ? '<span class="ad-selo">Sem frota</span>'
                : e.disponivel === 0 ? '<span class="ad-selo vermelho">Esgotado</span>'
                : e.disponivel <= 1 ? '<span class="ad-selo amarelo">' + e.disponivel + " disponível</span>"
                : '<span class="ad-selo verde">' + e.disponivel + " disponíveis</span>";

            return "<tr>" +
                '<td><div class="ad-produto-celula"><div class="ad-foto">' +
                (e.imagem ? '<img src="' + esc(e.imagem) + '" alt="">' : "") + "</div>" +
                '<div class="ad-celula-nome"><strong>' + esc(e.nome) + "</strong><span>" + esc(e.categoria) + "</span></div></div></td>" +
                '<td class="num"><strong>' + e.frota + "</strong></td>" +
                '<td class="num">' + e.em_uso + '<div class="ad-barra-uso"><i class="' + classeBarra + '" style="width:' + Math.min(100, pct) + '%"></i></div></td>' +
                "<td>" + seloDisp + "</td>" +
                '<td class="num">' + esc(brl(e.custo_aquisicao)) + "</td>" +
                '<td class="num"><button class="ad-botao-sec pequeno" type="button" data-acao="estoque-editar" data-id="' + e.id + '">Editar</button></td>' +
                "</tr>";
        }).join("");

        $("estoque-tabela").innerHTML = '<div class="ad-tabela-caixa"><table class="ad-tabela"><thead><tr>' +
            "<th>Equipamento</th><th class=\"num\">Frota</th><th class=\"num\">Em uso hoje</th><th>Disponibilidade</th>" +
            '<th class="num">Custo de aquisição</th><th></th></tr></thead><tbody>' + linhas + "</tbody></table></div>";
    }

    $("estoque-busca").addEventListener("input", debounce(desenharEstoque, 200));

    function abrirEdicaoEstoque(id) {
        const e = estado.estoque.filter(function (x) {
            return x.id === id;
        })[0];

        if (!e) {
            return;
        }

        const linhas = estado.estoqueUnidades.map(function (u) {
            const x = e.unidades.filter(function (l) {
                return l.unidade_id === u.id;
            })[0] || { locacao: 0, venda: 0, minimo: 0 };

            return "<tr><td>" + esc(u.nome) + "</td>" +
                '<td class="num"><input class="ad-campo" type="number" min="0" max="9999" step="1" data-u="' + u.id + '" data-c="locacao" value="' + x.locacao + '" aria-label="Aluguel em ' + esc(u.nome) + '"></td>' +
                '<td class="num"><input class="ad-campo" type="number" min="0" max="9999" step="1" data-u="' + u.id + '" data-c="minimo" value="' + x.minimo + '" aria-label="Mínimo em ' + esc(u.nome) + '"></td></tr>';
        }).join("");

        abrirModal("Editar estoque", e.nome + " · " + e.categoria,
            '<div class="ad-aviso-form" id="ed-erro" role="alert" hidden></div>' +
            '<form id="form-estoque" novalidate>' +
            '<div class="ad-tabela-caixa"><table class="ad-tabela ad-tabela-edicao"><thead><tr><th>Unidade</th>' +
            '<th class="num">Quantidade para aluguel</th><th class="num">Estoque mínimo</th></tr></thead><tbody>' + linhas + "</tbody></table></div>" +
            '<p class="ad-texto-suave" style="margin-top:8px;">Em uso hoje: <strong>' + e.em_uso + "</strong>. A frota total não pode ficar abaixo do que as reservas já feitas exigem.</p>" +
            '<div class="ad-form-grade" style="margin-top:16px;">' +
            '<label class="ad-rotulo"><span>Custo de aquisição (R$)</span><input class="ad-campo" type="number" min="0" step="0.01" id="ed-custo" value="' + e.custo_aquisicao + '"></label>' +
            "</div>" +
            '<div class="ad-modal-rodape"><button class="ad-botao-sec" type="button" id="ed-cancelar">Cancelar</button>' +
            '<button class="ad-botao" type="submit" id="ed-salvar">Salvar</button></div></form>');

        $("ed-cancelar").addEventListener("click", fecharModal);

        $("form-estoque").addEventListener("submit", function (evento) {
            evento.preventDefault();

            const unidades = estado.estoqueUnidades.map(function (u) {
                const valor = function (campo) {
                    return Number(document.querySelector('[data-u="' + u.id + '"][data-c="' + campo + '"]').value);
                };

                return { unidade_id: u.id, locacao: valor("locacao"), minimo: valor("minimo") };
            });

            const botao = $("ed-salvar");

            botao.disabled = true;
            botao.textContent = "Salvando...";

            api("estoque_salvar", {
                equipamento_id: e.id,
                unidades: unidades,
                custo_aquisicao: $("ed-custo").value
            }).then(function (r) {
                botao.disabled = false;
                botao.textContent = "Salvar";

                if (!r.ok) {
                    $("ed-erro").textContent = r.mensagem || "Não foi possível salvar.";
                    $("ed-erro").hidden = false;
                    return;
                }

                fecharModal();
                toast("Estoque de " + e.nome + " atualizado.");
                carregarEstoque();
            });
        });
    }

    /* ==========================================
       CLIENTES
    ========================================== */

    function carregarClientes() {
        $("clientes-tabela").innerHTML = carregando();

        api("clientes_listar", estado.clientes).then(function (r) {
            if (!r.ok) {
                $("clientes-tabela").innerHTML = erroBloco(r.mensagem || "Não foi possível carregar os clientes.");
                return;
            }

            const contas = {
                total: r.resumo.total,
                ativos: r.resumo.ativos,
                bloqueados: r.resumo.total - r.resumo.ativos
            };

            document.querySelectorAll("#clientes-situacao [data-conta]").forEach(function (el) {
                el.textContent = inteiro(contas[el.getAttribute("data-conta")]);
            });

            if (!r.clientes.length) {
                $("clientes-tabela").innerHTML = vazio("Nenhum cliente encontrado.");
                $("clientes-paginacao").innerHTML = "";
                return;
            }

            const linhas = r.clientes.map(function (c) {
                return "<tr>" +
                    '<td class="ad-celula-nome"><strong>' + esc(c.nome) + "</strong><span>" + esc(c.email) + "</span></td>" +
                    "<td>" + esc(c.telefone || "—") + '<br><span class="ad-texto-suave">' + esc(c.cidade || "") + "</span></td>" +
                    "<td>" + esc(dataBR(c.criado_em)) + "</td>" +
                    '<td class="num">' + c.reservas + " / " + c.vendas + "</td>" +
                    '<td class="num">' + esc(brl(c.gasto)) + "</td>" +
                    "<td>" + (c.ativo ? '<span class="ad-selo verde">Ativo</span>' : '<span class="ad-selo vermelho">Bloqueado</span>') + "</td>" +
                    '<td><div class="ad-acoes-celula">' +
                    '<button class="ad-botao-sec pequeno" type="button" data-acao="cliente-detalhe" data-id="' + c.id + '">Detalhes</button>' +
                    '<button class="ad-botao-sec pequeno ' + (c.ativo ? "perigo" : "") + '" type="button" data-acao="cliente-status" data-id="' + c.id +
                    '" data-ativo="' + (c.ativo ? 0 : 1) + '" data-nome="' + esc(c.nome) + '">' + (c.ativo ? "Bloquear" : "Reativar") + "</button>" +
                    "</div></td></tr>";
            }).join("");

            $("clientes-tabela").innerHTML = '<div class="ad-tabela-caixa"><table class="ad-tabela"><thead><tr>' +
                "<th>Cliente</th><th>Contato</th><th>Cadastro</th><th class=\"num\">Reservas / vendas</th><th class=\"num\">Total gasto</th><th>Situação</th><th></th>" +
                "</tr></thead><tbody>" + linhas + "</tbody></table></div>";

            desenharPaginacao("clientes-paginacao", r, function (pagina) {
                estado.clientes.pagina = pagina;
                carregarClientes();
            });

            marcarAtualizado();
        });
    }

    $("clientes-busca").addEventListener("input", debounce(function () {
        estado.clientes.busca = $("clientes-busca").value.trim();
        estado.clientes.pagina = 1;
        carregarClientes();
    }, 350));

    $("clientes-situacao").addEventListener("click", function (evento) {
        const botao = evento.target.closest("[data-situacao]");

        if (!botao) {
            return;
        }

        estado.clientes.situacao = botao.getAttribute("data-situacao");
        estado.clientes.pagina = 1;

        document.querySelectorAll("#clientes-situacao .ad-filtro").forEach(function (b) {
            b.classList.toggle("ativo", b === botao);
        });

        carregarClientes();
    });

    function abrirCliente(id) {
        abrirModal("Cliente", "", carregando());

        api("cliente_detalhe", { id: id }).then(function (r) {
            if (!r.ok) {
                $("ad-modal-corpo").innerHTML = erroBloco(r.mensagem || "Não foi possível carregar o cliente.");
                return;
            }

            const c = r.cliente;

            const reservas = r.reservas.length ? '<div class="ad-tabela-caixa"><table class="ad-tabela"><thead><tr><th>Reserva</th><th>Período</th><th class="num">Total</th><th>Status</th><th></th></tr></thead><tbody>' +
                r.reservas.map(function (x) {
                    return '<tr><td><span class="ad-codigo">' + esc(x.codigo) + "</span></td><td>" + esc(dataBR(x.retirada)) + " → " + esc(dataBR(x.devolucao)) +
                        '</td><td class="num">' + esc(brl(x.total)) + "</td><td>" + selo(STATUS_RESERVA, x.status) +
                        '</td><td class="num"><button class="ad-botao-sec pequeno" type="button" data-acao="reserva-detalhe" data-id="' + x.id + '">Abrir</button></td></tr>';
                }).join("") + "</tbody></table></div>" : vazio("Este cliente ainda não fez reservas.");

            const vendas = r.vendas.length ? '<div class="ad-tabela-caixa"><table class="ad-tabela"><thead><tr><th>Venda</th><th>Data</th><th class="num">Total</th><th>Status</th><th>Pagamento</th></tr></thead><tbody>' +
                r.vendas.map(function (v) {
                    return '<tr><td><span class="ad-codigo">' + esc(v.codigo) + "</span></td><td>" + esc(dataBR(v.data)) + '</td><td class="num">' + esc(brl(v.total)) +
                        "</td><td>" + selo(STATUS_VENDA, v.status) + "</td><td>" + selo(STATUS_PAGAMENTO, v.pagamento) + "</td></tr>";
                }).join("") + "</tbody></table></div>" : vazio("Nenhuma compra de equipamento.");

            abrirModal(c.nome, c.email,
                '<div class="ad-dl">' +
                "<div><span>Situação</span><strong>" + (c.ativo ? '<span class="ad-selo verde">Ativo</span>' : '<span class="ad-selo vermelho">Bloqueado</span>') + "</strong></div>" +
                "<div><span>Cliente desde</span><strong>" + esc(dataBR(c.criado_em)) + "</strong></div>" +
                "<div><span>Telefone</span><strong>" + esc(c.telefone || "—") + "</strong></div>" +
                "<div><span>CPF</span><strong>" + esc(c.cpf || "—") + "</strong></div>" +
                "<div><span>Cidade</span><strong>" + esc(c.cidade || "—") + "</strong></div>" +
                "<div><span>Total gasto (pago)</span><strong>" + esc(brl(c.gasto)) + "</strong></div>" +
                "</div>" +
                '<h4 class="ad-subtitulo">Reservas</h4>' + reservas +
                '<h4 class="ad-subtitulo">Compras</h4>' + vendas +
                '<div class="ad-modal-rodape"><button class="ad-botao-sec ' + (c.ativo ? "perigo" : "") + '" type="button" data-acao="cliente-status" data-id="' + c.id +
                '" data-ativo="' + (c.ativo ? 0 : 1) + '" data-nome="' + esc(c.nome) + '">' + (c.ativo ? "Bloquear conta" : "Reativar conta") + "</button></div>");
        });
    }

    /* ==========================================
       FINANCEIRO
    ========================================== */

    function carregarFinanceiro() {
        $("fin-kpis").innerHTML = carregando();
        ["fin-mensal", "fin-tipos", "fin-metodos", "fin-categorias", "fin-top", "fin-pendentes", "fin-perdas"].forEach(function (id) {
            $(id).innerHTML = "";
        });

        const periodo = dadosDoPeriodo();
        const parametros = new URLSearchParams({ tipo: "financeiro" });

        if (periodo.de) {
            parametros.set("de", periodo.de);
            parametros.set("ate", periodo.ate);
        }

        api("financeiro", periodo).then(function (r) {
            if (!r.ok) {
                $("fin-kpis").innerHTML = erroBloco(r.mensagem || "Não foi possível carregar o financeiro.");
                return;
            }

            const k = r.resumo;

            $("ad-periodo-texto").textContent = textoDoPeriodo(r.periodo);

            // A planilha leva o mesmo período mostrado na tela.
            const exportar = new URLSearchParams({ tipo: "financeiro", de: r.periodo.de, ate: r.periodo.ate });

            $("fin-exportar").href = "api/admin_exportar.php?" + exportar.toString();

            $("fin-kpis").innerHTML =
                cartaoKpi(ICONES.dinheiro, "", brl(k.receita), "Receita (pagamentos aprovados)") +
                cartaoKpi(ICONES.etiqueta, "azul", brl(k.custo), "Custos das operações pagas") +
                cartaoKpi(ICONES.grafico, "azul", brl(k.lucro), "Lucro · margem de " + String(k.margem).replace(".", ",") + "%") +
                cartaoKpi(ICONES.relogio, "amarelo", brl(k.a_receber), "A receber (pendente)") +
                cartaoKpi(ICONES.x, "vermelho", brl(k.nao_gerou_receita), "Cancelado ou estornado (sem receita)") +
                cartaoKpi(ICONES.dinheiro, "azul", brl(k.ticket_medio), "Ticket médio (" + inteiro(k.pagas) + " operações pagas)") +
                cartaoKpi(ICONES.calendario, "", inteiro(k.operacoes), inteiro(k.locacoes) + " locações · " + inteiro(k.vendas) + " vendas") +
                cartaoKpi(ICONES.x, "vermelho", inteiro(k.canceladas), "Operações canceladas");

            $("fin-mensal").innerHTML = tabelaMensal(r.mensal, k);

            $("fin-tipos").innerHTML = ranking([
                { rotulo: "Locações", valor: k.receita_locacoes, texto: brl(k.receita_locacoes), cor: "#00bd70" },
                { rotulo: "Vendas", valor: k.receita_vendas, texto: brl(k.receita_vendas), cor: "#004aad" }
            ]);

            $("fin-metodos").innerHTML = rosca(r.metodos.map(function (m) {
                return { rotulo: nomeMetodo(m.metodo), valor: m.receita, texto: brl(m.receita) };
            }), brl(k.receita));

            $("fin-categorias").innerHTML = ranking(r.categorias.map(function (c) {
                return { rotulo: c.categoria, valor: c.receita, texto: brl(c.receita) + " · " + inteiro(c.unidades) + " un." };
            }));

            $("fin-top").innerHTML = ranking(r.top.map(function (t) {
                return { rotulo: t.nome, valor: t.receita, texto: brl(t.receita) + " · " + inteiro(t.unidades) + " un." };
            }));

            $("fin-pendentes").innerHTML = tabelaOperacoes(r.pendentes, "Nenhum pagamento pendente.");
            $("fin-perdas").innerHTML = tabelaOperacoes(r.perdas, "Nenhum cancelamento ou estorno neste período.", true);

            carregarOperacoes();
            marcarAtualizado();
        });
    }

    function tabelaMensal(mensal, total) {
        if (!mensal.length) {
            return vazio("Nenhuma movimentação neste período.");
        }

        const linhas = mensal.map(function (m) {
            const margem = m.receita > 0 ? Math.round((m.lucro / m.receita) * 1000) / 10 : 0;

            return "<tr><td><strong>" + esc(rotuloMes(m.mes)) + '</strong></td><td class="num">' + m.operacoes + '</td><td class="num">' + m.canceladas +
                '</td><td class="num">' + esc(brl(m.receita)) + '</td><td class="num">' + esc(brl(m.custo)) +
                '</td><td class="num ' + (m.lucro >= 0 ? "ad-positivo" : "ad-negativo") + '">' + esc(brl(m.lucro)) +
                '</td><td class="num">' + String(margem).replace(".", ",") + '%</td><td class="num">' + esc(brl(m.cancelado)) + "</td></tr>";
        }).join("");

        const cancelado = mensal.reduce(function (soma, m) {
            return soma + m.cancelado;
        }, 0);

        return '<div class="ad-tabela-caixa"><table class="ad-tabela"><thead><tr><th>Mês</th><th class="num">Operações</th><th class="num">Canceladas</th>' +
            '<th class="num">Receita</th><th class="num">Custos</th><th class="num">Lucro</th><th class="num">Margem</th><th class="num">Cancelado</th></tr></thead><tbody>' + linhas +
            '</tbody><tfoot><tr><td>Total</td><td class="num">' + total.operacoes + '</td><td class="num">' + total.canceladas + '</td><td class="num">' + esc(brl(total.receita)) +
            '</td><td class="num">' + esc(brl(total.custo)) + '</td><td class="num">' + esc(brl(total.lucro)) + '</td><td class="num">' +
            String(total.margem).replace(".", ",") + '%</td><td class="num">' + esc(brl(cancelado)) + "</td></tr></tfoot></table></div>";
    }

    function botoesOperacao(o) {
        const botoes = [];

        if (o.pagamento === "pendente" && o.status !== "cancelada") {
            botoes.push('<button class="ad-botao pequeno" type="button" data-acao="pag-aprovar" data-tipo="' + (o.tipo === "venda" ? "venda" : "reserva") + '" data-id="' + o.id + '">Confirmar pagamento</button>');
        }
        if (o.pagamento === "aprovado") {
            botoes.push('<button class="ad-botao-sec pequeno perigo" type="button" data-acao="pag-estornar" data-tipo="' + (o.tipo === "venda" ? "venda" : "reserva") + '" data-id="' + o.id + '">Estornar</button>');
        }
        if (o.tipo === "venda" && o.status !== "cancelada") {
            botoes.push('<button class="ad-botao-sec pequeno perigo" type="button" data-acao="venda-cancelar" data-id="' + o.id + '">Cancelar venda</button>');
        }
        if (o.tipo === "locacao") {
            botoes.push('<button class="ad-botao-sec pequeno" type="button" data-acao="reserva-detalhe" data-id="' + o.id + '">Abrir</button>');
        }

        return botoes.join("");
    }

    function tabelaOperacoes(operacoes, textoVazio, semAcoes) {
        if (!operacoes.length) {
            return vazio(textoVazio);
        }

        const linhas = operacoes.map(function (o) {
            return "<tr>" +
                '<td><span class="ad-codigo">' + esc(o.codigo) + '</span><br><span class="ad-texto-suave">' + (o.tipo === "venda" ? "Venda" : "Locação") + " · " + esc(dataBR(o.data)) + "</span></td>" +
                "<td>" + esc(o.cliente) + "</td>" +
                "<td>" + seloOperacao(o.tipo, o.status) + "</td>" +
                "<td>" + selo(STATUS_PAGAMENTO, o.pagamento) + '<br><span class="ad-texto-suave">' + esc(nomeMetodo(o.metodo)) + "</span></td>" +
                '<td class="num">' + esc(brl(o.total)) + "</td>" +
                '<td class="num">' + esc(brl(o.custo)) + "</td>" +
                '<td class="num ' + (o.receita > 0 ? "ad-positivo" : "") + '">' + esc(brl(o.receita)) + "</td>" +
                '<td class="num ' + (o.lucro > 0 ? "ad-positivo" : "") + '">' + esc(brl(o.lucro)) + "</td>" +
                (semAcoes ? "" : '<td><div class="ad-acoes-celula">' + botoesOperacao(o) + "</div></td>") +
                "</tr>";
        }).join("");

        return '<div class="ad-tabela-caixa"><table class="ad-tabela"><thead><tr>' +
            "<th>Operação</th><th>Cliente</th><th>Status</th><th>Pagamento</th><th class=\"num\">Valor</th><th class=\"num\">Custo</th><th class=\"num\">Receita</th><th class=\"num\">Lucro</th>" +
            (semAcoes ? "" : "<th></th>") + "</tr></thead><tbody>" + linhas + "</tbody></table></div>";
    }

    function carregarOperacoes() {
        const f = estado.fin;

        $("fin-operacoes").innerHTML = carregando();

        api("operacoes_listar", Object.assign({}, dadosDoPeriodo(), f)).then(function (r) {
            if (!r.ok) {
                $("fin-operacoes").innerHTML = erroBloco(r.mensagem || "Não foi possível carregar as movimentações.");
                return;
            }

            $("fin-operacoes").innerHTML = tabelaOperacoes(r.operacoes, "Nenhuma movimentação encontrada.");

            desenharPaginacao("fin-paginacao", r, function (pagina) {
                estado.fin.pagina = pagina;
                carregarOperacoes();
            });
        });
    }

    $("fin-busca").addEventListener("input", debounce(function () {
        estado.fin.busca = $("fin-busca").value.trim();
        estado.fin.pagina = 1;
        carregarOperacoes();
    }, 350));

    ["fin-tipo", "fin-pagamento"].forEach(function (id) {
        $(id).addEventListener("change", function () {
            estado.fin.tipo = $("fin-tipo").value;
            estado.fin.pagamento = $("fin-pagamento").value;
            estado.fin.pagina = 1;
            carregarOperacoes();
        });
    });

    /* ==========================================
       REGISTRAR VENDA (balcão)
    ========================================== */

    function abrirNovaVenda() {
        abrirModal("Registrar venda", "Venda de equipamentos no balcão. O estoque de venda da unidade é descontado.", carregando());

        api("opcoes").then(function (r) {
            if (!r.ok) {
                $("ad-modal-corpo").innerHTML = erroBloco(r.mensagem || "Não foi possível carregar as opções.");
                return;
            }

            estado.opcoesVenda = r;

            if (!r.vendaveis.length) {
                $("ad-modal-corpo").innerHTML = vazio("Nenhum equipamento está marcado para venda. Defina um preço de venda na aba Estoque.");
                return;
            }

            abrirModal("Registrar venda", "Venda de equipamentos no balcão. O estoque de venda da unidade é descontado.",
                '<div class="ad-aviso-form" id="vd-erro" role="alert" hidden></div>' +
                '<form id="form-venda" novalidate>' +
                '<div class="ad-form-grade">' +
                '<label class="ad-rotulo"><span>Cliente</span><select class="ad-select" id="vd-cliente"><option value="">Escolha...</option>' +
                r.clientes.map(function (c) {
                    return '<option value="' + c.id + '">' + esc(c.nome) + " (" + esc(c.email) + ")</option>";
                }).join("") + "</select></label>" +
                '<label class="ad-rotulo"><span>Unidade</span><select class="ad-select" id="vd-unidade">' +
                r.unidades.map(function (u) {
                    return '<option value="' + u.id + '">' + esc(u.nome) + "</option>";
                }).join("") + "</select></label>" +
                '<label class="ad-rotulo"><span>Forma de pagamento</span><select class="ad-select" id="vd-metodo"><option value="pix">Pix</option><option value="cartao">Cartão</option><option value="boleto">Boleto</option></select></label>' +
                '<label class="ad-rotulo"><span>Desconto (R$)</span><input class="ad-campo" type="number" min="0" step="0.01" id="vd-desconto" value="0"></label>' +
                "</div>" +
                '<h4 class="ad-subtitulo">Equipamentos</h4><div id="vd-itens"></div>' +
                '<button class="ad-botao-sec pequeno" type="button" id="vd-add">+ Adicionar equipamento</button>' +
                '<label style="display:flex;align-items:center;gap:8px;margin-top:16px;font-size:13px;"><input type="checkbox" id="vd-pago" checked> Pagamento já recebido</label>' +
                '<div class="ad-resumo-valores" id="vd-resumo"></div>' +
                '<div class="ad-modal-rodape"><button class="ad-botao-sec" type="button" id="vd-cancelar">Cancelar</button>' +
                '<button class="ad-botao" type="submit" id="vd-salvar">Registrar venda</button></div></form>');

            adicionarLinhaVenda();
            atualizarResumoVenda();

            $("vd-add").addEventListener("click", adicionarLinhaVenda);
            $("vd-cancelar").addEventListener("click", fecharModal);
            $("vd-unidade").addEventListener("change", atualizarResumoVenda);
            $("vd-desconto").addEventListener("input", atualizarResumoVenda);
            $("form-venda").addEventListener("submit", enviarVenda);
        });
    }

    function opcoesDeEquipamento() {
        return estado.opcoesVenda.vendaveis.map(function (v) {
            return '<option value="' + v.id + '">' + esc(v.nome) + " — " + esc(brl(v.preco)) + "</option>";
        }).join("");
    }

    function adicionarLinhaVenda() {
        const linha = document.createElement("div");

        linha.className = "ad-linha-item";
        linha.innerHTML = '<select class="ad-select" data-vd="equip">' + opcoesDeEquipamento() + "</select>" +
            '<input class="ad-campo" type="number" min="1" max="999" step="1" value="1" data-vd="qtd" aria-label="Quantidade">' +
            '<button class="ad-botao-sec pequeno perigo" type="button" data-vd="remover" aria-label="Remover item">&times;</button>';

        $("vd-itens").appendChild(linha);

        linha.addEventListener("change", atualizarResumoVenda);
        linha.addEventListener("input", atualizarResumoVenda);
        linha.querySelector('[data-vd="remover"]').addEventListener("click", function () {
            if ($("vd-itens").children.length > 1) {
                linha.remove();
                atualizarResumoVenda();
            }
        });

        atualizarResumoVenda();
    }

    function itensDaVenda() {
        return Array.prototype.map.call($("vd-itens").children, function (linha) {
            return {
                equipamento_id: Number(linha.querySelector('[data-vd="equip"]').value),
                quantidade: Number(linha.querySelector('[data-vd="qtd"]').value)
            };
        });
    }

    function atualizarResumoVenda() {
        if (!$("vd-resumo")) {
            return;
        }

        const unidade = $("vd-unidade").value;
        let subtotal = 0;
        let aviso = "";

        itensDaVenda().forEach(function (item) {
            const v = estado.opcoesVenda.vendaveis.filter(function (x) {
                return x.id === item.equipamento_id;
            })[0];

            if (!v) {
                return;
            }

            subtotal += v.preco * (item.quantidade || 0);

            const disponivel = v.estoque[unidade] || 0;

            if (item.quantidade > disponivel) {
                aviso = v.nome + ": só há " + disponivel + " à venda nesta unidade.";
            }
        });

        const desconto = Math.max(0, Number($("vd-desconto").value) || 0);
        const total = Math.max(0, subtotal - desconto);

        $("vd-resumo").innerHTML = "<div><span>Subtotal</span><span>" + esc(brl(subtotal)) + "</span></div>" +
            "<div><span>Desconto</span><span>- " + esc(brl(desconto)) + "</span></div>" +
            '<div class="total"><span>Total</span><span>' + esc(brl(total)) + "</span></div>" +
            (aviso ? '<p class="ad-negativo" style="margin-top:8px;font-size:12px;">' + esc(aviso) + "</p>" : "");
    }

    function enviarVenda(evento) {
        evento.preventDefault();

        const erro = $("vd-erro");

        erro.hidden = true;

        if (!$("vd-cliente").value) {
            erro.textContent = "Escolha o cliente.";
            erro.hidden = false;
            return;
        }

        const botao = $("vd-salvar");

        botao.disabled = true;
        botao.textContent = "Registrando...";

        api("venda_criar", {
            cliente_id: Number($("vd-cliente").value),
            unidade_id: Number($("vd-unidade").value),
            metodo: $("vd-metodo").value,
            pago: $("vd-pago").checked,
            desconto: $("vd-desconto").value,
            itens: itensDaVenda()
        }).then(function (r) {
            botao.disabled = false;
            botao.textContent = "Registrar venda";

            if (!r.ok) {
                erro.textContent = r.mensagem || "Não foi possível registrar a venda.";
                erro.hidden = false;
                return;
            }

            fecharModal();
            toast("Venda " + r.codigo + " registrada.");
            carregarFinanceiro();
        });
    }

    $("fin-nova-venda").addEventListener("click", abrirNovaVenda);

    /* ==========================================
       AÇÕES DOS BOTÕES (reservas, pagamentos, clientes, estoque)
    ========================================== */

    // Depois de uma ação, recarrega o que está na tela.
    function recarregarTelaAtual() {
        carregarAba(estado.aba, true);
    }

    function acaoNaReserva(id, tarefa, mensagem) {
        return api("reserva_acao", { id: id, tarefa: tarefa }).then(function (r) {
            if (!r.ok) {
                toast(r.mensagem || "Não foi possível concluir a ação.", true);
                return;
            }

            toast(mensagem);

            if (r.reserva && !$("ad-modal").hidden) {
                mostrarReservaNaJanela(r.reserva);
            }

            recarregarTelaAtual();
        });
    }

    function acaoNoPagamento(tipo, id, tarefa, mensagem) {
        return api("pagamento_acao", { tipo: tipo, id: id, tarefa: tarefa }).then(function (r) {
            if (!r.ok) {
                toast(r.mensagem || "Não foi possível concluir a ação.", true);
                return;
            }

            toast(mensagem);

            // A janela de reserva aberta precisa mostrar o pagamento novo.
            if (tipo === "reserva" && !$("ad-modal").hidden) {
                abrirReserva(id);
            }

            recarregarTelaAtual();
        });
    }

    document.addEventListener("click", function (evento) {
        const botao = evento.target.closest("[data-acao]");

        if (!botao) {
            return;
        }

        const acao = botao.getAttribute("data-acao");
        const id = Number(botao.getAttribute("data-id"));
        const tipo = botao.getAttribute("data-tipo");

        if (acao === "reserva-detalhe") {
            abrirReserva(id);
        } else if (acao === "res-retirar") {
            confirmar("Marcar como retirada?", "O cliente retirou os equipamentos e a reserva passa para \"Em andamento\".", "Marcar como retirada").then(function (ok) {
                if (ok) {
                    acaoNaReserva(id, "retirar", "Reserva marcada como retirada.");
                }
            });
        } else if (acao === "res-concluir") {
            confirmar("Concluir a devolução?", "Os equipamentos voltaram e ficam disponíveis no estoque de novo.", "Concluir devolução").then(function (ok) {
                if (ok) {
                    acaoNaReserva(id, "concluir", "Devolução concluída.");
                }
            });
        } else if (acao === "res-cancelar") {
            confirmar("Cancelar esta reserva?", "O pagamento aprovado será estornado e a reserva não gera receita. Essa ação não pode ser desfeita.", "Cancelar reserva", true).then(function (ok) {
                if (ok) {
                    acaoNaReserva(id, "cancelar", "Reserva cancelada e pagamento estornado.");
                }
            });
        } else if (acao === "pag-aprovar") {
            confirmar("Confirmar o pagamento?", "O valor passa a contar como receita.", "Confirmar pagamento").then(function (ok) {
                if (ok) {
                    acaoNoPagamento(tipo, id, "aprovar", "Pagamento confirmado.");
                }
            });
        } else if (acao === "pag-estornar") {
            confirmar("Estornar o pagamento?", "O valor deixa de contar como receita.", "Estornar", true).then(function (ok) {
                if (ok) {
                    acaoNoPagamento(tipo, id, "estornar", "Pagamento estornado.");
                }
            });
        } else if (acao === "venda-cancelar") {
            confirmar("Cancelar esta venda?", "Os equipamentos voltam ao estoque de venda e o pagamento é estornado. Não gera receita.", "Cancelar venda", true).then(function (ok) {
                if (ok) {
                    api("venda_acao", { id: id, tarefa: "cancelar" }).then(function (r) {
                        toast(r.ok ? "Venda cancelada." : (r.mensagem || "Não foi possível cancelar a venda."), !r.ok);

                        if (r.ok) {
                            recarregarTelaAtual();
                        }
                    });
                }
            });
        } else if (acao === "cliente-detalhe") {
            abrirCliente(id);
        } else if (acao === "cliente-status") {
            const ativar = botao.getAttribute("data-ativo") === "1";
            const nome = botao.getAttribute("data-nome") || "este cliente";

            confirmar(ativar ? "Reativar a conta?" : "Bloquear a conta?",
                ativar ? nome + " poderá entrar e reservar de novo." : nome + " não poderá mais entrar nem reservar. As reservas existentes continuam.",
                ativar ? "Reativar" : "Bloquear", !ativar).then(function (ok) {
                if (!ok) {
                    return;
                }

                api("cliente_status", { id: id, ativo: ativar }).then(function (r) {
                    toast(r.ok ? (ativar ? "Conta reativada." : "Conta bloqueada.") : (r.mensagem || "Não foi possível alterar a conta."), !r.ok);

                    if (r.ok) {
                        if (!$("ad-modal").hidden) {
                            fecharModal();
                        }

                        carregarClientes();
                    }
                });
            });
        } else if (acao === "estoque-editar") {
            abrirEdicaoEstoque(id);
        }
    });

    /* ==========================================
       COMEÇO
    ========================================== */

    $("ad-periodos").querySelector('[data-periodo="6m"]').classList.add("ativo");

    api("sessao").then(function (r) {
        if (r.ok && r.admin) {
            estado.admin = r.admin;
            mostrarPainel();
        } else if (r.ok) {
            mostrarLogin("");
        } else {
            mostrarLogin(r.mensagem || "Não foi possível falar com o servidor.");
        }
    });
});
