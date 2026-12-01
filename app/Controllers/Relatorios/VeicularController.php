<?php

namespace App\Controllers\Relatorios;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Views\Template;
use App\Models\Relatorios\VeicularReport;
use App\Helpers\FilialHelper;

/**
 * Controller de Relatórios da categoria Veicular
 *
 * Implementa os 12 relatórios:
 *  - Manutenções
 *  - Lucro por Veículo
 *  - Despesas Veicular
 *  - Veículo/Cliente
 *  - Licenciamento
 *  - Disponibilidade
 *  - Taxa de Ocupação por Grupo
 *  - Depreciação
 *  - Tempo Médio Parado
 *  - Quilometragem Média
 *  - Evolução da Quilometragem
 *  - Custo Total de Propriedade (TCO)
 */
class VeicularController extends BaseRelatorioController
{
    // =====================================================
    // MANUTENÇÕES
    // =====================================================

    /** GET /pages/relatorios/veicular/manutencoes */
    public function viewManutencoes(Request $request): void
    {
        $html = Template::render('pages.relatorios.veicular.manutencoes');
        Response::html($html);
    }

    /** GET /api/relatorios/veicular/manutencoes */
    public function manutencoes(Request $request): void
    {
        try {
            if (!$this->checkPermission('relatorios.veicular.manutencoes')) return;

            $filters = $this->parseFilters($request);
            $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
            if ($erro) {
                Response::json(['success' => false, 'message' => $erro], 422);
                return;
            }

            if (!$this->validateFilialAccess($filters['filial'])) return;

            [$filialWhere, $filialParams] = $this->getFilialFilter();

            $statusFiltro = $request->query('status', '');
            $oficinaId = $request->query('oficina', '');
            $veiculoIds = $this->parseIdsCsv($request->query('veiculos', $request->query('veiculo', '')));

            $model = new VeicularReport();
            $result = $model->manutencoes(
                $filters['data_inicio'],
                $filters['data_fim'],
                $filialWhere,
                $filialParams,
                $filters['filial'],
                $statusFiltro,
                $oficinaId,
                $veiculoIds
            );

            $this->reportResponse($result['details'], $result['totals'], $result['chart']);
        } catch (\Exception $e) {
            Response::json(['success' => false, 'message' => t('modules.relatorios.messages.load_error')], 500);
        }
    }

    /** GET /relatorios/veicular/manutencoes/pdf */
    public function manutencoesPdf(Request $request): void
    {
        if (!$this->checkPermission('relatorios.veicular.manutencoes')) return;
        $filters = $this->parseFilters($request);
        $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
        if ($erro) { Response::html("<h3>{$erro}</h3>"); return; }

        [$filialWhere, $filialParams] = $this->getFilialFilter();
        $model = new VeicularReport();
        $result = $model->manutencoes(
            $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams,
            $filters['filial'],
            $request->query('status', ''),
            $request->query('oficina', ''),
            $this->parseIdsCsv($request->query('veiculos', $request->query('veiculo', '')))
        );

        $this->renderPdf(
            'manutencoes.php',
            t('modules.relatorios.veicular.manutencoes.title'),
            t('modules.relatorios.veicular.manutencoes.description'),
            $result['totals'],
            $result['details'],
            $filters['data_inicio'],
            $filters['data_fim'],
            'L'
        );
    }

