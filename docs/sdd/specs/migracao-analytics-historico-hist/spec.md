# Spec: Migrar o histórico `hist` do legado para a tabela `analytics` (`api-hyperf-to-migration`)

> Status: proposto — atualizado em 2026-12-18 com as decisões da spec irmã (`EXP` usa o layout de
> importação em `layout_id`; marca `user_is_support`) e com as respostas 1–4 deste spec (amostra de `hist`, `tipo` só
> `imp`/`exp`, `contract_name` pela consulta, validação de duplicados); consulta atualizada pelo
> usuário e `contract_name` resolvido uma vez por banco (2026-12-18)
> Spec irmã: `conciliadorweb:docs/sdd/specs/tabela-analytics-importacoes-exportacoes-logins` (cria a
> tabela `analytics`, grava os eventos novos e troca a fonte dos Indicadores; o pedido original
> está lá, em "Contexto → Pedido original")
> Slug: `migracao-analytics-historico-hist`
> Data da investigação: 2026-12-18
> Repositório: **`api-hyperf-to-migration`** (Hyperf 3.1 / Swoole). Os caminhos `app/...` são deste
> repositório; os prefixados com `conciliadorweb:` são de `/var/www/conciliadorweb`.

## Contexto

Os Indicadores do conciliadorweb passam a ler a tabela `analytics` (spec irmã). O histórico de
importações, exportações (e possivelmente logins) do sistema legado está na tabela `hist` de cada
banco `cont_*`. O usuário pediu um source novo neste repositório que leia `hist` com a consulta
abaixo e grave em `analytics`, com uma regra explícita: **usuário, empresa e layout não passam pelo
`fkMap()`**; são resolvidos na linha e, quando não existem no destino, a linha guarda o valor em
texto, como se o vínculo tivesse sido excluído.

Consulta informada pelo usuário:

```sql
select
pk as legacy_id,
h.inclusao created_at,
h.alteracao updated_at,
h.fk_empresa legacy_company_id,
h.fk_layout legacy_layout_id,
h.fk_usuario legacy_user_id,
h.lancamentos records_total,
tipo type
from hist h
```

Escopo: o source, o registro dele, os testes. A tabela de destino, o enum da tela de migração e
os widgets ficam na spec irmã.

## Investigação

Leitura do código (branch `orquestrador/2026-12-15-1500`, HEAD `3f36aa2`). Nenhum código foi
alterado. A tabela `hist` não foi consultada: os bancos legados `cont_*` são remotos e não estão
no Postgres local; não há dump do esquema legado no repositório, nem menção a `hist`
(`grep -rniw hist` sem resultados fora de `vendor/`).

### Evidências

- **Amostra de `hist` (CSV do usuário, 2026-12-18)**, com a consulta do pedido:

  | legacy_id | created_at | updated_at | company | layout | user | records_total | type |
  |---|---|---|---|---|---|---|---|
  | 51 | 2024-12-17 16:38:50.590 | 2024-12-17 16:39:05.286 | 280 | 20 | 3 | 765 | imp |
  | 52 | 2024-12-17 17:32:00.763 | 2024-12-17 17:32:20.784 | 280 | 1023 | 3 | 768 | imp |
  | 56 | 2024-12-17 18:07:18.829 | 2024-12-17 18:07:26.151 | 280 | 1024 | 3 | 765 | imp |
  | 57 | 2024-12-17 18:07:45.435 | 2024-12-17 18:07:47.954 | 280 | 1025 | 3 | 8 | imp |

  (mais 53–55, iguais à 51 em empresa/layout/usuário/contagem). `pk` inteiro e crescente; `tipo`
  em **minúsculas**; datas com milissegundos.

- **Como um source funciona.** `app/PullMode/Source/AbstractLegacySource.php`: `entity()` (:44),
  `targetTable()` (:59), `sql()` (:67); padrões `fkMap()` = `['legacy_contract_id' => 'contracts']`
  (:92-97), `chunkSize()` 1000 (:72), `paginationKey()` `legacy_id` (:81), `normalizeStrings()`
  true (:120), `countSql()` null (:132). Keyset só quando o SQL tem `:last_id` e `:limit`
  (:234-266); sem eles carrega tudo de uma vez e, numa retomada, devolve vazio (:259-261).
- **Pipeline.** `app/Service/EntityMigrator.php:51-335`: `transformRow` no produtor (:150-153);
  idempotência por `migration_id_mappings` `(entity, legacy_id, scope)` (:221); `recordPrepPrepare`
  (`app/Trait/RecordPreparation.php:194-239`) remove `legacy_id`, gera uuid7, resolve o `fkMap`.
  **Toda chave que sobra no registro vira coluna do insert** (`ParallelInsertService.php:56`):
  `legacy_*` não removido ou alias com nome diferente da coluna quebra o chunk inteiro.
