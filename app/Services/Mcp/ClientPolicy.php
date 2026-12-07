<?php

declare(strict_types=1);

namespace App\Services\Mcp;

/** One policy for OAuth discovery, issuance and every credential-backed request. */
final class ClientPolicy
{
    public static function pilotMode(): bool
    {
        $value = Config::value('MCP_PILOT_MODE', 'false');
        if (!in_array($value, ['true', 'false'], true)) {
            throw new \RuntimeException('MCP_PILOT_MODE deve ser true ou false.');
        }
        return $value === 'true';
    }

    public static function employeeIds(): array
    {
        $ids = self::items('MCP_PILOT_EMPLOYEE_IDS');
        foreach ($ids as $id) {
            if (!ctype_digit($id) || (string) (int) $id !== $id || (int) $id < 1) return [];
        }
        return array_map('intval', $ids);
    }

    public static function items(string $key): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', (string) Config::value($key, ''))),
            static fn ($value) => $value !== '')));
    }

    public static function permitsClient(array $client): bool
    {
        return Config::enabled() && self::permitsConfiguredClient($client);
    }

    public static function exclusiveClaudePilot(string $clientId): bool
    {
        return in_array($clientId, [ClientRegistry::CLAUDE_CODE_CLIENT_ID, ClientRegistry::CLAUDE_WEB_CLIENT_ID], true)
            && Config::value('APP_ENV', 'development') === 'production'
            && !self::pilotMode()
            && Config::allTenants()
            && in_array($clientId, self::items('MCP_PILOT_CLIENT_IDS'), true);
    }

    // Readiness also checks the configured policy before MCP is switched on.
    public static function permitsConfiguredClient(array $client): bool
    {
        if ((int) ($client['enabled'] ?? 0) !== 1) return false;
        $clientId = $client['client_id'];
        if (self::pilotMode()) {
            return self::employeeIds() !== [] && self::items('MCP_PILOT_TENANTS') !== []
                && in_array($clientId, self::items('MCP_PILOT_CLIENT_IDS'), true);
        }
        if (self::exclusiveClaudePilot($clientId)) {
            $tenants = self::items('MCP_PILOT_TENANTS');
            return count(self::employeeIds()) === 1 && count($tenants) === 1
                && strlen($tenants[0]) <= 45 && !preg_match('/[\x00-\x20\x7f]/', $tenants[0]);
        }
        return Config::value('APP_ENV', 'development') !== 'production' || (int) ($client['homologated'] ?? 0) === 1;
    }

    public static function permitsIdentity(array $client, string $chave, int $employeeId): bool
    {
        if (!self::permitsClient($client) || !Config::enabled($chave)) return false;
        if (self::exclusiveClaudePilot($client['client_id'])) {
            return self::items('MCP_PILOT_TENANTS') === [$chave] && self::employeeIds() === [$employeeId];
        }
        return !self::pilotMode() || in_array($employeeId, self::employeeIds(), true);
    }
}
