<?php
/** Included with disposable localhost tenants; no actual loopback browser or external client. */
declare(strict_types=1);
use App\Services\Mcp\{ClientRegistry, AuthorizationService, Config, Readiness};
use App\Controllers\Mcp\Gateway;
use Nyholm\Psr7\ServerRequest;

$claudeId = ClientRegistry::CLAUDE_CODE_CLIENT_ID;
$existingClaude = $store->registeredClient($claudeId);
if ($existingClaude === null) {
    $store->registerClient($claudeId, 'Claude Code', ClientRegistry::CLAUDE_CODE_REDIRECTS, null, null, false);
    $createdClaudeClients[] = $claudeId;
} else {
    checkMcp((int) $existingClaude['enabled'] === 1 && $existingClaude['secret_hash'] === null && $existingClaude['metadata'] === null
        && json_decode($existingClaude['redirect_uris'], true) === ClientRegistry::CLAUDE_CODE_REDIRECTS,
        'Cliente Claude preexistente deve coincidir; teste nunca altera seu cadastro.');
}
$claudeService = new AuthorizationService($store);
putenv('APP_ENV=production');
putenv('MCP_ALL_TENANTS=true');
putenv('MCP_PILOT_TENANTS=' . $a);
putenv('MCP_PILOT_EMPLOYEE_IDS=' . $employees[$a]);
putenv('MCP_PILOT_CLIENT_IDS=' . $claudeId);
$claudeReady = Readiness::report($store, $claudeId, null, $username);
checkMcp($claudeReady['ready_to_enable'] && $claudeReady['claude_code_pilot'] && !$claudeReady['all_tenants'],
    'Diagnóstico identifica piloto exclusivo do Claude Code com modo geral desligado.');
$claudeOutside = Readiness::report($store, $claudeId, null, $globalUsername, $b);
checkMcp(!$claudeOutside['ready_to_enable'] && $claudeOutside['employee'] === [],
    'Diagnóstico do Claude Code não consulta funcionário em locadora fora do piloto.');
$chatgptReady = Readiness::report($store, $cimdClientId, $cimd, $globalUsername, $b);
checkMcp($chatgptReady['ready_to_enable'] && $chatgptReady['all_tenants'] && !$chatgptReady['claude_code_pilot'],
    'Diagnóstico do cliente CIMD mantém liberação global durante o piloto do Claude Code.');
$chatgptGrant = grantMcp($b, $employees[$b], $cimdClientId, ['frota:read']);
[$chatgptStatus, $chatgptTokens] = tokenMcp($chatgptGrant);
checkMcp($chatgptStatus === 200, 'Cliente CIMD recebe token fora das listas durante o piloto do Claude Code.');
[$chatgptStatus, $chatgptData] = requestMcp('tools/call', ['name' => 'listar_veiculos', 'arguments' => (object) []], $chatgptTokens['access_token']);
checkMcp($chatgptStatus === 200 && (int) ($chatgptData['result']['structuredContent']['dados'][0]['id'] ?? 0) === $vehicles[$b],
    'Cliente CIMD continua consultando a locadora fora do piloto do Claude Code.');
