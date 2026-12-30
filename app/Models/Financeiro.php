<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\DetectsCrossTenant;
use App\Helpers\DateHelper;
use App\Helpers\FilialHelper;

/**
 * Model Financeiro
 *
 * Gerencia lancamentos financeiros (faturas/documentos).
 * Cada lancamento pode ter multiplos itens via financeiro_itens.
 *
 * Tipos:
 * - D = Despesa (contas a pagar)
 * - R = Receita (contas a receber)
 *
 * Status:
 * - pago = 'S' -> Pago
 * - pago = 'N' -> Pendente/Vencido
 *
 * Valores:
 * - valor_subtotal = Cache de SUM(financeiro_itens.valor), mantido por triggers
 * - juros = Juros por atraso
 * - multa = Multa por atraso
 * - desconto = Desconto aplicado
 * - valor_total = CALCULADO (valor_subtotal + juros + multa - desconto)
 */
class Financeiro extends Model
{
    use Auditable;
    use DetectsCrossTenant;

    public const MIN_PARCELAS = 2;
    public const MAX_PARCELAS = 120;

    /**
     * Retorna o nome da entidade para auditoria
     */
    protected function getEntidadeAuditoria(): string
    {
        return 'o lancamento financeiro';
    }

    /**
     * Retorna o campo identificador para auditoria
     */
    protected function getCampoIdentificador(): string
    {
        return 'descricao';
    }

