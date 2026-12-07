# 7Carros para Claude Code — 1.0.0

Plugin com um servidor MCP remoto HTTP em `https://locadora.7carros.com/mcp`.
Inclui `.claude-plugin/plugin.json`, `.mcp.json`, `assets/logo.png` e este README.
Não contém tokens, senhas, segredos, chaves de IA ou arquivos de ambiente.

## Instalação a partir do ZIP

No 7Carros, abra **Integrações → IA/MCP → Downloads** e baixe o ZIP do Claude
Code. No terminal, na pasta em que salvou o arquivo, execute:

```bash
unzip 7carros-claude-code-1.0.0.zip -d 7carros
claude plugin validate ./7carros
claude --plugin-dir "$PWD/7carros"
```

Use `--plugin-dir` nas sessões em que quiser carregar esse pacote. Dentro do
Claude Code, abra `/mcp`, selecione `plugin:7carros:7carros` e escolha
**Authenticate**. Abra o link exibido no terminal se o navegador não abrir
automaticamente. Entre no 7Carros e autorize as categorias que quer consultar.
Depois pergunte: “Consulte o 7Carros: quantos veículos tenho no total?”.

A porta local 8765 precisa estar livre para o retorno OAuth. Se estiver ocupada,
libere-a antes de autenticar; mudar a porta no JSON exige cadastrar e aprovar
explicitamente o novo callback no servidor. Não use segredos ou bearer fixo no ZIP.

## Acesso em produção

O Claude Code está homologado e liberado em produção desde 07/12/2026. A
locadora deve atribuir ao funcionário ativo a permissão `mcp.conectar` e as
permissões dos módulos que ele pode consultar. O acesso segue as categorias
autorizadas, as permissões e as filiais do funcionário no 7Carros. Para encerrar
o acesso, revogue a conexão em **Integrações → IA/MCP**.

O pacote usa o cliente público pré-cadastrado `7carros-claude-code`, PKCE S256 e
`oauth.callbackPort=8765`. Use a sua conta autenticada no Claude Code. A
conexão com o 7Carros usa o consentimento no navegador.

Somente os callbacks exatos abaixo são aceitos para esse cliente:

- `http://localhost:8765/callback`
- `http://127.0.0.1:8765/callback`

Os demais clientes continuam exigindo HTTPS. As permissões, filiais, categorias,
suspensão, renovação e revogação são verificadas pelo 7Carros em cada fluxo.
O endpoint remoto permanece HTTPS. A logo é a PNG original 7Carros; o campo
`icon` atende aos metadados do diretório, mas o Claude Code não o usa ao carregar.
Versões anteriores a 2.1.281 podem avisar sobre esse campo. O pacote foi
homologado no Claude Code 2.1.337.

## Gerar novamente

Na raiz desta pasta:

```bash
python3 -m zipfile -c 7carros-claude-code-1.0.0.zip .claude-plugin/plugin.json .mcp.json assets/logo.png README.md
python3 -m zipfile -t 7carros-claude-code-1.0.0.zip
```

## Referências

- https://code.claude.com/docs/en/plugins-reference
- https://code.claude.com/docs/en/mcp#use-pre-configured-oauth-credentials
