<?php
/** php tests/test_locacao_pagamento_avulso_controller.php — apenas tabelas temporárias locais. */
use App\Controllers\LocacoesController;
use App\Core\Database;
use App\Core\Request;
use App\Models\Financeiro;
use App\Models\Model;

define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/vendor/autoload.php';
require APP_ROOT . '/app/Helpers/helpers.php';

$_ENV['APP_ENV'] = 'development';
if (Database::env('DB_HOST') !== 'localhost') {
    throw new RuntimeException('Somente localhost');
}

// Response::json encerra a requisição. Cada caso usa processo e conexões próprios.
$casos = [
    'avulsa' => [200, 90],
    'avaria' => [200, 103],
    'outra_receita' => [200, 104],
    'plano_omitido' => [200, 90],
    'despesa' => [400, null],
    'plano_externo' => [400, null],
    'locacao_externa' => [404, null],
    'filial_negada' => [403, null],
    'sem_empresa' => [403, null],
];
if (!isset($argv[1])) {
    foreach (array_keys($casos) as $caso) {
        $p = proc_open([PHP_BINARY, __FILE__, $caso], [1 => ['pipe', 'w']], $pipes);
        $saida = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($p) !== 0 || trim($saida) !== "OK {$caso}") {
            throw new RuntimeException("Falha em {$caso}: {$saida}");
        }
        echo $saida;
    }
    exit;
}

$caso = $argv[1];
[$status, $plano] = $casos[$caso];
session_save_path(sys_get_temp_dir());
session_start();
$_SESSION = ['chave' => '1111111111111', 'user_id' => 7, 'authenticated' => true,
    'filiais_permitidas' => [$caso === 'filial_negada' ? 8 : 14]];
