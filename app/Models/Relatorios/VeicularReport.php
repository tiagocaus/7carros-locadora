<?php

namespace App\Models\Relatorios;

use App\Core\Auth;
use App\Helpers\DateHelper;

/**
 * Model para relatórios da categoria Veicular
 *
 * Métodos de agregação para os 12 relatórios:
 * - Manutenções
 * - Lucro por Veículo
 * - Despesas Veicular
 * - Veículo/Cliente
 * - Licenciamento
 * - Disponibilidade
 * - Taxa de Ocupação por Grupo
 * - Depreciação
 * - Tempo Médio Parado
 * - Quilometragem Média
 * - Evolução da Quilometragem
 * - Custo Total de Propriedade (TCO)
 */
class VeicularReport extends BaseReportModel
{
    /** Histórico individual; totais e PDF usam exatamente os mesmos filtros. */
    public function historicoOdometros(array $filters, string $filialWhere, array $filialParams, int $page = 1, int $perPage = 50, bool $export = false): array
    {
        $build = function () use ($filters, $filialWhere, $filialParams) {
            $query = $this->qb->table('contratos_odometros', 'co')
                ->joinRaw('contratos', 'c', 'c.id = co.id_contrato AND c.chave = co.chave')
                ->joinRaw('contratos_veiculos', 'cv', 'cv.id = co.id_contrato_veiculo AND cv.id_contrato = c.id AND cv.chave = co.chave')
                ->leftJoinRaw('veiculos', 'v', 'v.id = cv.id_veiculo AND v.chave = co.chave')
                ->leftJoinRaw('clientes', 'cl', 'cl.id = c.id_cliente AND cl.chave = co.chave')
                ->leftJoinRaw('matrizes_filiais', 'mf', 'mf.id = c.id_matriz_filial_retirada AND mf.chave = co.chave')
                ->leftJoinRaw('grupos', 'g', 'g.id = cv.id_grupo AND g.chave = co.chave');
            if ($filialWhere !== '' && $filialWhere !== '1=1') $query->whereRaw($filialWhere, $filialParams);
            foreach (['filial' => 'c.id_matriz_filial_retirada', 'grupo' => 'cv.id_grupo', 'veiculo' => 'cv.id_veiculo', 'cliente' => 'c.id_cliente', 'contrato' => 'c.sequencia'] as $key => $column) {
                if (($filters[$key] ?? '') !== '') $query->where($column, '=', (int) $filters[$key]);
            }
            if (($filters['data_inicio'] ?? '') !== '') $query->where('co.data', '>=', $filters['data_inicio']);
            if (($filters['data_fim'] ?? '') !== '') $query->where('co.data', '<=', $filters['data_fim']);
            return $query;
        };
        $totals = $build()->selectRaw('COUNT(*) AS registros, COUNT(DISTINCT cv.id_veiculo) AS veiculos, COUNT(DISTINCT c.id) AS contratos')->first();
        $totals = array_map('intval', $totals);
        $perPage = max(1, min(50, $perPage));
        $page = max(1, min($page, max(1, (int) ceil($totals['registros'] / $perPage))));
        $query = $build()->select([
            'co.id', 'co.data', 'co.data_referencia', 'co.odometro', 'co.obs', 'co.created_at',
            'c.sequencia AS contrato', 'c.codigo AS contrato_codigo',
            'v.placa', 'v.modelo', 'cl.nome_rsocial AS cliente', 'mf.nome_fantasia AS filial', 'g.nome AS grupo',
        ])->orderByDesc('co.data')->orderByRaw("COALESCE(co.data_referencia, CONCAT(co.data, ' 00:00:00')) DESC")->orderByDesc('co.id');
        if (!$export) $query->limit($perPage)->offset(($page - 1) * $perPage);
        return ['details' => $query->get(), 'totals' => $totals, 'page' => $page, 'perPage' => $perPage];
    }

    /**
     * Manutenções Veicular
     *
     * Lista manutenções no período com totalizadores de custo, dias parados
     * e custo por km rodado. Agrupa custos no eixo mensal para gráfico.
     *
     * Status: C=Criada (pendente), A=Aberta (em andamento), F=Fechada (concluída)
     *
     * @return array{totals: array, details: array, chart: array}
     */
    public function manutencoes(
        string $dataInicio,
        string $dataFim,
        string $filialWhere,
        array $filialParams,
        string $filialId = '',
        string $statusFiltro = '',
        string $oficinaId = '',
        array $veiculoIds = []
    ): array {
        $details = $this->detalhesManutencoes(
            $dataInicio, $dataFim, $filialWhere, $filialParams,
            $filialId, $statusFiltro, $oficinaId, $veiculoIds
        );

        // Totalizadores
        $totalManutencoes = count($details);
        $custoTotal = 0.0;
        $descontoTotal = 0.0;
        $diasParadosTotal = 0;
        $kmRodadoTotal = 0;

        foreach ($details as $row) {
            $custoTotal += (float) $row['valor'];
            $descontoTotal += (float) ($row['desconto'] ?? 0);
            $diasParadosTotal += (int) $row['dias_parado'];
            // Para custo/km usamos diferença entre odo_retorno e odo_enviado quando ambos existem
            if (!empty($row['_km_diff'])) {
                $kmRodadoTotal += (int) $row['_km_diff'];
            }
        }

        $custoMedio = $this->safeDivide($custoTotal, $totalManutencoes);
        $custoPorKm = $this->safeDivide($custoTotal, $kmRodadoTotal, 4);

        // Limpar campo auxiliar `_km_diff` antes de retornar
        foreach ($details as &$row) {
            unset($row['_km_diff']);
        }
        unset($row);

        return [
            'totals' => [
                'total_manutencoes' => $totalManutencoes,
                'custo_total' => round($custoTotal, 2),
                'desconto_total' => round($descontoTotal, 2),
                'custo_medio' => $custoMedio,
                'dias_parados_total' => $diasParadosTotal,
                'custo_por_km' => $custoPorKm,
            ],
            'details' => $details,
            'chart' => $this->chartManutencoesMensal(
                $dataInicio, $dataFim, $filialWhere, $filialParams,
                $filialId, $statusFiltro, $oficinaId, $veiculoIds
            ),
        ];
    }

    /**
     * Detalhes das manutenções no período
     */
    private function detalhesManutencoes(
        string $dataInicio,
        string $dataFim,
        string $filialWhere,
        array $filialParams,
        string $filialId,
        string $statusFiltro,
        string $oficinaId,
        array $veiculoIds
    ): array {
        $query = $this->qb
            ->table('manutencoes', 'm')
            ->select([
                'm.id',
                'm.os',
                'm.status',
                'm.motivo',
                'm.data_enviado',
                'm.data_retorno',
                'm.odo_enviado',
                'm.odo_retorno',
                'm.total_servicos',
                'm.total_pago',
                'm.total_pendente',
                'v.placa',
                'v.marca',
                'v.modelo',
            ])
            ->selectRaw('o.empresa AS oficina_nome')
            ->selectSubquery(function ($q) {
                $q->table('manutencoes_itens', 'mi')
                    ->selectRaw('COALESCE(SUM(mi.desconto), 0)')
                    ->whereRaw('mi.id_manutencao = m.id');
            }, 'desconto_total')
            ->leftJoin('veiculos', 'v', 'm.id_veiculo', '=', 'v.id')
            ->leftJoin('oficinas', 'o', 'm.id_oficina', '=', 'o.id')
            ->whereRaw('COALESCE(m.data_enviado, m.created_at) >= ?', [$dataInicio . ' 00:00:00'])
            ->whereRaw('COALESCE(m.data_enviado, m.created_at) <= ?', [$dataFim . ' 23:59:59']);

        if (!empty($filialWhere)) {
            $filialPrefixed = str_replace('id_matriz_filial', 'm.id_matriz_filial', $filialWhere);
            $query->whereRaw($filialPrefixed, $filialParams);
        }

        if (!empty($filialId)) {
            $query->where('m.id_matriz_filial', '=', (int) $filialId);
        }

        if (!empty($statusFiltro)) {
            $query->where('m.status', '=', $statusFiltro);
        }

        if (!empty($oficinaId)) {
            $query->where('m.id_oficina', '=', (int) $oficinaId);
        }

        if (!empty($veiculoIds)) {
            $query->whereIn('m.id_veiculo', $veiculoIds);
        }

        $rows = $query->orderByRaw('COALESCE(m.data_enviado, m.created_at) DESC')->get();

        return array_map(function ($r) {
            $diasParado = 0;
            if (!empty($r['data_enviado'])) {
                $fim = !empty($r['data_retorno']) ? $r['data_retorno'] : now();
                $diasParado = max(0, (int) ceil((strtotime($fim) - strtotime($r['data_enviado'])) / 86400));
            }
            $kmDiff = 0;
            if (!empty($r['odo_enviado']) && !empty($r['odo_retorno'])) {
                $ini = (int) preg_replace('/\D/', '', $r['odo_enviado']);
                $fim = (int) preg_replace('/\D/', '', $r['odo_retorno']);
                $kmDiff = max(0, $fim - $ini);
            }
            return [
                'id' => (int) $r['id'],
                'os' => $r['os'] ?? '',
                'placa' => $r['placa'] ?? '-',
                'veiculo' => trim(($r['marca'] ?? '') . ' ' . ($r['modelo'] ?? '')) ?: '-',
                'descricao' => $r['motivo'] ?? '',
                'oficina' => $r['oficina_nome'] ?? '-',
                'data_entrada' => $r['data_enviado'],
                'data_saida' => $r['data_retorno'],
                'dias_parado' => $diasParado,
                'valor' => round((float) ($r['total_servicos'] ?? 0), 2),
                'desconto' => round((float) ($r['desconto_total'] ?? 0), 2),
                'pago' => round((float) ($r['total_pago'] ?? 0), 2),
                'pendente' => round((float) ($r['total_pendente'] ?? 0), 2),
                'km' => $r['odo_enviado'] ?? '',
                'status' => $r['status'] ?? '',
                'status_label' => $this->labelStatusManutencao($r['status'] ?? ''),
                '_km_diff' => $kmDiff,
            ];
        }, $rows);
    }

    /**
     * Custos de manutenção agregados por mês para gráfico
     */
    private function chartManutencoesMensal(
        string $dataInicio,
        string $dataFim,
        string $filialWhere,
        array $filialParams,
        string $filialId,
        string $statusFiltro,
        string $oficinaId,
        array $veiculoIds
    ): array {
        $query = $this->qb
            ->table('manutencoes', 'm')
            ->selectRaw("DATE_FORMAT(COALESCE(m.data_enviado, m.created_at), '%Y-%m') AS mes, COALESCE(SUM(m.total_servicos), 0) AS custo, COUNT(*) AS qtd")
            ->whereRaw('COALESCE(m.data_enviado, m.created_at) >= ?', [$dataInicio . ' 00:00:00'])
            ->whereRaw('COALESCE(m.data_enviado, m.created_at) <= ?', [$dataFim . ' 23:59:59']);

        if (!empty($filialWhere)) {
            $filialPrefixed = str_replace('id_matriz_filial', 'm.id_matriz_filial', $filialWhere);
            $query->whereRaw($filialPrefixed, $filialParams);
        }
        if (!empty($filialId)) $query->where('m.id_matriz_filial', '=', (int) $filialId);
        if (!empty($statusFiltro)) $query->where('m.status', '=', $statusFiltro);
        if (!empty($oficinaId)) $query->where('m.id_oficina', '=', (int) $oficinaId);
        if (!empty($veiculoIds)) $query->whereIn('m.id_veiculo', $veiculoIds);

        $rows = $query->groupBy("DATE_FORMAT(COALESCE(m.data_enviado, m.created_at), '%Y-%m')")
            ->orderByRaw("DATE_FORMAT(COALESCE(m.data_enviado, m.created_at), '%Y-%m')")
            ->get();

        $labels = [];
        $custos = [];
        $qtds = [];
        foreach ($rows as $r) {
            $labels[] = $r['mes'];
            $custos[] = round((float) $r['custo'], 2);
            $qtds[] = (int) $r['qtd'];
        }

        return [
            'labels' => $labels,
            'datasets' => [
                ['label' => 'Custo (R$)', 'data' => $custos],
                ['label' => 'Quantidade', 'data' => $qtds],
            ],
        ];
    }

