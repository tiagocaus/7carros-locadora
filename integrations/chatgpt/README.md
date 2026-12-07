# Plugin privado 7Carros — 1.0.2

Fontes do pacote Agent Plugins para instalação privada no ChatGPT. O ZIP contém
`plugin.json` e `mcp.json` na raiz e `assets/logo.png`. Não contém credenciais, tokens,
configurações de ambiente ou arquivos do servidor PHP.

## Instalação

1. No 7Carros, abrir **Integrações → IA/MCP → Downloads** e baixar
   `7carros-chatgpt-1.0.2.zip`.
2. Em uma conta do ChatGPT com importação privada disponível, abrir **Plugins →
   Adicionar → Enviar arquivo compactado do plugin** e selecionar o ZIP para
   importar os metadados. Esse caminho foi conferido em 16/11/2026.
3. Conferir nome **7Carros**, site **https://7carros.com** e desenvolvedor informado
   como **7Carros**. A apresentação da autoria pode depender da identidade da conta;
   para uma publicação pública, a OpenAI usa a identidade verificada selecionada.
4. Conectar o plugin, entrar no 7Carros e autorizar as categorias desejadas. O
   administrador da locadora deve atribuir ao funcionário ativo a permissão
   `mcp.conectar` e as permissões dos módulos que ele pode consultar.
5. Testar uma consulta. Por exemplo, com a categoria Frota autorizada, perguntar
   “Consulte o 7Carros: quantos veículos tenho no total?”.

Se o nome já existir, procurar o plugin em **Pessoal → Criados por você** e usar
**Mais ações → Enviar nova versão**, em vez de criar um cadastro duplicado.
O ChatGPT está homologado e liberado em produção para as locadoras que
autorizarem seus usuários. A homologação usou uma conexão existente. A
instalação do ZIP privado do zero em outra locadora ainda precisa ser validada.

## Metadados e OAuth

- `plugin.json`: nome portátil `7carros`, versão `1.0.2`, autor, homepage e os
  campos de apresentação `extensions.com.openai.interface`, incluindo
  `developerName` e `websiteURL`.
- `assets/logo.png`: cópia exata de `public/assets/img/ico.png` (151×151), usada
  em `logo`, `logoDark`, `composerIcon` e `composerIconDark`.
- `mcp.json`: um servidor Streamable HTTP em `https://locadora.7carros.com/mcp`,
  com `extensions.com.openai.auth` no servidor e `client.mode: cimd`. Endpoints e
  escopos são obtidos pela descoberta existente. Não declarar client ID ou segredo
  nesse objeto CIMD. Nenhuma implementação DCR foi acrescentada ao servidor.
- Servidor PHP: anuncia título, descrição e `websiteUrl` no `serverInfo`, que o
  SDK 0.10.0 serializa em `result._meta["io.modelcontextprotocol/serverInfo"]`
  na revisão 2026-07-28. Esse campo não substitui o `websiteURL` do pacote.

O site escolhido, `https://7carros.com`, foi consultado e respondeu HTTP 200 após
redirecionar para `https://www.7carros.com.br/` em 16/11/2026.

## Validação e divergência das referências

O `plugin.json` passou no schema oficial Agent Plugins 1.0.0. O núcleo portátil
de `mcp.json`, sem a extensão OpenAI, também passou no schema oficial. A extensão
OAuth/CIMD foi conferida separadamente contra a documentação oficial da OpenAI.

Existe uma divergência nas referências consultadas em 16/11/2026: o schema
genérico de MCP usa `additionalProperties: false` e rejeita `extensions`, mas os
exemplos oficiais da OpenAI exigem esse campo para configurar OAuth. O pacote
preserva o formato documentado pela OpenAI. Portanto, não se afirma validação
integral do `mcp.json` estendido pelo schema genérico, nem aceitação do ZIP pelo
ChatGPT antes do upload real.

Referências:

- [Manifest de apresentação](https://developers.openai.com/plugins/deploy/submission#listing-metadata)
- [OAuth no pacote](https://developers.openai.com/plugins/build/plugins#configure-mcp-authentication)
- [Schema plugin.json](https://agent-plugins.org/schemas/1.0.0/plugin.schema.json)
- [Schema mcp.json](https://agent-plugins.org/schemas/1.0.0/mcp.schema.json)

## Gerar novamente o ZIP

Na raiz do projeto, após revisar as versões nos manifests e no servidor:

```bash
cd integrations/chatgpt
python3 -m zipfile -c 7carros-chatgpt-1.0.2.zip plugin.json mcp.json assets/logo.png
python3 -m zipfile -t 7carros-chatgpt-1.0.2.zip
```

O pacote é entregue localmente para upload no ChatGPT, não é um arquivo de runtime
do servidor. Esta atualização não exige Composer, migrations ou alterações nas ENVs.


## Atualização com a logo

A versão 1.0.2 acrescenta a PNG fornecida pelo responsável, sem redimensionar ou
alterar o arquivo original. Os quatro campos de imagem apontam para o mesmo asset.
O pacote 1.0.1 permanece disponível como histórico. Envie a versão 1.0.2 pelo menu
**Mais ações → Enviar nova versão** do plugin existente. Não recrie a conexão.
A interface do diretório pode manter a autoria vinculada à conta do publicador;
a logo do pacote e o nome do desenvolvedor são metadados distintos.
