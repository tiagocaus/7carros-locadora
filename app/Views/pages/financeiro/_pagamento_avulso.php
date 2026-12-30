<div id="formAdicionarParcela" class="bg-green-50 p-4 rounded-md my-4 hidden"
     data-invalid="{{ t('modules.financeiro.invalid_single_payment') }}"
     data-invalid-plan="{{ t('modules.financeiro.invalid_revenue_account') }}"
     data-error="{{ t('modules.locacoes.installments.add_error') }}">
    <h4 class="text-sm font-semibold text-green-700 mb-3"><?= t('modules.locacoes.installments.add_single') ?></h4>
    <div class="grid grid-cols-1 md:grid-cols-12 gap-4">
        <div class="md:col-span-3 form-input-group">
            <label for="parcela_valor" class="form-label-group"><?= t('modules.locacoes.installments.value') ?></label>
            <div class="relative">
                <span class="currency-symbol absolute top-1/2 transform -translate-y-1/2 text-slate-500">R$</span>
                <input type="text" id="parcela_valor" class="form-input-group-field pl-10 input-moeda">
            </div>
        </div>
        <div class="md:col-span-3 form-input-group">
            <label for="parcela_data_venci" class="form-label-group"><?= t('modules.locacoes.installments.due_date') ?></label>
            <input type="date" id="parcela_data_venci" class="form-input-group-field">
        </div>
        <div class="md:col-span-6 form-input-group">
            <label for="parcela_id_conta" class="form-label-group"><?= t('modules.financeiro.fields.bank_account') ?></label>
            <select id="parcela_id_conta" class="form-input-group-field chosen-select" data-chosen-type="server-side" data-chosen-search-url="/api/contas-bancarias/buscar" data-chosen-placeholder="<?= t('common.labels.select') ?>">
                <option value=""><?= t('common.labels.select') ?></option>
            </select>
        </div>
        <div class="md:col-span-6 form-input-group">
            <label for="parcela_id_forma_pagamento" class="form-label-group"><?= t('modules.financeiro.fields.payment_method') ?></label>
            <select id="parcela_id_forma_pagamento" class="form-input-group-field chosen-select" data-chosen-type="server-side" data-chosen-search-url="/api/formas-pagamento/select" data-chosen-placeholder="<?= t('common.labels.select') ?>">
                <option value=""><?= t('common.labels.select') ?></option>
            </select>
        </div>
        <div class="md:col-span-6 form-input-group">
            <label for="parcela_id_plano_de_conta" class="form-label-group"><?= t('modules.financeiro.fields.chart_of_accounts') ?></label>
            <select id="parcela_id_plano_de_conta" class="form-input-group-field chosen-select" data-chosen-type="server-side" data-chosen-search-url="/api/financeiro/planos-de-contas?tipo=R" data-chosen-placeholder="<?= t('common.labels.select') ?>">
                <option value=""><?= t('common.labels.select') ?></option>
                <?php if (($planoLocacao['tipo'] ?? '') === 'R'): ?>
                    <option value="<?= (int) $planoLocacao['id'] ?>" selected>{{ $planoLocacao['hierarquia'] }} - {{ \App\Models\PlanoDeContas::getDescricao($planoLocacao) }}</option>
                <?php endif; ?>
            </select>
        </div>
        <div class="md:col-span-12 form-input-group">
            <label for="parcela_descricao" class="form-label-group"><?= t('modules.financeiro.fields.description') ?></label>
            <input type="text" id="parcela_descricao" class="form-input-group-field" placeholder="<?= t('modules.locacoes.installments.optional_description') ?>">
        </div>
    </div>
    <div class="flex justify-end gap-2 mt-4">
        <button type="button" id="btnConfirmarAdicionarParcela" class="btn-blue py-2 px-3 rounded-md text-sm font-medium">
            <i class="fas fa-check mr-1"></i><?= t('common.buttons.save') ?>
        </button>
        <button type="button" id="btnCancelarAdicionarParcela" class="btn-secondary py-2 px-3 rounded-md text-sm font-medium">
            <?= t('common.buttons.cancel') ?>
        </button>
    </div>
</div>
<script src="<?= asset('js/pagamento-avulso.min.js') ?>"></script>
