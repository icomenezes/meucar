---
name: exportar-empresa
description: Exporta todos os dados de uma empresa do MeuCar (clientes, veiculos, negociacoes, financeiro etc.) do banco de producao para um zip com Excel e CSVs, para entregar a um cliente que deixou o sistema. Use quando pedirem "exportar empresa", "gerar xls/csv da empresa X", "passar os dados para o cliente que cancelou".
---

# Exportar dados de uma empresa

O trabalho e feito por `scripts/exportar-empresa.php` (somente leitura, so `SELECT`). Esta skill
roda o script na VPS de producao e traz o resultado para a maquina local.

Argumento: id da empresa ou parte do nome (ex.: `/exportar-empresa life motors`).
Se nao vier argumento, pergunte qual empresa.

## Passos

Variaveis usadas abaixo:

- `SSH="ssh -o BatchMode=yes -p 2222 root@meucar.trsystem.com.br"`
- `INI=/www/wwwroot/meucar.trsystem.com.br/application/configs/application.ini`
- `PHP=/www/server/php/74/bin/php`
- destino local: `$USERPROFILE/Documents/meucar-exports/` (fora do repositorio; sao dados pessoais de clientes)

1. Envie a versao local do script (assim nao depende de deploy):
   `scp -P 2222 scripts/exportar-empresa.php root@meucar.trsystem.com.br:/tmp/exportar-empresa.php`

2. Confira a empresa e o plano, sem exportar:
   `$SSH "$PHP /tmp/exportar-empresa.php '<empresa>' --ini=$INI --listar"`
   - Saida com codigo 2 e uma lista: o nome combina com mais de uma empresa (ou nenhuma).
     Mostre a lista ao usuario e pergunte o id. Nunca escolha por conta propria.
   - Leia "Tabelas que ficam de fora" e "Avisos". Se alguma tabela que parece ser da empresa
     ficou de fora, avise o usuario antes de seguir.

3. Exporte usando o **id** confirmado:
   `$SSH "$PHP /tmp/exportar-empresa.php <id> --ini=$INI --saida=/tmp"`
   A ultima linha e `ARQUIVO=/tmp/export-empresa-<id>-<nome>-<data>.zip`.
   (Se a extensao zip do PHP faltar no servidor, `ARQUIVO` e uma pasta so com CSVs:
   compacte com `tar czf` no servidor antes de baixar.)

4. Baixe para a pasta de destino local com `scp -P 2222`.

5. Apague do servidor o zip, a pasta `export-empresa-*` correspondente e `/tmp/exportar-empresa.php`.
   Apague so esses caminhos exatos.

6. Informe ao usuario: caminho completo do zip local, total de linhas por tabela (do RESUMO.txt),
   tabelas que ficaram de fora e colunas omitidas (senhas/tokens).

## Regras

- Nunca rode o script com outra coisa que nao leitura; nao altere dados nem o `application.ini`.
- Nao imprima nem copie senhas do `application.ini`; o script le o arquivo sozinho.
- Nao envie o zip a ninguem: quem entrega ao cliente e o usuario.
- Fotos e anexos (arquivos) nao entram; os CSVs trazem so os nomes dos arquivos.
- Opcoes do script: `--excluir=t1,t2`, `--incluir-backups` (tabelas com nome de backup ficam
  de fora por padrao), `--env=`. Detalhes no cabecalho do proprio script.
- Tabelas globais (modelos, opcionais, origens) entram como "apoio", so com as linhas
  referenciadas. Se uma coluna de id nao achar a tabela certa (nome diferente), acrescente-a
  em `APELIDOS_APOIO` no script depois de conferir o join nos models.
