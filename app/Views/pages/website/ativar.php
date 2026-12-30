@extends('layouts.iframe')

@section('title', '<?= t("modules.website.activate_title") ?>')

@section('content')
<div class="pl-1 pr-2 py-0">
    <div class="flex items-center justify-between mb-6">
        <h2 class="title-page"><?= t('modules.website.activate_title') ?></h2>
    </div>

    <!-- Estado: Pendente -->
    <div id="estadoPendente" class="hidden">
        <div class="bg-white shadow-md rounded-lg p-8 text-center max-w-lg mx-auto">
            <div class="w-16 h-16 bg-yellow-100 rounded-full flex items-center justify-center mx-auto mb-4">
                <i class="fas fa-clock text-yellow-600 text-2xl"></i>
            </div>
            <h3 class="text-lg font-semibold mb-2"><?= t('modules.website.waiting_activation') ?></h3>
            <p class="text-slate-500"><?= t('modules.website.waiting_message') ?></p>
            <p class="text-sm text-slate-400 mt-4" id="pendenteDominio"></p>
        </div>
    </div>

    <!-- Estado: Formulario de Ativacao (2 colunas) -->
    <div id="estadoFormulario" class="hidden">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">

            <!-- COLUNA ESQUERDA: Formulario -->
            <div class="bg-white shadow-md rounded-lg p-6">
                <div class="text-center mb-6">
                    <div class="w-16 h-16 bg-blue-100 rounded-full flex items-center justify-center mx-auto mb-4">
                        <i class="fas fa-globe text-blue-600 text-2xl"></i>
                    </div>
                    <h3 class="text-lg font-semibold"><?= t('modules.website.activate_description') ?></h3>
                </div>

                <form id="formAtivar">
                    @csrf

                    <!-- Registro de dominio -->
                    <div class="p-4 bg-slate-50 rounded-lg mb-5">
                        <p class="font-medium mb-3"><i class="fas fa-globe mr-2 text-slate-400"></i><?= t('modules.website.domain') ?></p>
                        <label class="flex items-center mb-2 cursor-pointer">
                            <input type="radio" name="quer_registro" value="1" class="mr-2 text-blue-600">
                            <span class="text-sm"><?= t('modules.website.want_domain') ?></span>
                        </label>
                        <label class="flex items-center cursor-pointer">
                            <input type="radio" name="quer_registro" value="0" class="mr-2 text-blue-600">
                            <span class="text-sm"><?= t('modules.website.have_domain') ?></span>
                        </label>
                    </div>

                    <!-- Dominio -->
                    <div class="form-input-group mb-5">
                        <label for="dominio" class="form-label-group"><?= t('modules.website.domain') ?></label>
                        <div class="flex gap-2">
                            <input type="text" id="dominio" name="dominio" class="form-input-group-field flex-1" placeholder="<?= t('modules.website.domain_placeholder') ?>" maxlength="253" autocapitalize="none" spellcheck="false" title="<?= t('modules.website.domain_invalid') ?>" required>
                            <button type="button" id="btnVerificarDns" class="bg-purple-600 text-white hover:bg-purple-700 py-2 px-4 rounded-md text-sm font-medium whitespace-nowrap hidden">
                                <i class="fas fa-search mr-1"></i> Verificar
                            </button>
                        </div>
                    </div>
                    <p id="dnsResult" role="status" class="text-sm mb-5 ml-2 hidden"></p>

                    <!-- Botao -->
                    <div class="flex justify-center">
                        <button type="submit" id="btnAtivar" class="btn-blue py-3 px-8 rounded-md text-sm font-medium flex items-center shadow hover:shadow-md transition-shadow disabled:opacity-50 disabled:cursor-not-allowed">
                            <i class="fas fa-rocket mr-2"></i> <?= t('modules.website.activate_button') ?>
                        </button>
                    </div>
                </form>
            </div>

            <!-- COLUNA DIREITA: Informacoes -->
            <div class="space-y-6">
                <!-- Card Valores -->
                <div class="bg-blue-100 rounded-lg p-6">
                    <h3 class="text-lg font-semibold mb-3 text-blue-600">Valores</h3>
                    <p class="text-sm text-slate-700 mb-1">O site é <strong>Grátis!</strong></p>
                    <p class="text-sm text-slate-600 mb-3">A hospedagem é cobrada mensalmente. O registro do domínio só será cobrado se você ainda não tiver um domínio registrado.</p>
                    <ul class="text-sm text-slate-700 space-y-1 ml-1">
                        <li>- Registro brasileiro (.com.br): <strong>R$60,00</strong> por ano.</li>
                        <li>- Registro internacional (.com): <strong>R$80,00</strong> por ano.</li>
                        <li>- Hospedagem: <strong>R$29,90</strong> por mês.</li>
                    </ul>
                </div>

                <!-- Card Explicacao -->
                <div class="bg-blue-100 rounded-lg p-6">
                    <h3 class="text-lg font-semibold mb-3 text-blue-600">Explicação</h3>
                    <p class="text-sm text-slate-700 mb-3">
                        <strong>Domínio:</strong> É o nome utilizado para acessar um site, como, por exemplo, www.NomeEscolhido.com.br.
                    </p>
                    <p class="text-sm text-slate-700 mb-3">
                        <strong>Hospedagem:</strong> Após adquirir um domínio, ele é vinculado a um serviço de hospedagem. Isso permite que, ao acessar o seu domínio, o site possa carregar os arquivos armazenados na hospedagem. Mesmo princípio para o email, que terá direito.
                    </p>
                    <p class="text-sm text-slate-700">
                        <strong>Resumo:</strong> Um depende do outro; não é possível ter um site online apenas com o domínio ou apenas com a hospedagem.
                    </p>
                </div>
            </div>

        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
