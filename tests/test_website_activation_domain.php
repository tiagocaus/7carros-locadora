<?php

// Execute: php tests/test_website_activation_domain.php
require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\WebsiteDomain;

foreach ([
    '7carros.com.br' => '7carros.com.br',
    'empresa123.com' => 'empresa123.com',
    'minha-empresa.com.br' => 'minha-empresa.com.br',
    '123.com' => '123.com',
    'WWW.7Carros.com.br' => '7carros.com.br',
    'empresa123.pt' => 'empresa123.pt',
    'empresa123.co.uk' => 'empresa123.co.uk',
    'nome.sobrenome.nom.br' => 'nome.sobrenome.nom.br', // *.nom.br
    'city.kawasaki.jp' => 'city.kawasaki.jp', // !city.kawasaki.jp
] as $entrada => $esperado) {
    if (WebsiteDomain::exigirPrincipal($entrada) !== $esperado) {
        throw new RuntimeException("Dominio principal incorreto: {$entrada}");
    }
}

foreach ([
    'reservas.empresa.com.br', 'loja.empresa.com', 'site.7carros.com.br',
    'www.reservas.empresa123.com.br', 'https://loja.empresa.com/path',
    'www.www.empresa.com', 'loja.empresa.co.uk', 'loja.empresa.pt',
    'loja.github.io', 'loja.city.kawasaki.jp', 'sobrenome.nom.br',
    'com.br', 'co.uk', 'empresa.invalid', '127.0.0.1', 'localhost',
    'minha..empresa.com', '-empresa.com', 'empresa-.com', str_repeat('a', 64) . '.com',
] as $entrada) {
    try {
        WebsiteDomain::exigirPrincipal($entrada);
        throw new RuntimeException("Dominio indevido aceito: {$entrada}");
    } catch (InvalidArgumentException) {
        // Rejeição esperada.
    }
}

if (WebsiteDomain::urlBase('loja.empresa.com') !== 'https://loja.empresa.com') {
    throw new RuntimeException('Sites antigos devem manter seu host.');
}

echo "OK: ativacao exige dominio principal com sufixo ICANN e preserva sites existentes.\n";
