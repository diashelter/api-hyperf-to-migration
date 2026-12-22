# Spec: Telefone e celular da empresa — gravar só os números e alertar o que passa do limite (`api-hyperf-to-migration`)

> Status: proposto — questões respondidas em 2026-12-16 (alerta mede só os números; acima de 15 números a
> migração falha; `contrato.telefone` fica fora)
> Slug: `migracao-empresas-telefone-celular-limite`
> Data da investigação: 2026-12-16
> Repositório: **`api-hyperf-to-migration`** (Hyperf 3.1 / Swoole), branch `orquestrador/2026-12-15-1500`,
> commit `92503b4`. Os caminhos `app/...` são deste repositório; os prefixados com `conciliadorweb:`
> são de `/var/www/conciliadorweb`.
> Spec relacionada: `validacao-tamanho-campos-sources` (a mesma verificação para os demais campos)

## Contexto

Em 2026-12-16 a migração de um contrato falhou ao gravar as empresas:

```
SQLSTATE[22001]: String data, right truncated: ERROR: value too long for type character varying(15)
(SQL: insert into "companies" (...) values (...))
```

A mensagem do Postgres não diz qual coluna nem qual linha estourou, e a verificação feita antes da
migração não acusou nada.

Pedido do usuário:

1. em `LegacyDuplicateValidationService`, um verificador de telefone e celular maiores que o limite de
   caracteres;
2. na consulta de empresas (`CompanySource`), um replace para trazer **apenas os números** nesses dois
   campos.

Escopo: `empresas.telefone` → `companies.phone` e `empresas.celular` → `companies.phone_cell`.

## Investigação

Leitura do log do erro e do código, limites das colunas no Postgres de dev (`information_schema`) e
simulação das expressões SQL no mesmo Postgres com linhas fictícias. O banco legado (servidor remoto)
**não** foi consultado: não se sabe quantas empresas têm o problema em outros contratos. Nenhum código
foi alterado e nenhum dado foi gravado.

### Evidências

| O quê | Onde | Achado |
|---|---|---|
| Limite no destino | `companies.phone`, `companies.phone_cell` | As duas são `varchar(15)`. São as únicas colunas de 15 caracteres da tabela. |
| Valor que estourou | log, empresa de código 194 | `phone_cell` = `(19) 9 9712-0399`, **16** caracteres. É o único valor do lote acima do limite. |
| Origem dos campos | `app/PullMode/Source/CompanySource.php:50` e `:58` | `telefone` e `celular` são copiados sem tratamento. O `cnpj` (`:49`) já passa por `REGEXP_REPLACE(..., '[^0-9]', '', 'g')`. |
| Verificação prévia | `app/Service/LegacyDuplicateValidationService.php:401-474` | `companyRules()` confere CNPJ, regime tributário, código duplicado e referências. Nada sobre telefone. |
| Regras do source | `CompanySource.php:82-90` | `validationRules()` não cita os campos e, de todo modo, nada em `app/` chama esse método. |
| Alcance da falha | `app/Service/ParallelInsertService.php:39`, `:56-70` | O `INSERT` é feito por lote de até `MIGRATION_CHUNK_SIZE` (1000) linhas. Se uma falha, o lote inteiro conta como `failed`. |
| Retomada | `app/Service/EntityMigrator.php:69`, `:293` | `last_id` avança mesmo quando o lote falha. Retomar o mesmo job continua depois do lote perdido. |
| Continuação do job | `app/Service/MigrationOrchestrator.php:156-163` | Só `contracts` aborta a migração. Com `companies` em erro, as entidades seguintes rodam sem as empresas do lote. |
| Exibição do alerta | `conciliadorweb:app/Enums/DatabaseMigration/DatabaseMigrationRuleEnum.php` (`optionalFrom`) | Regra sem rótulo no enum aparece com o código cru (ex.: `phone_too_long`). |
| Máscara na tela de empresas | `conciliadorweb:app/Filament/App/Resources/CompanyResource/Schemas/CompanySchema.php:163-179` | Os dois campos usam a máscara `(99) 99999-9999`; gravar só números é compatível. |

### Simulação das expressões

`REGEXP_REPLACE(campo, '[^0-9]', '', 'g')` aplicado a valores fictícios (o primeiro é o do log):