(function() {
    pageLoading.start();

    API.get('/api/website/config').then(result => {
        if (result.success && result.data) {
            const status = result.data.status;

            if (status === 'pendente') {
                document.getElementById('estadoPendente').classList.remove('hidden');
                document.getElementById('pendenteDominio').textContent = result.data.dominio || '';
            } else {
                document.getElementById('estadoFormulario').classList.remove('hidden');
            }
        } else {
            document.getElementById('estadoFormulario').classList.remove('hidden');
        }
    }).catch(() => {
        document.getElementById('estadoFormulario').classList.remove('hidden');
    }).finally(() => {
        pageLoading.done();
    });

    const campo = document.getElementById('dominio');
    const btnVerificar = document.getElementById('btnVerificarDns');
    const btnAtivar = document.getElementById('btnAtivar');
    const resultEl = document.getElementById('dnsResult');
    const opcoes = document.querySelectorAll('input[name="quer_registro"]');
    let versao = 0;
    let disponivel = null;
    let confirmacao = null;
    let consultando = false;

    function opcao() {
        return document.querySelector('input[name="quer_registro"]:checked')?.value;
    }

    function atualizarBotoes() {
        const registro = opcao() === '1';
        btnVerificar.classList.toggle('hidden', !registro);
        btnVerificar.disabled = consultando;
        btnAtivar.disabled = consultando || !opcao() || (registro && !disponivel);
    }

    function limparVerificacao() {
        versao++;
        disponivel = null;
        confirmacao = null;
        consultando = false;
        resultEl.classList.add('hidden');
        atualizarBotoes();
    }

    campo.addEventListener('input', limparVerificacao);
    opcoes.forEach(radio => radio.addEventListener('change', limparVerificacao));

    function mostrarResultado(texto, cor) {
        resultEl.textContent = texto;
        resultEl.className = 'text-sm mb-5 ml-2 ' + cor;
    }

    async function verificarDominio(registro) {
        limparVerificacao();
        const dominio = campo.value.trim();
        if (!dominio) {
            toast.error(<?= js_t('modules.website.domain_required') ?>);
            return;
        }
        // O servidor resolve a extensão e distingue o domínio principal de um subdomínio.
        if (!/^[a-z0-9.-]+$/i.test(dominio)) {
            toast.error(<?= js_t('modules.website.domain_invalid') ?>);
            return;
        }

        const consulta = versao;
        consultando = true;
        atualizarBotoes();
        const erro = <?= js_t('modules.website.domain_check_error') ?>;
        if (registro) {
            mostrarResultado('Verificando...', 'text-slate-500');
        }

        try {
            const params = registro ? { dominio } : { dominio, somente_validar: 1 };
            const result = await API.get('/api/website/verificar-dominio', params);
            if (consulta !== versao) return;
            if (!result.success || !result.data?.dominio) {
                mostrarResultado(result.message || erro, 'text-red-600');
                return;
            }

            campo.value = result.data.dominio;
            if (!registro) return result.data.dominio;

            if (result.data.disponivel === true) {
                disponivel = result.data.dominio;
                mostrarResultado(<?= js_t('modules.website.domain_available') ?>, 'text-green-600');
            } else if (result.data.disponivel === false) {
                mostrarResultado(<?= js_t('modules.website.domain_taken') ?>, 'text-red-600');
            } else {
                mostrarResultado(<?= js_t('modules.website.domain_check_unknown') ?>, 'text-amber-600');
            }
        } catch (error) {
            if (consulta === versao) mostrarResultado(erro, 'text-red-600');
        } finally {
            if (consulta === versao) {
                consultando = false;
                atualizarBotoes();
            }
        }
    }

    btnVerificar.addEventListener('click', () => verificarDominio(true));

    document.getElementById('formAtivar').addEventListener('submit', async function(e) {
        e.preventDefault();
        if (consultando || !opcao()) return;

        const querRegistro = opcao() === '1';
        const dominio = querRegistro ? disponivel : await verificarDominio(false);
        if (!dominio || dominio !== campo.value) return;

        confirmacao = { dominio, quer_registro: querRegistro };
        let msg = <?= js_t('modules.website.confirm_domain') ?> + ': ' + dominio + '\n\n';
        if (querRegistro) {
            msg += <?= js_t('modules.website.confirm_charge_domain') ?> + '\n';
        }
        msg += <?= js_t('modules.website.confirm_charge_hosting') ?>;

        window.parent.postMessage({
            action: 'openGenericConfirmModal',
            title: <?= js_t('modules.website.confirm_activation_title') ?>,
            message: msg,
            confirmText: <?= js_t('modules.website.confirm_activate') ?>
        }, window.location.origin);
    });

    window.addEventListener('message', function(event) {
        if (event.source !== window.parent || event.origin !== window.location.origin) return;
        if (event.data?.action === 'genericModalClosed') confirmacao = null;
        if (event.data?.action === 'genericConfirmed' && confirmacao) {
            enviarAtivacao(confirmacao);
            confirmacao = null;
        }
    });

    async function enviarAtivacao(dados) {
        try {
            const result = await API.post('/api/website/ativar', dados);

            if (result.success) {
                toast.success(result.message);
                document.getElementById('estadoFormulario').classList.add('hidden');
                document.getElementById('estadoPendente').classList.remove('hidden');
                document.getElementById('pendenteDominio').textContent = dados.dominio;
            } else {
                toast.error(result.message || '<?= t("common.messages.error") ?>');
            }
        } catch (error) {
            toast.error('<?= t("common.messages.error") ?>');
        }
    }

    atualizarBotoes();
})();
</script>
@endsection