    /**
     * Lista lancamentos do tenant com paginacao e busca
     *
     * @param string $chave Chave do tenant
     * @param int $page Pagina atual
     * @param int $perPage Registros por pagina
     * @param string $search Termo de busca (opcional)
     * @param string $filialWhere Filtro de filial (opcional)
     * @param array $filialParams Parametros do filtro de filial
     * @param string $filialId Filtro de filial especifica (opcional)
     * @param string $ano Filtro de ano (opcional)
     * @param string $mes Filtro de mes (opcional)
     * @param string $tipo Filtro de tipo (R receita, D despesa)
     * @return array Lista de lancamentos
     */
    public function listarPaginado(
        string $chave,
        int $page,
        int $perPage,
        string $search = '',
        string $filialWhere = '',
        array $filialParams = [],
        string $filialId = '',
        string $ano = '',
        string $mes = '',
        string $status = '',
        string $tipo = ''
    ): array {
        $query = $this->qb
            ->table('financeiro', 'f')
            ->select([
                'f.*',
                'c.nome_rsocial AS cliente_nome',
                'fo.nome_rsocial AS fornecedor_nome',
                'func.nome AS funcionario_nome',
                'pc.descricao_i18n AS plano_conta_descricao_i18n',
                'pc.hierarquia AS plano_conta_hierarquia',
                'fp.nome AS forma_pagamento_descricao',
                'mf.nome_fantasia AS filial_nome',
                'mf.currency_code AS filial_currency_code',
                'mf.locale AS filial_locale'
            ])
            ->selectSubquery(function ($q) {
                $q->table('financeiro_itens', 'fi')
                  ->selectRaw('COUNT(*)')
                  ->whereRaw('fi.id_financeiro = f.id');
            }, 'qtd_itens')
            ->selectSubquery(function ($q) {
                $q->table('veiculos', 'v_placas')
                  ->selectRaw("GROUP_CONCAT(DISTINCT v_placas.placa ORDER BY v_placas.placa SEPARATOR ', ')")
                  ->whereRaw('v_placas.chave = f.chave')
                  ->whereRaw(
                      "(v_placas.id = f.id_veiculo OR EXISTS (
                          SELECT 1
                          FROM financeiro_itens fi_placas
                          WHERE fi_placas.id_financeiro = f.id
                              AND fi_placas.chave = f.chave
                              AND fi_placas.id_veiculo = v_placas.id
                      ))"
                  );
            }, 'veiculo_placas')
            ->selectSubquery(function ($q) {
                $q->table('nfse', 'nf')
                  ->selectRaw('COUNT(*)')
                  ->whereRaw('nf.id_financeiro = f.id AND nf.chave = f.chave AND nf.status != \'cancelada\'');
            }, 'tem_nfse')
            ->selectSubquery(function ($q) {
                $q->table('nfse', 'nf')
                  ->selectRaw('nf.id')
                  ->whereRaw('nf.id_financeiro = f.id AND nf.chave = f.chave AND nf.status != \'cancelada\'')
                  ->orderByDesc('nf.id')
                  ->limit(1);
            }, 'nfse_id')
            ->selectSubquery(function ($q) {
                $q->table('nfse', 'nf')
                  ->selectRaw('nf.status')
                  ->whereRaw('nf.id_financeiro = f.id AND nf.chave = f.chave AND nf.status != \'cancelada\'')
                  ->orderByDesc('nf.id')
                  ->limit(1);
            }, 'nfse_status')
            ->selectSubquery(function ($q) {
                $q->table('nfse', 'nf')
                  ->selectRaw('nf.numero')
                  ->whereRaw('nf.id_financeiro = f.id AND nf.chave = f.chave AND nf.status != \'cancelada\'')
                  ->orderByDesc('nf.id')
                  ->limit(1);
            }, 'nfse_numero')
            ->leftJoin('clientes', 'c', 'f.id_cliente', '=', 'c.id')
            ->leftJoin('fornecedores', 'fo', 'f.id_fornecedor', '=', 'fo.id')
            ->leftJoin('funcionarios', 'func', 'f.id_funcionario', '=', 'func.id')
            ->leftJoin('planos_de_contas', 'pc', 'f.id_plano_de_conta', '=', 'pc.id')
            ->leftJoin('formas_pagamento', 'fp', 'f.id_forma_pagamento', '=', 'fp.id')
            ->leftJoin('matrizes_filiais', 'mf', 'f.id_matriz_filial', '=', 'mf.id');

        // Filtro de busca (busca em todas as colunas visiveis + status por palavra-chave)
        $this->aplicarBuscaListagem($query, $search);

        // Filtro de filial (permissoes do usuario)
        if (!empty($filialWhere)) {
            $filialWherePrefixed = str_replace('id_matriz_filial', 'f.id_matriz_filial', $filialWhere);
            $query->whereRaw($filialWherePrefixed, $filialParams);
        }

        // Filtro de filial especifica
        if (!empty($filialId) && is_numeric($filialId)) {
            $query->where('f.id_matriz_filial', '=', (int) $filialId);
        }

        // Filtro de ano (pela data_venci)
        if (!empty($ano) && is_numeric($ano)) {
            $query->whereRaw('YEAR(f.data_venci) = ?', [(int) $ano]);
        }

        // Filtro de mes (pela data_venci)
        if (!empty($mes) && is_numeric($mes) && $mes >= 1 && $mes <= 12) {
            $query->whereRaw('MONTH(f.data_venci) = ?', [(int) $mes]);
        }

        // Filtro de status (pago/em aberto/vencido/vence hoje)
        $this->aplicarFiltroStatus($query, $status);

        // Filtro de tipo (receita/despesa)
        $this->aplicarFiltroTipo($query, $tipo);

        return $query
            ->orderByDesc('f.data_venci')
            ->orderByDesc('f.id')
            ->paginate($page, $perPage)
            ->get();
    }

    /**
     * Lista faturas vinculadas a um veiculo pelo cabecalho ou pelos itens.
     */
    public function listarPorVeiculo(int $idVeiculo, string $filialWhere = '', array $filialParams = []): array
    {
        $query = $this->qb
            ->table('financeiro', 'f')
            ->select([
                'f.id',
                'f.tipo',
                'f.codigo',
                'f.sequencia',
                'f.documento',
                'f.descricao',
                'f.data_venci',
                'f.data_pago',
                'f.valor_total',
                'f.pago',
                'f.id_locacao',
                'f.id_contrato',
                'c.nome_rsocial AS cliente_nome',
                'fo.nome_rsocial AS fornecedor_nome',
                'fp.nome AS forma_pagamento_descricao',
                'mf.nome_fantasia AS filial_nome'
            ])
            ->leftJoin('clientes', 'c', 'f.id_cliente', '=', 'c.id')
            ->leftJoin('fornecedores', 'fo', 'f.id_fornecedor', '=', 'fo.id')
            ->leftJoin('formas_pagamento', 'fp', 'f.id_forma_pagamento', '=', 'fp.id')
            ->leftJoin('matrizes_filiais', 'mf', 'f.id_matriz_filial', '=', 'mf.id')
            ->whereRaw(
                "(f.id_veiculo = ? OR EXISTS (
                    SELECT 1
                    FROM financeiro_itens fi
                    WHERE fi.id_financeiro = f.id
                        AND fi.chave = f.chave
                        AND fi.id_veiculo = ?
                ))",
                [$idVeiculo, $idVeiculo]
            );

        if (!empty($filialWhere)) {
            $filialWherePrefixed = str_replace('id_matriz_filial', 'f.id_matriz_filial', $filialWhere);
            $query->whereRaw($filialWherePrefixed, $filialParams);
        }

        return $query
            ->orderByDesc('f.data_venci')
            ->orderByDesc('f.id')
            ->get();
    }

    /**
     * Conta total de lancamentos com filtros
     *
     * @param string $chave Chave do tenant
     * @param string $search Termo de busca
     * @param string $filialWhere Filtro de filial
     * @param array $filialParams Parametros do filtro
     * @param string $filialId Filtro de filial especifica (opcional)
     * @param string $ano Filtro de ano (opcional)
     * @param string $mes Filtro de mes (opcional)
     * @param string $tipo Filtro de tipo (R receita, D despesa)
     * @return int Total de registros
     */
    public function contar(
        string $chave,
        string $search = '',
        string $filialWhere = '',
        array $filialParams = [],
        string $filialId = '',
        string $ano = '',
        string $mes = '',
        string $status = '',
        string $tipo = ''
    ): int {
        // Mesmo schema da listagem (com JOINs) para que a busca por
        // cliente/fornecedor/funcionario funcione tambem na contagem.
        $query = $this->qb
            ->table('financeiro', 'f')
            ->leftJoin('clientes', 'c', 'f.id_cliente', '=', 'c.id')
            ->leftJoin('fornecedores', 'fo', 'f.id_fornecedor', '=', 'fo.id')
            ->leftJoin('funcionarios', 'func', 'f.id_funcionario', '=', 'func.id');

        $this->aplicarBuscaListagem($query, $search);

        if (!empty($filialWhere)) {
            $filialWherePrefixed = str_replace('id_matriz_filial', 'f.id_matriz_filial', $filialWhere);
            $query->whereRaw($filialWherePrefixed, $filialParams);
        }

        // Filtro de filial especifica
        if (!empty($filialId) && is_numeric($filialId)) {
            $query->where('f.id_matriz_filial', '=', (int) $filialId);
        }

        // Filtro de ano (pela data_venci)
        if (!empty($ano) && is_numeric($ano)) {
            $query->whereRaw('YEAR(f.data_venci) = ?', [(int) $ano]);
        }

        // Filtro de mes (pela data_venci)
        if (!empty($mes) && is_numeric($mes) && $mes >= 1 && $mes <= 12) {
            $query->whereRaw('MONTH(f.data_venci) = ?', [(int) $mes]);
        }

        // Filtro de status (pago/em aberto/vencido/vence hoje)
        $this->aplicarFiltroStatus($query, $status);

        // Filtro de tipo (receita/despesa)
        $this->aplicarFiltroTipo($query, $tipo);

        return $query->count();
    }

    /**
     * Aplica filtro por tipo do lancamento.
     */
    private function aplicarFiltroTipo($query, string $tipo): void
    {
        if (in_array($tipo, ['R', 'D'], true)) {
            $query->where('f.tipo', '=', $tipo);
        }
    }

    /**
     * Aplica filtro por status do lancamento.
     *
     * Valores aceitos:
     * - 'paid'      → pago = 'S'
     * - 'overdue'   → pago = 'N' AND data_venci < hoje do tenant
     * - 'due_today' → pago = 'N' AND data_venci = hoje do tenant
     * - 'open'      → pago = 'N' AND data_venci > hoje do tenant
     * - ''          → sem filtro
     */
    private function aplicarFiltroStatus($query, string $status): void
    {
        $hoje = DateHelper::todayForDatabase();

        switch ($status) {
            case 'paid':
                $query->where('f.pago', '=', 'S');
                break;
            case 'overdue':
                $query->where('f.pago', '=', 'N')->where('f.data_venci', '<', $hoje);
                break;
            case 'due_today':
                $query->where('f.pago', '=', 'N')->where('f.data_venci', '=', $hoje);
                break;
            case 'open':
                $query->where('f.pago', '=', 'N')->where('f.data_venci', '>', $hoje);
                break;
        }
    }

    /**
     * Aplica filtro de busca textual em todas as colunas visiveis da listagem
     * (Seq, Descrição, Cliente/Fornec/Func, Vencimento, Valor) + Status via
     * palavras-chave (paga/vencida/pendente).
     *
     * Requer alias 'f' na tabela principal e LEFT JOINs com clientes (c),
     * fornecedores (fo) e funcionarios (func).
     */
    private function aplicarBuscaListagem($query, string $search): void
    {
        if (empty($search)) {
            return;
        }

        $term = '%' . $search . '%';
        $searchLower = mb_strtolower(trim($search));
        $placaTerm = '%' . str_replace(['-', ' '], '', mb_strtoupper(trim($search))) . '%';
        $hoje = DateHelper::todayForDatabase();

        // Detecta palavra-chave de status e monta branch SQL adicional
        $statusBranch = null;
        $statusBranchParams = [];
        if (in_array($searchLower, ['paga', 'pago', 'pagas'], true)) {
            $statusBranch = "f.pago = 'S'";
        } elseif (in_array($searchLower, ['vencida', 'vencidas', 'venceu', 'vencido'], true)) {
            $statusBranch = "f.pago = 'N' AND f.data_venci < ?";
            $statusBranchParams = [$hoje];
        } elseif (in_array($searchLower, ['pendente', 'em aberto', 'aberto', 'a vencer'], true)) {
            $statusBranch = "f.pago = 'N' AND f.data_venci >= ?";
            $statusBranchParams = [$hoje];
        }

        $query->whereNested(function ($q) use ($term, $placaTerm, $statusBranch, $statusBranchParams) {
            $q->where('f.descricao', 'LIKE', $term)
              ->orWhere('f.documento', 'LIKE', $term)
              ->orWhere('f.codigo', 'LIKE', $term)
              ->orWhereRaw('CAST(f.sequencia AS CHAR) LIKE ?', [$term])
              ->orWhere('c.nome_rsocial', 'LIKE', $term)
              ->orWhere('fo.nome_rsocial', 'LIKE', $term)
              ->orWhere('func.nome', 'LIKE', $term)
              ->orWhereRaw("DATE_FORMAT(f.data_venci, '%d/%m/%Y') LIKE ?", [$term])
              ->orWhereRaw('CAST(f.valor_total AS CHAR) LIKE ?', [$term])
              ->orWhereRaw(
                  "EXISTS (
                      SELECT 1
                      FROM veiculos v_busca
                      WHERE v_busca.id = f.id_veiculo
                          AND v_busca.chave = f.chave
                          AND (
                              v_busca.placa LIKE ?
                              OR REPLACE(REPLACE(UPPER(v_busca.placa), '-', ''), ' ', '') LIKE ?
                          )
                  )",
                  [$term, $placaTerm]
              )
              ->orWhereRaw(
                  "EXISTS (
                      SELECT 1
                      FROM financeiro_itens fi_busca
                      INNER JOIN veiculos vi_busca
                          ON vi_busca.id = fi_busca.id_veiculo
                          AND vi_busca.chave = fi_busca.chave
                      WHERE fi_busca.id_financeiro = f.id
                          AND fi_busca.chave = f.chave
                          AND (
                              vi_busca.placa LIKE ?
                              OR REPLACE(REPLACE(UPPER(vi_busca.placa), '-', ''), ' ', '') LIKE ?
                          )
                  )",
                  [$term, $placaTerm]
              );

            if ($statusBranch !== null) {
                $q->orWhereRaw('(' . $statusBranch . ')', $statusBranchParams);
            }
        });
    }

    /**
     * Busca um lancamento por ID
     *
     * @param int $id ID do lancamento
     * @return array|null Dados do lancamento ou null
     */
    public function buscarPorId(int $id): ?array
    {
        return $this->qb
            ->table('financeiro', 'f')
            ->select([
                'f.*',
                'c.nome_rsocial AS cliente_nome',
                'c.cpf_cnpj AS cliente_cpf_cnpj',
                'c.tipo AS cliente_tipo',
                'c.pais AS cliente_pais',
                'c.codigo_municipio AS cliente_codigo_municipio',
                "(SELECT ce.email FROM contatos_emails ce WHERE ce.entidade_tipo = 'cliente' AND ce.entidade_id = c.id ORDER BY ce.principal = 'S' DESC, ce.id ASC LIMIT 1) AS cliente_email",
                'fo.nome_rsocial AS fornecedor_nome',
                'pc.descricao_i18n AS plano_conta_descricao_i18n',
                'pc.hierarquia AS plano_conta_hierarquia',
                'fp.nome AS forma_pagamento_descricao',
                'mf.nome_fantasia AS filial_nome',
                'mf.razao_social AS filial_razao_social',
                'mf.cpf_cnpj AS filial_cnpj',
                'ct.nome AS conta_descricao',
                'func.nome AS funcionario_nome',
                'v.placa AS veiculo_placa',
                'v.marca AS veiculo_marca',
                'v.modelo AS veiculo_modelo'
            ])
            ->leftJoin('clientes', 'c', 'f.id_cliente', '=', 'c.id')
            ->leftJoin('fornecedores', 'fo', 'f.id_fornecedor', '=', 'fo.id')
            ->leftJoin('planos_de_contas', 'pc', 'f.id_plano_de_conta', '=', 'pc.id')
            ->leftJoin('formas_pagamento', 'fp', 'f.id_forma_pagamento', '=', 'fp.id')
            ->leftJoin('matrizes_filiais', 'mf', 'f.id_matriz_filial', '=', 'mf.id')
            ->leftJoin('contas_bancarias', 'ct', 'f.id_conta', '=', 'ct.id')
            ->leftJoin('funcionarios', 'func', 'f.id_funcionario', '=', 'func.id')
            ->leftJoin('veiculos', 'v', 'f.id_veiculo', '=', 'v.id')
            ->where('f.id', '=', $id)
            ->first();
    }

    /**
     * Busca e bloqueia um lancamento do tenant durante a transacao atual.
     */
    public function buscarPorIdParaAtualizacao(int $id): ?array
    {
        return $this->qb
            ->table('financeiro')
            ->where('id', '=', $id)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Busca um lancamento com seus itens
     *
     * @param int $id ID do lancamento
     * @return array|null Dados do lancamento com itens ou null
     */
    public function buscarPorIdComItens(int $id): ?array
    {
        $lancamento = $this->buscarPorId($id);

        if (!$lancamento) {
            return null;
        }

        // Carregar itens
        $financeiroItem = new FinanceiroItem();
        $lancamento['itens'] = $financeiroItem->listarComRelacionamentos($id);

        return $lancamento;
    }

    /**
     * Cria um novo lancamento
     *
     * @param array $dados Dados do lancamento
     * @return int ID criado
     */
    public function criar(array $dados): int
    {
        if (empty($_SESSION['chave']) && empty($dados['chave'])) {
            throw new \InvalidArgumentException('Empresa do lançamento não identificada.');
        }

        $parcela = !empty($dados['parcela']) ? (int) $dados['parcela'] : 0;
        $totalParcelasLancamento = !empty($dados['total_parcelas']) ? (int) $dados['total_parcelas'] : 0;
        $pago = $dados['pago'] ?? 'N';

        // Auto-calcular taxa para receitas com forma de pagamento
        if (($dados['tipo'] ?? 'D') === 'R' && !empty($dados['id_forma_pagamento']) && !isset($dados['valor_taxa'])) {
            $formaPagamento = (new FormaPagamento())->buscarPorId((int) $dados['id_forma_pagamento']);
            if ($formaPagamento) {
                $totalParcelas = max((int) ($dados['total_parcelas'] ?? 1), 1);
                $valorParcela = currency_parse($dados['valor_subtotal'] ?? 0);
                $dados['valor_taxa'] = $this->calcularTaxaParcela($formaPagamento, $valorParcela, $totalParcelas);
                $dados['taxa_percentual_snapshot'] = $formaPagamento['taxa_percentual_parcela'];
                $dados['taxa_fixa_snapshot'] = $formaPagamento['taxa_fixa'];
                $dados['taxa_fixa_parcela_snapshot'] = $formaPagamento['taxa_fixa_parcela'];
            }
        }

        $dadosInsert = [
                'sequencia' => $dados['sequencia'] ?? null,
                'codigo' => $dados['codigo'] ?? null,
                'id_matriz_filial' => !empty($dados['id_matriz_filial']) ? (int) $dados['id_matriz_filial'] : null,
                'id_cliente' => !empty($dados['id_cliente']) ? (int) $dados['id_cliente'] : null,
                'id_fornecedor' => !empty($dados['id_fornecedor']) ? (int) $dados['id_fornecedor'] : null,
                'id_funcionario' => !empty($dados['id_funcionario']) ? (int) $dados['id_funcionario'] : null,
                'id_conta' => !empty($dados['id_conta']) ? (int) $dados['id_conta'] : null,
                'id_forma_pagamento' => !empty($dados['id_forma_pagamento']) ? (int) $dados['id_forma_pagamento'] : null,
                'id_plano_de_conta' => !empty($dados['id_plano_de_conta']) ? (int) $dados['id_plano_de_conta'] : null,
                'id_promissoria' => !empty($dados['id_promissoria']) ? (int) $dados['id_promissoria'] : null,
                'id_multa' => !empty($dados['id_multa']) ? (int) $dados['id_multa'] : null,
                'id_oficina' => !empty($dados['id_oficina']) ? (int) $dados['id_oficina'] : null,
                'tipo' => $dados['tipo'] ?? 'D',
                'pago' => $pago,
                'parcela' => $parcela,
                'total_parcelas' => $totalParcelasLancamento,
                'documento' => $dados['documento'] ?? null,
                'descricao' => $dados['descricao'] ?? null,
                'data_criada' => $dados['data_criada'] ?? DateHelper::todayForDatabase(),
                'data_venci' => $dados['data_venci'] ?? DateHelper::todayForDatabase(),
                'data_pago' => $pago === 'S'
                    ? ((!empty($dados['data_pago']) && $dados['data_pago'] !== '0000-00-00')
                        ? $dados['data_pago']
                        : DateHelper::todayForDatabase())
                    : null,
                'valor_subtotal' => currency_parse($dados['valor_subtotal'] ?? 0),
                'juros' => currency_parse($dados['juros'] ?? 0),
                'multa' => currency_parse($dados['multa'] ?? 0),
                'desconto' => currency_parse($dados['desconto'] ?? 0),
                'valor_total' => $this->calcularValorTotal($dados),
                'valor_taxa' => currency_parse($dados['valor_taxa'] ?? 0),
                'taxa_percentual_snapshot' => $dados['taxa_percentual_snapshot'] ?? null,
                'taxa_fixa_snapshot' => $dados['taxa_fixa_snapshot'] ?? null,
                'taxa_fixa_parcela_snapshot' => $dados['taxa_fixa_parcela_snapshot'] ?? null,
                'id_financeiro_origem' => !empty($dados['id_financeiro_origem']) ? (int) $dados['id_financeiro_origem'] : null,
                'id_contrato' => !empty($dados['id_contrato']) ? (int) $dados['id_contrato'] : null,
                'id_locacao' => !empty($dados['id_locacao']) ? (int) $dados['id_locacao'] : null,
                'id_veiculo' => !empty($dados['id_veiculo']) ? (int) $dados['id_veiculo'] : null,
        ];

        if (FinanceiroTaxa::schemaDisponivel()) {
            $dadosInsert['id_gateway'] = !empty($dados['id_gateway']) ? (int) $dados['id_gateway'] : null;
            $dadosInsert['id_financeiro_taxa_origem'] = !empty($dados['id_financeiro_taxa_origem'])
                ? (int) $dados['id_financeiro_taxa_origem']
                : null;
        }

        // O QueryBuilder injeta a chave da sessão. Rotas públicas podem operar sem sessão.
        if (empty($_SESSION['chave'])) {
            $dadosInsert['chave'] = $dados['chave'];
        }

        $id = $this->qb->table('financeiro')->insert($dadosInsert);

        if (($dados['tipo'] ?? 'D') === 'R' && $pago === 'S') {
            (new \App\Services\FinanceiroTaxaService())->sincronizar($id);
        }

        return $id;
    }

    /**
     * Cria um lancamento completo (lancamento + itens + parcelas) de forma atomica.
     *
     * Orquestra em uma unica transacao:
     * 1. Geracao de sequencia (se nao informada)
     * 2. Criacao do lancamento principal
     * 3. Insercao de itens (se enviados)
     * 4. Criacao de parcelas adicionais + ajuste da primeira parcela (se parcelado)
     *
     * @param array $dados Dados do lancamento. Pode conter 'itens' e 'parcelas'.
     * @return int ID do lancamento criado
     */
    public function criarCompleto(array $dados): int
    {
        $chave = $dados['chave'];
        $parcelas = !empty($dados['parcelas']) && is_array($dados['parcelas']) ? $dados['parcelas'] : [];
        $totalParcelas = count($parcelas);
        $parcelasAdicionais = $totalParcelas > 1 ? array_slice($parcelas, 1) : [];
        $sequenciasParcelas = [];

        $idMatrizFilial = (int) ($dados['id_matriz_filial'] ?? 0);
        $quantidadeSequencias = (empty($dados['sequencia']) ? 1 : 0) + count($parcelasAdicionais);

        if ($idMatrizFilial > 0 && $quantidadeSequencias > 0) {
            $sequenciasReservadas = \App\Helpers\SequenciaHelper::proximasSequencias(
                $chave,
                $idMatrizFilial,
                'financeiro',
                $quantidadeSequencias
            );

            if (empty($dados['sequencia'])) {
                $dados['sequencia'] = array_shift($sequenciasReservadas);
            }

            $sequenciasParcelas = $sequenciasReservadas;
        }

        $mysqli = $this->getMysqli();
        $mysqli->begin_transaction();

        try {
            // Gerar sequencia se nao informada
            if (empty($dados['sequencia']) && $idMatrizFilial > 0) {
                $dados['sequencia'] = \App\Helpers\SequenciaHelper::proximaSequencia(
                    $chave,
                    $idMatrizFilial,
                    'financeiro'
                );
            }

            $id = $this->criar($dados);

            // Salvar itens se enviados
            if (!empty($dados['itens']) && is_array($dados['itens'])) {
                (new FinanceiroItem())->salvarTodos($id, $chave, $dados['itens']);
                if ($totalParcelas === 0) {
                    $this->recalcularTotal($id);
                }
            }

            // Criar parcelas se enviadas
            if ($totalParcelas > 0) {
                // A primeira parcela ja foi criada (o lancamento principal)
                // Precisamos criar as demais (a partir do indice 1)
                if (!empty($parcelasAdicionais)) {
                    $lancamentoCriado = $this->buscarPorId($id);
                    $this->criarParcelas($id, $parcelasAdicionais, $lancamentoCriado, $sequenciasParcelas);
                }

                // Atualizar a primeira parcela com dados de parcelamento
                $valorPrimeiraParcela = (float) $parcelas[0]['valor'];

                $this->atualizar($id, [
                    'parcela' => 1,
                    'total_parcelas' => $totalParcelas,
                    'id_financeiro_origem' => null,
                    'valor_subtotal' => $valorPrimeiraParcela,
                    'valor_total' => $valorPrimeiraParcela
                ]);
            }

            $mysqli->commit();
            return $id;

        } catch (\Exception $e) {
            $mysqli->rollback();
            throw $e;
        }
    }

    /**
     * Atualiza um lancamento existente
     *
     * @param int $id ID do lancamento
     * @param array $dados Dados a atualizar
     * @return int Linhas afetadas
     */
    public function atualizar(int $id, array $dados, bool $transacaoExterna = false): int
    {
        if ((new ContratoKm())->financeiroProtegido($id)) {
            $original=$this->buscarPorId($id);
            foreach (['valor_subtotal','id_contrato','id_veiculo','id_cliente','id_plano_de_conta','tipo','id_financeiro_origem','parcela','total_parcelas'] as $campo) {
                if (array_key_exists($campo,$dados) && $dados[$campo] != ($original[$campo]??null)) {
                    throw new \InvalidArgumentException('O principal e os vínculos desta fatura são controlados pela apuração de km.');
                }
            }
        }

        $lancamento = $this->buscarPorId($id);
        if (!$lancamento) {
            throw new \InvalidArgumentException('Lancamento nao encontrado');
        }
        if (!empty($lancamento['id_financeiro_taxa_origem'])) {
            throw new \InvalidArgumentException('A despesa de taxa e gerenciada automaticamente pela receita de origem');
        }

        $dadosUpdate = [];

        // Relacionamentos
        if (isset($dados['id_matriz_filial'])) {
            $dadosUpdate['id_matriz_filial'] = !empty($dados['id_matriz_filial']) ? (int) $dados['id_matriz_filial'] : null;
        }
        if (isset($dados['id_cliente'])) {
            $dadosUpdate['id_cliente'] = !empty($dados['id_cliente']) ? (int) $dados['id_cliente'] : null;
        }
        if (isset($dados['id_fornecedor'])) {
            $dadosUpdate['id_fornecedor'] = !empty($dados['id_fornecedor']) ? (int) $dados['id_fornecedor'] : null;
        }
        if (isset($dados['id_funcionario'])) {
            $dadosUpdate['id_funcionario'] = !empty($dados['id_funcionario']) ? (int) $dados['id_funcionario'] : null;
        }
        if (isset($dados['id_conta'])) {
            $dadosUpdate['id_conta'] = !empty($dados['id_conta']) ? (int) $dados['id_conta'] : null;
        }
        if (isset($dados['id_forma_pagamento'])) {
            $dadosUpdate['id_forma_pagamento'] = !empty($dados['id_forma_pagamento']) ? (int) $dados['id_forma_pagamento'] : null;
        }
        if (isset($dados['id_plano_de_conta'])) {
            $dadosUpdate['id_plano_de_conta'] = !empty($dados['id_plano_de_conta']) ? (int) $dados['id_plano_de_conta'] : null;
        }
        if (isset($dados['id_contrato'])) {
            $dadosUpdate['id_contrato'] = !empty($dados['id_contrato']) ? (int) $dados['id_contrato'] : null;
        }
        if (isset($dados['id_locacao'])) {
            $dadosUpdate['id_locacao'] = !empty($dados['id_locacao']) ? (int) $dados['id_locacao'] : null;
        }
        if (isset($dados['id_veiculo'])) {
            $dadosUpdate['id_veiculo'] = !empty($dados['id_veiculo']) ? (int) $dados['id_veiculo'] : null;
        }

        // Dados basicos
        if (isset($dados['tipo'])) {
            $dadosUpdate['tipo'] = $dados['tipo'];
        }
        if (array_key_exists('pago', $dados)) {
            $dadosUpdate['pago'] = $dados['pago'];
        }
        if (array_key_exists('parcela', $dados)) {
            $dadosUpdate['parcela'] = (int) $dados['parcela'];
        }
        if (array_key_exists('documento', $dados)) {
            $dadosUpdate['documento'] = $dados['documento'];
        }
        if (array_key_exists('descricao', $dados)) {
            $dadosUpdate['descricao'] = $dados['descricao'];
        }

        // Datas
        if (isset($dados['data_venci'])) {
            $dadosUpdate['data_venci'] = $dados['data_venci'];
        }
        if (array_key_exists('pago', $dados) || array_key_exists('data_pago', $dados)) {
            $statusEfetivo = $dados['pago'] ?? ($lancamento['pago'] ?? 'N');

            if ($statusEfetivo !== 'S') {
                // A situacao do lancamento prevalece sobre qualquer data
                // residual enviada por formularios ou integracoes.
                $dadosUpdate['data_pago'] = null;
            } elseif (!empty($dados['data_pago']) && $dados['data_pago'] !== '0000-00-00') {
                $dadosUpdate['data_pago'] = $dados['data_pago'];
            } elseif (($lancamento['pago'] ?? 'N') === 'S'
                && !empty($lancamento['data_pago'])
                && $lancamento['data_pago'] !== '0000-00-00') {
                $dadosUpdate['data_pago'] = $lancamento['data_pago'];
            } else {
                $dadosUpdate['data_pago'] = DateHelper::todayForDatabase();
            }
        }

        // O subtotal precisa entrar em $dadosUpdate antes do calculo do total.
        // Alguns fluxos internos ajustam parcelas diretamente pelo Model.
        if (isset($dados['valor_subtotal'])) {
            $dadosUpdate['valor_subtotal'] = currency_parse($dados['valor_subtotal']);
        }

        // Valores de juros/multa/desconto
        if (isset($dados['juros'])) {
            $dadosUpdate['juros'] = currency_parse($dados['juros']);
        }
        if (isset($dados['multa'])) {
            $dadosUpdate['multa'] = currency_parse($dados['multa']);
        }
        if (isset($dados['desconto'])) {
            $dadosUpdate['desconto'] = currency_parse($dados['desconto']);
        }

        // Recalcular valor_total se algum componente da formula foi alterado.
        $componenteTotalAlterado = isset($dados['valor_subtotal'])
            || isset($dados['juros'])
            || isset($dados['multa'])
            || isset($dados['desconto']);
        if ($componenteTotalAlterado) {
            $novosDados = array_merge($lancamento, $dadosUpdate);
            $dadosUpdate['valor_total'] = $this->calcularValorTotal($novosDados);
        }

        // Taxa de operadora
        if (isset($dados['valor_taxa'])) {
            $dadosUpdate['valor_taxa'] = currency_parse($dados['valor_taxa']);
        }
        if (array_key_exists('taxa_percentual_snapshot', $dados)) {
            $dadosUpdate['taxa_percentual_snapshot'] = $dados['taxa_percentual_snapshot'];
        }
        if (array_key_exists('taxa_fixa_snapshot', $dados)) {
            $dadosUpdate['taxa_fixa_snapshot'] = $dados['taxa_fixa_snapshot'];
        }
        if (array_key_exists('taxa_fixa_parcela_snapshot', $dados)) {
            $dadosUpdate['taxa_fixa_parcela_snapshot'] = $dados['taxa_fixa_parcela_snapshot'];
        }

        // Campos de parcelamento (usados ao criar/ajustar parcelas)
        if (array_key_exists('total_parcelas', $dados)) {
            $dadosUpdate['total_parcelas'] = (int) $dados['total_parcelas'];
        }
        if (array_key_exists('id_financeiro_origem', $dados)) {
            $dadosUpdate['id_financeiro_origem'] = $dados['id_financeiro_origem'];
        }

        // valor_total pode ser atualizado diretamente quando nenhum componente
        // da formula foi informado (ajustes internos de parcelas).
        if (isset($dados['valor_total']) && !$componenteTotalAlterado) {
            // Se valor_total foi passado explicitamente e nao ha juros/multa/desconto, usar direto
            $dadosUpdate['valor_total'] = currency_parse($dados['valor_total']);
        }

        if (empty($dadosUpdate)) {
            return 0;
        }

        $dadosUpdate['updated_at'] = DateHelper::systemNow();

        $afetadas = $this->qb
            ->table('financeiro')
            ->where('id', '=', $id)
            ->update($dadosUpdate);

        if ($afetadas > 0 && array_key_exists('pago', $dadosUpdate)) {
            if (!empty($lancamento['id_multa'])) {
                (new Multa())->sincronizarStatusFinanceiros((int) $lancamento['id_multa']);
            }

            if ($dadosUpdate['pago'] === 'S') {
                (new \App\Services\FinanceiroTaxaService())->sincronizar($id, null, $transacaoExterna);
            } elseif ($dadosUpdate['pago'] === 'N' && ($lancamento['pago'] ?? 'N') === 'S') {
                (new \App\Services\FinanceiroTaxaService())->estornar($id);
            }
        } elseif ($afetadas > 0 && ($lancamento['pago'] ?? 'N') === 'S'
            && (isset($dadosUpdate['valor_taxa']) || isset($dadosUpdate['id_forma_pagamento']) || isset($dadosUpdate['data_pago']))) {
            (new \App\Services\FinanceiroTaxaService())->sincronizar($id, null, $transacaoExterna);
        }

        return $afetadas;
    }

    /**
     * Exclui um lancamento
     *
     * @param int $id ID do lancamento
     * @return int Linhas afetadas
     */
    public function deletar(int $id): int
    {
        if ((new ContratoKm())->financeiroProtegido($id)) throw new \DomainException('Exclua a cobrança de km pela tela do contrato, informando o motivo.');
        $lancamento = $this->buscarPorId($id);
        if ($lancamento && !empty($lancamento['id_financeiro_taxa_origem'])) {
            throw new \InvalidArgumentException('A despesa de taxa e gerenciada automaticamente pela receita de origem');
        }

        // Itens sao deletados automaticamente via FK CASCADE
        return $this->qb
            ->table('financeiro')
            ->where('id', '=', $id)
            ->delete();
    }

    /**
     * Exclui atomicamente uma receita que ainda esteja pendente e vinculada
     * ao contrato informado.
     */
    public function deletarReceitaPendenteContrato(int $id, int $contratoId): int
    {
        $lancamento = $this->buscarPorId($id);
        if ($lancamento && !empty($lancamento['id_financeiro_taxa_origem'])) {
            throw new \InvalidArgumentException('A despesa de taxa e gerenciada automaticamente pela receita de origem');
        }

        $query = $this->qb
            ->table('financeiro')
            ->where('id', '=', $id)
            ->where('id_contrato', '=', $contratoId)
            ->where('tipo', '=', 'R')
            ->where('pago', '=', 'N');

        if ((new ContratoCaucao())->tabelaDisponivel()) {
            $query->whereRaw('NOT EXISTS (
                SELECT 1
                FROM contratos_caucoes cc
                WHERE cc.chave = financeiro.chave
                  AND cc.id_contrato = financeiro.id_contrato
                  AND (
                      cc.id_financeiro_entrada = financeiro.id
                      OR cc.id_financeiro_devolucao = financeiro.id
                  )
            )');
        }

        return $query->delete();
    }

    /**
     * Recalcula o valor_total de um lancamento
     *
     * Usado apos alteracoes em itens (trigger ja faz isso automaticamente)
     *
     * @param int $id ID do lancamento
     * @return float Novo valor_total
     */
    public function recalcularTotal(int $id): float
    {
        $lancamento = $this->buscarPorId($id);
        if (!$lancamento) {
            return 0.0;
        }

        // valor_subtotal = soma dos itens (cache)
        $financeiroItem = new FinanceiroItem();
        $somaItens = $financeiroItem->somarValores($id);

        // valor_total = valor_subtotal + juros + multa - desconto
        $valorTotal = $somaItens
            + (float) $lancamento['juros']
            + (float) $lancamento['multa']
            - (float) $lancamento['desconto'];

        $this->qb
            ->table('financeiro')
            ->where('id', '=', $id)
            ->update([
                'valor_subtotal' => $somaItens,
                'valor_total' => $valorTotal,
            ]);

        return $valorTotal;
    }

    /**
     * Registra baixa parcial desdobrando o lancamento em pago + diferenca pendente.
     *
     * @return array{id_original:int,id_diferenca:int,valor_original:float,valor_pago:float,valor_diferenca:float}
     */
    public function baixarParcial(int $id, float $valorPago, string $dataPago, string $dataVenciDiferenca, string $chave): array
    {
        $mysqli = $this->getMysqli();
        $mysqli->begin_transaction();

        try {
            $stmt = $mysqli->prepare('SELECT * FROM financeiro WHERE id = ? AND chave = ? FOR UPDATE');
            $stmt->bind_param('is', $id, $chave);
            $stmt->execute();
            $result = $stmt->get_result();
            $lancamento = $result->fetch_assoc();
            $stmt->close();

            if (!$lancamento) {
                throw new \InvalidArgumentException('Lancamento nao encontrado');
            }

            if (($lancamento['pago'] ?? 'N') === 'S') {
                throw new \InvalidArgumentException('Lancamento ja esta pago');
            }

            $valorOriginal = round((float) ($lancamento['valor_total'] ?? 0), 2);
            $valorPago = round($valorPago, 2);

            if ($valorOriginal <= 0) {
                throw new \InvalidArgumentException('Lancamento sem valor para baixa parcial');
            }

            if ($valorPago <= 0 || $valorPago >= $valorOriginal) {
                throw new \InvalidArgumentException('Valor pago deve ser maior que zero e menor que o valor total');
            }

            if (!$this->dataValida($dataPago) || !$this->dataValida($dataVenciDiferenca)) {
                throw new \InvalidArgumentException('Data invalida para baixa parcial');
            }

            $valorDiferenca = round($valorOriginal - $valorPago, 2);
            $itensOriginais = (new FinanceiroItem())->listarPorFinanceiro($id);
            $itensPago = [];
            $itensDiferenca = [];

            if (!empty($itensOriginais)) {
                $itensPago = $this->ratearItensPorValor($itensOriginais, $valorPago);
                $itensDiferenca = $this->ratearItensPorValor($itensOriginais, $valorDiferenca);
            }

            $valorTaxaOriginal = round((float) ($lancamento['valor_taxa'] ?? 0), 2);
            [$valorTaxaPago, $valorTaxaDiferenca] = $this->dividirValorProporcional($valorTaxaOriginal, $valorPago / $valorOriginal);

            $this->qb
                ->table('financeiro')
                ->where('id', '=', $id)
                ->update([
                    'pago' => 'S',
                    'data_pago' => $dataPago,
                    'valor_subtotal' => $valorPago,
                    'juros' => 0,
                    'multa' => 0,
                    'desconto' => 0,
                    'valor_total' => $valorPago,
                    'valor_taxa' => $valorTaxaPago,
                    'updated_at' => DateHelper::systemNow(),
                ]);

            if (!empty($itensPago)) {
                (new FinanceiroItem())->salvarTodos($id, $chave, $itensPago);
                $this->recalcularTotal($id);
            }

            (new \App\Services\FinanceiroTaxaService())->sincronizar($id);

            $descricaoBase = trim((string) ($lancamento['descricao'] ?? ''));
            $descricaoDiferenca = 'Diferenca de pagamento parcial';
            if ($descricaoBase !== '') {
                $descricaoDiferenca .= ' - ' . $descricaoBase;
            }

            $dadosDiferenca = [
                'chave' => $chave,
                'sequencia' => $this->gerarSequenciaFinanceiro($lancamento),
                'id_matriz_filial' => $lancamento['id_matriz_filial'] ?? null,
                'id_cliente' => $lancamento['id_cliente'] ?? null,
                'id_fornecedor' => $lancamento['id_fornecedor'] ?? null,
                'id_funcionario' => $lancamento['id_funcionario'] ?? null,
                'id_conta' => $lancamento['id_conta'] ?? null,
                'id_forma_pagamento' => $lancamento['id_forma_pagamento'] ?? null,
                'id_plano_de_conta' => $lancamento['id_plano_de_conta'] ?? null,
                'id_promissoria' => $lancamento['id_promissoria'] ?? null,
                'id_multa' => $lancamento['id_multa'] ?? null,
                'id_oficina' => $lancamento['id_oficina'] ?? null,
                'tipo' => $lancamento['tipo'] ?? 'D',
                'pago' => 'N',
                'parcela' => 0,
                'total_parcelas' => 0,
                'documento' => $lancamento['documento'] ?? null,
                'descricao' => mb_substr($descricaoDiferenca, 0, 5000),
                'data_criada' => DateHelper::todayForDatabase(),
                'data_venci' => $dataVenciDiferenca,
                'data_pago' => null,
                'valor_subtotal' => $valorDiferenca,
                'juros' => 0,
                'multa' => 0,
                'desconto' => 0,
                'valor_total' => $valorDiferenca,
                'valor_taxa' => $valorTaxaDiferenca,
                'taxa_percentual_snapshot' => $lancamento['taxa_percentual_snapshot'] ?? null,
                'taxa_fixa_snapshot' => $lancamento['taxa_fixa_snapshot'] ?? null,
                'taxa_fixa_parcela_snapshot' => $lancamento['taxa_fixa_parcela_snapshot'] ?? null,
                'id_contrato' => $lancamento['id_contrato'] ?? null,
                'id_locacao' => $lancamento['id_locacao'] ?? null,
                'id_veiculo' => $lancamento['id_veiculo'] ?? null,
            ];

            $idDiferenca = $this->criar($dadosDiferenca);

            if (!empty($itensDiferenca)) {
                (new FinanceiroItem())->salvarTodos($idDiferenca, $chave, $itensDiferenca);
                $this->recalcularTotal($idDiferenca);
            }

            if (!empty($lancamento['id_multa'])) {
                (new Multa())->sincronizarStatusFinanceiros((int) $lancamento['id_multa']);
            }

            $mysqli->commit();

            return [
                'id_original' => $id,
                'id_diferenca' => $idDiferenca,
                'valor_original' => $valorOriginal,
                'valor_pago' => $valorPago,
                'valor_diferenca' => $valorDiferenca,
            ];
        } catch (\Throwable $e) {
            $mysqli->rollback();
            throw $e;
        }
    }

    /**
     * Converte uma receita pendente ainda nao parcelada em uma serie de parcelas.
     * A fatura original e preservada como parcela 1 e as demais apontam para ela.
     *
     * @return array{
     *   id_origem:int,
     *   ids_parcelas:array<int,int>,
     *   quantidade:int,
     *   valor_original:float,
     *   subtotal_original:float,
     *   juros_original:float,
     *   multa_original:float,
     *   desconto_original:float,
     *   parcelas:array<int,array{numero:int,data_venci:string,valor:float}>
     * }
     */
    public function parcelarExistente(
        int $id,
        int $quantidade,
        string $dataPrimeira,
        int $intervaloValor,
        string $intervaloTipo,
        string $chave
    ): array {
        if ($quantidade < self::MIN_PARCELAS || $quantidade > self::MAX_PARCELAS) {
            throw new \InvalidArgumentException(sprintf(
                'O numero de parcelas deve estar entre %d e %d',
                self::MIN_PARCELAS,
                self::MAX_PARCELAS
            ));
        }

        if (!$this->dataValida($dataPrimeira)) {
            throw new \InvalidArgumentException('Data da primeira parcela invalida');
        }

        if ($intervaloValor < 1 || $intervaloValor > 365) {
            throw new \InvalidArgumentException('O intervalo deve estar entre 1 e 365');
        }

        if (!in_array($intervaloTipo, ['dias', 'semanas', 'meses', 'anos'], true)) {
            throw new \InvalidArgumentException('Tipo de intervalo invalido');
        }

        $mysqli = $this->getMysqli();
        $mysqli->begin_transaction();

        try {
            $stmt = $mysqli->prepare('SELECT * FROM financeiro WHERE id = ? AND chave = ? FOR UPDATE');
            $stmt->bind_param('is', $id, $chave);
            $stmt->execute();
            $lancamento = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$lancamento) {
                throw new \InvalidArgumentException('Lancamento nao encontrado');
            }

            if (($lancamento['tipo'] ?? '') !== 'R') {
                throw new \InvalidArgumentException('Somente faturas de clientes podem ser parceladas');
            }

            if (($lancamento['pago'] ?? 'N') !== 'N') {
                throw new \InvalidArgumentException('Somente faturas pendentes podem ser parceladas');
            }

            if (!empty($lancamento['id_financeiro_origem']) || (int) ($lancamento['total_parcelas'] ?? 0) > 1) {
                throw new \InvalidArgumentException('Este lancamento ja pertence a um parcelamento');
            }

            if (!empty($lancamento['id_financeiro_taxa_origem'])) {
                throw new \InvalidArgumentException('A despesa de taxa e gerenciada automaticamente pela receita de origem');
            }

            if (!empty($lancamento['id_promissoria'])) {
                throw new \InvalidArgumentException('Faturas vinculadas a promissoria devem ser parceladas pela propria promissoria');
            }

            if (!empty($lancamento['id_multa'])) {
                throw new \InvalidArgumentException('Faturas de multa devem ser parceladas pelo fluxo da multa');
            }

            $stmtFilhas = $mysqli->prepare('SELECT COUNT(*) AS total FROM financeiro WHERE id_financeiro_origem = ? AND chave = ?');
            $stmtFilhas->bind_param('is', $id, $chave);
            $stmtFilhas->execute();
            $totalFilhas = (int) ($stmtFilhas->get_result()->fetch_assoc()['total'] ?? 0);
            $stmtFilhas->close();

            if ($totalFilhas > 0) {
                throw new \InvalidArgumentException('Este lancamento ja possui parcelas vinculadas');
            }

            $valorOriginal = round((float) ($lancamento['valor_total'] ?? 0), 2);
            if ($valorOriginal <= 0) {
                throw new \InvalidArgumentException('Lancamento sem saldo para parcelar');
            }

            $parcelas = $this->montarParcelasConversao(
                $valorOriginal,
                $quantidade,
                $dataPrimeira,
                $intervaloValor,
                $intervaloTipo
            );

            $sequencias = [];
            if (!empty($lancamento['id_matriz_filial']) && $quantidade > 1) {
                $sequencias = \App\Helpers\SequenciaHelper::proximasSequencias(
                    $chave,
                    (int) $lancamento['id_matriz_filial'],
                    'financeiro',
                    $quantidade - 1
                );
            }

            $parcelasAdicionais = array_map(
                static fn(array $parcela): array => [
                    'dataVenci' => $parcela['data_venci'],
                    'valor' => $parcela['valor'],
                ],
                array_slice($parcelas, 1)
            );
            $idsFilhas = $this->criarParcelas($id, $parcelasAdicionais, $lancamento, $sequencias);

            $formaPagamento = null;
            if (!empty($lancamento['id_forma_pagamento'])) {
                $formaPagamento = (new FormaPagamento())->buscarPorId((int) $lancamento['id_forma_pagamento']);
            }

            $valorPrimeira = (float) $parcelas[0]['valor'];
            $valorTaxaPrimeira = $formaPagamento
                ? $this->calcularTaxaParcela($formaPagamento, $valorPrimeira, $quantidade)
                : 0.0;

            $this->atualizar($id, [
                'parcela' => 1,
                'total_parcelas' => $quantidade,
                'id_financeiro_origem' => null,
                'data_venci' => $parcelas[0]['data_venci'],
                'valor_subtotal' => $valorPrimeira,
                'juros' => 0,
                'multa' => 0,
                'desconto' => 0,
                'valor_taxa' => $valorTaxaPrimeira,
                'taxa_percentual_snapshot' => $formaPagamento['taxa_percentual_parcela'] ?? null,
                'taxa_fixa_snapshot' => $formaPagamento['taxa_fixa'] ?? null,
                'taxa_fixa_parcela_snapshot' => $formaPagamento['taxa_fixa_parcela'] ?? null,
            ]);

            $itensOriginais = (new FinanceiroItem())->listarPorFinanceiro($id);
            $idsParcelas = array_merge([$id], $idsFilhas);
            if (!empty($itensOriginais)) {
                $itemModel = new FinanceiroItem();
                foreach ($idsParcelas as $index => $idParcela) {
                    $itensRateados = $this->ratearItensPorValor($itensOriginais, (float) $parcelas[$index]['valor']);
                    $itemModel->salvarTodos($idParcela, $chave, $itensRateados);
                    $this->recalcularTotal($idParcela);
                }
            }

            $mysqli->commit();

            return [
                'id_origem' => $id,
                'ids_parcelas' => $idsParcelas,
                'quantidade' => $quantidade,
                'valor_original' => $valorOriginal,
                'subtotal_original' => round((float) ($lancamento['valor_subtotal'] ?? 0), 2),
                'juros_original' => round((float) ($lancamento['juros'] ?? 0), 2),
                'multa_original' => round((float) ($lancamento['multa'] ?? 0), 2),
                'desconto_original' => round((float) ($lancamento['desconto'] ?? 0), 2),
                'parcelas' => $parcelas,
            ];
        } catch (\Throwable $e) {
            $mysqli->rollback();
            throw $e;
        }
    }

    /**
     * @return array<int,array{numero:int,data_venci:string,valor:float}>
     */
    private function montarParcelasConversao(
        float $valorTotal,
        int $quantidade,
        string $dataPrimeira,
        int $intervaloValor,
        string $intervaloTipo
    ): array {
        $totalCentavos = (int) round($valorTotal * 100);
        $valorBaseCentavos = intdiv($totalCentavos, $quantidade);
        $parcelas = [];

        for ($index = 0; $index < $quantidade; $index++) {
            $valorCentavos = $index === $quantidade - 1
                ? $totalCentavos - ($valorBaseCentavos * ($quantidade - 1))
                : $valorBaseCentavos;

            $multiplicador = $index * $intervaloValor;
            $dataVencimento = match ($intervaloTipo) {
                'dias' => DateHelper::addDaysForDatabase($multiplicador, $dataPrimeira),
                'semanas' => DateHelper::addDaysForDatabase($multiplicador * 7, $dataPrimeira),
                'meses' => DateHelper::addMonthsForDatabase($multiplicador, $dataPrimeira),
                'anos' => DateHelper::addMonthsForDatabase($multiplicador * 12, $dataPrimeira),
            };

            $parcelas[] = [
                'numero' => $index + 1,
                'data_venci' => $dataVencimento,
                'valor' => $valorCentavos / 100,
            ];
        }

        return $parcelas;
    }

    /**
     * Divide itens existentes proporcionalmente para compor um novo total.
     */
    private function ratearItensPorValor(array $itens, float $total): array
    {
        $total = round($total, 2);
        if ($total <= 0) {
            return [];
        }

        $somaOriginal = 0.0;
        foreach ($itens as $item) {
            $somaOriginal += max(0, (float) ($item['valor'] ?? 0));
        }

        if ($somaOriginal <= 0) {
            return [[
                'id_veiculo' => null,
                'id_plano_de_conta' => null,
                'descricao' => 'Pagamento parcial',
                'valor' => $total,
            ]];
        }

        $rateados = [];
        $restante = $total;
        $itensComValor = array_values(array_filter($itens, fn($item) => (float) ($item['valor'] ?? 0) > 0));
        $ultimoIndex = count($itensComValor) - 1;

        foreach ($itensComValor as $index => $item) {
            $valorItem = (float) ($item['valor'] ?? 0);
            $valorRateado = $index === $ultimoIndex
                ? $restante
                : round($total * ($valorItem / $somaOriginal), 2);

            $valorRateado = round(max(0, $valorRateado), 2);
            $restante = round($restante - $valorRateado, 2);

            if ($valorRateado <= 0) {
                continue;
            }

            $rateados[] = [
                'id_veiculo' => $item['id_veiculo'] ?? null,
                'id_plano_de_conta' => $item['id_plano_de_conta'] ?? null,
                'descricao' => $item['descricao'] ?? null,
                'valor' => $valorRateado,
            ];
        }

        return $rateados;
    }

    /**
     * Divide um valor em duas partes mantendo fechamento de centavos.
     *
     * @return array{0:float,1:float}
     */
    private function dividirValorProporcional(float $valor, float $proporcao): array
    {
        $valor = round($valor, 2);
        if ($valor <= 0) {
            return [0.0, 0.0];
        }

        $primeiraParte = round($valor * $proporcao, 2);
        $segundaParte = round($valor - $primeiraParte, 2);

        return [$primeiraParte, $segundaParte];
    }

    private function gerarSequenciaFinanceiro(array $lancamento): ?int
    {
        if (empty($lancamento['id_matriz_filial'])) {
            return null;
        }

        return \App\Helpers\SequenciaHelper::proximaSequencia(
            $lancamento['chave'],
            (int) $lancamento['id_matriz_filial'],
            'financeiro'
        );
    }

    /** Validação comum aos formulários de pagamento avulso, antes da renumeração. */
    public function validarPagamentoAvulso(array $dados): void
    {
        $valor = $dados['valor'] ?? null;
        $data = $dados['data_venci'] ?? null;
        $conta = filter_var($dados['id_conta'] ?? null, FILTER_VALIDATE_INT);
        $forma = filter_var($dados['id_forma_pagamento'] ?? null, FILTER_VALIDATE_INT);

        if (!is_scalar($valor) || is_bool($valor) || round(currency_parse($valor), 2) <= 0
            || !is_string($data) || !$this->dataValida($data)
            || !is_string($dados['descricao'] ?? '')
            || !$conta || !(new ContaBancaria())->buscarPorId($conta)
            || !$forma || !(new FormaPagamento())->buscarPorId($forma)) {
            throw new \InvalidArgumentException(t('modules.financeiro.invalid_single_payment'));
        }
    }

    private function dataValida(string $data): bool
    {
        $dt = \DateTime::createFromFormat('Y-m-d', $data);
        return $dt instanceof \DateTime && $dt->format('Y-m-d') === $data;
    }

    /**
     * Verifica se um lancamento possui vinculos que impedem exclusao
     *
     * @param int $id ID do lancamento
     * @return array ['temVinculos' => bool, 'detalhes' => [...]]
     */
    public function verificarVinculos(int $id): array
    {
        $vinculos = [];
        if ((new ContratoKm())->financeiroProtegido($id)) $vinculos[] = 'Apuração de quilometragem do contrato';

        // Promissorias vinculadas
        $promissorias = $this->qb
            ->table('promissorias')
            ->where('id_financeiro', '=', $id)
            ->count();

        if ($promissorias > 0) {
            $vinculos[] = "{$promissorias} promissoria(s)";
        }

        return [
            'temVinculos' => count($vinculos) > 0,
            'detalhes' => $vinculos,
        ];
    }

    /**
     * Lista lancamentos pendentes de um cliente
     *
     * @param int $idCliente ID do cliente
     * @return array Lista de lancamentos pendentes
     */
    public function listarPendentesCliente(int $idCliente): array
    {
        return $this->qb
            ->table('financeiro')
            ->where('id_cliente', '=', $idCliente)
            ->where('pago', '=', 'N')
            ->where('tipo', '=', 'R')
            ->orderBy('data_venci', 'ASC')
            ->get();
    }

    /**
     * Lista lancamentos pendentes de um fornecedor
     *
     * @param int $idFornecedor ID do fornecedor
     * @return array Lista de lancamentos pendentes
     */
    public function listarPendentesFornecedor(int $idFornecedor): array
    {
        return $this->qb
            ->table('financeiro')
            ->where('id_fornecedor', '=', $idFornecedor)
            ->where('pago', '=', 'N')
            ->where('tipo', '=', 'D')
            ->orderBy('data_venci', 'ASC')
            ->get();
    }

    /**
     * Gera proxima sequencia para o tenant
     *
     * @param string $chave Chave do tenant
     * @return int Proxima sequencia
     */
    public function gerarSequencia(string $chave): int
    {
        $maxSequencia = $this->qb
            ->table('financeiro')
            ->max('sequencia');

        return ($maxSequencia ?? 0) + 1;
    }

    /**
     * Calcula valor_total baseado nos dados fornecidos
     *
     * @param array $dados Dados do lancamento
     * @return float Valor total calculado
     */
    private function calcularValorTotal(array $dados): float
    {
        // valor_subtotal eh cache de SUM(financeiro_itens.valor); triggers
        // sincronizam ao inserir/atualizar/excluir itens. Aqui calculamos o
        // total inicial (antes da insercao dos itens) usando o que veio.
        $valorSubtotal = currency_parse($dados['valor_subtotal'] ?? 0);
        $juros = currency_parse($dados['juros'] ?? 0);
        $multa = currency_parse($dados['multa'] ?? 0);
        $desconto = currency_parse($dados['desconto'] ?? 0);

        return $valorSubtotal + $juros + $multa - $desconto;
    }

    /**
     * Lista clientes para select do formulario
     */
    public function listarClientesSelect(string $chave, string $search = ''): array
    {
        $query = $this->qb
            ->table('clientes')
            ->select(['id', 'nome_rsocial AS nome', 'cpf_cnpj AS documento']);

        if (!empty($search)) {
            $searchTerm = "%{$search}%";
            $query->whereNested(function ($q) use ($searchTerm) {
                $q->where('nome_rsocial', 'LIKE', $searchTerm)
                  ->orWhere('cpf_cnpj', 'LIKE', $searchTerm);
            });
        }

        return $query
            ->orderBy('nome_rsocial', 'ASC')
            ->limit(50)
            ->get();
    }

    /**
     * Lista fornecedores para select do formulario
     */
    public function listarFornecedoresSelect(string $chave, string $search = ''): array
    {
        $query = $this->qb
            ->table('fornecedores')
            ->select(['id', 'nome_rsocial AS nome', 'cpf_cnpj AS documento']);

        if (!empty($search)) {
            $searchTerm = "%{$search}%";
            $query->whereNested(function ($q) use ($searchTerm) {
                $q->where('nome_rsocial', 'LIKE', $searchTerm)
                  ->orWhere('cpf_cnpj', 'LIKE', $searchTerm);
            });
        }

        return $query
            ->orderBy('nome_rsocial', 'ASC')
            ->limit(50)
            ->get();
    }

    /**
     * Lista planos de contas para select
     */
    public function listarPlanosDeContasSelect(string $chave, string $tipo = '', string $search = ''): array
    {
        $locale = current_locale();
        $descricaoAtual = "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(descricao_i18n, '$.{$locale}')), '')";
        $descricaoFallback = "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(descricao_i18n, '$.pt_BR')), '')";
        $descricaoSelect = "COALESCE({$descricaoAtual}, {$descricaoFallback}, '')";

        $query = $this->qb
            ->table('planos_de_contas')
            ->select([
                'id',
                'hierarquia',
                'tipo',
                "CONCAT(hierarquia, ' - ', {$descricaoSelect}) AS text"
            ])
            ->withGlobals();

        if (!empty($tipo)) {
            $query->where('tipo', '=', $tipo);
        }

        if (!empty($search)) {
            $searchTerm = "%{$search}%";
            $query->whereNested(function ($q) use ($searchTerm, $locale) {
                $q->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(descricao_i18n, '$.{$locale}')) LIKE ?", [$searchTerm])
                  ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(descricao_i18n, '$.pt_BR')) LIKE ?", [$searchTerm])
                  ->orWhere('hierarquia', 'LIKE', $searchTerm);
            });
        }

        return $query
            ->orderBy('hierarquia', 'ASC')
            ->get();
    }

    /**
     * Lista formas de pagamento para select
     */
    public function listarFormasPagamentoSelect(string $chave): array
    {
        return $this->qb
            ->table('formas_pagamento')
            ->select(['id', 'nome'])
            ->orderBy('nome', 'ASC')
            ->get();
    }

    /**
     * Lista veiculos para select
     */
    public function listarVeiculosSelect(string $chave, string $search = ''): array
    {
        $query = $this->qb
            ->table('veiculos')
            ->select(['id', 'placa', 'modelo']);

        if (!empty($search)) {
            $searchTerm = "%{$search}%";
            $query->whereNested(function ($q) use ($searchTerm) {
                $q->where('placa', 'LIKE', $searchTerm)
                  ->orWhere('modelo', 'LIKE', $searchTerm);
            });
        }

        return $query
            ->orderBy('placa', 'ASC')
            ->limit(50)
            ->get();
    }

    /**
     * Lista contas bancárias para select
     */
    public function listarContasBancariasSelect(string $chave): array
    {
        return $this->qb
            ->table('contas_bancarias')
            ->select(['id', 'nome'])
            ->orderBy('nome', 'ASC')
            ->get();
    }

    /**
     * Lista funcionarios para select do formulario
     */
    public function listarFuncionariosSelect(string $chave, string $search = ''): array
    {
        $query = $this->qb
            ->table('funcionarios')
            ->select(['id', 'nome']);

        if (!empty($search)) {
            $searchTerm = "%{$search}%";
            $query->where('nome', 'LIKE', $searchTerm);
        }

        return $query
            ->orderBy('nome', 'ASC')
            ->limit(50)
            ->get();
    }

    // ==========================================
    // METODOS DE PARCELAMENTO
    // ==========================================

    /**
     * Lista parcelas de um lancamento (incluindo o proprio se for a origem)
     *
     * @param int $idOrigem ID do lancamento origem (primeira parcela)
     * @return array Lista de parcelas
     */
    public function listarParcelas(int $idOrigem): array
    {
        // Buscar todas as parcelas: a origem e as que apontam para ela
        // Exclui registros que nao sao parcelas (parcela = 0 ou NULL)
        return $this->qb
            ->table('financeiro')
            ->select(['id', 'parcela', 'total_parcelas', 'data_venci', 'valor_subtotal', 'pago', 'data_pago'])
            ->whereNested(function ($q) use ($idOrigem) {
                $q->where('id', '=', $idOrigem)
                  ->orWhere('id_financeiro_origem', '=', $idOrigem);
            })
            ->whereNotNull('parcela')
            ->where('parcela', '>', 0)
            ->orderBy('parcela', 'ASC')
            ->get();
    }

    /**
     * Conta o numero de parcelas de um lancamento
     *
     * @param int $idOrigem ID do lancamento origem
     * @return int Total de parcelas
     */
    public function contarParcelas(int $idOrigem): int
    {
        return $this->qb
            ->table('financeiro')
            ->whereNested(function ($q) use ($idOrigem) {
                $q->where('id', '=', $idOrigem)
                  ->orWhere('id_financeiro_origem', '=', $idOrigem);
            })
            ->count();
    }

    /**
     * Cria parcelas em lote a partir de um lancamento base
     *
     * @param int $idOrigem ID do lancamento que sera a primeira parcela
     * @param array $parcelas Array de parcelas a criar (exceto a primeira)
     * @param array $dadosBase Dados base herdados do lancamento original
     * @param array<int,int>|null $sequenciasReservadas Sequencias financeiras ja reservadas
     * @return array IDs das parcelas criadas
     */
    public function criarParcelas(int $idOrigem, array $parcelas, array $dadosBase, ?array $sequenciasReservadas = null): array
    {
        $idsGerados = [];
        $totalParcelas = count($parcelas) + 1; // +1 porque a primeira parcela eh o lancamento original

        // Nota: A atualizacao do lancamento original (parcela, total_parcelas, valor)
        // eh feita no Controller para consolidar a logica em um unico lugar

        // Pre-fetch forma de pagamento para calculo de taxa (antes do loop para evitar reset do QB)
        $formaPagamento = null;
        $isReceita = ($dadosBase['tipo'] ?? 'D') === 'R';
        if ($isReceita && !empty($dadosBase['id_forma_pagamento'])) {
            $formaPagamento = (new FormaPagamento())->buscarPorId((int) $dadosBase['id_forma_pagamento']);
        }

        // Criar demais parcelas
        foreach ($parcelas as $index => $parcela) {
            $numeroParcela = $index + 2; // Comeca em 2 (a 1 eh o original)

            // Calcular taxa para esta parcela
            $valorTaxa = 0;
            $taxaPercentualSnapshot = null;
            $taxaFixaSnapshot = null;
            $taxaFixaParcelaSnapshot = null;

            if ($formaPagamento) {
                $valorParcela = currency_parse($parcela['valor'] ?? 0);
                $valorTaxa = $this->calcularTaxaParcela($formaPagamento, $valorParcela, $totalParcelas);
                $taxaPercentualSnapshot = $formaPagamento['taxa_percentual_parcela'];
                $taxaFixaSnapshot = $formaPagamento['taxa_fixa'];
                $taxaFixaParcelaSnapshot = $formaPagamento['taxa_fixa_parcela'];
            }

            $sequencia = $sequenciasReservadas[$index] ?? null;
            if ($sequencia === null && !empty($dadosBase['id_matriz_filial'])) {
                // Fallback para chamadas antigas que nao reservam sequencias em lote.
                $sequencia = \App\Helpers\SequenciaHelper::proximaSequencia(
                    $dadosBase['chave'],
                    (int) $dadosBase['id_matriz_filial'],
                    'financeiro'
                );
            }

            $id = $this->qb
                ->table('financeiro')
                ->insert([
                    'chave' => $dadosBase['chave'],
                    'sequencia' => $sequencia,
                    'id_matriz_filial' => $dadosBase['id_matriz_filial'] ?? null,
                    'id_cliente' => $dadosBase['id_cliente'] ?? null,
                    'id_fornecedor' => $dadosBase['id_fornecedor'] ?? null,
                    'id_funcionario' => $dadosBase['id_funcionario'] ?? null,
                    'id_oficina' => $dadosBase['id_oficina'] ?? null,
                    'id_conta' => $dadosBase['id_conta'] ?? null,
                    'id_forma_pagamento' => $dadosBase['id_forma_pagamento'] ?? null,
                    'id_plano_de_conta' => $dadosBase['id_plano_de_conta'] ?? null,
                    'tipo' => $dadosBase['tipo'] ?? 'D',
                    'pago' => 'N',
                    'parcela' => $numeroParcela,
                    'total_parcelas' => $totalParcelas,
                    'id_financeiro_origem' => $idOrigem,
                    'documento' => $dadosBase['documento'] ?? null,
                    'codigo' => $dadosBase['codigo'] ?? null,
                    'descricao' => $dadosBase['descricao'] ?? null,
                    'data_criada' => $dadosBase['data_criada'] ?? DateHelper::todayForDatabase(),
                    'data_venci' => $parcela['dataVenci'] ?? DateHelper::todayForDatabase(),
                    'data_pago' => null,
                    'valor_subtotal' => currency_parse($parcela['valor'] ?? 0),
                    'juros' => 0,
                    'multa' => 0,
                    'desconto' => 0,
                    'valor_total' => currency_parse($parcela['valor'] ?? 0),
                    'valor_taxa' => $valorTaxa,
                    'taxa_percentual_snapshot' => $taxaPercentualSnapshot,
                    'taxa_fixa_snapshot' => $taxaFixaSnapshot,
                    'taxa_fixa_parcela_snapshot' => $taxaFixaParcelaSnapshot,
                    'id_contrato' => !empty($dadosBase['id_contrato']) ? (int) $dadosBase['id_contrato'] : null,
                    'id_locacao' => !empty($dadosBase['id_locacao']) ? (int) $dadosBase['id_locacao'] : null,
                    'id_veiculo' => !empty($dadosBase['id_veiculo']) ? (int) $dadosBase['id_veiculo'] : null,
                ]);

            $idsGerados[] = $id;
        }

        return $idsGerados;
    }

    /**
     * Atualiza parcelas em lote
     *
     * @param array $ids IDs das parcelas a atualizar
     * @param array $campos Campos a atualizar
     * @param string $chave Chave do tenant para validacao
     * @return int Quantidade de parcelas atualizadas
     */
    public function atualizarParcelasLote(array $ids, array $campos, string $chave): int
    {
        if (empty($ids) || empty($campos)) {
            return 0;
        }

        $dadosUpdate = [];

        if (isset($campos['data_venci'])) {
            $dadosUpdate['data_venci'] = $campos['data_venci'];
        }

        if (array_key_exists('pago', $campos)) {
            $dadosUpdate['pago'] = $campos['pago'];
            if ($campos['pago'] !== 'S') {
                $dadosUpdate['data_pago'] = null;
            } elseif (!empty($campos['data_pago']) && $campos['data_pago'] !== '0000-00-00') {
                $dadosUpdate['data_pago'] = $campos['data_pago'];
            } else {
                $dadosUpdate['data_pago'] = DateHelper::todayForDatabase();
            }
        } elseif (array_key_exists('data_pago', $campos)) {
            // Sem uma situacao explicita, a edicao em lote nao pode garantir
            // a consistencia de lancamentos com estados diferentes.
            throw new \InvalidArgumentException('Informe a situacao do pagamento ao alterar a data em lote');
        }

        if (empty($dadosUpdate)) {
            return 0;
        }

        $dadosUpdate['updated_at'] = DateHelper::systemNow();

        $afetadas = $this->qb
            ->table('financeiro')
            ->whereIn('id', $ids)
            ->update($dadosUpdate);

        if ($afetadas > 0 && isset($dadosUpdate['pago'])) {
            $idsNormalizados = array_values(array_unique(array_filter(array_map('intval', $ids))));
            $idsMultas = $this->qb
                ->table('financeiro')
                ->whereIn('id', $idsNormalizados)
                ->whereNotNull('id_multa')
                ->pluck('id_multa');

            $multaModel = new Multa();
            foreach (array_values(array_unique(array_map('intval', $idsMultas))) as $idMulta) {
                $multaModel->sincronizarStatusFinanceiros($idMulta);
            }

            $service = new \App\Services\FinanceiroTaxaService();
            foreach ($idsNormalizados as $id) {
                if ($dadosUpdate['pago'] === 'S') {
                    $service->sincronizar($id);
                } else {
                    $service->estornar($id);
                }
            }
        }

        return $afetadas;
    }

    /**
     * Busca parcelas que podem gerar comissao de investidor ao serem pagas em lote.
     *
     * @param array $ids IDs das parcelas a verificar
     * @return array<int> IDs elegiveis
     */
    public function listarIdsElegiveisComissaoPagamentoLote(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (empty($ids)) {
            return [];
        }

        $rows = $this->qb
            ->table('financeiro')
            ->select(['id'])
            ->whereIn('id', $ids)
            ->where('tipo', '=', 'R')
            ->where('pago', '!=', 'S')
            ->whereRaw('(id_locacao IS NOT NULL OR id_contrato IS NOT NULL)')
            ->get();

        return array_map(fn($row) => (int) $row['id'], $rows);
    }

    /**
     * Exclui parcelas em lote
     *
     * @param array $ids IDs das parcelas a excluir
     * @param string $chave Chave do tenant para validacao
     * @return int Quantidade de parcelas excluidas
     */
    public function excluirParcelasLote(array $ids, string $chave): int
    {
        if (empty($ids)) {
            return 0;
        }

        // Nao permitir excluir a primeira parcela (origem)
        // Apenas parcelas que tem id_financeiro_origem preenchido
        return $this->qb
            ->table('financeiro')
            ->whereIn('id', $ids)
            ->whereNotNull('id_financeiro_origem') // Protege a primeira parcela
            ->delete();
    }

    /**
     * Verifica se um lancamento eh a primeira parcela (origem)
     *
     * @param int $id ID do lancamento
     * @return bool True se for origem
     */
    public function ehParcelaOrigem(int $id): bool
    {
        $lancamento = $this->qb
            ->table('financeiro')
            ->select(['id_financeiro_origem', 'total_parcelas'])
            ->where('id', '=', $id)
            ->first();

        if (!$lancamento) {
            return false;
        }

        // Eh origem se: tem total_parcelas > 1 e id_financeiro_origem eh null
        return $lancamento['total_parcelas'] > 1 && $lancamento['id_financeiro_origem'] === null;
    }

    /**
     * Busca o ID da parcela origem de um lancamento
     *
     * @param int $id ID do lancamento
     * @return int|null ID da origem ou null se nao for parcela
     */
    public function buscarIdOrigem(int $id): ?int
    {
        $lancamento = $this->qb
            ->table('financeiro')
            ->select(['id', 'id_financeiro_origem'])
            ->where('id', '=', $id)
            ->first();

        if (!$lancamento) {
            return null;
        }

        // Se tem origem, retorna ela. Se nao tem mas eh parcelado, ele mesmo eh a origem
        return $lancamento['id_financeiro_origem'] ?? $id;
    }

    /**
     * Calcula a taxa da operadora para uma parcela individual
     *
     * @param array $formaPagamento Dados da forma de pagamento (taxa_fixa, taxa_fixa_parcela, taxa_percentual_parcela)
     * @param float $valorParcela Valor desta parcela
     * @param int $totalParcelas Total de parcelas do lancamento
     * @return float Taxa calculada para esta parcela
     */
    public function calcularTaxaParcela(array $formaPagamento, float $valorParcela, int $totalParcelas): float
    {
        $totalParcelas = max($totalParcelas, 1);
        $taxaFixaDiluida = ((float) ($formaPagamento['taxa_fixa'] ?? 0)) / $totalParcelas;
        $taxaFixaParcela = (float) ($formaPagamento['taxa_fixa_parcela'] ?? 0);
        $taxaPercentual = $valorParcela * (((float) ($formaPagamento['taxa_percentual_parcela'] ?? 0)) / 100);

        return round($taxaFixaDiluida + $taxaFixaParcela + $taxaPercentual, 2);
    }

    /**
     * Conta faturas vencidas (nao pagas e com data de vencimento anterior a hoje)
     */
    public function contarVencidas(): int
    {
        return $this->qb
            ->table('financeiro')
            ->where('pago', '=', 'N')
            ->where('data_venci', '<', DateHelper::todayForDatabase())
            ->count();
    }

    /**
     * Lista faturas vencidas para a tela de notificacoes.
     * Inclui receitas e despesas — a coluna 'tipo' indica qual.
     */
    public function listarParaNotificacoes(int $limit = 25, int $offset = 0): array
    {
        return $this->qb
            ->table('financeiro', 'f')
            ->select([
                'f.id', 'f.codigo', 'f.sequencia', 'f.descricao', 'f.tipo',
                'f.data_venci', 'f.valor_total',
                'c.nome_rsocial AS cliente_nome',
                'fo.nome_rsocial AS fornecedor_nome',
            ])
            ->leftJoin('clientes', 'c', 'f.id_cliente', '=', 'c.id')
            ->leftJoin('fornecedores', 'fo', 'f.id_fornecedor', '=', 'fo.id')
            ->where('f.pago', '=', 'N')
            ->where('f.data_venci', '<', DateHelper::todayForDatabase())
            ->orderBy('f.data_venci', 'ASC')
            ->limit($limit)
            ->offset($offset)
            ->get();
    }

    /**
     * Resumo financeiro para o dashboard.
     *
     * Receita/despesa = somatorio de pagamentos efetuados no mes corrente (data_pago).
     * Vencidas = receitas pendentes com data_venci anterior a hoje.
     * maintenance_cost_pct fica como TODO ate identificarmos o plano de contas de manutencao.
     */
    public function dashboardFinancialSummary(string $chave): array
    {
        $hoje = DateHelper::todayForDatabase();
        $mesAtual = DateHelper::todayForDatabase('Y-m');

        $row = $this->qb
            ->table('financeiro')
            ->selectRaw("
                COALESCE(SUM(CASE WHEN tipo='R' AND pago='S' AND DATE_FORMAT(data_pago, '%Y-%m') = '{$mesAtual}' THEN valor_total ELSE 0 END), 0) AS revenue,
                COALESCE(SUM(CASE WHEN tipo='D' AND pago='S' AND DATE_FORMAT(data_pago, '%Y-%m') = '{$mesAtual}' THEN valor_total ELSE 0 END), 0) AS expenses,
                COALESCE(SUM(CASE WHEN tipo='R' AND pago='N' AND data_venci < '{$hoje}' THEN valor_total ELSE 0 END), 0) AS overdue_total,
                COALESCE(SUM(CASE WHEN tipo='R' AND pago='N' AND data_venci < '{$hoje}' THEN 1 ELSE 0 END), 0) AS overdue_count
            ")
            ->first();

        $revenue = (float) ($row['revenue'] ?? 0);
        $expenses = (float) ($row['expenses'] ?? 0);

        return [
            'revenue' => $revenue,
            'expenses' => $expenses,
            'balance' => $revenue - $expenses,
            'maintenance_cost_pct' => 0.0,
            'overdue_total' => (float) ($row['overdue_total'] ?? 0),
            'overdue_count' => (int) ($row['overdue_count'] ?? 0),
        ];
    }

    /**
     * Top N clientes com debitos vencidos (receitas em atraso).
     */
    public function dashboardOverdueAccounts(string $chave, int $limit = 5): array
    {
        $rows = $this->qb
            ->table('financeiro', 'f')
            ->selectRaw('COALESCE(cl.nome_rsocial, "—") AS cliente, COALESCE(SUM(f.valor_total), 0) AS valor')
            ->leftJoin('clientes', 'cl', 'f.id_cliente', '=', 'cl.id')
            ->where('f.tipo', '=', 'R')
            ->where('f.pago', '=', 'N')
            ->where('f.data_venci', '<', DateHelper::todayForDatabase())
            ->whereNotNull('f.id_cliente')
            ->groupBy(['f.id_cliente', 'cl.nome_rsocial'])
            ->orderByRaw('valor DESC')
            ->limit($limit)
            ->get();

        return array_map(function ($r) {
            return [
                'cliente' => $r['cliente'],
                'valor' => (float) $r['valor'],
            ];
        }, $rows);
    }

    /**
     * Despesas a vencer nos proximos N dias.
     */
    public function dashboardUpcomingDue(string $chave, int $limit = 5, int $days = 30): array
    {
        $hoje = DateHelper::todayForDatabase();
        $dataLimite = DateHelper::addDaysForDatabase($days);

        $rows = $this->qb
            ->table('financeiro')
            ->select(['descricao', 'valor_total', 'data_venci'])
            ->where('tipo', '=', 'D')
            ->where('pago', '=', 'N')
            ->whereRaw('data_venci BETWEEN ? AND ?', [$hoje, $dataLimite])
            ->orderBy('data_venci', 'ASC')
            ->limit($limit)
            ->get();

        return array_map(function ($r) {
            return [
                'descricao' => $r['descricao'] ?: '—',
                'valor' => (float) ($r['valor_total'] ?? 0),
            ];
        }, $rows);
    }
}