    private function parseIdsCsv(string|array|null $value): array
    {
        if (is_array($value)) {
            $parts = $value;
        } else {
            $parts = explode(',', (string) $value);
        }

        $ids = [];
        foreach ($parts as $part) {
            $id = (int) trim((string) $part);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    // =====================================================
    // 3.2 LUCRO POR VEÍCULO
    // =====================================================

    /** GET /pages/relatorios/veicular/lucro-veiculo */
    public function viewLucroVeiculo(Request $request): void
    {
        $html = Template::render('pages.relatorios.veicular.lucro-veiculo');
        Response::html($html);
    }

    /** GET /api/relatorios/veicular/lucro-veiculo */
    public function lucroVeiculo(Request $request): void
    {
        try {
            if (!$this->checkPermission('relatorios.veicular.lucro_veiculo')) return;

            $filters = $this->parseFilters($request);
            $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
            if ($erro) { Response::json(['success' => false, 'message' => $erro], 422); return; }
            if (!$this->validateFilialAccess($filters['filial'])) return;
            $criterio = $this->parseLucroVeiculoCriterio($request);
            if ($criterio === null) {
                Response::json(['success' => false, 'message' => t('modules.relatorios.veicular.lucro_veiculo.criterio_invalido')], 422);
                return;
            }

            [$filialWhere, $filialParams] = $this->getFilialFilter();
            $exibicao = $this->parseLucroVeiculoExibicao($request);

            $model = new VeicularReport();
            $result = $model->lucroVeiculo(
                $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams,
                $filters['filial'], $request->query('grupo', ''), $request->query('veiculo', ''),
                $exibicao, $criterio
            );

            $this->reportResponse($result['details'], $result['totals'], $result['chart']);
        } catch (\Exception $e) {
            Response::json(['success' => false, 'message' => t('modules.relatorios.messages.load_error')], 500);
        }
    }

    /** GET /relatorios/veicular/lucro-veiculo/pdf */
    public function lucroVeiculoPdf(Request $request): void
    {
        if (!$this->checkPermission('relatorios.veicular.lucro_veiculo')) return;
        $filters = $this->parseFilters($request);
        $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
        if ($erro) { Response::html("<h3>{$erro}</h3>"); return; }
        if (!$this->validateFilialAccess($filters['filial'])) return;
        $criterio = $this->parseLucroVeiculoCriterio($request);
        if ($criterio === null) {
            $mensagem = htmlspecialchars(t('modules.relatorios.veicular.lucro_veiculo.criterio_invalido'));
            Response::html("<h3>{$mensagem}</h3>", 422);
            return;
        }

        [$filialWhere, $filialParams] = $this->getFilialFilter();
        $exibicao = $this->parseLucroVeiculoExibicao($request);
        $model = new VeicularReport();
        $result = $model->lucroVeiculo(
            $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams,
            $filters['filial'], $request->query('grupo', ''), $request->query('veiculo', ''),
            $exibicao, $criterio
        );

        $this->renderPdf(
            'lucro-veiculo.php',
            t('modules.relatorios.veicular.lucro_veiculo.title'),
            t('modules.relatorios.veicular.lucro_veiculo.description'),
            $result['totals'], $result['details'],
            $filters['data_inicio'], $filters['data_fim'], 'L',
            ['exibicao' => $exibicao, 'criterio' => $criterio]
        );
    }

    private function parseLucroVeiculoExibicao(Request $request): string
    {
        $exibicao = (string) $request->query('exibicao', 'simples');
        return in_array($exibicao, ['simples', 'detalhado', 'super_detalhado'], true)
            ? $exibicao
            : 'simples';
    }

    private function parseLucroVeiculoCriterio(Request $request): ?string
    {
        $criterio = $request->query('criterio', 'registrado');
        return in_array($criterio, ['registrado', 'caixa'], true) ? $criterio : null;
    }

    // =====================================================
    // 3.3 DESPESAS VEICULAR
    // =====================================================

    /** GET /pages/relatorios/veicular/despesas */
    public function viewDespesas(Request $request): void
    {
        $html = Template::render('pages.relatorios.veicular.despesas');
        Response::html($html);
    }

    /** GET /api/relatorios/veicular/despesas */
    public function despesas(Request $request): void
    {
        try {
            if (!$this->checkPermission('relatorios.veicular.despesas')) return;

            $filters = $this->parseFilters($request);
            $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
            if ($erro) { Response::json(['success' => false, 'message' => $erro], 422); return; }
            if (!$this->validateFilialAccess($filters['filial'])) return;

            [$filialWhere, $filialParams] = $this->getFilialFilter();

            $model = new VeicularReport();
            $result = $model->despesasVeicular(
                $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams,
                $filters['filial'], $request->query('grupo', ''), $request->query('veiculo', '')
            );

            $this->reportResponse($result['details'], $result['totals'], $result['chart']);
        } catch (\Exception $e) {
            Response::json(['success' => false, 'message' => t('modules.relatorios.messages.load_error')], 500);
        }
    }

    /** GET /relatorios/veicular/despesas/pdf */
    public function despesasPdf(Request $request): void
    {
        if (!$this->checkPermission('relatorios.veicular.despesas')) return;
        $filters = $this->parseFilters($request);
        $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
        if ($erro) { Response::html("<h3>{$erro}</h3>"); return; }

        [$filialWhere, $filialParams] = $this->getFilialFilter();
        $model = new VeicularReport();
        $result = $model->despesasVeicular(
            $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams,
            $filters['filial'], $request->query('grupo', ''), $request->query('veiculo', '')
        );

        $this->renderPdf(
            'despesas.php',
            t('modules.relatorios.veicular.despesas.title'),
            t('modules.relatorios.veicular.despesas.description'),
            $result['totals'], $result['details'],
            $filters['data_inicio'], $filters['data_fim'], 'L'
        );
    }

    // =====================================================
    // 3.4 VEÍCULO/CLIENTE
    // =====================================================

    /** GET /pages/relatorios/veicular/veiculo-cliente */
    public function viewVeiculoCliente(Request $request): void
    {
        $html = Template::render('pages.relatorios.veicular.veiculo-cliente');
        Response::html($html);
    }

    /** GET /api/relatorios/veicular/veiculo-cliente */
    public function veiculoCliente(Request $request): void
    {
        try {
            if (!$this->checkPermission('relatorios.veicular.veiculo_cliente')) return;

            $filters = $this->parseFilters($request);
            $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
            if ($erro) { Response::json(['success' => false, 'message' => $erro], 422); return; }
            if (!$this->validateFilialAccess($filters['filial'])) return;

            [$filialWhere, $filialParams] = $this->getFilialFilter();

            $model = new VeicularReport();
            $result = $model->veiculoCliente(
                $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams,
                $filters['filial'],
                $request->query('grupo', ''),
                $request->query('veiculo', ''),
                $request->query('cliente', ''),
                $request->query('status', '')
            );

            $this->reportResponse($result['details'], $result['totals'], $result['chart']);
        } catch (\Exception $e) {
            Response::json(['success' => false, 'message' => t('modules.relatorios.messages.load_error')], 500);
        }
    }

    /** GET /relatorios/veicular/veiculo-cliente/pdf */
    public function veiculoClientePdf(Request $request): void
    {
        if (!$this->checkPermission('relatorios.veicular.veiculo_cliente')) return;
        $filters = $this->parseFilters($request);
        $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
        if ($erro) { Response::html("<h3>{$erro}</h3>"); return; }

        [$filialWhere, $filialParams] = $this->getFilialFilter();
        $model = new VeicularReport();
        $result = $model->veiculoCliente(
            $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams,
            $filters['filial'],
            $request->query('grupo', ''),
            $request->query('veiculo', ''),
            $request->query('cliente', ''),
            $request->query('status', '')
        );

        $this->renderPdf(
            'veiculo-cliente.php',
            t('modules.relatorios.veicular.veiculo_cliente.title'),
            t('modules.relatorios.veicular.veiculo_cliente.description'),
            $result['totals'], $result['details'],
            $filters['data_inicio'], $filters['data_fim'], 'L'
        );
    }

    // =====================================================
    // 3.5 LICENCIAMENTO
    // =====================================================

    /** GET /pages/relatorios/veicular/licenciamento */
    public function viewLicenciamento(Request $request): void
    {
        $html = Template::render('pages.relatorios.veicular.licenciamento');
        Response::html($html);
    }

    /** GET /api/relatorios/veicular/licenciamento */
    public function licenciamento(Request $request): void
    {
        try {
            if (!$this->checkPermission('relatorios.veicular.licenciamento')) return;

            $filters = $this->parseFilters($request);
            $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
            if ($erro) { Response::json(['success' => false, 'message' => $erro], 422); return; }
            if (!$this->validateFilialAccess($filters['filial'])) return;

            [$filialWhere, $filialParams] = $this->getFilialFilter();

            $model = new VeicularReport();
            $result = $model->licenciamento(
                $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams,
                $filters['filial'],
                $request->query('grupo', ''),
                $request->query('status', '')
            );

            $this->reportResponse($result['details'], $result['totals'], $result['chart']);
        } catch (\Exception $e) {
            Response::json(['success' => false, 'message' => t('modules.relatorios.messages.load_error')], 500);
        }
    }

    /** GET /relatorios/veicular/licenciamento/pdf */
    public function licenciamentoPdf(Request $request): void
    {
        if (!$this->checkPermission('relatorios.veicular.licenciamento')) return;
        $filters = $this->parseFilters($request);
        $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
        if ($erro) { Response::html("<h3>{$erro}</h3>"); return; }

        [$filialWhere, $filialParams] = $this->getFilialFilter();
        $model = new VeicularReport();
        $result = $model->licenciamento(
            $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams,
            $filters['filial'], $request->query('grupo', ''), $request->query('status', '')
        );

        $this->renderPdf(
            'licenciamento.php',
            t('modules.relatorios.veicular.licenciamento.title'),
            t('modules.relatorios.veicular.licenciamento.description'),
            $result['totals'], $result['details'],
            $filters['data_inicio'], $filters['data_fim'], 'L'
        );
    }

    // =====================================================
    // 3.6 DISPONIBILIDADE
    // =====================================================

    /** GET /pages/relatorios/veicular/disponibilidade */
    public function viewDisponibilidade(Request $request): void
    {
        $html = Template::render('pages.relatorios.veicular.disponibilidade', [
            'disponibilidadeOptions' => VeicularReport::opcoesDisponibilidade(),
        ]);
        Response::html($html);
    }

    /** GET /api/relatorios/veicular/disponibilidade */
    public function disponibilidade(Request $request): void
    {
        try {
            if (!$this->checkPermission('relatorios.veicular.disponibilidade')) return;

            $filialId = $request->query('filial', '');
            if (!$this->validateFilialAccess($filialId)) return;

            [$filialWhere, $filialParams] = $this->getFilialFilter();

            $disponibilidades = $this->parseDisponibilidades($request->query('disponibilidades', ''));
            $model = new VeicularReport();
            $result = $model->disponibilidade(
                $filialWhere, $filialParams, $filialId, $request->query('grupo', ''), $disponibilidades
            );

            $this->reportResponse($result['details'], $result['totals'], $result['chart']);
        } catch (\InvalidArgumentException $e) {
            Response::json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            Response::json(['success' => false, 'message' => t('modules.relatorios.messages.load_error')], 500);
        }
    }

    /** GET /relatorios/veicular/disponibilidade/pdf */
    public function disponibilidadePdf(Request $request): void
    {
        if (!$this->checkPermission('relatorios.veicular.disponibilidade')) return;
        $filialId = $request->query('filial', '');
        if (!$this->validateFilialAccess($filialId)) return;
        try {
            $disponibilidades = $this->parseDisponibilidades($request->query('disponibilidades', ''));
        } catch (\InvalidArgumentException $e) {
            Response::html('<h3>' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</h3>', 422);
            return;
        }
        [$filialWhere, $filialParams] = $this->getFilialFilter();

        $model = new VeicularReport();
        $result = $model->disponibilidade(
            $filialWhere, $filialParams, $filialId, $request->query('grupo', ''), $disponibilidades
        );

        // Disponibilidade não usa período — passa data atual nos dois lados pro header
        $hoje = today();
        $this->renderPdf(
            'disponibilidade.php',
            t('modules.relatorios.veicular.disponibilidade.title'),
            t('modules.relatorios.veicular.disponibilidade.description'),
            $result['totals'], $result['details'],
            $hoje, $hoje, 'P', [
                'disponibilidadesSelecionadas' => $disponibilidades,
                'disponibilidadeOptions' => VeicularReport::opcoesDisponibilidade(),
            ]
        );
    }

    private function parseDisponibilidades(mixed $value): array
    {
        $message = t('modules.relatorios.veicular.disponibilidade.invalid_filter');
        if (!is_string($value)) {
            throw new \InvalidArgumentException($message);
        }
        if (trim($value) === '') return [];

        $values = array_values(array_unique(array_map('trim', explode(',', $value))));
        if (array_diff($values, array_keys(VeicularReport::opcoesDisponibilidade())) !== []) {
            throw new \InvalidArgumentException($message);
        }
        return $values;
    }

    // =====================================================
    // 3.7 TAXA DE OCUPAÇÃO POR GRUPO
    // =====================================================

    /** GET /pages/relatorios/veicular/ocupacao-grupo */
    public function viewOcupacaoGrupo(Request $request): void
    {
        $html = Template::render('pages.relatorios.veicular.ocupacao-grupo');
        Response::html($html);
    }

    /** GET /api/relatorios/veicular/ocupacao-grupo */
    public function ocupacaoGrupo(Request $request): void
    {
        try {
            if (!$this->checkPermission('relatorios.veicular.ocupacao_grupo')) return;

            $filters = $this->parseFilters($request);
            $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
            if ($erro) { Response::json(['success' => false, 'message' => $erro], 422); return; }
            if (!$this->validateFilialAccess($filters['filial'])) return;

            [$filialWhere, $filialParams] = $this->getFilialFilter();

            $model = new VeicularReport();
            $result = $model->ocupacaoPorGrupo(
                $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams, $filters['filial']
            );

            $this->reportResponse($result['details'], $result['totals'], $result['chart']);
        } catch (\Exception $e) {
            Response::json(['success' => false, 'message' => t('modules.relatorios.messages.load_error')], 500);
        }
    }

    /** GET /relatorios/veicular/ocupacao-grupo/pdf */
    public function ocupacaoGrupoPdf(Request $request): void
    {
        if (!$this->checkPermission('relatorios.veicular.ocupacao_grupo')) return;
        $filters = $this->parseFilters($request);
        $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
        if ($erro) { Response::html("<h3>{$erro}</h3>"); return; }

        [$filialWhere, $filialParams] = $this->getFilialFilter();
        $model = new VeicularReport();
        $result = $model->ocupacaoPorGrupo(
            $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams, $filters['filial']
        );

        $this->renderPdf(
            'ocupacao-grupo.php',
            t('modules.relatorios.veicular.ocupacao_grupo.title'),
            t('modules.relatorios.veicular.ocupacao_grupo.description'),
            $result['totals'], $result['details'],
            $filters['data_inicio'], $filters['data_fim'], 'L'
        );
    }

    // =====================================================
    // 3.8 DEPRECIAÇÃO DE FROTA
    // =====================================================

    /** GET /pages/relatorios/veicular/depreciacao */
    public function viewDepreciacao(Request $request): void
    {
        $html = Template::render('pages.relatorios.veicular.depreciacao');
        Response::html($html);
    }

    /** GET /api/relatorios/veicular/depreciacao */
    public function depreciacao(Request $request): void
    {
        try {
            if (!$this->checkPermission('relatorios.veicular.depreciacao')) return;

            $filters = $this->parseFilters($request);
            $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
            if ($erro) { Response::json(['success' => false, 'message' => $erro], 422); return; }
            if (!$this->validateFilialAccess($filters['filial'])) return;

            [$filialWhere, $filialParams] = $this->getFilialFilter();
            $model = new VeicularReport();
            $result = $model->depreciacao(
                $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams,
                $filters['filial'], $request->query('grupo', ''), $request->query('veiculo', '')
            );
            $this->reportResponse($result['details'], $result['totals'], $result['chart']);
        } catch (\Exception $e) {
            Response::json(['success' => false, 'message' => t('modules.relatorios.messages.load_error')], 500);
        }
    }

    /** GET /relatorios/veicular/depreciacao/pdf */
    public function depreciacaoPdf(Request $request): void
    {
        if (!$this->checkPermission('relatorios.veicular.depreciacao')) return;
        $filters = $this->parseFilters($request);
        $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
        if ($erro) { Response::html("<h3>{$erro}</h3>"); return; }

        [$filialWhere, $filialParams] = $this->getFilialFilter();
        $model = new VeicularReport();
        $result = $model->depreciacao(
            $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams,
            $filters['filial'], $request->query('grupo', ''), $request->query('veiculo', '')
        );
        $this->renderPdf('depreciacao.php', t('modules.relatorios.veicular.depreciacao.title'), t('modules.relatorios.veicular.depreciacao.description'), $result['totals'], $result['details'], $filters['data_inicio'], $filters['data_fim'], 'L');
    }

    // =====================================================
    // 3.9 TEMPO MÉDIO PARADO
    // =====================================================

    /** GET /pages/relatorios/veicular/tempo-parado */
    public function viewTempoParado(Request $request): void
    {
        $html = Template::render('pages.relatorios.veicular.tempo-parado');
        Response::html($html);
    }

    /** GET /api/relatorios/veicular/tempo-parado */
    public function tempoParado(Request $request): void
    {
        try {
            if (!$this->checkPermission('relatorios.veicular.tempo_parado')) return;

            $filters = $this->parseFilters($request);
            $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
            if ($erro) { Response::json(['success' => false, 'message' => $erro], 422); return; }
            if (!$this->validateFilialAccess($filters['filial'])) return;

            [$filialWhere, $filialParams] = $this->getFilialFilter();
            $model = new VeicularReport();
            $result = $model->tempoParado(
                $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams,
                $filters['filial'], $request->query('grupo', ''), $request->query('veiculo', '')
            );
            $this->reportResponse($result['details'], $result['totals'], $result['chart']);
        } catch (\Exception $e) {
            Response::json(['success' => false, 'message' => t('modules.relatorios.messages.load_error')], 500);
        }
    }

    /** GET /relatorios/veicular/tempo-parado/pdf */
    public function tempoParadoPdf(Request $request): void
    {
        if (!$this->checkPermission('relatorios.veicular.tempo_parado')) return;
        $filters = $this->parseFilters($request);
        $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
        if ($erro) { Response::html("<h3>{$erro}</h3>"); return; }

        [$filialWhere, $filialParams] = $this->getFilialFilter();
        $model = new VeicularReport();
        $result = $model->tempoParado(
            $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams,
            $filters['filial'], $request->query('grupo', ''), $request->query('veiculo', '')
        );
        $this->renderPdf('tempo-parado.php', t('modules.relatorios.veicular.tempo_parado.title'), t('modules.relatorios.veicular.tempo_parado.description'), $result['totals'], $result['details'], $filters['data_inicio'], $filters['data_fim'], 'L');
    }

    // =====================================================
    // 3.10 QUILOMETRAGEM MÉDIA
    // =====================================================

    /** GET /pages/relatorios/veicular/quilometragem-media */
    public function viewQuilometragemMedia(Request $request): void
    {
        $html = Template::render('pages.relatorios.veicular.quilometragem-media');
        Response::html($html);
    }

    /** GET /api/relatorios/veicular/quilometragem-media */
    public function quilometragemMedia(Request $request): void
    {
        try {
            if (!$this->checkPermission('relatorios.veicular.quilometragem_media')) return;

            $filters = $this->parseFilters($request);
            $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
            if ($erro) { Response::json(['success' => false, 'message' => $erro], 422); return; }
            if (!$this->validateFilialAccess($filters['filial'])) return;

            [$locacaoFilialWhere, $locacaoFilialParams] = FilialHelper::whereLocacoes('l');
            [$contratoFilialWhere, $contratoFilialParams] = FilialHelper::whereContratos('c');
            $model = new VeicularReport();
            $result = $model->quilometragemMedia(
                $filters['data_inicio'], $filters['data_fim'],
                $locacaoFilialWhere, $locacaoFilialParams,
                $contratoFilialWhere, $contratoFilialParams,
                $filters['filial'], $request->query('grupo', ''), $request->query('veiculo', '')
            );
            $this->reportResponse($result['details'], $result['totals'], $result['chart']);
        } catch (\Exception $e) {
            Response::json(['success' => false, 'message' => t('modules.relatorios.messages.load_error')], 500);
        }
    }

    /** GET /relatorios/veicular/quilometragem-media/pdf */
    public function quilometragemMediaPdf(Request $request): void
    {
        if (!$this->checkPermission('relatorios.veicular.quilometragem_media')) return;
        $filters = $this->parseFilters($request);
        $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
        if ($erro) { Response::html("<h3>{$erro}</h3>"); return; }
        if (!$this->validateFilialAccess($filters['filial'])) return;

        [$locacaoFilialWhere, $locacaoFilialParams] = FilialHelper::whereLocacoes('l');
        [$contratoFilialWhere, $contratoFilialParams] = FilialHelper::whereContratos('c');
        $model = new VeicularReport();
        $result = $model->quilometragemMedia(
            $filters['data_inicio'], $filters['data_fim'],
            $locacaoFilialWhere, $locacaoFilialParams,
            $contratoFilialWhere, $contratoFilialParams,
            $filters['filial'], $request->query('grupo', ''), $request->query('veiculo', '')
        );
        $this->renderPdf('quilometragem-media.php', t('modules.relatorios.veicular.quilometragem_media.title'), t('modules.relatorios.veicular.quilometragem_media.description'), $result['totals'], $result['details'], $filters['data_inicio'], $filters['data_fim'], 'L');
    }

    // =====================================================
    // EVOLUCAO DA QUILOMETRAGEM
    // =====================================================

    public function viewHistoricoOdometros(Request $request): void
    {
        if (!$this->checkPermission('relatorios.veicular.historico_odometros')) return;
        Response::html(Template::render('pages.relatorios.veicular.historico-odometros'));
    }

    /** Datas são opcionais neste relatório, inclusive intervalos abertos. */
    protected function filtrosHistoricoOdometros(Request $request): array
    {
        $filters = [];
        foreach (['data_inicio', 'data_fim', 'filial', 'grupo', 'veiculo', 'cliente', 'contrato'] as $key) {
            $value = $request->query($key, '');
            if (!is_string($value) && !is_int($value)) throw new \InvalidArgumentException();
            $value = trim((string) $value);
            if ($value !== '') {
                if (str_starts_with($key, 'data_')) {
                    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts)
                        || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) throw new \InvalidArgumentException();
                } elseif (!ctype_digit($value) || (int) $value < 1 || strlen($value) > 10 || (int) $value > 4294967295) {
                    throw new \InvalidArgumentException();
                }
            }
            $filters[$key] = $value;
        }
        if ($filters['data_inicio'] !== '' && $filters['data_fim'] !== '' && $filters['data_inicio'] > $filters['data_fim']) throw new \InvalidArgumentException();
        return $filters;
    }

    public function historicoOdometros(Request $request): void
    {
        $this->responderHistoricoOdometros($request, false);
    }

    public function historicoOdometrosPdf(Request $request): void
    {
        $this->responderHistoricoOdometros($request, true);
    }

    private function responderHistoricoOdometros(Request $request, bool $pdf): void
    {
        if (!$this->checkPermission('relatorios.veicular.historico_odometros')) return;
        try {
            $filters = $this->filtrosHistoricoOdometros($request);
            if (!$this->validateFilialAccess($filters['filial'])) return;
            $page = filter_var($request->query('page', 1), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $perPage = filter_var($request->query('per_page', 50), FILTER_VALIDATE_INT);
            if ($page === false || !in_array($perPage, [10, 20, 30, 50], true)) throw new \InvalidArgumentException();
            [$where, $params] = FilialHelper::whereContratos('c');
            $result = (new VeicularReport())->historicoOdometros($filters, $where, $params, $page, $perPage, $pdf);
            if (!$pdf) {
                $this->reportPaginatedResponse($result['details'], $result['totals'], $result['page'], $result['perPage'], $result['totals']['registros']);
                return;
            }
            $this->renderPdf('historico-odometros.php', t('modules.relatorios.veicular.historico_odometros.title'),
                t('modules.relatorios.veicular.historico_odometros.description'), $result['totals'], $result['details'],
                $filters['data_inicio'], $filters['data_fim'], 'L');
        } catch (\InvalidArgumentException $e) {
            $message = t('modules.relatorios.veicular.historico_odometros.invalid_filters');
            if ($pdf) Response::html('<p>' . htmlspecialchars($message) . '</p>', 422);
            else Response::json(['success' => false, 'message' => $message], 422);
        } catch (\Throwable $e) {
            error_log('historico-odometros: ' . $e->getMessage());
            $message = t('modules.relatorios.messages.load_error');
            if ($pdf) Response::html('<p>' . htmlspecialchars($message) . '</p>', 500);
            else Response::json(['success' => false, 'message' => $message], 500);
        }
    }

    /** GET /pages/relatorios/veicular/evolucao-quilometragem */
    public function viewEvolucaoQuilometragem(Request $request): void
    {
        $html = Template::render('pages.relatorios.veicular.evolucao-quilometragem');
        Response::html($html);
    }

    /** GET /api/relatorios/veicular/evolucao-quilometragem */
    public function evolucaoQuilometragem(Request $request): void
    {
        try {
            if (!$this->checkPermission('relatorios.veicular.evolucao_quilometragem')) return;

            $filters = $this->parseFilters($request);
            $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
            if ($erro) { Response::json(['success' => false, 'message' => $erro], 422); return; }
            if (!$this->validateFilialAccess($filters['filial'])) return;

            $granularidade = (string) $request->query('granularidade', 'dia');
            if (!in_array($granularidade, ['dia', 'semana', 'mes', 'ano'], true)) {
                Response::json([
                    'success' => false,
                    'message' => t('modules.relatorios.veicular.evolucao_quilometragem.invalid_granularity'),
                ], 422);
                return;
            }

            [$locacaoFilialWhere, $locacaoFilialParams] = FilialHelper::whereLocacoes('l');
            [$contratoFilialWhere, $contratoFilialParams] = FilialHelper::whereContratos('c');
            $model = new VeicularReport();
            $result = $model->evolucaoQuilometragem(
                $filters['data_inicio'],
                $filters['data_fim'],
                $locacaoFilialWhere,
                $locacaoFilialParams,
                $contratoFilialWhere,
                $contratoFilialParams,
                $filters['filial'],
                $request->query('grupo', ''),
                $request->query('veiculo', ''),
                $granularidade
            );
            $this->reportResponse($result['details'], $result['totals'], $result['chart']);
        } catch (\Exception $e) {
            Response::json(['success' => false, 'message' => t('modules.relatorios.messages.load_error')], 500);
        }
    }

    /** GET /relatorios/veicular/evolucao-quilometragem/pdf */
    public function evolucaoQuilometragemPdf(Request $request): void
    {
        if (!$this->checkPermission('relatorios.veicular.evolucao_quilometragem')) return;

        $filters = $this->parseFilters($request);
        $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
        if ($erro) { Response::html("<h3>{$erro}</h3>"); return; }
        if (!$this->validateFilialAccess($filters['filial'])) return;

        $granularidade = (string) $request->query('granularidade', 'dia');
        if (!in_array($granularidade, ['dia', 'semana', 'mes', 'ano'], true)) {
            Response::html('<h3>' . t('modules.relatorios.veicular.evolucao_quilometragem.invalid_granularity') . '</h3>');
            return;
        }

        [$locacaoFilialWhere, $locacaoFilialParams] = FilialHelper::whereLocacoes('l');
        [$contratoFilialWhere, $contratoFilialParams] = FilialHelper::whereContratos('c');
        $model = new VeicularReport();
        $result = $model->evolucaoQuilometragem(
            $filters['data_inicio'],
            $filters['data_fim'],
            $locacaoFilialWhere,
            $locacaoFilialParams,
            $contratoFilialWhere,
            $contratoFilialParams,
            $filters['filial'],
            $request->query('grupo', ''),
            $request->query('veiculo', ''),
            $granularidade
        );

        $this->renderPdf(
            'evolucao-quilometragem.php',
            t('modules.relatorios.veicular.evolucao_quilometragem.title'),
            t('modules.relatorios.veicular.evolucao_quilometragem.description'),
            $result['totals'],
            $result['details'],
            $filters['data_inicio'],
            $filters['data_fim'],
            'L'
        );
    }

    // =====================================================
    // 3.11 TCO
    // =====================================================

    /** GET /pages/relatorios/veicular/tco */
    public function viewTco(Request $request): void
    {
        $html = Template::render('pages.relatorios.veicular.tco');
        Response::html($html);
    }

    /** GET /api/relatorios/veicular/tco */
    public function tco(Request $request): void
    {
        try {
            if (!$this->checkPermission('relatorios.veicular.tco')) return;

            $filters = $this->parseFilters($request);
            $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
            if ($erro) { Response::json(['success' => false, 'message' => $erro], 422); return; }
            if (!$this->validateFilialAccess($filters['filial'])) return;

            [$filialWhere, $filialParams] = $this->getFilialFilter();
            [$locacaoFilialWhere, $locacaoFilialParams] = FilialHelper::whereLocacoes('l');
            [$contratoFilialWhere, $contratoFilialParams] = FilialHelper::whereContratos('c');
            $model = new VeicularReport();
            $result = $model->tco(
                $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams,
                $locacaoFilialWhere, $locacaoFilialParams,
                $contratoFilialWhere, $contratoFilialParams,
                $filters['filial'], $request->query('grupo', ''), $request->query('veiculo', '')
            );
            $this->reportResponse($result['details'], $result['totals'], $result['chart']);
        } catch (\Exception $e) {
            Response::json(['success' => false, 'message' => t('modules.relatorios.messages.load_error')], 500);
        }
    }

    /** GET /relatorios/veicular/tco/pdf */
    public function tcoPdf(Request $request): void
    {
        if (!$this->checkPermission('relatorios.veicular.tco')) return;
        $filters = $this->parseFilters($request);
        $erro = $this->validatePeriodo($filters['data_inicio'], $filters['data_fim']);
        if ($erro) { Response::html("<h3>{$erro}</h3>"); return; }

        [$filialWhere, $filialParams] = $this->getFilialFilter();
        [$locacaoFilialWhere, $locacaoFilialParams] = FilialHelper::whereLocacoes('l');
        [$contratoFilialWhere, $contratoFilialParams] = FilialHelper::whereContratos('c');
        $model = new VeicularReport();
        $result = $model->tco(
            $filters['data_inicio'], $filters['data_fim'], $filialWhere, $filialParams,
            $locacaoFilialWhere, $locacaoFilialParams,
            $contratoFilialWhere, $contratoFilialParams,
            $filters['filial'], $request->query('grupo', ''), $request->query('veiculo', '')
        );
        $this->renderPdf('tco.php', t('modules.relatorios.veicular.tco.title'), t('modules.relatorios.veicular.tco.description'), $result['totals'], $result['details'], $filters['data_inicio'], $filters['data_fim'], 'L');
    }

    // =====================================================
    // PDF HELPER
    // =====================================================

    /**
     * Renderiza o template PDF de um relatório veicular.
     *
     * Usa output buffering para capturar o HTML do template (não Blade)
     * e envia para o mPDF pelo helper compartilhado de relatorios.
     */
    private function renderPdf(
        string $templateFile,
        string $titulo,
        string $descricao,
        array $totals,
        array $details,
        string $dataInicio,
        string $dataFim,
        string $orientation = 'P',
        array $viewData = []
    ): void {
        $user = Auth::user();
        $empresa = $this->resolveReportPdfCompany($user);
        $usuario = $user['nome'] ?? '';

        ob_start();
        extract($viewData, EXTR_SKIP);
        $viewPath = __DIR__ . '/../../Views/pages/relatorios/imprimir/veicular/' . $templateFile;
        include $viewPath;
        $html = ob_get_clean();

        $this->outputReportPdf($html, 'relatorio.pdf', [
            'orientation' => $orientation,
        ], 'veicular/' . $templateFile);
    }
}