    private function labelStatusManutencao(string $status): string
    {
        return match ($status) {
            'C' => 'Pendente',
            'A' => 'Em andamento',
            'F' => 'Concluída',
            default => $status,
        };
    }

    // =====================================================
    // 3.2 LUCRO POR VEÍCULO
    // =====================================================

    /**
     * Lucro por Veículo
     *
     * A visão de custos registrados usa vencimentos e custos operacionais.
     * A visão de caixa usa exclusivamente os lançamentos baixados.
     */
    public function lucroVeiculo(
        string $dataInicio,
        string $dataFim,
        string $filialWhere,
        array $filialParams,
        string $filialId = '',
        string $grupoId = '',
        string $veiculoId = '',
        string $exibicao = 'simples',
        string $criterio = 'registrado'
    ): array {
        $exibicao = $this->normalizarExibicaoLucroVeiculo($exibicao);
        $isDetalhado = in_array($exibicao, ['detalhado', 'super_detalhado'], true);
        $isSuperDetalhado = $exibicao === 'super_detalhado';
        $caixa = $criterio === 'caixa';

        $financeiro = [
            'filial_where' => $filialWhere,
            'filial_params' => $filialParams,
            'grupo_id' => $grupoId,
            'veiculo_id' => $veiculoId,
        ];
        if ($filialId !== '') {
            $financeiro['extra_where'][] = 'f.id_matriz_filial = ?';
            $financeiro['extra_params'][] = (int) $filialId;
        }
        if ($caixa) {
            $financeiro['caixa'] = true;
            $financeiro['extra_where'][] = 'f.pago = ?';
            $financeiro['extra_params'][] = 'S';
        }

        $receitas = $this->financeiroVeiculoRows('R', $dataInicio, $dataFim, $financeiro);
        if (!$caixa) {
            $financeiro['extra_where'][] = 'f.id_multa IS NULL';
            $financeiro['extra_where'][] = 'f.id_oficina IS NULL';
        }
        $despesas = ['outros' => $this->financeiroVeiculoRows('D', $dataInicio, $dataFim, $financeiro)];
        $despesasOperacionais = !$caixa || $isDetalhado
            ? $this->despesasOperacionaisLucro($dataInicio, $dataFim, $filialWhere, $filialParams, $filialId, $grupoId, $veiculoId, $caixa)
            : [];
        if (!$caixa) {
            $despesas += $despesasOperacionais;
        }

        $rotulos = $isSuperDetalhado ? [
            'manutencao' => t('modules.relatorios.veicular.despesas.col_manutencao') . ' OS',
            'multas' => t('modules.relatorios.veicular.despesas.col_multas'),
            'encargos' => t('modules.relatorios.veicular.despesas.col_encargos'),
        ] : [];
        $valoresPorVeiculo = [];
        $itensPorVeiculo = [];
        foreach (['receita' => $receitas, ...$despesas] as $categoria => $itens) {
            $somasRateadas = [];
            $lista = $categoria === 'receita' ? 'receitas_detalhe' : 'despesas_detalhe';
            foreach ($itens as $item) {
                $idVeiculo = (int) $item['id_veiculo'];
                $valor = (float) ($item['valor'] ?? 0);
                $centavos = (int) round($valor * 100);
                if (!$caixa && isset($item['id_financeiro'])) {
                    // O arredondamento acumulado mantém o total da fatura atribuído ao veículo.
                    $idFinanceiro = (int) $item['id_financeiro'];
                    $anterior = $somasRateadas[$idFinanceiro][$idVeiculo] ?? 0.0;
                    $acumulado = $anterior + $valor;
                    $somasRateadas[$idFinanceiro][$idVeiculo] = $acumulado;
                    $centavos = (int) round($acumulado * 100) - (int) round($anterior * 100);
                }
                $valoresPorVeiculo[$idVeiculo][$categoria] = ($valoresPorVeiculo[$idVeiculo][$categoria] ?? 0) + $centavos;

                if ($isSuperDetalhado) {
                    $descricao = trim($item['descricao'] ?? '');
                    if (isset($rotulos[$categoria])) {
                        $descricao = trim($rotulos[$categoria] . ' ' . $descricao);
                    }
                    $itensPorVeiculo[$idVeiculo][$lista][] = [
                        'data' => $caixa ? $item['data_pago'] : ($item['data'] ?? $item['data_venci'] ?? ''),
                        'descricao' => $descricao !== '' ? $descricao : '-',
                        'valor' => $centavos / 100.0,
                    ];
                }
            }
        }

        $diasLocadosPorVeiculo = $isDetalhado
            ? $this->diasLocadosPorVeiculo($dataInicio, $dataFim, $filialWhere, $filialParams, $filialId, $grupoId, $veiculoId)
            : [];
        $locacoesPorVeiculo = $isDetalhado
            ? $this->contaLocacoesContratosPorVeiculo($dataInicio, $dataFim, $filialWhere, $filialParams, $filialId, $grupoId, $veiculoId)
            : [];
        $diasPeriodo = $this->daysBetween($dataInicio, $dataFim) ?: 1;
        $manutencoesQtdPorVeiculo = $isDetalhado
            ? array_count_values(array_column($despesasOperacionais['manutencao'], 'id_veiculo'))
            : [];
        $veiculosInfo = $this->buscarVeiculosInfo(array_keys($valoresPorVeiculo));

        $details = [];
        $totalReceita = 0;
        $totalDespesa = 0;

        foreach ($veiculosInfo as $vid => $vinfo) {
            $valores = $valoresPorVeiculo[$vid];
            $receita = $valores['receita'] ?? 0;
            $despesa = array_sum($valores) - $receita;
            $lucro = $receita - $despesa;

            $linha = [
                'id' => (int) $vid,
                'placa' => $vinfo['placa'] ?? '-',
                'veiculo' => trim(($vinfo['marca'] ?? '') . ' ' . ($vinfo['modelo'] ?? '')) ?: '-',
                'grupo' => $vinfo['grupo_nome'] ?? '-',
                'receita' => $receita / 100.0,
                'manutencao' => ($valores['manutencao'] ?? 0) / 100.0,
                'multas' => ($valores['multas'] ?? 0) / 100.0,
                'encargos' => ($valores['encargos'] ?? 0) / 100.0,
                'outros' => ($valores['outros'] ?? 0) / 100.0,
                'despesa_total' => $despesa / 100.0,
                'lucro' => $lucro / 100.0,
                'margem' => $this->pct($lucro, $receita),
            ];

            if ($isDetalhado) {
                $linha['ocupacao'] = $this->pct((float) ($diasLocadosPorVeiculo[$vid] ?? 0), (float) $diasPeriodo);
                $linha['locacoes'] = (int) ($locacoesPorVeiculo[$vid] ?? 0);
                $linha['manutencoes_qtd'] = (int) ($manutencoesQtdPorVeiculo[$vid] ?? 0);
            }

            if ($isSuperDetalhado) {
                $linha['receitas_detalhe'] = $itensPorVeiculo[$vid]['receitas_detalhe'] ?? [];
                $linha['despesas_detalhe'] = $itensPorVeiculo[$vid]['despesas_detalhe'] ?? [];
                usort($linha['despesas_detalhe'], fn($a, $b) => $a['data'] <=> $b['data']);
            }

            $details[] = $linha;

            $totalReceita += $receita;
            $totalDespesa += $despesa;
        }

        usort($details, fn($a, $b) => $b['lucro'] <=> $a['lucro']);

        $lucroTotal = $totalReceita - $totalDespesa;

        return [
            'totals' => [
                'receita_total' => $totalReceita / 100.0,
                'despesa_total' => $totalDespesa / 100.0,
                'lucro_total' => $lucroTotal / 100.0,
                'margem_geral' => $this->pct($lucroTotal, $totalReceita),
                'qtd_veiculos' => count($details),
                ...($caixa ? $this->caixaVeicularSemData($dataInicio, $dataFim, $financeiro) : []),
            ],
            'details' => $details,
            'chart' => $this->chartLucroTopN($details, 10, $caixa),
        ];
    }

    private function caixaVeicularSemData(string $dataInicio, string $dataFim, array $financeiro): array
    {
        $financeiro['sem_data_pagamento'] = true;
        $ids = [];
        $totals = ['sem_data_receitas' => 0, 'sem_data_despesas' => 0];
        foreach (['R' => 'sem_data_receitas', 'D' => 'sem_data_despesas'] as $tipo => $campo) {
            foreach ($this->financeiroVeiculoRows($tipo, $dataInicio, $dataFim, $financeiro) as $item) {
                $ids[(int) $item['id_financeiro']] = true;
                $totals[$campo] += (int) round((float) ($item['valor'] ?? 0) * 100);
            }
            $totals[$campo] /= 100.0;
        }
        $totals['sem_data_quantidade'] = count($ids);

        return $totals;
    }

    private function normalizarExibicaoLucroVeiculo(string $exibicao): string
    {
        return in_array($exibicao, ['simples', 'detalhado', 'super_detalhado'], true)
            ? $exibicao
            : 'simples';
    }

    private function despesasOperacionaisLucro(
        string $dataInicio,
        string $dataFim,
        string $filialWhere,
        array $filialParams,
        string $filialId,
        string $grupoId,
        string $veiculoId,
        bool $somenteManutencao
    ): array {
        $fontes = [
            'manutencao' => ['manutencoes', 'COALESCE(d.data_enviado, d.created_at)', 'd.os', 'd.total_servicos'],
        ];
        if (!$somenteManutencao) {
            $fontes['multas'] = ['multas', 'd.data_hora', 'd.descri', 'd.valor'];
            $fontes['encargos'] = ['veiculos_encargos', 'd.vencimento', 'd.nome', 'd.valor'];
        }
        $despesas = [];

        foreach ($fontes as $categoria => [$tabela, $data, $descricao, $valor]) {
            $encargo = $categoria === 'encargos';
            $colunaFilial = $encargo ? 'v.id_matriz_filial' : 'd.id_matriz_filial';
            $query = $this->qb
                ->table($tabela, 'd')
                ->select(['d.id_veiculo'])
                ->selectRaw("DATE({$data}) AS data, {$descricao} AS descricao, {$valor} AS valor")
                ->joinRaw('veiculos', 'v', 'v.id = d.id_veiculo AND v.chave = d.chave');

            if ($encargo) {
                $query->whereBetween('d.vencimento', $dataInicio, $dataFim)->where('d.ativo', '=', 1);
            } else {
                $query->whereRaw("{$data} BETWEEN ? AND ?", [$dataInicio . ' 00:00:00', $dataFim . ' 23:59:59']);
            }
            if ($filialWhere !== '') {
                $query->whereRaw(str_replace('id_matriz_filial', $colunaFilial, $filialWhere), $filialParams);
            }
            if ($filialId !== '') {
                $query->where($colunaFilial, '=', (int) $filialId);
            }
            if ($grupoId !== '') {
                $query->where('v.id_grupo', '=', (int) $grupoId);
            }
            if ($veiculoId !== '') {
                $query->where('d.id_veiculo', '=', (int) $veiculoId);
            }

            $despesas[$categoria] = $query->orderBy('d.id')->get();
        }

        return $despesas;
    }

    private function somaManutencoesPorVeiculo(string $dataInicio, string $dataFim, string $filialId, string $veiculoId): array
    {
        $query = $this->qb
            ->table('manutencoes', 'm')
            ->select(['m.id_veiculo'])
            ->selectRaw('COALESCE(SUM(m.total_servicos), 0) AS valor')
            ->whereRaw('COALESCE(m.data_enviado, m.created_at) >= ?', [$dataInicio . ' 00:00:00'])
            ->whereRaw('COALESCE(m.data_enviado, m.created_at) <= ?', [$dataFim . ' 23:59:59'])
            ->whereNotNull('m.id_veiculo');

        if (!empty($filialId)) $query->where('m.id_matriz_filial', '=', (int) $filialId);
        if (!empty($veiculoId)) $query->where('m.id_veiculo', '=', (int) $veiculoId);

        $rows = $query->groupBy('m.id_veiculo')->get();
        $out = [];
        foreach ($rows as $r) $out[(int) $r['id_veiculo']] = (float) $r['valor'];
        return $out;
    }