$db = Model::sharedMysqli();
foreach (['locacoes', 'locacoes_veiculos', 'financeiro', 'planos_de_contas'] as $tabela) {
    $db->query("CREATE TEMPORARY TABLE estrutura_{$tabela} LIKE {$tabela}");
    $db->query("CREATE TEMPORARY TABLE {$tabela} LIKE estrutura_{$tabela}");
}
// A auditoria usa PDO. Manter a escrita na mesma conexão que criou a tabela temporária.
$pdo = Database::getConnection();
$pdo->exec('CREATE TEMPORARY TABLE estrutura_logs LIKE logs');
$pdo->exec('CREATE TEMPORARY TABLE logs LIKE estrutura_logs');
$db->query("INSERT INTO locacoes (id, chave, codigo, status, id_matriz_filial_retirada, data_saida, data_prevista, dias, cliente_nome, total_fatura, total_pagar)
    VALUES (900001, '1111111111111', 'TESTE1', 'R', 14, '2026-12-29', '2026-12-30', 1, 'Teste', 40, 40),
           (900002, '2222222222222', 'TESTE2', 'R', 14, '2026-12-29', '2026-12-30', 1, 'Teste', 40, 40)");
$db->query("INSERT INTO planos_de_contas (id, chave, hierarquia, tipo) VALUES
    (90, '0', '4.1.1.03', 'R'), (103, '0', '4.2.2.01', 'R'), (104, '1111111111111', '4.2.2.02', 'R'),
    (105, '2222222222222', '4.2.2.02', 'R'), (106, '0', '3.4.1.23', 'D')");
$db->query("INSERT INTO financeiro (id, chave, id_locacao, parcela, total_parcelas, tipo, pago, data_criada, data_venci, valor_subtotal)
    VALUES (1,'1111111111111',900001,1,2,'R','N',CURRENT_DATE,CURRENT_DATE,10),
           (2,'1111111111111',900001,2,2,'R','N',CURRENT_DATE,CURRENT_DATE,30),
           (3,'2222222222222',900001,1,1,'R','N',CURRENT_DATE,CURRENT_DATE,10)");
// A busca da locação faz dois JOINs com contas_bancarias. MySQL não permite
// reabrir uma tabela temporária, então apenas lemos uma conta da empresa de teste.
$conta = $db->query("SELECT id FROM contas_bancarias WHERE chave='1111111111111' AND status='A' ORDER BY id LIMIT 1")->fetch_column();
$forma = $db->query("SELECT id FROM formas_pagamento WHERE chave='1111111111111' AND status='A' ORDER BY id LIMIT 1")->fetch_column();
if (!$conta || !$forma) throw new RuntimeException('Cadastre conta e forma de pagamento na empresa de teste local.');
$_POST = ['valor' => 100, 'data_venci' => '2026-12-30', 'id_conta' => (string) $conta, 'id_forma_pagamento' => (string) $forma,
    'descricao' => 'Teste', 'chave' => '2222222222222', 'id_plano_de_conta' => match ($caso) {
        'outra_receita' => '104', 'despesa' => '106', 'plano_externo' => '105', default => '90',
    }];
if ($caso === 'avaria') $_POST['tipo_lancamento'] = 'avaria';
if ($caso === 'plano_omitido') unset($_POST['id_plano_de_conta']);
if ($caso === 'sem_empresa') {
    unset($_SESSION['chave']);
    $financeiro = new Financeiro();
    $dados = ['tipo' => 'R', 'valor_subtotal' => 10, 'data_venci' => '2026-12-30'];
    try {
        $financeiro->criar($dados);
        throw new RuntimeException('Gravação sem empresa aceita.');
    } catch (InvalidArgumentException $e) {
        // A ausência de contexto deve ser bloqueada antes do INSERT.
    }
    $id = $financeiro->criar($dados + ['chave' => '1111111111111']);
    if ($db->query("SELECT chave FROM financeiro WHERE id = {$id}")->fetch_column() !== '1111111111111') {
        throw new RuntimeException('Fluxo sem sessão perdeu a chave explícita.');
    }
    $db->query("DELETE FROM financeiro WHERE id = {$id}");
}

set_error_handler(static function (int $nivel, string $mensagem, string $arquivo, int $linha) {
    if (error_reporting() & $nivel) throw new ErrorException($mensagem, 0, $nivel, $arquivo, $linha);
    return false;
});
ob_start();
register_shutdown_function(static function () use ($db, $pdo, $caso, $plano, $status): void {
    $saida = ob_get_clean();
    $resposta = json_decode($saida, true);
    $ok = $status === 200;
    $linhas = $db->query('SELECT * FROM financeiro ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    $auditorias = (int) $pdo->query('SELECT COUNT(*) FROM logs')->fetchColumn();
    $total = $ok ? 3 : 2;
    if (http_response_code() !== $status || ($resposta['success'] ?? null) !== $ok
        || count($linhas) !== $total + 1 || $auditorias !== (int) $ok
        || (int) $linhas[0]['total_parcelas'] !== $total || (int) $linhas[1]['total_parcelas'] !== $total
        || (int) $linhas[2]['total_parcelas'] !== 1) {
        fwrite(STDERR, "Resposta ou persistência incorreta em {$caso}: {$saida}\n");
        exit(1);
    }
    if ($ok) {
        $nova = $linhas[3];
        if ((int) $nova['id'] !== ($resposta['data']['id'] ?? null) || (int) $nova['id_locacao'] !== 900001
            || $nova['chave'] !== '1111111111111' || (int) $nova['id_matriz_filial'] !== 14
            || (int) $nova['parcela'] !== 3 || (float) $nova['valor_total'] !== 100.0
            || (int) $nova['id_plano_de_conta'] !== $plano) {
            fwrite(STDERR, "Lançamento incorreto em {$caso}\n");
            exit(1);
        }
    }
    echo "OK {$caso}\n";
});
(new LocacoesController())->adicionarParcela(new Request(), $caso === 'locacao_externa' ? 900002 : 900001);