- **fkMap.** `RecordPreparation.php:119-142`: alvo não encontrado → coluna fica nula, sem texto.
  Nenhum source atual guarda nome quando o alvo não existe.
- **Resolução na linha (precedente).** `app/PullMode/Source/RuleSource.php:114-123` e
  `ReplicatedLayoutSource.php:46-55`: `IdMappingService::resolve($entity, $legacyId, $contractId)`
  (`app/Service/IdMappingService.php:123`), `unset` do `legacy_*`, grava o uuid ou null.
  `EntityMigratorTest.php:304-324` documenta a armadilha de manter no `fkMap` um campo já resolvido.
- **Contrato.** O escopo do job (`legacy_db`) vira o uuid do contrato em
  `recordPrepResolveContractIdFK` (`RecordPreparation.php:148-183`); lança erro sem o mapeamento
  `contracts`.
- **Mapeamentos disponíveis.** `users` ← `usuarios.pk` (`UserSource.php:57`; pula o usuário de
  suporte, :64); `companies` ← `empresas.pk` (`CompanySource.php:45`; pula `pk = 0`, :72);
  `layouts` ← `layout.pk`, só layouts **IMP** visíveis (`LayoutSource.php:199-209`) e replicados
  (`ReplicatedLayoutSource.php:57-66`). Layout de exportação vai para `layouts_admin` por
  `lookup_cache` (`CompanyLayoutSource.php:100`), não para `layouts`.
- **Nomes no legado.** `usuarios.nome`, `empresas.razaosocial`, `layout.nome`. A consulta do
  usuário não faz join com essas tabelas.
- **Destino.** O migrator nunca cria tabela em `conciliador_web` (`docs/ai/database.md:41`).
  Sem a tabela, cada chunk falha e a entidade termina `completed_with_errors`
  (`ParallelInsertService.php:63-69`, `EntityMigrator.php:319`).
- **Testes.** Molde: `test/Cases/Unit/PullMode/Source/ReplicatedLayoutSourceTest.php` (SQL :40-62,
  entidade/destino :64-71, ordem no registry :73-80, `fkMap` :90-93, `transformRow` com
  `IdMappingService` mockado por `injectProperty` :95-123). `MigrationOrchestratorTest.php:211-216`
  instancia todo source com `new $sourceClass()`: construtor sem argumentos.

### Causa raiz

**C1. Não existe source para `hist`.** Nada lê a tabela nem grava em `analytics`.

**C2. O `fkMap()` não atende a regra pedida.** Ele grava null quando o alvo não existe
(`RecordPreparation.php:134-138`); o pedido é guardar o valor em texto.

### Agravantes

**A1. A consulta como está quebraria o insert.** `records_total` não é coluna do destino
(`records_count`), e os `legacy_company_id`/`legacy_layout_id`/`legacy_user_id` precisam sair do
registro depois de resolvidos.

**A2. A consulta não tem keyset.** Sem `:last_id`/`:limit`, carrega `hist` inteira e não retoma
(`AbstractLegacySource.php:259-261`); `docs/ai/architecture.md:260` exige keyset em source novo.

**A3. Layout de exportação não está em `layouts`.** Layouts de exportação do legado vão para
`layouts_admin` por `LookupCacheService::resolve('layouts_admin', $legacy)`
(`CompanyLayoutSource.php:99-102`), não para o mapeamento `layouts`. A spec irmã decidiu que a
linha `EXP` guarda o **layout de importação** em `layout_id`. Se `hist.fk_layout` das linhas `exp`
apontar para o layout de exportação, ele não resolve em `layouts` e cai no texto (Questão 6).
*Resolvido em 2026-12-18 (resposta 6): `hist.fk_layout` é sempre o layout de importação, também
nas linhas `exp`; resolve pelo mapeamento `layouts`.*

**A4. `normalizeStrings()` deixa os nomes em maiúsculas.** Igual ao que os sources de empresa e
usuário já gravam; só importa se a spec irmã comparar nomes.

**A5. `tipo` vem em minúsculas e só tem `imp`/`exp`.** O destino aceita `IMP`/`EXP`/`LGN`
(`CHECK` da spec irmã): sem `UPPER`, todo chunk falharia. Não há login no legado.

## Objetivo