| Valor no legado | Tamanho original > 15 | Só números | Números > 15 |
|---|---|---|---|
| `(19) 9 9712-0399` | **sim** | `19997120399` (11) | não |
| `19 99621-5104` | não | `19996215104` (11) | não |
| `(19) 99712-0399` (15 exatos) | não | `19997120399` (11) | não |
| `(19) 3891-8495 / (19) 3891-2036` | **sim** | `19389184951938912036` (20) | **sim** |
| `1234567890123456` | **sim** | igual (16) | **sim** |
| `NAO TEM TELEFONE` | **sim** | vazio | não |
| `NULL` | — | `NULL` | — |

Com o replace, o caso do log deixa de quebrar a migração. O que ainda quebra é o campo com mais de 15
**números**, em geral dois telefones no mesmo campo.

**Exemplo no formato `(xx) x xxxx-xxxx`:** formatado, esse celular sempre ocupa 16 caracteres, um a mais que
o limite. É o formato do caso do log.

| Etapa | Valor | Tamanho | Resultado |
|---|---|---|---|
| Legado | `(19) 9 9712-0399` | 16 | Hoje o `INSERT` falha |
| Depois do replace | `19997120399` | 11 | Grava normalmente e não gera alerta |

### Causa raiz

**C1. O telefone e o celular vão para o destino com a formatação do legado.**
`CompanySource.php:50` e `:58` copiam o texto livre. Parênteses, espaços e traços contam no limite: um
celular de 11 números chegou com 16 caracteres.

**C2. Nada confere o tamanho desses campos antes do `INSERT`.** `companyRules()` não tem a regra, então o
problema só aparece como erro do Postgres, sem coluna nem empresa identificadas.

### Agravantes

**A1. Uma linha inválida descarta o lote inteiro**, e a retomada do job não volta a ele (Evidências:
"Alcance da falha" e "Retomada"). Fica registrado aqui, mas está fora do escopo.

## Objetivo

As empresas migram com telefone e celular só com números, e o que ainda não couber em 15 caracteres
aparece na verificação prévia, com a empresa e o valor identificados.

## Requisitos

### Funcionais

- **RF1.** `companies.phone` e `companies.phone_cell` recebem somente os dígitos de `empresas.telefone`
  e `empresas.celular`.
- **RF2.** `NULL` continua `NULL`. Um texto sem nenhum dígito vira texto vazio, como já acontece hoje
  com o campo vazio no legado.
- **RF3.** A verificação prévia acusa a empresa cujo telefone, depois do replace, passa de 15 números.
  Exatamente 15 não é acusado.
- **RF4.** O mesmo vale para o celular, em violação separada, para o usuário saber qual campo corrigir.
- **RF5.** Cada violação mostra o valor **original** do legado e o código da empresa (`pk`).
- **RF6.** A empresa `pk = 0` fica fora, como nas demais regras de `companies`.
- **RF7.** Um telefone com mais de 15 números não é cortado nem trocado por `NULL`: se a migração rodar sem
  a correção no legado, o `INSERT` falha, como hoje.
- **RF8.** As outras colunas de `CompanySource`, as regras existentes e o formato da resposta da
  verificação não mudam.

### Não-funcionais

- **RNF1.** A verificação e o source usam a mesma expressão de limpeza; um não pode mudar sem o outro
  (coberto por teste).
- **RNF2.** No máximo duas regras novas, isto é, duas consultas a mais em `empresas` por verificação
  (quatro quando há violação, por causa dos totais).

## Design (direção)

### D1. Replace no `CompanySource` (resolve C1; RF1, RF2)

Nas linhas `:50` e `:58`, no padrão do `cnpj` da linha `:49`:

```sql
REGEXP_REPLACE(telefone, '[^0-9]', '', 'g')   AS phone,
REGEXP_REPLACE(celular,  '[^0-9]', '', 'g')   AS phone_cell,
```

Sem `LEFT(..., 15)`: cortar gravaria um telefone errado sem avisar ninguém (decisão 2; RF7).

### D2. Duas regras em `companyRules()` (resolve C2; RF3 a RF6)

Duas chamadas a `buildInvalidRowsRule`, com `entity: 'companies'`, `table: 'empresas'`,
`rule: 'phone_too_long'` e `field` `phone` ou `phone_cell`. Consulta do telefone:

```sql
SELECT telefone AS value, COALESCE(pk::text, '') AS legacy_id
FROM empresas
WHERE pk <> 0
  AND LENGTH(REGEXP_REPLACE(telefone, '[^0-9]', '', 'g')) > 15
```