    private function contaLocacoesContratosPorVeiculo(
        string $dataInicio,
        string $dataFim,
        string $filialWhere,
        array $filialParams,
        string $filialId,
        string $grupoId,
        string $veiculoId
    ): array {
        $resultado = [];

        $queryL = $this->qb
            ->table('locacoes_veiculos', 'lv')
            ->select(['lv.id_veiculo'])
            ->selectRaw('COUNT(DISTINCT l.id) AS qtd')
            ->innerJoin('locacoes', 'l', 'lv.id_locacao', '=', 'l.id')
            ->where('l.status', '!=', 'C')
            ->whereRaw('lv.data_saida <= ?', [$dataFim . ' 23:59:59'])
            ->whereRaw('COALESCE(lv.data_entrada, ?) >= ?', [$dataFim . ' 23:59:59', $dataInicio . ' 00:00:00'])
            ->whereNotNull('lv.id_veiculo');

        if (!empty($filialWhere)) {
            $queryL->whereRaw(str_replace('id_matriz_filial', 'l.id_matriz_filial_retirada', $filialWhere), $filialParams);
        }
        if (!empty($filialId)) $queryL->where('l.id_matriz_filial_retirada', '=', (int) $filialId);
        if (!empty($grupoId)) $queryL->where('lv.id_grupo', '=', (int) $grupoId);
        if (!empty($veiculoId)) $queryL->where('lv.id_veiculo', '=', (int) $veiculoId);

        foreach ($queryL->groupBy('lv.id_veiculo')->get() as $r) {
            $vid = (int) $r['id_veiculo'];
            $resultado[$vid] = ($resultado[$vid] ?? 0) + (int) $r['qtd'];
        }

        $queryC = $this->qb
            ->table('contratos_veiculos', 'cv')
            ->select(['cv.id_veiculo'])
            ->selectRaw('COUNT(DISTINCT c.id) AS qtd')
            ->innerJoin('contratos', 'c', 'cv.id_contrato', '=', 'c.id')
            ->where('c.status', '!=', 'C')
            ->whereRaw('cv.data_saida <= ?', [$dataFim . ' 23:59:59'])
            ->whereRaw('COALESCE(cv.data_entrada, ?) >= ?', [$dataFim . ' 23:59:59', $dataInicio . ' 00:00:00'])
            ->whereNotNull('cv.id_veiculo');

        if (!empty($filialWhere)) {
            $queryC->whereRaw(str_replace('id_matriz_filial', 'c.id_matriz_filial_retirada', $filialWhere), $filialParams);
        }
        if (!empty($filialId)) $queryC->where('c.id_matriz_filial_retirada', '=', (int) $filialId);
        if (!empty($grupoId)) $queryC->where('cv.id_grupo', '=', (int) $grupoId);
        if (!empty($veiculoId)) $queryC->where('cv.id_veiculo', '=', (int) $veiculoId);

        foreach ($queryC->groupBy('cv.id_veiculo')->get() as $r) {
            $vid = (int) $r['id_veiculo'];
            $resultado[$vid] = ($resultado[$vid] ?? 0) + (int) $r['qtd'];
        }

        return $resultado;
    }

    private function somaMultasPorVeiculo(string $dataInicio, string $dataFim, string $filialId, string $veiculoId): array
    {
        $query = $this->qb
            ->table('multas', 'mt')
            ->select(['mt.id_veiculo'])
            ->selectRaw('COALESCE(SUM(mt.valor), 0) AS valor')
            ->whereBetween('mt.data_hora', $dataInicio . ' 00:00:00', $dataFim . ' 23:59:59')
            ->whereNotNull('mt.id_veiculo');

        if (!empty($filialId)) $query->where('mt.id_matriz_filial', '=', (int) $filialId);
        if (!empty($veiculoId)) $query->where('mt.id_veiculo', '=', (int) $veiculoId);

        $rows = $query->groupBy('mt.id_veiculo')->get();
        $out = [];
        foreach ($rows as $r) $out[(int) $r['id_veiculo']] = (float) $r['valor'];
        return $out;
    }

    private function somaEncargosPorVeiculo(string $dataInicio, string $dataFim, string $veiculoId): array
    {
        $query = $this->qb
            ->table('veiculos_encargos', 've')
            ->select(['ve.id_veiculo'])
            ->selectRaw('COALESCE(SUM(ve.valor), 0) AS valor')
            ->whereBetween('ve.vencimento', $dataInicio, $dataFim)
            ->where('ve.ativo', '=', 1);

        if (!empty($veiculoId)) $query->where('ve.id_veiculo', '=', (int) $veiculoId);

        $rows = $query->groupBy('ve.id_veiculo')->get();
        $out = [];
        foreach ($rows as $r) $out[(int) $r['id_veiculo']] = (float) $r['valor'];
        return $out;
    }

    private function buscarVeiculosInfo(array $ids): array
    {
        if (empty($ids)) return [];

        $rows = $this->qb
            ->table('veiculos', 'v')
            ->select(['v.id', 'v.id_grupo', 'v.placa', 'v.marca', 'v.modelo'])
            ->selectRaw('g.nome AS grupo_nome')
            ->leftJoinRaw('grupos', 'g', 'g.id = v.id_grupo AND g.chave = v.chave')
            ->whereIn('v.id', $ids)
            ->get();

        $map = [];
        foreach ($rows as $r) $map[(int) $r['id']] = $r;
        return $map;
    }

    private function chartLucroTopN(array $details, int $n, bool $caixa): array
    {
        $top = array_slice($details, 0, $n);
        $labels = array_map(fn($r) => $r['placa'], $top);
        $receita = array_map(fn($r) => $r['receita'], $top);
        $despesa = array_map(fn($r) => $r['despesa_total'], $top);
        $lucro = array_map(fn($r) => $r['lucro'], $top);

        return [
            'labels' => $labels,
            'datasets' => [
                ['label' => $caixa ? t('modules.relatorios.veicular.lucro_veiculo.caixa_recebimentos') : 'Receita', 'data' => $receita],
                ['label' => $caixa ? t('modules.relatorios.veicular.lucro_veiculo.caixa_pagamentos') : 'Despesa', 'data' => $despesa],
                ['label' => $caixa ? t('modules.relatorios.veicular.lucro_veiculo.caixa_saldo') : 'Lucro', 'data' => $lucro],
            ],
        ];
    }

    // =====================================================
    // 3.3 DESPESAS VEICULAR
    // =====================================================

    /**
     * Despesas Veicular
     *
     * Detalha despesas por categoria (Manutenção, Multas, Encargos, Outros) por veículo.
     */
    public function despesasVeicular(
        string $dataInicio,
        string $dataFim,
        string $filialWhere,
        array $filialParams,
        string $filialId = '',
        string $grupoId = '',
        string $veiculoId = ''
    ): array {
        $manutPorVeiculo = $this->somaManutencoesPorVeiculo($dataInicio, $dataFim, $filialId, $veiculoId);
        $multasPorVeiculo = $this->somaMultasPorVeiculo($dataInicio, $dataFim, $filialId, $veiculoId);
        $encargosPorVeiculo = $this->somaEncargosPorVeiculo($dataInicio, $dataFim, $veiculoId);
        $outrasPorVeiculo = $this->somaOutrasDespesasPorVeiculo($dataInicio, $dataFim, $filialId, $veiculoId);

        $idsVeiculos = array_unique(array_merge(
            array_keys($manutPorVeiculo),
            array_keys($multasPorVeiculo),
            array_keys($encargosPorVeiculo),
            array_keys($outrasPorVeiculo)
        ));

        if (!empty($grupoId) && !empty($idsVeiculos)) {
            $idsVeiculos = $this->filtrarVeiculosPorGrupo($idsVeiculos, (int) $grupoId);
        }

        $veiculosInfo = $this->buscarVeiculosInfo($idsVeiculos);

        $details = [];
        $tot = ['manutencao' => 0.0, 'multas' => 0.0, 'encargos' => 0.0, 'outros' => 0.0];

        foreach ($veiculosInfo as $vid => $vinfo) {
            $manut = (float) ($manutPorVeiculo[$vid] ?? 0);
            $mults = (float) ($multasPorVeiculo[$vid] ?? 0);
            $encs = (float) ($encargosPorVeiculo[$vid] ?? 0);
            $outr = (float) ($outrasPorVeiculo[$vid] ?? 0);
            $total = $manut + $mults + $encs + $outr;

            $details[] = [
                'id' => (int) $vid,
                'placa' => $vinfo['placa'] ?? '-',
                'veiculo' => trim(($vinfo['marca'] ?? '') . ' ' . ($vinfo['modelo'] ?? '')) ?: '-',
                'grupo' => $vinfo['grupo_nome'] ?? '-',
                'manutencao' => round($manut, 2),
                'multas' => round($mults, 2),
                'encargos' => round($encs, 2),
                'outros' => round($outr, 2),
                'total' => round($total, 2),
            ];

            $tot['manutencao'] += $manut;
            $tot['multas'] += $mults;
            $tot['encargos'] += $encs;
            $tot['outros'] += $outr;
        }

        usort($details, fn($a, $b) => $b['total'] <=> $a['total']);

        $totalGeral = $tot['manutencao'] + $tot['multas'] + $tot['encargos'] + $tot['outros'];

        return [
            'totals' => [
                'manutencao_total' => round($tot['manutencao'], 2),
                'multas_total' => round($tot['multas'], 2),
                'encargos_total' => round($tot['encargos'], 2),
                'outros_total' => round($tot['outros'], 2),
                'total_geral' => round($totalGeral, 2),
                'qtd_veiculos' => count($details),
            ],
            'details' => $details,
            'chart' => [
                'labels' => ['Manutenção', 'Multas', 'Encargos', 'Outros'],
                'datasets' => [[
                    'label' => 'Despesas (R$)',
                    'data' => [
                        round($tot['manutencao'], 2),
                        round($tot['multas'], 2),
                        round($tot['encargos'], 2),
                        round($tot['outros'], 2),
                    ],
                ]],
            ],
        ];
    }

    private function somaOutrasDespesasPorVeiculo(string $dataInicio, string $dataFim, string $filialId, string $veiculoId): array
    {
        return $this->financeiroVeiculoSomas('D', $dataInicio, $dataFim, [
            'date_field' => 'data_venci',
            'filial_id' => $filialId,
            'veiculo_id' => $veiculoId,
            'extra_where' => ['f.id_multa IS NULL', 'f.id_oficina IS NULL'],
        ]);
    }

    private function filtrarVeiculosPorGrupo(array $ids, int $grupoId): array
    {
        if (empty($ids)) return [];
        $rows = $this->qb
            ->table('veiculos')
            ->select(['id'])
            ->whereIn('id', $ids)
            ->where('id_grupo', '=', $grupoId)
            ->get();
        return array_map(fn($r) => (int) $r['id'], $rows);
    }

    // =====================================================
    // 3.4 VEÍCULO/CLIENTE
    // =====================================================