Uma execução da migração copia todas as linhas de `hist` do banco legado para `analytics`, uma
vez, retomável, com usuário, empresa e layout resolvidos quando existem e com o nome em texto
quando não existem.

## Requisitos

### Funcionais

- **RF1.** Source `AnalyticsSource`: entidade `analytics`, destino `analytics`, registrada no fim
  de `EntityMetadataRegistry::sources()` (depois de todas as dependências).
- **RF2.** Cada linha de `hist` vira uma linha de `analytics` com `created_at`/`updated_at` do
  legado, `records_count` = `lancamentos`, `type` = `tipo` e `contract_id` do escopo do job.
- **RF3.** `user_id`, `company_id` e o layout resolvidos por linha e **fora** do `fkMap()`:
  usuário, empresa e layout por `IdMappingService::resolve` (layout pelo mapeamento `layouts`, em
  `layout_id`, nas linhas `IMP` e `EXP`). `contract_id` continua pelo fluxo padrão.
- **RF4.** Quando o id não resolve, a FK fica nula e `user_name`/`company_name`/`layout_name`
  recebem o nome do legado (join na consulta) ou, se nem o legado tiver o registro (join nulo),
  o texto fixo **`DESCONHECIDO`** (resposta 5). Quando resolve, o nome também é gravado (mesma
  regra da spec irmã: nome sempre presente).
- **RF5.** Reexecutar ou retomar não duplica (`migration_id_mappings`, entidade `analytics`).
- **RF6.** `fk_*` igual a 0 ou nulo grava FK e nome nulos: não há vínculo, então não é
  `DESCONHECIDO`.
- **RF7.** ~~Linha de login (`LGN`) grava `records_count = 1`~~ — descartado (2026-12-18): o legado
  só tem `imp`/`exp` (resposta 2).
- **RF8.** `type` gravado em maiúsculas (`IMP`/`EXP`); linha com outro `tipo` não é migrada e
  aparece na validação de duplicados (D4).
- **RF9.** `contract_name` é resolvido **uma vez por execução** (a migração é por banco e o
  contrato é o mesmo em todas as linhas) e injetado em cada linha; a consulta devolve `null`
  nessa coluna.

### Não-funcionais

- **RNF1.** Paginação por keyset em `hist.pk`, chunk padrão; `countSql()` para a barra de
  progresso.

## Design (direção)

### D1. Consulta com keyset, nomes e aliases do destino (resolve C1, A1, A2; RF2, RF4, RNF1)

Consulta atualizada pelo usuário (2026-12-18), mais três ajustes obrigatórios marcados com
`-- (ajuste)`: `UPPER` no tipo (o `CHECK` do destino só aceita maiúsculas e o legado grava
`imp`/`exp`), o filtro dos tipos válidos e o keyset de `PlanItemSource.php:64-66` (sem
`:last_id`/`:limit` o pipeline carrega tudo de uma vez e não retoma, A2):

```sql
SELECT
    h.pk AS legacy_id,
    CURRENT_DATABASE() AS legacy_contract_id,
    h.fk_empresa legacy_company_id,
    h.fk_layout legacy_layout_id,
    h.fk_usuario legacy_user_id,

    NULL contract_name,
    e.razaosocial company_name,
    l.nome layout_name,
    u.nome user_name,
    false user_is_support,
    h.lancamentos records_count,
    UPPER(h.tipo) "type",                                          -- (ajuste)
    h.inclusao created_at,
    h.alteracao updated_at
FROM hist h
LEFT JOIN empresas e ON e.pk = h.fk_empresa
LEFT JOIN layout l ON l.pk = h.fk_layout
LEFT JOIN usuarios u ON u.pk = h.fk_usuario
WHERE LOWER(h.tipo) IN ('imp', 'exp')                              -- (ajuste)
  AND h.pk > COALESCE(CAST(NULLIF(:last_id, '') AS INTEGER), 0)    -- (ajuste)
ORDER BY h.pk                                                      -- (ajuste)
LIMIT :limit                                                       -- (ajuste)
```

`legacy_contract_id = CURRENT_DATABASE()` segue o padrão de `CompanySource.php:60`: o `fkMap()`
padrão (`legacy_contract_id => contracts`) resolve `contract_id` e remove o campo.

`countSql()`: `SELECT COUNT(*) AS count FROM hist WHERE LOWER(tipo) IN ('imp', 'exp')`. Colunas e
`pk` inteiro confirmados pela amostra (resposta 1).