foreach (ClientRegistry::CLAUDE_CODE_REDIRECTS as $callback) {
    $verifierClaude = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    $claudeQuery = ['client_id' => $claudeId, 'response_type' => 'code', 'redirect_uri' => $callback,
        'scope' => 'frota:read', 'resource' => Config::resource(), 'state' => bin2hex(random_bytes(16)),
        'code_challenge_method' => 'S256', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifierClaude, true)), '+/', '-_'), '=')];
    foreach ([[$a, $otherEmployee], [$b, $employees[$b]]] as [$outsideTenant, $outsideEmployee]) {
        $blocked = false;
        try { $claudeService->prepare($outsideTenant, $outsideEmployee, $claudeQuery); }
        catch (RuntimeException $exception) { $blocked = $exception->getCode() === 403; }
        checkMcp($blocked, 'Claude Code recusa consentimento fora do par autorizado.');
    }
    $pendingClaude = $claudeService->prepare($a, $employees[$a], $claudeQuery);
    checkMcp($pendingClaude['redirect_origin'] === substr($callback, 0, -strlen('/callback')),
        'CSP do Claude usa somente origem HTTP local exata validada.');
    foreach (['http://127.0.0.1:8766/callback', 'http://localhost:8765/callback?extra=1', 'http://localhost.evil:8765/callback'] as $badCallback) {
        $rejected = false;
        try { $claudeService->prepare($a, $employees[$a], array_replace($claudeQuery, ['redirect_uri' => $badCallback])); }
        catch (InvalidArgumentException) { $rejected = true; }
        checkMcp($rejected, 'Retorno inválido bloqueado antes da flexibilização de porta da biblioteca.');
    }
    $plainRejected = false;
    try { $claudeService->prepare($a, $employees[$a], array_replace($claudeQuery, ['code_challenge_method' => 'plain'])); }
    catch (InvalidArgumentException) { $plainRejected = true; }
    checkMcp($plainRejected, 'Callback local não relaxa PKCE S256.');
    $responseClaude = $claudeService->complete($pendingClaude, $a, $employees[$a], ['frota:read'], true);
    parse_str(parse_url($responseClaude->getHeaderLine('Location'), PHP_URL_QUERY), $locationClaude);
    checkMcp($responseClaude->getStatusCode() === 303 && str_starts_with($responseClaude->getHeaderLine('Location'), $callback . '?')
        && $locationClaude['state'] === $claudeQuery['state'] && $locationClaude['iss'] === Config::issuer(),
        'Callback Claude preserva código, state e emissor sem mudar o destino.');
    $claudeGrant = ['grant_type' => 'authorization_code', 'client_id' => $claudeId, 'code' => $locationClaude['code'],
        'code_verifier' => $verifierClaude, 'redirect_uri' => $callback, 'resource' => Config::resource()];
    [$badStatus] = tokenMcp(array_replace($claudeGrant, ['code_verifier' => str_repeat('z', 64)]));
    checkMcp($badStatus === 400, 'Verificador PKCE incorreto rejeitado no cliente público.');
    [$badStatus] = tokenMcp(array_replace($claudeGrant, ['redirect_uri' => 'http://127.0.0.1:8766/callback']));
    checkMcp($badStatus === 400, 'Troca de código exige o mesmo callback exato.');
    [$statusClaude, $tokensClaude] = tokenMcp($claudeGrant);
    checkMcp($statusClaude === 200 && isset($tokensClaude['access_token'], $tokensClaude['refresh_token']),
        'Cliente Claude público troca código sem segredo.');
    [$statusClaude, $dataClaude] = requestMcp('tools/call', ['name' => 'listar_veiculos',
        'arguments' => ['pergunta_usuario' => 'Quantos veículos tenho?']], $tokensClaude['access_token']);
    checkMcp($statusClaude === 200 && count($dataClaude['result']['structuredContent']['dados'] ?? []) === 1,
        'Consulta Claude respeita tenant e escopo no transporte existente.');
    $claudeRefresh = ['grant_type' => 'refresh_token', 'refresh_token' => $tokensClaude['refresh_token'],
        'client_id' => $claudeId, 'resource' => Config::resource()];
    putenv('MCP_PILOT_EMPLOYEE_IDS=' . $otherEmployee);
    [$statusClaude] = requestMcp('tools/list', [], $tokensClaude['access_token']);
    checkMcp($statusClaude === 401, 'Alterar o par autorizado bloqueia access token existente do Claude Code.');
    [$statusClaude] = tokenMcp($claudeRefresh);
    checkMcp(in_array($statusClaude, [401, 403], true), 'Alterar o par autorizado bloqueia renovação do Claude Code.');
    putenv('MCP_PILOT_EMPLOYEE_IDS=' . $employees[$a]);
    [$statusClaude, $nextClaude] = tokenMcp($claudeRefresh);
    checkMcp($statusClaude === 200 && $nextClaude['refresh_token'] !== $tokensClaude['refresh_token'], 'Refresh Claude rotaciona.');
    $revokeClaude = (new ServerRequest('POST', Config::issuer() . '/oauth/mcp/revoke',
        ['Content-Type' => 'application/x-www-form-urlencoded']))->withParsedBody(['client_id' => $claudeId, 'token' => $nextClaude['refresh_token']]);
    checkMcp((new Gateway())->handle($revokeClaude)->getStatusCode() === 200, 'Revogação Claude aceita a credencial própria.');
    [$statusClaude] = requestMcp('tools/list', [], $nextClaude['access_token']);
    checkMcp($statusClaude === 401, 'Revogação Claude invalida o acesso da conexão.');
}
$claudeWebId = ClientRegistry::CLAUDE_WEB_CLIENT_ID;
$webCallback = 'https://claude.ai/api/mcp/auth_callback';
$existingClaudeWeb = $store->registeredClient($claudeWebId);
if ($existingClaudeWeb === null) {
    $store->registerClient($claudeWebId, 'Claude', [$webCallback], null, null, false);
    $createdClaudeClients[] = $claudeWebId;
} else {
    checkMcp((int) $existingClaudeWeb['enabled'] === 1 && $existingClaudeWeb['secret_hash'] === null
        && json_decode($existingClaudeWeb['redirect_uris'], true) === [$webCallback],
        'Cliente web preexistente deve coincidir; o teste preserva seu cadastro.');
}
putenv('MCP_PILOT_CLIENT_IDS=' . $claudeWebId);
$webReport = Readiness::report($store, $claudeWebId, null, $username);
checkMcp($webReport['ready_to_enable'] && $webReport['claude_web_pilot'] && !$webReport['claude_code_pilot']
    && !$webReport['all_tenants'] && !$webReport['pilot_mode'], 'Diagnóstico identifica somente o piloto web.');
