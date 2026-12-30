<?php

namespace App\Services;

final class WebsiteDomain
{
    public static function normalizar(string $dominio): string
    {
        $dominio = strtolower(trim($dominio));
        $dominio = preg_replace('#^https?://#i', '', $dominio);
        $dominio = preg_split('/[\/?#]/', $dominio)[0] ?? '';
        $dominio = rtrim(trim($dominio), '.');

        if (str_starts_with($dominio, 'www.')) {
            $dominio = substr($dominio, 4);
        }

        if (
            $dominio === ''
            || !str_contains($dominio, '.')
            || filter_var($dominio, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
        ) {
            return '';
        }

        return $dominio;
    }

    public static function exigirValido(string $dominio): string
    {
        $normalizado = self::normalizar($dominio);
        if ($normalizado === '') {
            throw new \InvalidArgumentException('Dominio invalido');
        }

        return $normalizado;
    }

    /**
     * Restrição das novas ativações. Sites já publicados continuam usando exigirValido().
     */
    public static function exigirPrincipal(string $dominio): string
    {
        $dominio = self::exigirValido($dominio);
        $partes = explode('.', $dominio);
        $regras = self::regrasIcann();
        $sufixo = '';
        $inicioSufixo = null;

        // A regra mais longa prevalece. Uma exceção (!nome) retira o primeiro rótulo.
        for ($i = count($partes) - 1; $i >= 0; --$i) {
            $anterior = $sufixo;
            $sufixo = $partes[$i] . ($anterior === '' ? '' : '.' . $anterior);
            if (isset($regras['!' . $sufixo])) {
                $inicioSufixo = $i + 1;
                break;
            }
            if (isset($regras[$sufixo]) || isset($regras['*.' . $anterior])) {
                $inicioSufixo = $i;
            }
        }

        // Exatamente um nome antes de um sufixo conhecido (ex.: 7carros + com.br).
        if ($inicioSufixo !== 1) {
            throw new \InvalidArgumentException('Dominio invalido');
        }

        return $dominio;
    }

    private static function regrasIcann(): array
    {
        static $regras = null;
        if ($regras === null) {
            $linhas = file(__DIR__ . '/../Config/public_suffix_list.dat', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (!$linhas || end($linhas) !== '// ===END ICANN DOMAINS===') {
                throw new \RuntimeException('Lista de sufixos de dominio indisponivel');
            }
            $regras = array_fill_keys($linhas, true);
        }

        return $regras;
    }

    public static function urlBase(string $dominio): string
    {
        return 'https://' . self::exigirValido($dominio);
    }

    public static function gerarHtaccess(string $dominio): string
    {
        $dominio = self::exigirValido($dominio);
        $hostPattern = preg_quote($dominio, '#');
        $urlBase = 'https://' . $dominio;

        return <<<HTACCESS
RewriteEngine On

# Canonical: HTTPS e dominio sem www.
RewriteCond %{HTTP_HOST} ^(?:www\.)?{$hostPattern}(?::[0-9]+)?$ [NC]
RewriteCond %{HTTPS} !=on
RewriteCond %{HTTP:X-Forwarded-Proto} !^https$ [NC]
RewriteRule ^ {$urlBase}%{REQUEST_URI} [R=301,L,NE]

RewriteCond %{HTTP_HOST} ^www\.{$hostPattern}(?::[0-9]+)?$ [NC]
RewriteRule ^ {$urlBase}%{REQUEST_URI} [R=301,L,NE]

HTACCESS;
    }
}