Colunas do destino que o source preenche (schema completo em
`conciliadorweb:docs/sdd/specs/tabela-analytics-importacoes-exportacoes-logins/spec.md`, D1):
`id` (gerado pelo pipeline), `contract_id` (via `legacy_contract_id`), `contract_name` (D5),
`company_id`, `company_name`, `layout_id`, `layout_name`, `user_id`, `user_name`,
`user_is_support` (`false` na consulta: o legado só tem `imp`/`exp`, e a marca só filtra logins),
`records_count`, `type`, `created_at`, `updated_at`. A idempotência é o `migration_id_mappings`.

### D2. Resolução na linha com texto de fallback (resolve C2; RF3, RF4, RF6)

`transformRow` com `#[Inject] IdMappingService` (padrão `ReplicatedLayoutSource`): para cada par
(`legacy_user_id` → `users` / `user_id` / `user_name`, `legacy_company_id` → `companies` /
`company_id` / `company_name`, `legacy_layout_id` → `layouts` / `layout_id` / `layout_name`, nas
linhas `IMP` e `EXP`), resolver, gravar o uuid ou null, preencher o nome com o do join ou com `DESCONHECIDO`, e `unset` do `legacy_*`. `fkMap()` fica só
com o padrão do contrato.

### D5. `contract_name` resolvido uma vez e injetado em cada linha (RF9)

O nome do contrato é o mesmo para todas as linhas do banco, então não vai na consulta paginada nem
é buscado por linha. `AnalyticsSource` sobrescreve `paginate(string $connection, ?string $lastId,
int $limit)` (o único método do pipeline que recebe a conexão legada; `transformRow` só recebe o
escopo): na primeira chamada lê o nome uma vez e guarda numa propriedade da instância, indexada
pela conexão (`private array $contractNames = []`); em todas as chamadas chama
`parent::paginate(...)` e preenche `contract_name` em cada linha devolvida. Vale também na
retomada (o primeiro `paginate` com `last_id` preenchido resolve o nome do mesmo jeito).

Fonte do nome: a mesma expressão com que `ContractSource` grava `contracts.name`
(`ContractSource.php:69`), para o texto bater com o contrato migrado:

```sql
SELECT COALESCE(NULLIF(fantasia, ''), razaosocial) AS name
FROM contrato
WHERE pk <> 0
ORDER BY pk
LIMIT 1
```

Sem linha em `contrato` (não acontece num banco migrável: a entidade `contracts` aborta o job
antes, `MigrationOrchestrator.php:155-162`), o nome fica `null`. A instância é criada sem argumentos
(`MigrationOrchestratorTest.php:211-216`), então o cache é propriedade comum, sem construtor.

### D3. Registro e testes (RF1, RF5)

Entrada no fim de `EntityMetadataRegistry::sources()`; teste
`test/Cases/Unit/PullMode/Source/AnalyticsSourceTest.php` no molde do
`ReplicatedLayoutSourceTest`: forma do SQL (keyset, aliases), entidade/destino, ordem no
registry, `fkMap` sem user/company/layout, `transformRow` com alvo resolvido, não resolvido (nome
do legado), não resolvido sem nome (`DESCONHECIDO`) e `fk = 0`; um caso com as linhas da amostra
(51, 52, 57); `paginate` com a conexão mockada mostrando o nome do contrato lido **uma** vez
em duas páginas e injetado em todas as linhas.

### D4. Regras na validação de duplicados (resposta 4)

Método `analyticsRules()` em `app/Service/LegacyDuplicateValidationService.php`, incluído em
`rules()` (:100), no padrão de `ignoredConciliationTermRules()` (:895-929), com
`buildInvalidRowsRule` (:1237) e entidade `analytics`, tabela `hist`:

- `invalid_type`: `tipo` fora de `imp`/`exp` (sem diferenciar maiúsculas) — linhas que o source pula;
- `invalid_records_total`: `lancamentos` nulo ou negativo (o destino exige `>= 0`);
- `missing_created_at`: `inclusao` nula.

Empresa, layout ou usuário inexistentes **não** entram como violação: viram texto (RF4).

## Não-objetivos

- Criar a tabela `analytics` ou o case do enum da tela de migração (spec irmã).
- Mudar o `fkMap()` ou o `recordPrepResolveForeignKeysFromMap` para os outros sources.
- Resolver layout de exportação (`layouts_admin`): a linha `EXP` usa o layout de importação.

## Critérios de aceite

1. **CA1** (RF1, RNF1). `AnalyticsSource` está no registry depois de `CompanySource`,
   `LayoutSource`, `ReplicatedLayoutSource` e `UserSource`; o SQL tem `:last_id`/`:limit`.
