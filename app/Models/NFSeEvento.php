<?php

namespace App\Models;

use App\Config\NFSe as NFSeConfig;

/**
 * Model NFSeEvento
 *
 * Log de eventos/auditoria das NFS-e.
 * Cada operacao (emissao, cancelamento, consulta, erro, reenvio) gera um registro.
 */
class NFSeEvento extends Model
{
    private const TIPO_REENVIO_MANUAL = 'reenvio_manual';
    private const CODIGO_LIMITE_TECNICO = 'LIMITE_TECNICO';
    private const CODIGO_CORRECAO_ENDERECO_XSD = 'CORRECAO_ENDERECO_XSD';
    public const CODIGO_CORRECAO_HORARIO_DPS = 'CORRECAO_HORARIO_DPS';

    /**
     * Registra um evento para uma NFS-e
     */
    public function registrar(
        int $idNfse,
        string $tipoEvento,
        ?string $codigoRetorno = null,
        ?string $mensagem = null,
        ?string $xmlEvento = null
    ): int {
        return $this->qb
            ->table('nfse_eventos')
            ->withoutChave()
            ->insert([
                'id_nfse' => $idNfse,
                'tipo_evento' => $tipoEvento,
                'codigo_retorno' => $codigoRetorno,
                'mensagem' => $mensagem,
                'xml_evento' => $xmlEvento,
            ]);
    }

    /**
     * Lista eventos de uma NFS-e em ordem cronologica
     */
    public function listarPorNfse(int $idNfse): array
    {
        return $this->qb
            ->table('nfse_eventos')
            ->withoutChave()
            ->where('id_nfse', '=', $idNfse)
            ->orderBy('created_at', 'DESC')
            ->get();
    }

    /**
     * Reserva atomicamente a excecao manual de reenvio para uma NFS-e do tenant.
     */
    public function reservarTentativaExtraManual(int $idNfse, string $chave, string $mensagem): bool
    {
        return $this->reservarExcecaoManual(
            $idNfse,
            $chave,
            self::CODIGO_LIMITE_TECNICO,
            NFSeConfig::MAX_ENVIOS_EXTRAS_MANUAIS,
            $mensagem
        );
    }

    /**
     * Reserva uma recuperacao auditada para o defeito historico do endereco XSD.
     */
    public function reservarRecuperacaoEnderecoXsd(int $idNfse, string $chave, string $mensagem): bool
    {
        return $this->reservarExcecaoManual(
            $idNfse,
            $chave,
            self::CODIGO_CORRECAO_ENDERECO_XSD,
            NFSeConfig::MAX_RECUPERACOES_ENDERECO_XSD,
            $mensagem
        );
    }

    /**
     * Revalida e prepara o envio da DPS enquanto a nota do tenant está bloqueada.
     */
    public function reservarRecuperacaoHorario(int $idNfse, string $chave, callable $prepararEnvio): bool
    {
        return $this->reservarExcecaoManual(
            $idNfse,
            $chave,
            self::CODIGO_CORRECAO_HORARIO_DPS,
            1,
            'Recuperação única após correção do horário de emissão da DPS rejeitada com E0008.',
            $prepararEnvio
        );
    }

    private function reservarExcecaoManual(
        int $idNfse,
        string $chave,
        string $codigoRetorno,
        int $limite,
        string $mensagem,
        ?callable $prepararEnvio = null
    ): bool
    {
        $mysqli = $this->getMysqli();
        $mysqli->begin_transaction();

        try {
            $stmtNfse = $mysqli->prepare(
                'SELECT id, status, tipo_emissao, codigo_rejeicao, id_financeiro, chave_acesso, protocolo, tentativas_envio'
                . ' FROM nfse WHERE id = ? AND chave = ? FOR UPDATE'
            );
            $stmtNfse->bind_param('is', $idNfse, $chave);
            $stmtNfse->execute();
            $nota = $stmtNfse->get_result()->fetch_assoc();
            $stmtNfse->close();

            if (!$nota) {
                $mysqli->rollback();
                return false;
            }

            $stmtContagem = $mysqli->prepare(
                'SELECT COUNT(*) AS total FROM nfse_eventos'
                . ' WHERE id_nfse = ? AND tipo_evento = ? AND codigo_retorno = ?'
            );
            $tipoEvento = self::TIPO_REENVIO_MANUAL;
            $stmtContagem->bind_param('iss', $idNfse, $tipoEvento, $codigoRetorno);
            $stmtContagem->execute();
            $total = (int) ($stmtContagem->get_result()->fetch_assoc()['total'] ?? 0);
            $stmtContagem->close();

            if ($total >= $limite || ($prepararEnvio !== null && !$prepararEnvio($nota))) {
                $mysqli->rollback();
                return false;
            }

            $stmtEvento = $mysqli->prepare(
                'INSERT INTO nfse_eventos (id_nfse, tipo_evento, codigo_retorno, mensagem)'
                . ' VALUES (?, ?, ?, ?)'
            );
            $stmtEvento->bind_param('isss', $idNfse, $tipoEvento, $codigoRetorno, $mensagem);
            $stmtEvento->execute();
            $stmtEvento->close();

            $mysqli->commit();
            return true;
        } catch (\Throwable $e) {
            $mysqli->rollback();
            throw $e;
        }
    }
}
