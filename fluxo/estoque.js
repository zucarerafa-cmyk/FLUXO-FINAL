/* ==========================================================
   ESTOQUE E DISPONIBILIDADE POR DATA
   ----------------------------------------------------------
   Os números vêm do banco de dados (via api/bootstrap.php):
   - frota: quantas unidades de cada equipamento a FLUXO tem
     (soma da tabela "estoque" nas 4 unidades físicas);
   - ocupações: as reservas que ainda não terminaram e não foram
     canceladas (de todos os clientes, sem nenhum dado pessoal).

   Para mudar a quantidade de um equipamento, edite a tabela
   "estoque" no phpMyAdmin. O conta.js entrega os dados para cá
   chamando FluxoEstoque.definirDados().
========================================================== */

window.FluxoEstoque = (function () {
    "use strict";

    // Mostra o aviso "Só N unidades disponíveis" quando restarem N ou menos.
    const AVISAR_QUANDO_RESTAR = 3;

    // Valor usado se o servidor não respondeu ou o equipamento é novo demais.
    const UNIDADES_PADRAO = 5;

    // Preenchido por definirDados(): { frota: { slug: n }, ocupacoes: { slug: [{inicio, fim, qtd}] } }
    let frota = {};
    let ocupacoes = {};

    function definirDados(estoque) {
        frota = estoque && estoque.frota ? estoque.frota : {};
        ocupacoes = estoque && estoque.ocupacoes ? estoque.ocupacoes : {};
    }

    /* ---------- datas (sempre no formato AAAA-MM-DD) ---------- */

    function paraISO(data) {
        const mes = String(data.getMonth() + 1).padStart(2, "0");
        const dia = String(data.getDate()).padStart(2, "0");
        return data.getFullYear() + "-" + mes + "-" + dia;
    }

    function somarDias(iso, dias) {
        const data = new Date(iso + "T12:00:00");
        data.setDate(data.getDate() + dias);
        return paraISO(data);
    }

    function hoje() {
        return paraISO(new Date());
    }

    /* ---------- reservas conhecidas (vêm do banco) ---------- */

    function reservas(id) {
        return Array.isArray(ocupacoes[id]) ? ocupacoes[id] : [];
    }

    /* ---------- consultas ---------- */

    function total(id) {
        return Object.prototype.hasOwnProperty.call(frota, id)
            ? Number(frota[id])
            : UNIDADES_PADRAO;
    }

    // Unidades livres em um dia. Retirada e devolução contam como dia ocupado.
    function disponivel(id, iso) {
        const usadas = reservas(id).reduce(function (soma, r) {
            return soma + (iso >= r.inicio && iso <= r.fim ? r.qtd : 0);
        }, 0);

        return Math.max(0, total(id) - usadas);
    }

    function estoqueHoje(id) {
        return disponivel(id, hoje());
    }

    // Primeiro dia (a partir de "desde") em que NÃO há "qtd" unidades livres.
    function primeiroDiaIndisponivel(id, qtd, desde, ate) {
        const lista = reservas(id);
        const limite = ate || somarDias(desde, 180);
        const tot = total(id);

        for (let dia = desde; dia <= limite; dia = somarDias(dia, 1)) {
            const usadas = lista.reduce(function (soma, r) {
                return soma + (dia >= r.inicio && dia <= r.fim ? r.qtd : 0);
            }, 0);

            if (tot - usadas < qtd) {
                return dia;
            }
        }

        return null;
    }

    // Próximo dia em que há "qtd" unidades livres (para avisar quando volta).
    function proximaDataLivre(id, qtd, desde) {
        const inicio = desde || hoje();
        const lista = reservas(id);
        const tot = total(id);

        for (let i = 0; i <= 180; i++) {
            const dia = somarDias(inicio, i);
            const usadas = lista.reduce(function (soma, r) {
                return soma + (dia >= r.inicio && dia <= r.fim ? r.qtd : 0);
            }, 0);

            if (tot - usadas >= qtd) {
                return dia;
            }
        }

        return null;
    }

    // Texto curto para selos e avisos. Devolve null quando o estoque está folgado.
    function avisoDeEstoque(id) {
        const livres = estoqueHoje(id);

        if (livres === 0) {
            const volta = proximaDataLivre(id, 1);
            return {
                nivel: "zero",
                livres: 0,
                curto: "Sem estoque hoje",
                longo: volta
                    ? "Sem estoque hoje. Volta a ficar disponível em " +
                      volta.slice(8, 10) + "/" + volta.slice(5, 7) + "."
                    : "Sem estoque no momento."
            };
        }

        if (livres <= AVISAR_QUANDO_RESTAR) {
            const texto = "Só " + livres +
                (livres === 1 ? " unidade disponível" : " unidades disponíveis");

            return { nivel: "baixo", livres: livres, curto: texto, longo: texto };
        }

        return null;
    }

    return {
        definirDados: definirDados,
        hoje: hoje,
        somarDias: somarDias,
        total: total,
        disponivel: disponivel,
        estoqueHoje: estoqueHoje,
        primeiroDiaIndisponivel: primeiroDiaIndisponivel,
        proximaDataLivre: proximaDataLivre,
        avisoDeEstoque: avisoDeEstoque
    };
})();
