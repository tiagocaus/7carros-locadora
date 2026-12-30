/** Formulário compartilhado pelas abas Financeiro de contratos e locações. */
window.configurarPagamentoAvulso = function ({ botao, url, antesDeAbrir, recarregar }) {
    const form = document.getElementById('formAdicionarParcela');
    const salvar = document.getElementById('btnConfirmarAdicionarParcela');
    const campo = nome => document.getElementById('parcela_' + nome);
    const planoInicial = campo('id_plano_de_conta').value;
    const aviso = message => window.parent.postMessage({ action: 'openAlert', message }, '*');

    function limpar() {
        campo('valor').value = '';
        campo('data_venci').value = '';
        campo('descricao').value = '';
        for (const nome of ['id_conta', 'id_forma_pagamento']) {
            const origem = document.getElementById(nome)?.selectedOptions[0];
            const select = campo(nome);
            select.replaceChildren(select.options[0]);
            if (origem?.value) select.add(new Option(origem.text, origem.value, false, true));
            select.chosenSelect?.refresh();
        }
        campo('id_plano_de_conta').value = planoInicial;
        campo('id_plano_de_conta').chosenSelect?.refresh();
    }

    function fechar() {
        form.classList.add('hidden');
        limpar();
    }

    document.getElementById(botao).addEventListener('click', () => {
        if (!form.classList.contains('hidden')) return fechar();
        antesDeAbrir();
        limpar();
        form.classList.remove('hidden');
        campo('valor').focus();
    });
    document.getElementById('btnCancelarAdicionarParcela').addEventListener('click', fechar);
    form.addEventListener('keydown', event => {
        if (event.key === 'Enter' && event.target.tagName === 'INPUT') event.preventDefault();
    });

    salvar.addEventListener('click', async () => {
        const endpoint = url();
        if (!endpoint || salvar.disabled) return;
        const dados = {
            valor: Currency.parse(campo('valor').value),
            data_venci: campo('data_venci').value,
            id_conta: campo('id_conta').value,
            id_forma_pagamento: campo('id_forma_pagamento').value,
            id_plano_de_conta: campo('id_plano_de_conta').value,
            descricao: campo('descricao').value.trim()
        };
        if (!(dados.valor > 0) || !dados.data_venci || !dados.id_conta || !dados.id_forma_pagamento) {
            return aviso(form.dataset.invalid);
        }
        if (!dados.id_plano_de_conta) return aviso(form.dataset.invalidPlan);

        salvar.disabled = true;
        try {
            const result = await API.post(endpoint, dados);
            if (!result.success) return aviso(result.message || form.dataset.error);
            fechar();
            window.parent.postMessage({ action: 'showToast', type: 'success', message: result.message }, '*');
            await recarregar();
        } catch (error) {
            aviso(error.message || form.dataset.error);
        } finally {
            salvar.disabled = false;
        }
    });
};