    /**
     * Veículo/Cliente — histórico de locações e contratos por veículo, mostrando clientes.
     */
    public function veiculoCliente(
        string $dataInicio,
        string $dataFim,
        string $filialWhere,
        array $filialParams,
        string $filialId = '',
        string $grupoId = '',
        string $veiculoId = '',
        string $clienteId = '',
        string $status = ''
    ): array {
        $rows = [];
        $statusFiltro = $this->normalizarStatusVeiculoCliente($status);

        // Locações
        $queryL = $this->qb
            ->table('locacoes_veiculos', 'lv')
            ->select([
                'lv.id_veiculo',
                'lv.data_saida',
                'lv.data_entrada',
                'lv.odometro_saida',
                'lv.odometro_entrada',
                'l.id AS id_locacao',
                'l.codigo',
                'l.id_cliente',
                'l.total_fatura',
            ])
            ->selectRaw("'L' AS origem")
            ->selectRaw("COALESCE(NULLIF(l.cliente_nome, ''), cl.nome_rsocial, '-') AS cliente_nome")
            ->selectRaw('v.placa, v.marca, v.modelo')
            ->selectRaw('g.nome AS grupo_nome')
            ->innerJoin('locacoes', 'l', 'lv.id_locacao', '=', 'l.id')
            ->leftJoinRaw('clientes', 'cl', 'cl.id = l.id_cliente AND cl.chave = l.chave')
            ->leftJoin('veiculos', 'v', 'lv.id_veiculo', '=', 'v.id')
            ->leftJoin('grupos', 'g', 'v.id_grupo', '=', 'g.id')
            ->whereBetween('lv.data_saida', $dataInicio . ' 00:00:00', $dataFim . ' 23:59:59');

        if ($statusFiltro !== '') {
            $queryL->where('l.status', '=', $statusFiltro);
        } else {
            $queryL->whereIn('l.status', ['A', 'F']);
        }
        if ($statusFiltro === 'A') {
            $queryL->whereNull('lv.data_entrada');
        }

        if (!empty($filialWhere)) {
            $queryL->whereRaw(str_replace('id_matriz_filial', 'l.id_matriz_filial_retirada', $filialWhere), $filialParams);
        }
        if (!empty($filialId)) $queryL->where('l.id_matriz_filial_retirada', '=', (int) $filialId);
        if (!empty($grupoId)) $queryL->where('lv.id_grupo', '=', (int) $grupoId);
        if (!empty($veiculoId)) $queryL->where('lv.id_veiculo', '=', (int) $veiculoId);
        if (!empty($clienteId)) $queryL->where('l.id_cliente', '=', (int) $clienteId);

        $locacoes = $queryL->orderBy('lv.data_saida', 'DESC')->get();

        foreach ($locacoes as $r) {
            $rows[] = $this->mapearLinhaVeiculoCliente($r, 'L');
        }

        // Contratos: o contrato e o registro principal; contratos_veiculos
        // entra apenas para identificar os veiculos usados no contrato.
        $queryC = $this->qb
            ->table('contratos', 'c')
            ->select([
                'c.id AS id_contrato',
                'c.codigo',
                'c.id_cliente',
                'c.data_ini AS data_saida',
                'c.data_fim AS data_entrada',
                'c.total_fatura',
            ])
            ->selectRaw("'C' AS origem")
            ->selectRaw("COALESCE(cl.nome_rsocial, '-') AS cliente_nome")
            ->leftJoinRaw('clientes', 'cl', 'cl.id = c.id_cliente AND cl.chave = c.chave')
            ->whereRaw('c.data_ini <= ?', [$dataFim . ' 23:59:59'])
            ->whereRaw('COALESCE(c.data_fim, ?) >= ?', [$dataInicio . ' 00:00:00', $dataInicio . ' 00:00:00']);

        if ($statusFiltro !== '') {
            $queryC->where('c.status', '=', $statusFiltro);
        } else {
            $queryC->whereIn('c.status', ['A', 'F']);
        }

        if (!empty($filialWhere)) {
            $queryC->whereRaw(str_replace('id_matriz_filial', 'c.id_matriz_filial_retirada', $filialWhere), $filialParams);
        }
        if (!empty($filialId)) $queryC->where('c.id_matriz_filial_retirada', '=', (int) $filialId);
        if (!empty($grupoId)) {
            $vinculoAtivoSql = $statusFiltro === 'A' ? ' AND cvf.data_entrada IS NULL' : '';
            $queryC->whereRaw(
                'EXISTS (SELECT 1 FROM contratos_veiculos cvf WHERE cvf.id_contrato = c.id AND cvf.chave = c.chave AND cvf.id_grupo = ?' . $vinculoAtivoSql . ')',
                [(int) $grupoId]
            );
        }
        if (!empty($veiculoId)) {
            $vinculoAtivoSql = $statusFiltro === 'A' ? ' AND cvf.data_entrada IS NULL' : '';
            $queryC->whereRaw(
                'EXISTS (SELECT 1 FROM contratos_veiculos cvf WHERE cvf.id_contrato = c.id AND cvf.chave = c.chave AND cvf.id_veiculo = ?' . $vinculoAtivoSql . ')',
                [(int) $veiculoId]
            );
        }
        if (!empty($clienteId)) $queryC->where('c.id_cliente', '=', (int) $clienteId);

        $contratos = $queryC->orderBy('c.data_ini', 'DESC')->get();

        foreach ($contratos as $r) {
            $veiculosContrato = $this->veiculosDoContratoCliente(
                (int) $r['id_contrato'],
                $grupoId,
                $veiculoId,
                $statusFiltro === 'A'
            );
            if (empty($veiculosContrato)) {
                continue;
            }
            $rows[] = $this->mapearLinhaVeiculoClienteContrato($r, $veiculosContrato);
        }

        usort($rows, fn($a, $b) => strcmp($b['data_inicio'] ?? '', $a['data_inicio'] ?? ''));

        // Totalizadores
        $totalReceita = 0.0;
        $totalDias = 0;
        $totalKm = 0;
        $clientesUnicos = [];

        foreach ($rows as $r) {
            $totalReceita += (float) $r['valor'];
            $totalDias += (int) $r['dias'];
            $totalKm += (int) $r['km_rodado'];
            if (!empty($r['id_cliente'])) $clientesUnicos[$r['id_cliente']] = true;
        }

        return [
            'totals' => [
                'qtd_locacoes' => count($rows),
                'qtd_clientes' => count($clientesUnicos),
                'receita_total' => round($totalReceita, 2),
                'dias_total' => $totalDias,
                'km_total' => $totalKm,
            ],
            'details' => $rows,
            'chart' => [],
        ];
    }

    private function mapearLinhaVeiculoCliente(array $r, string $origem): array
    {
        $dataIni = $r['data_saida'] ?? '';
        $dataFim = $r['data_entrada'] ?? '';
        $dias = 0;
        if (!empty($dataIni)) {
            $fim = !empty($dataFim) ? $dataFim : now();
            $dias = max(0, (int) ceil((strtotime($fim) - strtotime($dataIni)) / 86400));
        }

        $kmIni = (int) ($r['odometro_saida'] ?? 0);
        $kmFim = (int) ($r['odometro_entrada'] ?? 0);
        $kmRodado = ($kmFim > 0 && $kmFim >= $kmIni) ? ($kmFim - $kmIni) : 0;

        return [
            'tipo' => $origem === 'L' ? 'Locação' : 'Contrato',
            'codigo' => $r['codigo'] ?? '',
            'placa' => $r['placa'] ?? '-',
            'veiculo' => trim(($r['marca'] ?? '') . ' ' . ($r['modelo'] ?? '')) ?: '-',
            'grupo' => $r['grupo_nome'] ?? '-',
            'cliente' => $r['cliente_nome'] ?? '-',
            'id_cliente' => (int) ($r['id_cliente'] ?? 0),
            'data_inicio' => $dataIni,
            'data_fim' => $dataFim,
            'dias' => $dias,
            'km_inicial' => $kmIni,
            'km_final' => $kmFim,
            'km_rodado' => $kmRodado,
            'valor' => round((float) ($r['total_fatura'] ?? 0), 2),
        ];
    }

    private function mapearLinhaVeiculoClienteContrato(array $r, array $veiculos): array
    {
        $linha = $this->mapearLinhaVeiculoCliente($r, 'C');

        $kmTotal = 0;
        foreach ($veiculos as $veiculo) {
            $kmTotal += (int) ($veiculo['km_rodado'] ?? 0);
        }

        $primeiro = $veiculos[0] ?? [];
        $linha['placa'] = count($veiculos) === 1 ? ($primeiro['placa'] ?? '-') : 'Múltiplos';
        $linha['veiculo'] = count($veiculos) === 1 ? ($primeiro['veiculo'] ?? '-') : count($veiculos) . ' veículos';
        $linha['km_rodado'] = $kmTotal;
        $linha['veiculos'] = $veiculos;

        return $linha;
    }

    private function veiculosDoContratoCliente(int $contratoId, string $grupoId, string $veiculoId, bool $apenasAtivos = false): array
    {
        $query = $this->qb
            ->table('contratos_veiculos', 'cv')
            ->select([
                'cv.id_veiculo',
                'cv.data_saida',
                'cv.data_entrada',
                'cv.odometro_saida',
                'cv.odometro_entrada',
            ])
            ->selectRaw('v.placa, v.marca, v.modelo')
            ->leftJoinRaw('veiculos', 'v', 'v.id = cv.id_veiculo AND v.chave = cv.chave')
            ->where('cv.id_contrato', '=', $contratoId);

        if (!empty($grupoId)) $query->where('cv.id_grupo', '=', (int) $grupoId);
        if (!empty($veiculoId)) $query->where('cv.id_veiculo', '=', (int) $veiculoId);
        if ($apenasAtivos) $query->whereNull('cv.data_entrada');

        $rows = $query
            ->orderBy('cv.data_saida', 'ASC')
            ->get();

        $veiculos = [];
        foreach ($rows as $r) {
            $dataIni = $r['data_saida'] ?? '';
            $dataFim = $r['data_entrada'] ?? '';
            $kmIni = (int) ($r['odometro_saida'] ?? 0);
            $kmFim = (int) ($r['odometro_entrada'] ?? 0);

            $veiculos[] = [
                'placa' => $r['placa'] ?? '-',
                'veiculo' => trim(($r['marca'] ?? '') . ' ' . ($r['modelo'] ?? '')) ?: '-',
                'data_inicio' => $dataIni,
                'data_fim' => $dataFim,
                'km_rodado' => ($kmFim > 0 && $kmFim >= $kmIni) ? ($kmFim - $kmIni) : 0,
            ];
        }

        return $veiculos;
    }

    private function normalizarStatusVeiculoCliente(string $status): string
    {
        return match (strtolower(trim($status))) {
            'a', 'aberto', 'abertos' => 'A',
            'f', 'fechado', 'fechados' => 'F',
            default => '',
        };
    }

    // =====================================================
    // 3.5 LICENCIAMENTO
    // =====================================================

    /**
     * Licenciamento — controle de IPVA, Licenciamento, Seguro e demais encargos por veículo.
     *
     * Status calculado a partir de `vencimento` vs hoje:
     *  - vencido: vencimento < hoje E não pago
     *  - prox_30: vencimento <= hoje + 30 dias E não pago
     *  - em_dia: pago OU vencimento > hoje + 30 dias
     */
    public function licenciamento(
        string $dataInicio,
        string $dataFim,
        string $filialWhere,
        array $filialParams,
        string $filialId = '',
        string $grupoId = '',
        string $statusFiltro = ''
    ): array {
        $hoje = today();
        $limiteAlerta = \App\Helpers\DateHelper::addDaysForDatabase(30);

        $query = $this->qb
            ->table('veiculos_encargos', 've')
            ->select([
                've.id',
                've.id_veiculo',
                've.nome',
                've.descricao',
                've.valor',
                've.vencimento',
                've.recorrencia',
                've.id_financeiro',
                've.ativo',
            ])
            ->selectRaw('v.placa, v.marca, v.modelo, v.id_grupo')
            ->selectRaw('g.nome AS grupo_nome')
            ->selectRaw('f.pago AS financeiro_pago')
            ->innerJoin('veiculos', 'v', 've.id_veiculo', '=', 'v.id')
            ->leftJoin('grupos', 'g', 'v.id_grupo', '=', 'g.id')
            ->leftJoin('financeiro', 'f', 've.id_financeiro', '=', 'f.id')
            ->where('ve.ativo', '=', 1)
            ->whereNotNull('ve.vencimento')
            ->whereBetween('ve.vencimento', $dataInicio, $dataFim);

        if (!empty($filialWhere)) {
            $query->whereRaw(str_replace('id_matriz_filial', 'v.id_matriz_filial', $filialWhere), $filialParams);
        }
        if (!empty($filialId)) $query->where('v.id_matriz_filial', '=', (int) $filialId);
        if (!empty($grupoId)) $query->where('v.id_grupo', '=', (int) $grupoId);

        $rows = $query->orderBy('ve.vencimento', 'ASC')->get();

        $details = [];
        $tot = ['vencido' => 0, 'prox_30' => 0, 'em_dia' => 0, 'valor_total' => 0.0];

        foreach ($rows as $r) {
            $venci = $r['vencimento'];
            $pago = ($r['financeiro_pago'] ?? 'N') === 'S';

            if ($pago || $venci > $limiteAlerta) {
                $status = 'em_dia';
            } elseif ($venci < $hoje) {
                $status = 'vencido';
            } else {
                $status = 'prox_30';
            }

            if (!empty($statusFiltro) && $status !== $statusFiltro) continue;

            $details[] = [
                'id' => (int) $r['id'],
                'id_veiculo' => (int) $r['id_veiculo'],
                'placa' => $r['placa'] ?? '-',
                'veiculo' => trim(($r['marca'] ?? '') . ' ' . ($r['modelo'] ?? '')) ?: '-',
                'grupo' => $r['grupo_nome'] ?? '-',
                'tipo' => $r['nome'] ?? '-',
                'descricao' => $r['descricao'] ?? '',
                'valor' => round((float) ($r['valor'] ?? 0), 2),
                'vencimento' => $venci,
                'recorrencia' => $r['recorrencia'] ?? 'nenhuma',
                'pago' => $pago,
                'status' => $status,
                'status_label' => $this->labelStatusLicenciamento($status),
            ];

            $tot[$status]++;
            $tot['valor_total'] += (float) $r['valor'];
        }

        // Chart: distribuição por tipo
        $porTipo = [];
        foreach ($details as $d) {
            $tipo = $d['tipo'];
            $porTipo[$tipo] = ($porTipo[$tipo] ?? 0) + $d['valor'];
        }

        return [
            'totals' => [
                'total_encargos' => count($details),
                'vencidos' => $tot['vencido'],
                'prox_30' => $tot['prox_30'],
                'em_dia' => $tot['em_dia'],
                'valor_total' => round($tot['valor_total'], 2),
            ],
            'details' => $details,
            'chart' => [
                'labels' => array_keys($porTipo),
                'datasets' => [['label' => 'Valor (R$)', 'data' => array_map(fn($v) => round($v, 2), array_values($porTipo))]],
            ],
        ];
    }