O limite fica numa constante da classe (ex.: `COMPANY_PHONE_MAX_LENGTH = 15`). As regras entram pelo
`rules()` e, por consequência, em `rules_checked` e no payload, sem outra mudança.

### D3. Rótulo no conciliadorweb (RF3, RF4)

Caso `PHONE_TOO_LONG = 'phone_too_long'` em `DatabaseMigrationRuleEnum`, com o rótulo "Telefone/celular
com mais de 15 caracteres". A coluna "Campo" da tela já diferencia `phone` de `phone_cell`. É mudança em
outro repositório, com commit próprio; sem ela, o alerta funciona, mas mostra o código da regra.

## Não-objetivos

- Validar se o telefone existe ou tem DDD, ou separar dois números do mesmo campo.
- Corrigir dados no banco legado ou empresas já migradas.
- Impedir a migração quando houver violação: a verificação continua só informando.
- Mudar o descarte do lote inteiro ou a retomada (A1).
- Tratar `contrato.telefone` (decisão 3) e os demais campos com limite, que ficam na spec
  `validacao-tamanho-campos-sources`.

## Critérios de aceite

1. **CA1** (RF1). Formato `(xx) x xxxx-xxxx`: com `celular = '(19) 9 9712-0399'`, a consulta do `CompanySource` devolve
   `phone_cell = '19997120399'`, e a empresa é gravada.
2. **CA2** (RF2). `telefone` `NULL` devolve `NULL`; `'N/T'` devolve texto vazio.
3. **CA3** (RF3, RF5). Empresa com `telefone = '(19) 3891-8495 / (19) 3891-2036'` gera a violação
   `phone_too_long`, campo `phone`, com esse valor original e o código da empresa.
4. **CA4** (RF4). Empresa com 16 números no celular gera a violação com campo `phone_cell`.
5. **CA5** (RF3). 15 números não geram violação; 16 geram. `(19) 9 9712-0399` não gera.
6. **CA6** (RF6, RF8). A empresa `pk = 0` não é acusada, e os testes existentes de
   `LegacyDuplicateValidationServiceTest` continuam passando.
7. **CA7** (RNF1). Um teste falha se a expressão de limpeza do `CompanySource` e a da regra divergirem.
8. **CA8** (RF7). A consulta do `CompanySource` devolve os 16 números de um telefone com 16, sem cortar.
9. **CA9** (D3). A tela de migração do Admin mostra o rótulo em português na violação.

## Riscos

- **Tipo das colunas no legado.** `REGEXP_REPLACE` exige texto. O nome e os valores indicam `varchar`,
  mas o banco legado não foi consultado. Confirmar no baseline e usar `::text` se preciso.
- **Números grudados.** `(19) 3891-8495 R2` vira `19389184952`: tem 11 dígitos, não é acusado e grava
  um número errado. O replace não distingue ramal de número.
- **Testes unitários não executam o SQL.** Os testes atuais usam mock de `Db` e comparam texto. CA1 a
  CA5 exigem rodar as expressões num Postgres, de dev ou de teste.

## Decisões (questões respondidas pelo usuário em 2026-12-16)

1. **O alerta mede o valor original ou só os números?** Só os números. A empresa 194 do log não aparece no
   alerta, porque o replace já resolve o caso dela.
2. **O que fazer se alguém migrar sem corrigir um telefone com mais de 15 números?** Manter a falha. Sem
   corte e sem `NULL`.
3. **Incluir `contrato.telefone` nesta spec?** Não. `ContractSource.php:79` tem o mesmo defeito, e uma falha em
   `contracts` aborta a migração inteira (`MigrationOrchestrator.php:156-163`), então ele fica como primeiro
   item da spec `validacao-tamanho-campos-sources`. O usuário pediu também um exemplo com o formato
   `(xx) x xxxx-xxxx`, incluído em "Simulação das expressões" e no CA1.

Nenhuma questão em aberto.

## Arquivos envolvidos

- `app/PullMode/Source/CompanySource.php`
- `app/Service/LegacyDuplicateValidationService.php`
- `test/Cases/Unit/Service/LegacyDuplicateValidationServiceTest.php`
- `test/Cases/Unit/PullMode/Source/CompanySourceTest.php` (novo)
- `conciliadorweb:app/Enums/DatabaseMigration/DatabaseMigrationRuleEnum.php`