2. **CA2** (RF2). Teste de `transformRow`/registro mostra `records_count` e `type` nos nomes do
   destino e nenhum `legacy_*` sobrando.
3. **CA3** (RF3, RF4). Usuário, empresa e layout mapeados → uuid + nome; não mapeados → null + nome
   do legado; sem registro no legado → null + `DESCONHECIDO`. Linhas `IMP` e `EXP` resolvem o
   layout pelo mapeamento `layouts` em `layout_id`.
4. **CA4** (RF6). `fk_empresa = 0` ou `fk_layout = 0` → FK e nome nulos.
5. **CA5** (RF5). Migração rodada duas vezes no mesmo contrato não duplica linhas em `analytics`
   (validação manual depois do deploy da spec irmã).
6. **CA6** (RF8). `tipo = 'imp'` grava `IMP`; `tipo = 'exp'` grava `EXP`; outro valor não é migrado.
7. **CA7** (D4). A validação de duplicados aponta linhas de `hist` com `tipo` inválido,
   `lancamentos` nulo/negativo ou `inclusao` nula.
8. **CA8** (RF9, D5). Todas as linhas migradas de um banco têm o mesmo `contract_name`, igual a
   `contracts.name` do contrato migrado; a consulta do nome roda uma vez por execução.

## Riscos

- Ordem de deploy: o source só funciona depois da migration da spec irmã.
- `lancamentos` nulo ou negativo quebra o chunk inteiro (`CHECK` do destino); a regra
  `invalid_records_total` (D4) avisa antes de migrar.

## Questões em aberto

1. **Esquema de `hist`.** Confirmar num banco `cont_*`: `pk` inteiro e crescente, nomes
   `inclusao`, `alteracao`, `fk_empresa`, `fk_layout`, `fk_usuario`, `lancamentos`, `tipo`.

   **Resposta (2026-12-18):** CSV de amostra (ver Evidências); confirmado.
2. **Valores de `tipo`.** Quais existem em `hist`? Só `IMP`/`EXP`, ou também login? Valor fora da
   lista: pula a linha (recomendado) ou grava assim mesmo?

   **Resposta (2026-12-18):** no legado só existe `imp` | `exp` (RF7 descartado, RF8).
3. **`contract_name` nas linhas migradas.** Deixar nulo (recomendado: o contrato sempre existe no
   momento da migração) ou preencher com o nome do contrato do legado?

   **Resposta (2026-12-18):** o usuário ajusta a consulta a partir do schema da tabela (D1 da spec
   irmã) → `contract_name` vem da consulta (RF9).

   **Atualização (2026-12-18):** a consulta devolve `null`; o nome é resolvido uma vez por banco
   e injetado em cada linha (RF9, D5).
4. **Validação de duplicados.** `LegacyDuplicateValidationService` tem regras por source; o histórico
   não tem chave natural. Fica fora (recomendado) ou quer alguma checagem?

   **Resposta (2026-12-18):** sim → D4.
5. **"Valor em texto".** Entendi como o **nome** (`razaosocial`/`nome`) e, só se o legado também
   não tiver o registro, o id legado. Se a intenção era sempre o id legado em texto, a consulta
   não precisa dos joins.

   **Resposta parcial (2026-12-18):** o usuário pediu o schema para decidir; em aberto.

   **Atualização (2026-12-18):** a consulta do usuário traz o nome pelos joins → o texto é o
   **nome**. Falta confirmar só o caso em que nem o legado tem o registro (join nulo): gravar o id
   legado em texto (como está no RF4) ou deixar o nome nulo?

   **Resposta (2026-12-18):** gravar o nome `DESCONHECIDO` (RF4).

6. **`fk_layout` nas linhas `exp`.** Em `hist`, as linhas `exp` guardam o layout de importação
   (que resolve em `layouts`) ou o de exportação (que cairia no texto)? Uma linha `exp` da amostra
   ajuda a confirmar.

   **Resposta (2026-12-18):** só layout de importação; por isso o conciliadorweb também usa o
   layout de importação nas linhas `EXP` (A3 resolvido).

## Arquivos envolvidos

- `app/PullMode/Source/AnalyticsSource.php` (novo)
- `app/Service/EntityMetadataRegistry.php:62-92`
- `test/Cases/Unit/PullMode/Source/AnalyticsSourceTest.php` (novo)
- `app/Service/LegacyDuplicateValidationService.php:100` (novo `analyticsRules()`)
- `conciliadorweb:database/migrations/<data>_create_analytics_table.php` (spec irmã, pré-requisito)
