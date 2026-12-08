<?php

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\NFSe as NFSeConfig;
use App\Services\NFSe\NFSeErros;
use App\Services\NFSe\NFSeService;
use App\Models\NFSeEvento;

class FakeNFSeEventoTentativaExtra extends NFSeEvento
{
    public function __construct(private array $eventos = [])
    {
    }

    public function listarPorNfse(int $idNfse): array
    {
        return $this->eventos;
    }
}

function assertBoolSame(bool $expected, bool $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message);
    }
}

if (NFSeConfig::MAX_ENVIOS !== 5
    || NFSeConfig::MAX_ENVIOS_EXTRAS_MANUAIS !== 1
    || NFSeConfig::MAX_RECUPERACOES_ENDERECO_XSD !== 1) {
    throw new RuntimeException('A politica deve permitir cinco envios regulares e uma unica excecao manual.');
}

$service = (new ReflectionClass(NFSeService::class))->newInstanceWithoutConstructor();
$eventoProperty = new ReflectionProperty(NFSeService::class, 'eventoModel');
$eventoProperty->setAccessible(true);
$eventoProperty->setValue($service, new FakeNFSeEventoTentativaExtra());

$method = new ReflectionMethod(NFSeService::class, 'permiteTentativaExtraManual');
$method->setAccessible(true);
$recuperacaoEndereco = new ReflectionMethod(NFSeService::class, 'permiteRecuperacaoEnderecoXsd');
$recuperacaoEndereco->setAccessible(true);
$recuperacaoHorario = new ReflectionMethod(NFSeService::class, 'permiteRecuperacaoHorario');

$base = [
    'id' => 456,
    'codigo_rejeicao' => 'XML_INVALIDO',
    'id_financeiro' => 123,
    'motivo_rejeicao' => "Falha no esquema XML do DF-e. List of possible elements expected: 'cLocalidadeIncid'. Código: E1235",
];

$rejeicaoHorario = $base;
$rejeicaoHorario['tipo_emissao'] = 'nacional';
$rejeicaoHorario['status'] = 'rejeitada';
$rejeicaoHorario['tentativas_envio'] = NFSeConfig::MAX_ENVIOS + NFSeConfig::MAX_ENVIOS_EXTRAS_MANUAIS;
$rejeicaoHorario['motivo_rejeicao'] = 'A data de emissão da DPS não pode ser posterior à data do seu processamento.';
$erroHorario = ['id' => 13, 'tipo_evento' => 'erro', 'codigo_retorno' => 'E0008'];
$extraHorario = ['id' => 12, 'tipo_evento' => 'reenvio_manual', 'codigo_retorno' => 'LIMITE_TECNICO'];
$eventoProperty->setValue($service, new FakeNFSeEventoTentativaExtra([$extraHorario, $erroHorario]));
assertBoolSame(true, $recuperacaoHorario->invoke($service, $rejeicaoHorario), 'E0008 legado após a tentativa extra permite recuperação do horário.');
foreach ([
    ['tipo_emissao' => 'betha'], ['status' => 'autorizada'], ['codigo_rejeicao' => 'E0008'],
    ['id_financeiro' => null], ['chave_acesso' => '123'], ['protocolo' => '123'],
    ['tentativas_envio' => NFSeConfig::MAX_ENVIOS],
] as $campos) {
    assertBoolSame(false, $recuperacaoHorario->invoke($service, array_replace($rejeicaoHorario, $campos)), 'A recuperação tem de respeitar o estado e o histórico da nota.');
}
$eventoProperty->setValue($service, new FakeNFSeEventoTentativaExtra([$erroHorario]));
assertBoolSame(false, $recuperacaoHorario->invoke($service, $rejeicaoHorario), 'A recuperação exige que a tentativa técnica já tenha sido utilizada.');
$eventoProperty->setValue($service, new FakeNFSeEventoTentativaExtra([$extraHorario, $erroHorario, [
    'id' => 14, 'tipo_evento' => 'erro_configuracao', 'codigo_retorno' => 'E0160',
]]));
assertBoolSame(false, $recuperacaoHorario->invoke($service, $rejeicaoHorario), 'O erro E0008 tem de ser a última rejeição.');
$eventoProperty->setValue($service, new FakeNFSeEventoTentativaExtra([$extraHorario, $erroHorario, [
    'id' => 14, 'tipo_evento' => 'reenvio_manual', 'codigo_retorno' => NFSeEvento::CODIGO_CORRECAO_HORARIO_DPS,
]]));
assertBoolSame(false, $recuperacaoHorario->invoke($service, $rejeicaoHorario), 'A recuperação do horário só pode ser usada uma vez.');
assertBoolSame(true, NFSeErros::mapearErroRetorno('E0008', '', true) === 'E0008', 'O emissor Nacional preserva o código E0008.');
assertBoolSame(true, NFSeErros::mapearErroRetorno('E0008') === 'XML_INVALIDO', 'Os demais emissores mantêm a classificação existente.');
assertBoolSame(false, NFSeErros::isRecuperavel('E0008'), 'O cron mantém a política de reenvio anterior.');
$eventoProperty->setValue($service, new FakeNFSeEventoTentativaExtra());
assertBoolSame(true, $method->invoke($service, array_replace($rejeicaoHorario, ['codigo_rejeicao' => 'E0008'])), 'Um novo E0008 é elegível para a tentativa técnica manual regular.');