    private function labelStatusLicenciamento(string $status): string
    {
        return match ($status) {
            'vencido' => 'Vencido',
            'prox_30' => 'Vence em 30 dias',
            'em_dia' => 'Em dia',
            default => $status,
        };
    }

    // =====================================================
    // 3.6 DISPONIBILIDADE
    // =====================================================

    /**
     * Disponibilidade — snapshot atual da frota por status (D/L/R/O/E/V/AV/UI/RO).
     *
     * Não usa filtro de período (estado atual). Filtros: filial, grupo e disponibilidades.
     */
    public function disponibilidade(
        string $filialWhere,
        array $filialParams,
        string $filialId = '',
        string $grupoId = '',
        array $disponibilidades = []
    ): array {
        $query = $this->qb
            ->table('veiculos', 'v')
            ->select(['v.id', 'v.placa', 'v.marca', 'v.modelo', 'v.disponibilidade', 'v.odometro'])
            ->selectRaw('g.nome AS grupo_nome')
            ->leftJoin('grupos', 'g', 'v.id_grupo', '=', 'g.id');

        if (!empty($filialWhere)) {
            $query->whereRaw(str_replace('id_matriz_filial', 'v.id_matriz_filial', $filialWhere), $filialParams);
        }
        if (!empty($filialId)) $query->where('v.id_matriz_filial', '=', (int) $filialId);
        if (!empty($grupoId)) $query->where('v.id_grupo', '=', (int) $grupoId);

        if ($disponibilidades !== []) $query->whereIn('v.disponibilidade', $disponibilidades);

        $rows = $query->orderBy('v.placa', 'ASC')->get();

        $contagem = [];
        $details = [];
        foreach ($rows as $r) {
            $disp = $r['disponibilidade'] ?? '?';
            $contagem[$disp] = ($contagem[$disp] ?? 0) + 1;
            $details[] = [
                'id' => (int) $r['id'],
                'placa' => $r['placa'] ?? '-',
                'veiculo' => trim(($r['marca'] ?? '') . ' ' . ($r['modelo'] ?? '')) ?: '-',
                'grupo' => $r['grupo_nome'] ?? '-',
                'odometro' => (int) ($r['odometro'] ?? 0),
                'status' => $disp,
                'status_label' => $this->labelDisponibilidade($disp),
            ];
        }

        $totalFrota = count($details);
        $disponiveis = $contagem['D'] ?? 0;
        $locados = $contagem['L'] ?? 0;
        $reservados = $contagem['R'] ?? 0;
        $oficina = $contagem['O'] ?? 0;
        $outros = $totalFrota - $disponiveis - $locados - $reservados - $oficina;

        // Chart: doughnut por status
        $chartLabels = [];
        $chartData = [];
        foreach (array_keys(self::opcoesDisponibilidade()) as $s) {
            if (!empty($contagem[$s])) {
                $chartLabels[] = $this->labelDisponibilidade($s);
                $chartData[] = $contagem[$s];
            }
        }

        return [
            'totals' => [
                'total_frota' => $totalFrota,
                'disponiveis' => $disponiveis,
                'locados' => $locados,
                'reservados' => $reservados,
                'oficina' => $oficina,
                'outros' => max(0, $outros),
                'taxa_ocupacao_atual' => $this->pct($locados + $reservados, $totalFrota),
            ],
            'details' => $details,
            'chart' => [
                'labels' => $chartLabels,
                'datasets' => [['label' => 'Veículos', 'data' => $chartData]],
            ],
        ];
    }

    /** Opções do relatório com os mesmos códigos e traduções do cadastro. */
    public static function opcoesDisponibilidade(): array
    {
        $keys = [
            'D' => 'available', 'L' => 'rented', 'R' => 'reserved',
            'O' => 'in_shop', 'V' => 'sold', 'AV' => 'for_sale',
            'UI' => 'internal_use', 'RO' => 'stolen', 'E' => 'excluded',
        ];
        return array_map(static fn(string $key): string => t('modules.veiculos.availability.' . $key), $keys);
    }

    private function labelDisponibilidade(string $status): string
    {
        return self::opcoesDisponibilidade()[$status] ?? $status;
    }

    // =====================================================
    // 3.8 DEPRECIAÇÃO DE FROTA
    // =====================================================

    /**
     * Depreciação linear: vida útil 5 anos, valor residual 20% do valor_compra.
     * Calcula valor contábil atual e depreciação no período selecionado.
     */
    public function depreciacao(
        string $dataInicio,
        string $dataFim,
        string $filialWhere,
        array $filialParams,
        string $filialId = '',
        string $grupoId = '',
        string $veiculoId = ''
    ): array {
        $vidaUtilAnos = 5;
        $residualPct = 0.20;

        $query = $this->qb
            ->table('veiculos', 'v')
            ->select(['v.id', 'v.placa', 'v.marca', 'v.modelo', 'v.ano', 'v.valor_compra', 'v.data_compra', 'v.valor_venda', 'v.data_venda'])
            ->selectRaw('g.nome AS grupo_nome')
            ->leftJoin('grupos', 'g', 'v.id_grupo', '=', 'g.id')
            ->where('v.disponibilidade', '!=', 'V')
            ->whereNotNull('v.valor_compra')
            ->where('v.valor_compra', '>', 0);

        if (!empty($filialWhere)) {
            $query->whereRaw(str_replace('id_matriz_filial', 'v.id_matriz_filial', $filialWhere), $filialParams);
        }
        if (!empty($filialId)) $query->where('v.id_matriz_filial', '=', (int) $filialId);
        if (!empty($grupoId)) $query->where('v.id_grupo', '=', (int) $grupoId);
        if (!empty($veiculoId)) $query->where('v.id', '=', (int) $veiculoId);

        $rows = $query->orderBy('v.placa', 'ASC')->get();

        $details = [];
        $totAquisicao = 0.0;
        $totDeprecAcumulada = 0.0;
        $totDeprecPeriodo = 0.0;
        $totValorContabil = 0.0;

        foreach ($rows as $r) {
            $valorCompra = (float) $r['valor_compra'];
            $valorResidual = $valorCompra * $residualPct;
            $base = max(0, $valorCompra - $valorResidual);
            $deprecAnual = $base / $vidaUtilAnos;
            $deprecMensal = $deprecAnual / 12;

            // Idade do veículo em anos
            $dataCompra = !empty($r['data_compra']) ? $r['data_compra'] : null;
            $idadeAnos = 0.0;
            if ($dataCompra) {
                $idadeAnos = max(0, (strtotime('today') - strtotime($dataCompra)) / 86400 / 365.25);
            }
            $idadeAnos = min($idadeAnos, (float) $vidaUtilAnos);
            $deprecAcumulada = round($deprecAnual * $idadeAnos, 2);
            $valorContabil = round(max($valorResidual, $valorCompra - $deprecAcumulada), 2);

            // Depreciação no período (proporcional aos meses do período sobre a vida útil restante)
            $diasPeriodo = $this->daysBetween($dataInicio, $dataFim);
            $deprecPeriodo = round($deprecAnual / 365.25 * $diasPeriodo, 2);
            // Limitar à depreciação restante
            $maxDeprec = max(0, $base - $deprecAcumulada);
            $deprecPeriodo = min($deprecPeriodo, $maxDeprec);

            $details[] = [
                'id' => (int) $r['id'],
                'placa' => $r['placa'] ?? '-',
                'veiculo' => trim(($r['marca'] ?? '') . ' ' . ($r['modelo'] ?? '')) ?: '-',
                'ano' => $r['ano'] ?? '',
                'grupo' => $r['grupo_nome'] ?? '-',
                'valor_compra' => round($valorCompra, 2),
                'data_compra' => $dataCompra,
                'idade_anos' => round($idadeAnos, 2),
                'depreciacao_mensal' => round($deprecMensal, 2),
                'depreciacao_acumulada' => $deprecAcumulada,
                'depreciacao_periodo' => $deprecPeriodo,
                'valor_contabil' => $valorContabil,
                'pct_depreciado' => $this->pct($deprecAcumulada, $valorCompra),
            ];

            $totAquisicao += $valorCompra;
            $totDeprecAcumulada += $deprecAcumulada;
            $totDeprecPeriodo += $deprecPeriodo;
            $totValorContabil += $valorContabil;
        }

        usort($details, fn($a, $b) => $b['depreciacao_acumulada'] <=> $a['depreciacao_acumulada']);

        return [
            'totals' => [
                'qtd_veiculos' => count($details),
                'valor_aquisicao_total' => round($totAquisicao, 2),
                'depreciacao_acumulada_total' => round($totDeprecAcumulada, 2),
                'depreciacao_periodo_total' => round($totDeprecPeriodo, 2),
                'valor_contabil_total' => round($totValorContabil, 2),
                'pct_depreciado_geral' => $this->pct($totDeprecAcumulada, $totAquisicao),
            ],
            'details' => $details,
            'chart' => [
                'labels' => array_map(fn($d) => $d['placa'], array_slice($details, 0, 10)),
                'datasets' => [
                    ['label' => 'Valor Aquisição', 'data' => array_map(fn($d) => $d['valor_compra'], array_slice($details, 0, 10))],
                    ['label' => 'Valor Contábil', 'data' => array_map(fn($d) => $d['valor_contabil'], array_slice($details, 0, 10))],
                ],
            ],
        ];
    }

    // =====================================================
    // 3.9 TEMPO MÉDIO PARADO
    // =====================================================