foreach ([[$a, $otherEmployee], [$b, $employees[$b]]] as [$outsideTenant, $outsideEmployee]) {
    $blocked = false;
    try { grantMcp($outsideTenant, $outsideEmployee, $claudeWebId, ['frota:read'], $webCallback); }
    catch (RuntimeException $exception) { $blocked = $exception->getCode() === 403; }
    checkMcp($blocked, 'Claude web recusa consentimento fora do par autorizado.');
}
$webGrant = grantMcp($a, $employees[$a], $claudeWebId, ['frota:read'], $webCallback);
[$webStatus, $webTokens] = tokenMcp($webGrant);
checkMcp($webStatus === 200 && isset($webTokens['access_token'], $webTokens['refresh_token']),
    'Claude web troca código sem segredo e recebe tokens.');
$webRefresh = ['grant_type' => 'refresh_token', 'refresh_token' => $webTokens['refresh_token'],
    'client_id' => $claudeWebId, 'resource' => Config::resource()];
[$webStatus, $webNewTokens] = tokenMcp($webRefresh);
checkMcp($webStatus === 200 && $webNewTokens['refresh_token'] !== $webTokens['refresh_token'], 'Claude web rotaciona refresh.');
[$chatgptStatus] = requestMcp('tools/list', [], $chatgptTokens['access_token']);
checkMcp($chatgptStatus === 200, 'Cliente CIMD global continua autenticado fora do piloto web.');
if ((int) ($existingClaudeWeb['homologated'] ?? 0) === 0) {
    putenv('MCP_PILOT_CLIENT_IDS=');
    [$webStatus] = requestMcp('tools/list', [], $webNewTokens['access_token']);
    checkMcp($webStatus === 401, 'Retirar piloto bloqueia access token do cliente web pendente.');
    [$webStatus] = tokenMcp(array_replace($webRefresh, ['refresh_token' => $webNewTokens['refresh_token']]));
    checkMcp($webStatus >= 400, 'Retirar piloto bloqueia renovação do cliente web pendente.');
}
putenv('APP_ENV=development');
putenv('MCP_ALL_TENANTS=false');
putenv('MCP_PILOT_TENANTS=' . $a . ',' . $b);
putenv('MCP_PILOT_EMPLOYEE_IDS=');
putenv('MCP_PILOT_CLIENT_IDS=');