assertBoolSame(true, $method->invoke($service, $base), 'Erro Betha cLocalidadeIncid deve liberar tentativa extra manual.');

$semFinanceiro = $base;
$semFinanceiro['id_financeiro'] = null;
assertBoolSame(false, $method->invoke($service, $semFinanceiro), 'Sem financeiro vinculado nao deve liberar tentativa extra.');

$codigoDiferente = $base;
$codigoDiferente['codigo_rejeicao'] = 'ERRO_DESCONHECIDO';
assertBoolSame(true, $method->invoke($service, $codigoDiferente), 'Erro tecnico de XML deve liberar tentativa extra mesmo se o ultimo codigo foi sobrescrito.');

$erroNaoTecnico = $base;
$erroNaoTecnico['codigo_rejeicao'] = 'ERRO_DESCONHECIDO';
$erroNaoTecnico['motivo_rejeicao'] = 'Cliente sem email cadastrado.';
assertBoolSame(false, $method->invoke($service, $erroNaoTecnico), 'Erro nao tecnico nao deve liberar tentativa extra.');

$eventoProperty->setValue($service, new FakeNFSeEventoTentativaExtra([
    [
        'tipo_evento' => 'reenvio_manual',
        'codigo_retorno' => 'LIMITE_TECNICO',
        'mensagem' => 'Tentativa manual extra liberada após correção técnica do XML/data fiscal.',
    ],
]));
assertBoolSame(false, $method->invoke($service, $base), 'A tentativa extra manual deve ser liberada uma unica vez.');

$eventoProperty->setValue($service, new FakeNFSeEventoTentativaExtra([
    [
        'tipo_evento' => 'erro',
        'codigo_retorno' => 'E1235',
        'mensagem' => "Falha no esquema XML. List of possible elements expected: 'cLocalidadeIncid'.",
    ],
]));
$erroTecnicoHistorico = $erroNaoTecnico;
assertBoolSame(true, $method->invoke($service, $erroTecnicoHistorico), 'Erro tecnico historico deve liberar a tentativa extra quando ela ainda nao foi usada.');

$eventoProperty->setValue($service, new FakeNFSeEventoTentativaExtra());
$erroCIndOp = $base;
$erroCIndOp['codigo_rejeicao'] = 'IBSCBS_CONFIGURACAO';
$erroCIndOp['motivo_rejeicao'] = 'E082 Código indicador de operação inválido';
assertBoolSame(true, $method->invoke($service, $erroCIndOp), 'E082 corrigido deve liberar a tentativa manual extra.');

$rejeicaoEndereco = [
    'id' => 789,
    'chave' => '1111111111111',
    'codigo_rejeicao' => 'E1235',
    'motivo_rejeicao' => "Falha no esquema XML. The element 'end' has invalid child element 'xBairro'. List of possible elements expected: 'nro'.",
    'id_financeiro' => 321,
    'tentativas_envio' => 6,
    'chave_acesso' => null,
    'protocolo' => null,
];
$eventoProperty->setValue($service, new FakeNFSeEventoTentativaExtra([
    [
        'tipo_evento' => 'reenvio_manual',
        'codigo_retorno' => 'LIMITE_TECNICO',
        'mensagem' => 'Tentativa extra historica.',
    ],
]));
assertBoolSame(true, $recuperacaoEndereco->invoke($service, $rejeicaoEndereco), 'E1235 de endereco deve liberar uma recuperacao auditada apos a tentativa extra antiga.');