    /**
     * Tempo Médio Parado por veículo no período.
     * dias_parados = dias_periodo − dias_locados (locações + contratos sobrepostos).
     */
    public function tempoParado(
        string $dataInicio,
        string $dataFim,
        string $filialWhere,
        array $filialParams,
        string $filialId = '',
        string $grupoId = '',
        string $veiculoId = ''
    ): array {
        $diasPeriodo = $this->daysBetween($dataInicio, $dataFim) ?: 1;

        $diasLocadosPorVeiculo = $this->diasLocadosPorVeiculo(
            $dataInicio, $dataFim, $filialWhere, $filialParams, $filialId, $grupoId, $veiculoId
        );

        $queryV = $this->qb
            ->table('veiculos', 'v')
            ->select(['v.id', 'v.placa', 'v.marca', 'v.modelo', 'v.disponibilidade'])
            ->selectRaw('g.nome AS grupo_nome')
            ->leftJoin('grupos', 'g', 'v.id_grupo', '=', 'g.id')
            ->where('v.disponibilidade', '!=', 'V');

        if (!empty($filialWhere)) {
            $queryV->whereRaw(str_replace('id_matriz_filial', 'v.id_matriz_filial', $filialWhere), $filialParams);
        }
        if (!empty($filialId)) $queryV->where('v.id_matriz_filial', '=', (int) $filialId);
        if (!empty($grupoId)) $queryV->where('v.id_grupo', '=', (int) $grupoId);
        if (!empty($veiculoId)) $queryV->where('v.id', '=', (int) $veiculoId);

        $rows = $queryV->get();

        $details = [];
        $totDiasParados = 0;
        $totDiasLocados = 0;

        foreach ($rows as $r) {
            $vid = (int) $r['id'];
            $diasLocados = (int) ($diasLocadosPorVeiculo[$vid] ?? 0);
            $diasParados = max(0, $diasPeriodo - $diasLocados);

            $details[] = [
                'id' => $vid,
                'placa' => $r['placa'] ?? '-',
                'veiculo' => trim(($r['marca'] ?? '') . ' ' . ($r['modelo'] ?? '')) ?: '-',
                'grupo' => $r['grupo_nome'] ?? '-',
                'disponibilidade' => $r['disponibilidade'] ?? '?',
                'dias_periodo' => $diasPeriodo,
                'dias_locados' => $diasLocados,
                'dias_parados' => $diasParados,
                'pct_ociosidade' => $this->pct($diasParados, $diasPeriodo),
            ];

            $totDiasParados += $diasParados;
            $totDiasLocados += $diasLocados;
        }

        usort($details, fn($a, $b) => $b['dias_parados'] <=> $a['dias_parados']);

        $totVeiculos = count($details);
        $totDiasDisponiveis = $totVeiculos * $diasPeriodo;

        return [
            'totals' => [
                'qtd_veiculos' => $totVeiculos,
                'dias_periodo' => $diasPeriodo,
                'dias_locados_total' => $totDiasLocados,
                'dias_parados_total' => $totDiasParados,
                'pct_ociosidade_geral' => $this->pct($totDiasParados, $totDiasDisponiveis),
                'media_dias_parado' => $totVeiculos > 0 ? round($totDiasParados / $totVeiculos, 1) : 0,
            ],
            'details' => $details,
            'chart' => [
                'labels' => array_map(fn($d) => $d['placa'], array_slice($details, 0, 10)),
                'datasets' => [
                    ['label' => 'Dias Parados', 'data' => array_map(fn($d) => $d['dias_parados'], array_slice($details, 0, 10))],
                    ['label' => 'Dias Locados', 'data' => array_map(fn($d) => $d['dias_locados'], array_slice($details, 0, 10))],
                ],
            ],
        ];
    }

    /**
     * Soma de dias locados por id_veiculo no período (locações + contratos sobrepostos).
     */
    private function diasLocadosPorVeiculo(
        string $dataInicio,
        string $dataFim,
        string $filialWhere,
        array $filialParams,
        string $filialId,
        string $grupoId,
        string $veiculoId
    ): array {
        $resultado = [];

        $queryL = $this->qb
            ->table('locacoes_veiculos', 'lv')
            ->select(['lv.id_veiculo'])
            ->selectRaw("COALESCE(SUM(DATEDIFF(LEAST(COALESCE(lv.data_entrada, '{$dataFim}'), '{$dataFim}'), GREATEST(lv.data_saida, '{$dataInicio}')) + 1), 0) AS dias_locados")
            ->innerJoin('locacoes', 'l', 'lv.id_locacao', '=', 'l.id')
            ->where('l.status', '!=', 'C')
            ->whereRaw('lv.data_saida <= ?', [$dataFim])
            ->whereRaw("COALESCE(lv.data_entrada, '{$dataFim}') >= ?", [$dataInicio]);

        if (!empty($filialWhere)) {
            $queryL->whereRaw(str_replace('id_matriz_filial', 'l.id_matriz_filial_retirada', $filialWhere), $filialParams);
        }
        if (!empty($filialId)) $queryL->where('l.id_matriz_filial_retirada', '=', (int) $filialId);
        if (!empty($grupoId)) $queryL->where('lv.id_grupo', '=', (int) $grupoId);
        if (!empty($veiculoId)) $queryL->where('lv.id_veiculo', '=', (int) $veiculoId);

        foreach ($queryL->groupBy('lv.id_veiculo')->get() as $r) {
            $vid = (int) $r['id_veiculo'];
            $resultado[$vid] = ($resultado[$vid] ?? 0) + (int) $r['dias_locados'];
        }

        $queryC = $this->qb
            ->table('contratos_veiculos', 'cv')
            ->select(['cv.id_veiculo'])
            ->selectRaw("COALESCE(SUM(DATEDIFF(LEAST(COALESCE(cv.data_entrada, '{$dataFim}'), '{$dataFim}'), GREATEST(cv.data_saida, '{$dataInicio}')) + 1), 0) AS dias_locados")
            ->innerJoin('contratos', 'c', 'cv.id_contrato', '=', 'c.id')
            ->where('c.status', '!=', 'C')
            ->whereRaw('cv.data_saida <= ?', [$dataFim])
            ->whereRaw("COALESCE(cv.data_entrada, '{$dataFim}') >= ?", [$dataInicio]);

        if (!empty($filialWhere)) {
            $queryC->whereRaw(str_replace('id_matriz_filial', 'c.id_matriz_filial_retirada', $filialWhere), $filialParams);
        }
        if (!empty($filialId)) $queryC->where('c.id_matriz_filial_retirada', '=', (int) $filialId);
        if (!empty($grupoId)) $queryC->where('cv.id_grupo', '=', (int) $grupoId);
        if (!empty($veiculoId)) $queryC->where('cv.id_veiculo', '=', (int) $veiculoId);

        foreach ($queryC->groupBy('cv.id_veiculo')->get() as $r) {
            $vid = (int) $r['id_veiculo'];
            $resultado[$vid] = ($resultado[$vid] ?? 0) + (int) $r['dias_locados'];
        }

        return $resultado;
    }

    // =====================================================
    // 3.10 QUILOMETRAGEM MÉDIA
    // =====================================================

    /**
     * Quilometragem reconhecida na data da medicao: devolucao de locacao,
     * leitura intermediaria de contrato ou devolucao de contrato.
     */
    public function quilometragemMedia(
        string $dataInicio,
        string $dataFim,
        string $locacaoFilialWhere,
        array $locacaoFilialParams,
        string $contratoFilialWhere,
        array $contratoFilialParams,
        string $filialId = '',
        string $grupoId = '',
        string $veiculoId = ''
    ): array {
        $eventos = $this->buscarEventosQuilometragem(
            $dataInicio,
            $dataFim,
            $locacaoFilialWhere,
            $locacaoFilialParams,
            $contratoFilialWhere,
            $contratoFilialParams,
            $filialId,
            $grupoId,
            $veiculoId
        );

        $consolidado = $this->consolidarEventosQuilometragem($eventos);
        $idsVeiculos = array_keys($consolidado);
        $veiculosInfo = $this->buscarVeiculosInfo($idsVeiculos);
        $diasPeriodo = $this->daysBetween($dataInicio, $dataFim) + 1;

        $details = [];
        $totKm = 0;
        $utilizacoesGlobais = [];

        foreach ($veiculosInfo as $vid => $vinfo) {
            $dados = $consolidado[$vid] ?? null;
            if (!$dados) continue;

            $km = (int) $dados['km_total'];
            $qtd = count($dados['utilizacoes']);
            $kmDia = round($km / $diasPeriodo, 1);
            $kmLocacao = $qtd > 0 ? round($km / $qtd, 0) : 0;
            foreach ($dados['utilizacoes'] as $utilizacao => $_) $utilizacoesGlobais[$utilizacao] = true;

            $details[] = [
                'id' => (int) $vid,
                'id_grupo' => (int) ($vinfo['id_grupo'] ?? $dados['id_grupo'] ?? 0),
                'placa' => $vinfo['placa'] ?? '-',
                'veiculo' => trim(($vinfo['marca'] ?? '') . ' ' . ($vinfo['modelo'] ?? '')) ?: '-',
                'grupo' => $vinfo['grupo_nome'] ?? '-',
                'km_inicial' => (int) $dados['km_inicial'],
                'km_final' => (int) $dados['km_final'],
                'km_total' => $km,
                'qtd_locacoes' => $qtd,
                'km_dia' => $kmDia,
                'km_locacao' => $kmLocacao,
            ];

            $totKm += $km;
        }

        $this->aplicarAlertasQuilometragem($details);
        usort($details, fn($a, $b) => $b['km_total'] <=> $a['km_total']);
        $totLocacoes = count($utilizacoesGlobais);

        return [
            'totals' => [
                'qtd_veiculos' => count($details),
                'km_total' => $totKm,
                'qtd_locacoes' => $totLocacoes,
                'media_km_veiculo' => count($details) > 0 ? round($totKm / count($details), 0) : 0,
                'media_km_locacao' => $totLocacoes > 0 ? round($totKm / $totLocacoes, 0) : 0,
                'media_km_dia' => round($totKm / $diasPeriodo, 1),
            ],
            'details' => $details,
            'chart' => [
                'labels' => array_map(fn($d) => $d['placa'], array_slice($details, 0, 10)),
                'datasets' => [['label' => 'Km Rodado', 'data' => array_map(fn($d) => $d['km_total'], array_slice($details, 0, 10))]],
            ],
        ];
    }

    /**
     * Evolucao temporal da quilometragem reconhecida, sem calculos de media.
     */
    public function evolucaoQuilometragem(
        string $dataInicio,
        string $dataFim,
        string $locacaoFilialWhere,
        array $locacaoFilialParams,
        string $contratoFilialWhere,
        array $contratoFilialParams,
        string $filialId = '',
        string $grupoId = '',
        string $veiculoId = '',
        string $granularidade = 'dia'
    ): array {
        $primeiroPeriodo = DateHelper::periodStartForDatabase($dataInicio, $granularidade);
        $eventos = $this->buscarEventosQuilometragem(
            $dataInicio,
            $dataFim,
            $locacaoFilialWhere,
            $locacaoFilialParams,
            $contratoFilialWhere,
            $contratoFilialParams,
            $filialId,
            $grupoId,
            $veiculoId
        );

        $periodos = [];
        $inicioPeriodo = $primeiroPeriodo;
        while ($inicioPeriodo <= $dataFim) {
            $fimPeriodo = DateHelper::periodEndForDatabase($inicioPeriodo, $granularidade);
            $periodos[$inicioPeriodo] = [
                'periodo' => $inicioPeriodo,
                'label' => DateHelper::formatPeriodLabel($inicioPeriodo, $granularidade),
                'data_inicio' => max($inicioPeriodo, $dataInicio),
                'data_fim' => min($fimPeriodo, $dataFim),
                'km_total' => 0,
                'veiculos' => [],
                'utilizacoes' => [],
            ];
            $inicioPeriodo = DateHelper::addPeriodsForDatabase(1, $inicioPeriodo, $granularidade);
        }

        $veiculosGlobais = [];
        $utilizacoesGlobais = [];
        foreach ($eventos as $idVeiculo => $itens) {
            foreach ($itens as $evento) {
                $dataEvento = substr((string) $evento['data'], 0, 10);
                $chavePeriodo = DateHelper::periodStartForDatabase($dataEvento, $granularidade);
                if (!isset($periodos[$chavePeriodo])) continue;

                $utilizacao = (string) $evento['utilizacao'];
                $periodos[$chavePeriodo]['km_total'] += (int) $evento['km'];
                $periodos[$chavePeriodo]['veiculos'][(int) $idVeiculo] = true;
                $periodos[$chavePeriodo]['utilizacoes'][$utilizacao] = true;
                $veiculosGlobais[(int) $idVeiculo] = true;
                $utilizacoesGlobais[$utilizacao] = true;
            }
        }

        $details = [];
        $picoKm = 0;
        $picoPeriodo = '';
        foreach ($periodos as $periodo) {
            $kmTotal = (int) $periodo['km_total'];
            if ($picoPeriodo === '' || $kmTotal > $picoKm) {
                $picoKm = $kmTotal;
                $picoPeriodo = (string) $periodo['label'];
            }

            $details[] = [
                'periodo' => $periodo['periodo'],
                'label' => $periodo['label'],
                'data_inicio' => $periodo['data_inicio'],
                'data_fim' => $periodo['data_fim'],
                'km_total' => $kmTotal,
                'qtd_veiculos' => count($periodo['veiculos']),
                'qtd_utilizacoes' => count($periodo['utilizacoes']),
            ];
        }

        return [
            'totals' => [
                'km_total' => array_sum(array_column($details, 'km_total')),
                'qtd_veiculos' => count($veiculosGlobais),
                'qtd_utilizacoes' => count($utilizacoesGlobais),
                'qtd_periodos' => count($details),
                'pico_km' => $picoKm,
                'pico_periodo' => $picoPeriodo,
                'granularidade' => $granularidade,
            ],
            'details' => $details,
            'chart' => [
                'labels' => array_column($details, 'label'),
                'datasets' => [[
                    'label' => t('modules.relatorios.veicular.evolucao_quilometragem.chart_km'),
                    'data' => array_column($details, 'km_total'),
                ]],
            ],
        ];
    }

