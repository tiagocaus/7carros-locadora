<?php

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\NFSe\Betha\NFSeXMLBetha;
use App\Services\NFSe\Nacional\NFSeXMLNacional;
use App\Services\NFSe\NFSeErros;
use App\Services\NFSe\NFSeService;
use App\Models\NFSeConfiguracao;

function assertEndereco(bool $condicao, string $mensagem): void
{
    if (!$condicao) {
        throw new RuntimeException($mensagem);
    }
}

$service = (new ReflectionClass(NFSeService::class))->newInstanceWithoutConstructor();
$validar = new ReflectionMethod(NFSeService::class, 'validarDPS');
$normalizar = new ReflectionMethod(NFSeService::class, 'normalizarEnderecoTomador');
$codigoValidacao = new ReflectionMethod(NFSeService::class, 'codigoValidacaoDPS');
$preparar = new ReflectionMethod(NFSeService::class, 'prepararXMLAssinado');

$base = [
    'tipo_emissao' => 'nacional',
    'ambiente' => 2,
    'municipio_codigo' => '2611606',
    'serie' => '1',
    'numero' => 1,
    'data_emissao' => '2026-10-15T10:00:00-03:00',
    'data_competencia' => '2026-10-15',
    'prestador' => ['cnpj' => '11694532000192', 'regime_tributario' => 1],
    'tomador' => [
        'tipo' => 'PF',
        'pais' => 'BR',
        'nome' => 'Cliente de teste',
        'cpf_cnpj' => '52998224725',
        'endereco' => [
            'pais' => ' br ',
            'codigo_municipio' => ' 3522505 ',
            'cep' => ' 06663-095 ',
            'logradouro' => ' Rua de Teste ',
            'numero' => ' 130 ',
            'complemento' => ' Apto 13 ',
            'bairro' => ' Conjunto Habitacional - Setor ',
        ],
    ],
    'servico' => ['codigo' => '1.1101.11', 'descricao' => 'Locação'],
    'valores' => ['servicos' => 100, 'trib_issqn' => 4, 'preencher_ibscbs' => 'N'],
];

$normalizado = $base;
$normalizar->invokeArgs($service, [&$normalizado]);
$validar->invoke($service, $normalizado);
$endereco = $normalizado['tomador']['endereco'];
assertEndereco($endereco['pais'] === 'BR', 'Pais deve ser normalizado.');
assertEndereco($endereco['numero'] === '130', 'Numero deve perder espacos nas extremidades.');
assertEndereco($endereco['bairro'] === 'Conjunto Habitacional - Setor', 'Bairro deve perder espacos nas extremidades.');

foreach ([NFSeXMLNacional::class, NFSeXMLBetha::class] as $geradorClass) {
    $xml = (new $geradorClass())->gerarXML($normalizado);
    $trecho = '<xLgr>RUA DE TESTE</xLgr><nro>130</nro><xCpl>APTO 13</xCpl><xBairro>CONJUNTO HABITACIONAL - SETOR</xBairro>';
    assertEndereco(str_contains($xml, $trecho), $geradorClass . ' deve gerar o endereco completo, normalizado e na ordem do XSD.');
}

$semNumero = $base;
$semNumero['tomador']['endereco']['numero'] = '   ';
try {
    $normalizar->invokeArgs($service, [&$semNumero]);
    $validar->invoke($service, $semNumero);
    throw new RuntimeException('Endereco com CEP/IBGE e sem numero deveria ser bloqueado.');
} catch (InvalidArgumentException $e) {
    assertEndereco(str_contains($e->getMessage(), 'logradouro, número e bairro'), 'Erro deve orientar a correcao cadastral.');
    assertEndereco($codigoValidacao->invoke($service, $e->getMessage()) === 'TOMADOR_ENDERECO', 'Erro local deve usar TOMADOR_ENDERECO.');
}

$resultado = $preparar->invokeArgs($service, [
    'nacional',
    &$semNumero,
    ['id_matriz_filial' => 0],
    '1111111111111',
    [],
]);
assertEndereco(!$resultado['sucesso'] && $resultado['codigo'] === 'TOMADOR_ENDERECO', 'Validacao deve ocorrer antes da reserva da numeracao.');

foreach ([
    ['23', '23'],
    ["\u{FEFF} 23\u{200B}\u{202F}", '23'],
    ['23 A', '23 A'],
    ['S/N', 'S/N'],
] as [$numero, $esperado]) {
    $comNumero = $base;
    $comNumero['tomador']['endereco']['numero'] = $numero;
    $xml = (new NFSeXMLNacional())->gerarXML($comNumero);
    assertEndereco(str_contains($xml, '<nro>' . $esperado . '</nro>'), 'O XML Nacional deve preservar o numero valido apos normalizar as extremidades.');
    $normalizar->invokeArgs($service, [&$comNumero]);
    assertEndereco($comNumero['tomador']['endereco']['numero'] === $esperado, 'O endereco registrado deve refletir o numero normalizado.');
}

$configuracao = new class extends NFSeConfiguracao {
    public function __construct() {}

    public function consultarProximoNumero(int $idMatrizFilial, ?string $chave = null): int
    {
        return 1;
    }

    public function reservarNumero(int $idMatrizFilial, int $numero, ?string $chave = null): bool
    {
        throw new RuntimeException('DPS com numero de endereco invalido tentou reservar numeracao.');
    }
};
(new ReflectionProperty(NFSeService::class, 'configModel'))->setValue($service, $configuracao);
$comNumeroInvalido = $base;
$comNumeroInvalido['tomador']['endereco']['numero'] = "2\u{200B}3";
$resultado = $preparar->invokeArgs($service, [
    'nacional',
    &$comNumeroInvalido,
    ['id_matriz_filial' => 0],
    '1111111111111',
    [],
]);
assertEndereco(!$resultado['sucesso'] && $resultado['codigo'] === 'TOMADOR_ENDERECO', 'Caractere interno invalido deve ser rejeitado como erro de endereco.');
assertEndereco(str_contains($resultado['mensagem'], 'campo Número'), 'A mensagem deve identificar o campo a corrigir.');

$semBlocoFiscal = $base;
$semBlocoFiscal['tomador']['endereco']['codigo_municipio'] = '';
$normalizar->invokeArgs($service, [&$semBlocoFiscal]);
$validar->invoke($service, $semBlocoFiscal);
$xmlSemEndereco = (new NFSeXMLNacional())->gerarXML($semBlocoFiscal);
assertEndereco(!str_contains($xmlSemEndereco, '<end>'), 'Sem CEP/IBGE completos, o bloco de endereco deve ser omitido.');

$erroNumero = "Falha no esquema XML do DF-e. - The element 'end' has invalid child element 'xBairro'. List of possible elements expected: 'nro'.";
$erroBairro = "Falha no esquema XML do DF-e. - The 'xBairro' element is invalid according to its datatype 'TSBairro'.";
$erroDocumento = "The element 'toma' has invalid child element 'xNome'. Expected: 'CNPJ', 'CPF' or 'NIF'.";
assertEndereco(NFSeErros::mapearErroRetorno('E1235', $erroNumero) === 'TOMADOR_ENDERECO', 'E1235 sem nro deve mapear endereco.');
assertEndereco(NFSeErros::mapearErroRetorno('E1235', $erroBairro) === 'TOMADOR_ENDERECO', 'E1235 TSBairro deve mapear endereco.');
assertEndereco(NFSeErros::mapearErroRetorno('E1235', $erroDocumento) === 'E1235', 'E1235 de documento deve manter o mapeamento especifico.');

echo "Teste de endereco do tomador NFS-e passou.\n";