$eventoProperty->setValue($service, new FakeNFSeEventoTentativaExtra([
    ['tipo_evento' => 'reenvio_manual', 'codigo_retorno' => 'LIMITE_TECNICO'],
    ['tipo_evento' => 'reenvio_manual', 'codigo_retorno' => 'CORRECAO_ENDERECO_XSD'],
]));
assertBoolSame(false, $recuperacaoEndereco->invoke($service, $rejeicaoEndereco), 'Recuperacao do endereco XSD deve ser utilizada uma unica vez.');

$semVinculo = $rejeicaoEndereco;
$semVinculo['id_financeiro'] = null;
assertBoolSame(false, $recuperacaoEndereco->invoke($service, $semVinculo), 'DPS sem financeiro nao pode regenerar o endereco para recuperacao.');

$comProtocolo = $rejeicaoEndereco;
$comProtocolo['protocolo'] = '123';
assertBoolSame(false, $recuperacaoEndereco->invoke($service, $comProtocolo), 'DPS com protocolo nao pode usar recuperacao de rejeicao local.');

$rejeicaoFiscal = $base;
$rejeicaoFiscal['codigo_rejeicao'] = NFSeErros::mapearErroRetorno('E0160', 'Opção do Simples Nacional divergente.');
assertBoolSame(true, $rejeicaoFiscal['codigo_rejeicao'] === 'E0160', 'E0160 deve preservar seu codigo fiscal.');
assertBoolSame(true, str_contains(NFSeErros::getInstrucao('E0160'), 'contabilidade'), 'E0160 deve orientar a conferencia contabil.');
assertBoolSame(false, in_array('E0160', NFSeErros::getCodigosRecuperaveis(), true), 'O cron nao deve reenviar E0160.');
assertBoolSame(false, $method->invoke($service, $rejeicaoFiscal), 'E0160 nao pode liberar tentativa tecnica extra.');

$rejeicaoLegada = $rejeicaoEndereco;
$rejeicaoLegada['codigo_rejeicao'] = 'XML_INVALIDO';
$rejeicaoLegada['motivo_rejeicao'] = 'Opção do Simples Nacional divergente.';
$eventoFiscal = ['id' => 12, 'tipo_evento' => 'erro', 'codigo_retorno' => 'E0160'];
$eventoEndereco = [
    'id' => 11,
    'tipo_evento' => 'erro',
    'codigo_retorno' => 'E1235',
    'mensagem' => $rejeicaoEndereco['motivo_rejeicao'],
];
$eventoProperty->setValue($service, new FakeNFSeEventoTentativaExtra([
    ['id' => 13, 'tipo_evento' => 'numeracao', 'codigo_retorno' => null],
    $eventoEndereco,
    $eventoFiscal,
]));
assertBoolSame(false, $method->invoke($service, $rejeicaoLegada), 'E0160 legado mais recente deve impedir a tentativa tecnica extra.');
$eventoProperty->setValue($service, new FakeNFSeEventoTentativaExtra([
    ['id' => 13, 'tipo_evento' => 'reenvio_manual', 'codigo_retorno' => 'LIMITE_TECNICO'],
    $eventoEndereco,
    $eventoFiscal,
]));
assertBoolSame(false, $recuperacaoEndereco->invoke($service, $rejeicaoLegada), 'E0160 legado mais recente deve impedir a recuperacao de endereco.');

$eventoEndereco['id'] = 14;
$eventoProperty->setValue($service, new FakeNFSeEventoTentativaExtra([$eventoEndereco, $eventoFiscal]));
assertBoolSame(true, $method->invoke($service, $rejeicaoLegada), 'E0160 antigo nao deve bloquear a correcao de uma rejeicao tecnica posterior.');

echo "Teste de tentativa extra manual NFS-e passou.\n";