    /**
     * Coleta os eventos atomicos usados por todos os calculos de quilometragem.
     *
     * @return array<int, list<array<string, mixed>>>
     */
    private function buscarEventosQuilometragem(
        string $dataInicio,
        string $dataFim,
        string $locacaoFilialWhere,
        array $locacaoFilialParams,
        string $contratoFilialWhere,
        array $contratoFilialParams,
        string $filialId = '',
        string $grupoId = '',
        string $veiculoId = ''
    ): array {
        $eventos = [];

        $queryL = $this->qb
            ->table('locacoes_veiculos', 'lv')
            ->select([
                'lv.id', 'lv.id_locacao', 'lv.id_veiculo', 'lv.id_grupo',
                'lv.data_entrada', 'lv.odometro_saida', 'lv.odometro_entrada',
            ])
            ->joinRaw('locacoes', 'l', 'l.id = lv.id_locacao AND l.chave = lv.chave')
            ->whereIn('l.status', ['A', 'F'])
            ->whereNotNull('lv.id_veiculo')
            ->whereNotNull('lv.odometro_entrada')
            ->whereBetween('lv.data_entrada', $dataInicio . ' 00:00:00', $dataFim . ' 23:59:59');

        if (!empty($locacaoFilialWhere) && $locacaoFilialWhere !== '1=1') {
            $queryL->whereRaw($locacaoFilialWhere, $locacaoFilialParams);
        }
        if (!empty($filialId)) {
            $queryL->whereRaw(
                '(l.id_matriz_filial_retirada = ? OR l.id_matriz_filial_devolucao = ?)',
                [(int) $filialId, (int) $filialId]
            );
        }
        if (!empty($grupoId)) $queryL->where('lv.id_grupo', '=', (int) $grupoId);
        if (!empty($veiculoId)) $queryL->where('lv.id_veiculo', '=', (int) $veiculoId);

        foreach ($queryL->get() as $r) {
            $this->adicionarEventoQuilometragem($eventos, [
                'id_veiculo' => (int) $r['id_veiculo'],
                'id_grupo' => (int) ($r['id_grupo'] ?? 0),
                'utilizacao' => 'L:' . (int) $r['id_locacao'],
                'data' => (string) $r['data_entrada'],
                'ordem' => (int) $r['id'],
                'odometro_inicial' => (int) ($r['odometro_saida'] ?? 0),
                'odometro_final' => (int) ($r['odometro_entrada'] ?? 0),
            ]);
        }

        $queryLeituras = $this->qb
            ->table('contratos_odometros', 'co')
            ->select([
                'co.id', 'co.id_contrato', 'co.id_contrato_veiculo', 'co.data', 'co.odometro',
                'cv.id_veiculo', 'cv.id_grupo', 'cv.odometro_saida',
            ])
            ->joinRaw('contratos_veiculos', 'cv', 'cv.id = co.id_contrato_veiculo AND cv.chave = co.chave')
            ->joinRaw('contratos', 'c', 'c.id = cv.id_contrato AND c.chave = cv.chave')
            ->whereIn('c.status', ['A', 'F'])
            ->whereRaw('co.data >= DATE(cv.data_saida)')
            ->whereRaw('(cv.data_entrada IS NULL OR co.data <= DATE(cv.data_entrada))')
            ->whereRaw('co.data <= ?', [$dataFim])
            ->whereRaw('(cv.data_entrada IS NULL OR DATE(cv.data_entrada) >= ?)', [$dataInicio]);

        if (!empty($contratoFilialWhere) && $contratoFilialWhere !== '1=1') {
            $queryLeituras->whereRaw($contratoFilialWhere, $contratoFilialParams);
        }
        if (!empty($filialId)) $queryLeituras->where('c.id_matriz_filial_retirada', '=', (int) $filialId);
        if (!empty($grupoId)) $queryLeituras->where('cv.id_grupo', '=', (int) $grupoId);
        if (!empty($veiculoId)) $queryLeituras->where('cv.id_veiculo', '=', (int) $veiculoId);

        $odometrosAnteriores = [];
        foreach ($queryLeituras->orderBy('co.id_contrato_veiculo')->orderBy('co.data')->orderBy('co.id')->get() as $r) {
            $idContratoVeiculo = (int) $r['id_contrato_veiculo'];
            $odometroAnterior = (int) ($odometrosAnteriores[$idContratoVeiculo] ?? $r['odometro_saida'] ?? 0);
            $odometroFinal = (int) $r['odometro'];
            $odometrosAnteriores[$idContratoVeiculo] = max($odometroAnterior, $odometroFinal);
            if ((string) $r['data'] < $dataInicio) continue;

            $this->adicionarEventoQuilometragem($eventos, [
                'id_veiculo' => (int) $r['id_veiculo'],
                'id_grupo' => (int) ($r['id_grupo'] ?? 0),
                'utilizacao' => 'C:' . (int) $r['id_contrato'],
                'data' => (string) $r['data'] . ' 00:00:00',
                'ordem' => (int) $r['id'],
                'odometro_inicial' => $odometroAnterior,
                'odometro_final' => $odometroFinal,
            ]);
        }

        $queryDevolucoes = $this->qb
            ->table('contratos_veiculos', 'cv')
            ->select([
                'cv.id', 'cv.id_contrato', 'cv.id_veiculo', 'cv.id_grupo',
                'cv.data_entrada', 'cv.odometro_saida', 'cv.odometro_entrada',
            ])
            ->joinRaw('contratos', 'c', 'c.id = cv.id_contrato AND c.chave = cv.chave')
            ->whereIn('c.status', ['A', 'F'])
            ->whereNotNull('cv.odometro_entrada')
            ->whereBetween('cv.data_entrada', $dataInicio . ' 00:00:00', $dataFim . ' 23:59:59');

        if (!empty($contratoFilialWhere) && $contratoFilialWhere !== '1=1') {
            $queryDevolucoes->whereRaw($contratoFilialWhere, $contratoFilialParams);
        }
        if (!empty($filialId)) $queryDevolucoes->where('c.id_matriz_filial_retirada', '=', (int) $filialId);
        if (!empty($grupoId)) $queryDevolucoes->where('cv.id_grupo', '=', (int) $grupoId);
        if (!empty($veiculoId)) $queryDevolucoes->where('cv.id_veiculo', '=', (int) $veiculoId);

        $devolucoes = $queryDevolucoes->get();
        $leiturasPorContratoVeiculo = $this->ultimasLeiturasContratosDevolvidos($devolucoes);

        foreach ($devolucoes as $r) {
            $idContratoVeiculo = (int) $r['id'];
            $odometroInicial = (int) ($leiturasPorContratoVeiculo[$idContratoVeiculo] ?? $r['odometro_saida'] ?? 0);
            $this->adicionarEventoQuilometragem($eventos, [
                'id_veiculo' => (int) $r['id_veiculo'],
                'id_grupo' => (int) ($r['id_grupo'] ?? 0),
                'utilizacao' => 'C:' . (int) $r['id_contrato'],
                'data' => (string) $r['data_entrada'],
                'ordem' => PHP_INT_MAX,
                'odometro_inicial' => $odometroInicial,
                'odometro_final' => (int) ($r['odometro_entrada'] ?? 0),
            ]);
        }

        return $eventos;
    }

    private function adicionarEventoQuilometragem(array &$eventos, array $evento): void
    {
        $idVeiculo = (int) ($evento['id_veiculo'] ?? 0);
        if ($idVeiculo <= 0) return;

        $inicial = max(0, (int) ($evento['odometro_inicial'] ?? 0));
        $final = max(0, (int) ($evento['odometro_final'] ?? 0));
        $evento['odometro_inicial'] = $inicial;
        $evento['odometro_final'] = $final;
        $evento['km'] = max(0, $final - $inicial);
        $eventos[$idVeiculo][] = $evento;
    }

    private function ultimasLeiturasContratosDevolvidos(array $devolucoes): array
    {
        if (empty($devolucoes)) return [];

        $ids = array_values(array_unique(array_map(fn($r) => (int) $r['id'], $devolucoes)));
        $limites = [];
        foreach ($devolucoes as $r) {
            $limites[(int) $r['id']] = substr((string) $r['data_entrada'], 0, 10);
        }

        $leituras = $this->qb
            ->table('contratos_odometros', 'co')
            ->select(['co.id', 'co.id_contrato_veiculo', 'co.data', 'co.odometro'])
            ->whereIn('co.id_contrato_veiculo', $ids)
            ->orderBy('co.data')
            ->orderBy('co.id')
            ->get();

        $ultimas = [];
        foreach ($leituras as $leitura) {
            $id = (int) $leitura['id_contrato_veiculo'];
            if ((string) $leitura['data'] <= ($limites[$id] ?? '')) {
                $ultimas[$id] = (int) $leitura['odometro'];
            }
        }
        return $ultimas;
    }

    private function consolidarEventosQuilometragem(array $eventos): array
    {
        $consolidado = [];
        foreach ($eventos as $idVeiculo => $itens) {
            usort($itens, static function (array $a, array $b): int {
                $porData = strcmp((string) $a['data'], (string) $b['data']);
                return $porData !== 0 ? $porData : ((int) $a['ordem'] <=> (int) $b['ordem']);
            });

            $primeiro = $itens[0];
            $ultimo = $itens[count($itens) - 1];
            $utilizacoes = [];
            $kmTotal = 0;
            foreach ($itens as $item) {
                $kmTotal += (int) $item['km'];
                $utilizacoes[(string) $item['utilizacao']] = true;
            }

            $consolidado[(int) $idVeiculo] = [
                'id_grupo' => (int) ($ultimo['id_grupo'] ?? 0),
                'km_inicial' => (int) $primeiro['odometro_inicial'],
                'km_final' => (int) $ultimo['odometro_final'],
                'km_total' => $kmTotal,
                'utilizacoes' => $utilizacoes,
            ];
        }
        return $consolidado;
    }

    private function aplicarAlertasQuilometragem(array &$details): void
    {
        $indicesPorGrupo = [];
        foreach ($details as $indice => $row) {
            $indicesPorGrupo[(int) ($row['id_grupo'] ?? 0)][] = $indice;
        }

        foreach ($indicesPorGrupo as $indices) {
            $valores = array_map(fn($indice) => (float) $details[$indice]['km_total'], $indices);
            sort($valores, SORT_NUMERIC);
            $amostra = count($valores);
            $q1 = $this->percentilQuilometragem($valores, 0.25);
            $q3 = $this->percentilQuilometragem($valores, 0.75);
            $iqr = $q3 - $q1;
            $suficiente = $amostra >= 5 && $iqr > 0;
            $limiteInferior = $suficiente ? max(0.0, $q1 - (1.5 * $iqr)) : null;
            $limiteSuperior = $suficiente ? $q3 + (1.5 * $iqr) : null;

            foreach ($indices as $indice) {
                $valor = (float) $details[$indice]['km_total'];
                $alerta = 'amostra_insuficiente';
                if ($suficiente) {
                    $alerta = $valor < $limiteInferior
                        ? 'baixo'
                        : ($valor > $limiteSuperior ? 'alto' : 'normal');
                }
                $details[$indice]['alerta_km'] = $alerta;
                $details[$indice]['alerta_referencia'] = [
                    'amostra' => $amostra,
                    'q1' => round($q1, 1),
                    'q3' => round($q3, 1),
                    'limite_inferior' => $limiteInferior !== null ? round($limiteInferior, 1) : null,
                    'limite_superior' => $limiteSuperior !== null ? round($limiteSuperior, 1) : null,
                ];
            }
        }
    }

    private function percentilQuilometragem(array $valores, float $percentil): float
    {
        $quantidade = count($valores);
        if ($quantidade === 0) return 0.0;
        if ($quantidade === 1) return (float) $valores[0];

        $posicao = ($quantidade - 1) * $percentil;
        $inferior = (int) floor($posicao);
        $superior = (int) ceil($posicao);
        if ($inferior === $superior) return (float) $valores[$inferior];

        $fracao = $posicao - $inferior;
        return (float) $valores[$inferior]
            + (((float) $valores[$superior] - (float) $valores[$inferior]) * $fracao);
    }

    // =====================================================
    // 3.11 CUSTO TOTAL DE PROPRIEDADE (TCO)
    // =====================================================

    /**
     * TCO — soma depreciação no período + manutenções + multas + encargos por veículo.
     * Mostra TCO total, TCO/mês, TCO/km.
     */
    public function tco(
        string $dataInicio,
        string $dataFim,
        string $filialWhere,
        array $filialParams,
        string $locacaoFilialWhere,
        array $locacaoFilialParams,
        string $contratoFilialWhere,
        array $contratoFilialParams,
        string $filialId = '',
        string $grupoId = '',
        string $veiculoId = ''
    ): array {
        // Reaproveitar lógica de despesas
        $manut = $this->somaManutencoesPorVeiculo($dataInicio, $dataFim, $filialId, $veiculoId);
        $mults = $this->somaMultasPorVeiculo($dataInicio, $dataFim, $filialId, $veiculoId);
        $encs = $this->somaEncargosPorVeiculo($dataInicio, $dataFim, $veiculoId);

        // Depreciação no período por veículo
        $depResult = $this->depreciacao($dataInicio, $dataFim, $filialWhere, $filialParams, $filialId, $grupoId, $veiculoId);
        $depPorVeiculo = [];
        foreach ($depResult['details'] as $d) {
            $depPorVeiculo[$d['id']] = $d['depreciacao_periodo'];
        }

        // KM rodado por veículo
        $kmResult = $this->quilometragemMedia(
            $dataInicio,
            $dataFim,
            $locacaoFilialWhere,
            $locacaoFilialParams,
            $contratoFilialWhere,
            $contratoFilialParams,
            $filialId,
            $grupoId,
            $veiculoId
        );
        $kmPorVeiculo = [];
        foreach ($kmResult['details'] as $d) {
            $kmPorVeiculo[$d['id']] = $d['km_total'];
        }

        $idsVeiculos = array_unique(array_merge(
            array_keys($depPorVeiculo),
            array_keys($manut),
            array_keys($mults),
            array_keys($encs),
            array_keys($kmPorVeiculo)
        ));

        if (!empty($grupoId) && !empty($idsVeiculos)) {
            $idsVeiculos = $this->filtrarVeiculosPorGrupo($idsVeiculos, (int) $grupoId);
        }

        $veiculosInfo = $this->buscarVeiculosInfo($idsVeiculos);
        $diasPeriodo = $this->daysBetween($dataInicio, $dataFim) ?: 1;
        $mesesPeriodo = $diasPeriodo / 30;

        $details = [];
        $tot = ['depreciacao' => 0.0, 'manutencao' => 0.0, 'multas' => 0.0, 'encargos' => 0.0];

        foreach ($veiculosInfo as $vid => $vinfo) {
            $dep = (float) ($depPorVeiculo[$vid] ?? 0);
            $mn = (float) ($manut[$vid] ?? 0);
            $mt = (float) ($mults[$vid] ?? 0);
            $en = (float) ($encs[$vid] ?? 0);
            $tco = $dep + $mn + $mt + $en;
            $km = (int) ($kmPorVeiculo[$vid] ?? 0);
            $tcoMes = $mesesPeriodo > 0 ? round($tco / $mesesPeriodo, 2) : 0;
            $tcoKm = $km > 0 ? round($tco / $km, 4) : 0;

            $details[] = [
                'id' => (int) $vid,
                'placa' => $vinfo['placa'] ?? '-',
                'veiculo' => trim(($vinfo['marca'] ?? '') . ' ' . ($vinfo['modelo'] ?? '')) ?: '-',
                'grupo' => $vinfo['grupo_nome'] ?? '-',
                'depreciacao' => round($dep, 2),
                'manutencao' => round($mn, 2),
                'multas' => round($mt, 2),
                'encargos' => round($en, 2),
                'tco_total' => round($tco, 2),
                'tco_mes' => $tcoMes,
                'km_rodado' => $km,
                'tco_km' => $tcoKm,
            ];

            $tot['depreciacao'] += $dep;
            $tot['manutencao'] += $mn;
            $tot['multas'] += $mt;
            $tot['encargos'] += $en;
        }

        usort($details, fn($a, $b) => $b['tco_total'] <=> $a['tco_total']);

        $tcoTotal = $tot['depreciacao'] + $tot['manutencao'] + $tot['multas'] + $tot['encargos'];

        return [
            'totals' => [
                'qtd_veiculos' => count($details),
                'tco_total' => round($tcoTotal, 2),
                'depreciacao_total' => round($tot['depreciacao'], 2),
                'manutencao_total' => round($tot['manutencao'], 2),
                'multas_total' => round($tot['multas'], 2),
                'encargos_total' => round($tot['encargos'], 2),
                'tco_medio_veiculo' => count($details) > 0 ? round($tcoTotal / count($details), 2) : 0,
            ],
            'details' => $details,
            'chart' => [
                'labels' => ['Depreciação', 'Manutenção', 'Multas', 'Encargos'],
                'datasets' => [[
                    'label' => 'TCO Componentes (R$)',
                    'data' => [
                        round($tot['depreciacao'], 2),
                        round($tot['manutencao'], 2),
                        round($tot['multas'], 2),
                        round($tot['encargos'], 2),
                    ],
                ]],
            ],
        ];
    }

    // =====================================================
    // 3.7 TAXA DE OCUPAÇÃO POR GRUPO
    // =====================================================

    /**
     * Taxa de Ocupação por Grupo — agrega ocupação e receita por id_grupo.
     *
     * Reaproveita lógica de KpiReport::taxaOcupacao mas com agregação por grupo.
     */
    public function ocupacaoPorGrupo(
        string $dataInicio,
        string $dataFim,
        string $filialWhere,
        array $filialParams,
        string $filialId = ''
    ): array {
        $diasPeriodo = $this->daysBetween($dataInicio, $dataFim) ?: 1;

        // Total de veículos por grupo
        $queryV = $this->qb
            ->table('veiculos', 'v')
            ->select(['v.id_grupo'])
            ->selectRaw('COUNT(*) AS total_veiculos, g.nome AS grupo_nome')
            ->leftJoin('grupos', 'g', 'v.id_grupo', '=', 'g.id')
            ->where('v.disponibilidade', '!=', 'V');

        if (!empty($filialWhere)) {
            $queryV->whereRaw(str_replace('id_matriz_filial', 'v.id_matriz_filial', $filialWhere), $filialParams);
        }
        if (!empty($filialId)) $queryV->where('v.id_matriz_filial', '=', (int) $filialId);

        $rowsV = $queryV->groupBy('v.id_grupo')->get();

        $grupos = [];
        foreach ($rowsV as $r) {
            $gid = (int) ($r['id_grupo'] ?? 0);
            $grupos[$gid] = [
                'id_grupo' => $gid,
                'grupo' => $r['grupo_nome'] ?? 'Sem grupo',
                'total_veiculos' => (int) $r['total_veiculos'],
                'dias_locados' => 0,
                'receita' => 0.0,
            ];
        }

        // Dias locados por grupo (locações)
        $queryDL = $this->qb
            ->table('locacoes_veiculos', 'lv')
            ->select(['lv.id_grupo'])
            ->selectRaw("COALESCE(SUM(DATEDIFF(LEAST(COALESCE(lv.data_entrada, '{$dataFim}'), '{$dataFim}'), GREATEST(lv.data_saida, '{$dataInicio}')) + 1), 0) AS dias_locados")
            ->innerJoin('locacoes', 'l', 'lv.id_locacao', '=', 'l.id')
            ->where('l.status', '!=', 'C')
            ->whereRaw('lv.data_saida <= ?', [$dataFim])
            ->whereRaw("COALESCE(lv.data_entrada, '{$dataFim}') >= ?", [$dataInicio]);

        if (!empty($filialWhere)) {
            $queryDL->whereRaw(str_replace('id_matriz_filial', 'l.id_matriz_filial_retirada', $filialWhere), $filialParams);
        }
        if (!empty($filialId)) $queryDL->where('l.id_matriz_filial_retirada', '=', (int) $filialId);

        foreach ($queryDL->groupBy('lv.id_grupo')->get() as $r) {
            $gid = (int) ($r['id_grupo'] ?? 0);
            if (isset($grupos[$gid])) $grupos[$gid]['dias_locados'] += (int) $r['dias_locados'];
        }

        // Dias locados por grupo (contratos)
        $queryDC = $this->qb
            ->table('contratos_veiculos', 'cv')
            ->select(['cv.id_grupo'])
            ->selectRaw("COALESCE(SUM(DATEDIFF(LEAST(COALESCE(cv.data_entrada, '{$dataFim}'), '{$dataFim}'), GREATEST(cv.data_saida, '{$dataInicio}')) + 1), 0) AS dias_locados")
            ->innerJoin('contratos', 'c', 'cv.id_contrato', '=', 'c.id')
            ->where('c.status', '!=', 'C')
            ->whereRaw('cv.data_saida <= ?', [$dataFim])
            ->whereRaw("COALESCE(cv.data_entrada, '{$dataFim}') >= ?", [$dataInicio]);

        if (!empty($filialWhere)) {
            $queryDC->whereRaw(str_replace('id_matriz_filial', 'c.id_matriz_filial_retirada', $filialWhere), $filialParams);
        }
        if (!empty($filialId)) $queryDC->where('c.id_matriz_filial_retirada', '=', (int) $filialId);

        foreach ($queryDC->groupBy('cv.id_grupo')->get() as $r) {
            $gid = (int) ($r['id_grupo'] ?? 0);
            if (isset($grupos[$gid])) $grupos[$gid]['dias_locados'] += (int) $r['dias_locados'];
        }

        // Receita por grupo (itens financeiros com fallback no cabeçalho)
        $receitaPorGrupo = $this->financeiroVeiculoSomasPorGrupo('R', $dataInicio, $dataFim, [
            'date_field' => 'data_venci',
            'filial_where' => $filialWhere,
            'filial_params' => $filialParams,
            'filial_id' => $filialId,
        ]);
        foreach ($receitaPorGrupo as $gid => $receita) {
            if (isset($grupos[$gid])) $grupos[$gid]['receita'] += (float) $receita;
        }

        // Montar details
        $details = [];
        $totVeiculos = 0;
        $totDiasDisponiveis = 0;
        $totDiasLocados = 0;
        $totReceita = 0.0;

        foreach ($grupos as $g) {
            $diasDispGrupo = $g['total_veiculos'] * $diasPeriodo;
            $taxa = $this->pct($g['dias_locados'], $diasDispGrupo);
            $revpar = $this->safeDivide($g['receita'], $diasDispGrupo);

            $details[] = [
                'id_grupo' => $g['id_grupo'],
                'grupo' => $g['grupo'],
                'total_veiculos' => $g['total_veiculos'],
                'dias_disponiveis' => $diasDispGrupo,
                'dias_locados' => $g['dias_locados'],
                'taxa_ocupacao' => $taxa,
                'receita' => round($g['receita'], 2),
                'revpar' => round($revpar, 2),
            ];

            $totVeiculos += $g['total_veiculos'];
            $totDiasDisponiveis += $diasDispGrupo;
            $totDiasLocados += $g['dias_locados'];
            $totReceita += $g['receita'];
        }

        usort($details, fn($a, $b) => $b['taxa_ocupacao'] <=> $a['taxa_ocupacao']);

        return [
            'totals' => [
                'qtd_grupos' => count($details),
                'total_veiculos' => $totVeiculos,
                'dias_locados' => $totDiasLocados,
                'taxa_geral' => $this->pct($totDiasLocados, $totDiasDisponiveis),
                'receita_total' => round($totReceita, 2),
                'revpar_geral' => round($this->safeDivide($totReceita, $totDiasDisponiveis), 2),
            ],
            'details' => $details,
            'chart' => [
                'labels' => array_map(fn($d) => $d['grupo'], $details),
                'datasets' => [
                    ['label' => 'Taxa Ocupação (%)', 'data' => array_map(fn($d) => $d['taxa_ocupacao'], $details)],
                ],
            ],
        ];
    }
}
