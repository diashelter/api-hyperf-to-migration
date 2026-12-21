# Validation: Migrar o histórico `hist` do legado para `analytics`

> Referência: [spec.md](./spec.md) · [tasks.md](./tasks.md)

## Medições de referência (antes)

Não se aplica: a spec não tem meta de tempo. Volume e tempo da entidade ficam no MV7, depois do
deploy.

## Execução

### T1 — 2026-12-21

Comando (pela trava do orquestrador, container `conciliador-migrator`):

```bash
ORCH_ROOT=/var/www/api-hyperf-to-migration ~/.claude/skills/orquestrar-specs/scripts/container.sh \
  vendor/bin/phpunit -c phpunit.unit.xml.dist <ARQUIVOS>
```

- **Caracterização, antes de qualquer mudança:** `ReplicatedLayoutSourceTest.php`,
  `MigrationOrchestratorTest.php`, `EntityMigratorTest.php`, `LegacyDuplicateValidationServiceTest.php`
  → **OK (42 tests, 140 assertions)**. Nenhuma falha pré-existente.
- **Depois dos alvos em skip** (os quatro arquivos + o novo `AnalyticsSourceTest.php`) →
  **OK, 73 tests, 140 assertions, 31 skipped**. Os 42 testes da caracterização continuam verdes;
  nenhum aviso de `#[CoversClass]` com a classe ainda inexistente (atributo mantido).
- **Alvos em skip (31)**, com a falha que cada grupo dá sem o skip (conferido rodando uma cópia
  sem os `markTestSkipped` em `runtime/`, removida depois):

  | Task | Arquivo | Alvos | Falha sem o skip |
  |---|---|---|---|
  | T2 | `AnalyticsSourceTest.php` | 6: `testSqlPaginatesByKeysetOnHistPk`, `testSqlFiltersAndUppercasesType`, `testSqlSelectsDestinationColumnNames`, `testCountSqlUsesSameTypeFilter`, `testEntityMappingAndTargetAreAnalytics`, `testFkMapOnlyResolvesContract` | `Error: Class "App\PullMode\Source\AnalyticsSource" not found` |
  | T3 | `AnalyticsSourceTest.php` | 17 (com data sets): `testTransformRowResolvesMappedLinksAndKeepsLegacyNames`, `testTransformRowKeepsLegacyNameWhenLinkWasNotMigrated`, `testTransformRowWritesDesconhecidoWhenLegacyHasNoRecord` (×3), `testTransformRowClearsLinkAndNameWhenLegacyFkIsEmpty` (×9: `null`/`0`/`'0'` × usuário/empresa/layout), `testTransformRowResolvesExportLayoutByImportLayoutMapping`, `testTransformRowLeavesOnlyDestinationColumnsAndPipelineKeys`, `testTransformRowWithSampleRows` | classe inexistente |
  | T3 | `EntityMigratorTest.php` | 2: `testMigrateInsertsAnalyticsRowWithDestinationColumnsOnly`, `testMigrateSkipsAnalyticsRowAlreadyMapped` | classe inexistente |
  | T4 | `AnalyticsSourceTest.php` | 3 (processo separado): `testPaginateReadsContractNameOnceAndInjectsItInEveryRow`, `testPaginateCachesContractNamePerConnection`, `testPaginateKeepsContractNameNullWhenContractIsMissing` | classe inexistente |
  | T5 | `AnalyticsSourceTest.php` | 1: `testRegistryRunsAnalyticsLastAfterItsDependencies` | falha de asserção: `AnalyticsSource::class` não está em `sources()` (`assertIsInt`) |
  | T6 | `LegacyDuplicateValidationServiceTest.php` | 2: `testAnalyticsRulesCheckHistRowsTheSourceCannotMigrate`, `testRulesIncludeAnalyticsRules` | `ReflectionException: Method ...::analyticsRules() does not exist`; e falha de asserção (nenhuma regra `analytics` em `rules()`) |

  Totais da sonda: `AnalyticsSourceTest` 27 testes → 26 errors + 1 failure; `EntityMigratorTest`
  15 → 2 errors; `LegacyDuplicateValidationServiceTest` 10 → 1 error + 1 failure.
- Nenhum arquivo em `app/` alterado.

### T2 — 2026-12-21

- `container.sh vendor/bin/phpunit -c phpunit.unit.xml.dist test/Cases/Unit/PullMode/Source/AnalyticsSourceTest.php test/Cases/Unit/PullMode/Source/ReplicatedLayoutSourceTest.php test/Cases/Unit/Service/MigrationOrchestratorTest.php`
  → **OK, 48 tests, 63 assertions, 21 skipped** (os 6 alvos da T2 verdes; os 21 em skip são T3–T5).
- Depois do `php-cs-fixer` no teste: `AnalyticsSourceTest.php` → OK, 27 tests, 32 assertions, 21 skipped.
- `container.sh composer analyse` → 1 erro, **pré-existente** e fora da spec:
  `config/autoload/async_queue.php:36 Class Hyperf\AsyncQueue\Handler\FailedHandler not found.`
  Nenhum erro em `app/PullMode/Source/AnalyticsSource.php`.

### T3 — 2026-12-21

- `container.sh vendor/bin/phpunit -c phpunit.unit.xml.dist test/Cases/Unit/PullMode/Source/AnalyticsSourceTest.php test/Cases/Unit/Service/EntityMigratorTest.php`
  → **OK, 42 tests, 182 assertions, 4 skipped** (os 17 alvos da T3 em `AnalyticsSourceTest` e os 2 em
  `EntityMigratorTest` verdes; os 13 testes anteriores de `EntityMigratorTest` continuam verdes; os 4
  em skip são da T4 e da T5).
- `testMigrateInsertsAnalyticsRowWithDestinationColumnsOnly`: o registro que chega ao `insertBatch`
  tem `contract_id` resolvido, FKs com os UUIDs, nomes em maiúsculas, `id` uuid v7 e nenhuma chave
  `legacy_*`; `storeBatch('analytics')`. `testMigrateSkipsAnalyticsRowAlreadyMapped`: `skipped = 1`,
  nada inserido (CA5, parte unitária).
- `php-cs-fixer --dry-run` em `AnalyticsSource.php` e `AnalyticsSourceTest.php` → 0 arquivos a corrigir.
- `container.sh composer analyse` → só o erro pré-existente (`config/autoload/async_queue.php:36`).

### T4 — 2026-12-21

- `container.sh vendor/bin/phpunit -c phpunit.unit.xml.dist test/Cases/Unit/PullMode/Source/AnalyticsSourceTest.php test/Cases/Unit/Service/EntityMigratorTest.php`
  → **OK, 42 tests, 191 assertions, 1 skipped** (os 3 alvos da T4 verdes, cada um em processo
  separado: `selectOne` uma vez para duas páginas, uma vez por conexão, e `contract_name` nulo sem
  nova leitura; T2/T3 continuam verdes; o skip restante é o da T5).
- `php-cs-fixer --dry-run` em `AnalyticsSource.php` e `AnalyticsSourceTest.php` → 0 arquivos a corrigir.
- `container.sh composer analyse` → só o erro pré-existente (`config/autoload/async_queue.php:36`).

### T5 — 2026-12-21

- `container.sh vendor/bin/phpunit -c phpunit.unit.xml.dist test/Cases/Unit/PullMode/Source/AnalyticsSourceTest.php test/Cases/Unit/PullMode/Source/ReplicatedLayoutSourceTest.php test/Cases/Unit/Service/MigrationOrchestratorTest.php`
  → **OK, 48 tests, 167 assertions, 0 skipped** (`testRegistryRunsAnalyticsLastAfterItsDependencies`
  verde; ordem e unicidade de `entityNames()` e a instanciação de todos os sources sem argumentos
  continuam verdes).
- `git diff docs/ai/architecture.md` → só a linha nova `| última | AnalyticsSource | ...` (arquivo em LF).
- `php-cs-fixer --dry-run` em `EntityMetadataRegistry.php` e `AnalyticsSourceTest.php` → teste limpo;
  no registry, só `static fn(` em `entityNames()` (linha pré-existente, não tocada).
- `container.sh composer analyse` → só o erro pré-existente (`config/autoload/async_queue.php:36`).

### T6 — 2026-12-21

- `container.sh vendor/bin/phpunit -c phpunit.unit.xml.dist test/Cases/Unit/Service/LegacyDuplicateValidationServiceTest.php`
  → **OK, 10 tests, 78 assertions, 0 skipped** (`testAnalyticsRulesCheckHistRowsTheSourceCannotMigrate`
  e `testRulesIncludeAnalyticsRules` verdes; os testes de `validate()`, que contam as regras
  dinamicamente, continuam verdes).
- `container.sh composer analyse` → só o erro pré-existente (`config/autoload/async_queue.php:36`).
- `php-cs-fixer --dry-run` nos dois arquivos → só estilo pré-existente em linhas fora da spec (ver
  notas da T6); nada nas linhas novas.

### T7 — 2026-12-21 (validação final, só por testes e comandos)

Sem navegador (`navegador: false`) e sem migração real nem chamada aos endpoints do migrator: tudo
que depende de banco legado ou de destino ficou no roteiro `manual-validation`.

- `container.sh vendor/bin/phpunit -c phpunit.unit.xml.dist test/Cases/Unit/PullMode/Source/AnalyticsSourceTest.php test/Cases/Unit/PullMode/Source/ReplicatedLayoutSourceTest.php test/Cases/Unit/Service/EntityMigratorTest.php test/Cases/Unit/Service/MigrationOrchestratorTest.php test/Cases/Unit/Service/LegacyDuplicateValidationServiceTest.php`
  → **OK, 73 tests, 311 assertions, 0 skipped**.
- `grep -rn "vale a partir da T" test/Cases/Unit` → vazio (nenhum skip de T2–T6 sobrando).
- `grep -rn source_id app/PullMode/Source/AnalyticsSource.php` → vazio.
- `container.sh composer analyse` → 1 erro, **pré-existente** e fora da spec
  (`config/autoload/async_queue.php:36`, `Hyperf\AsyncQueue\Handler\FailedHandler` não encontrada);
  nenhum erro em arquivo desta spec.
- Registro que chega ao insert: `testMigrateInsertsAnalyticsRowWithDestinationColumnsOnly` confere
  que só há colunas do schema D1 da spec irmã (nenhuma chave `legacy_*`, sem `source_id`).

| CA | Evidência |
|---|---|
| CA1 | `testRegistryRunsAnalyticsLastAfterItsDependencies` (último, depois de `UserSource`, `LayoutSource`, `ReplicatedLayoutSource`, `CompanySource`); `testSqlPaginatesByKeysetOnHistPk` (`:last_id`/`:limit`); MV2 |
| CA2 | `testSqlSelectsDestinationColumnNames`, `testTransformRowLeavesOnlyDestinationColumnsAndPipelineKeys`, `testMigrateInsertsAnalyticsRowWithDestinationColumnsOnly` |
| CA3 | `testTransformRowResolvesMappedLinksAndKeepsLegacyNames`, `testTransformRowKeepsLegacyNameWhenLinkWasNotMigrated`, `testTransformRowWritesDesconhecidoWhenLegacyHasNoRecord` (×3), `testTransformRowResolvesExportLayoutByImportLayoutMapping`, `testTransformRowWithSampleRows`; MV3 |
| CA4 | `testTransformRowClearsLinkAndNameWhenLegacyFkIsEmpty` (×9: `null`/`0`/`'0'` × usuário/empresa/layout); MV3 |
| CA5 | parte unitária: `testMigrateSkipsAnalyticsRowAlreadyMapped`; completo só pelo MV5 (depois do deploy) |
| CA6 | `testSqlFiltersAndUppercasesType`, `testCountSqlUsesSameTypeFilter`; MV2 |
| CA7 | `testAnalyticsRulesCheckHistRowsTheSourceCannotMigrate`, `testRulesIncludeAnalyticsRules`; MV6 |
| CA8 | parte unitária: `testPaginateReadsContractNameOnceAndInjectsItInEveryRow`, `testPaginateCachesContractNamePerConnection`, `testPaginateKeepsContractNameNullWhenContractIsMissing`; igualdade com `contracts.name` só pelo MV4 |

Roteiro `manual-validation` revisado: MV1–MV7 já cobrem os itens pedidos na T7; sem mudanças.

## Medições finais (depois)

Não se aplica (sem meta de custo; ver MV7).

## manual-validation

Validações manuais do usuário. O roteiro abaixo foi montado a partir dos RFs e CAs do spec. Quem
preenche **Status**, **Data** e **Observações** é o usuário; o agente não marca nenhum item como
`ok`. Status possíveis: `pendente`, `ok`, `falhou` (descreva o que viu) ou `n/a` (com o motivo).

### MV1. Depois do deploy — tabela `analytics` existe (pré-requisito)
- **Passos:** confirmar que a migration `create_analytics_table` do conciliadorweb (spec irmã
  `tabela-analytics-importacoes-exportacoes-logins`) está aplicada no banco de destino do ambiente e
  que o migrator com esta versão está no ar (`conciliador-migrator` e workers reiniciados).
- **Esperado:** `\d analytics` no destino mostra as colunas do D1 da spec irmã; o worker sobe sem erro.
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV2. Migrar um banco `cont_*` e conferir contagens (RF1, RF2, CA1, CA6)
- **Passos:** disparar `POST /api/v1/migration/database` com o `legacy_db`; acompanhar o job; no
  legado, `SELECT COUNT(*) FROM hist WHERE LOWER(tipo) IN ('imp', 'exp')` e
  `SELECT UPPER(tipo), COUNT(*) FROM hist GROUP BY 1`; no destino,
  `SELECT type, COUNT(*) FROM analytics WHERE contract_id = <uuid> GROUP BY type`.
- **Esperado:** entidade `analytics` `completed`, `target` e `inserted` iguais ao total do legado;
  contagem por `type` igual (só `IMP`/`EXP`); `records_count` igual a `lancamentos` numa amostra de
  `legacy_id`.
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV3. Nomes e vínculos (RF3, RF4, RF6, CA3, CA4)
- **Passos:** no destino, conferir uma amostra de linhas de `analytics` do contrato contra `hist`
  (com os joins de `empresas`, `layout`, `usuarios`) e os mapeamentos.
- **Esperado:** usuário/empresa/layout migrados → FK preenchida + nome; layout não migrado (ex.:
  invisível ou sem empresa) → `layout_id` nulo e nome do legado; `fk_*` sem registro no legado →
  `DESCONHECIDO`; `fk_empresa = 0`/`fk_layout = 0` → FK e nome nulos; linhas `EXP` com `layout_id`
  do layout de importação.
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV4. `contract_name` (RF9, CA8)
- **Passos:** `SELECT DISTINCT contract_name FROM analytics WHERE contract_id = <uuid>` e
  `SELECT name FROM contracts WHERE id = <uuid>`.
- **Esperado:** uma linha só, igual a `contracts.name`.
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV5. Rodar duas vezes não duplica (RF5, CA5)
- **Passos:** disparar um segundo job para o mesmo banco e recontar `analytics` do contrato.
- **Esperado:** mesmo total; no job, `analytics` com `inserted = 0` e `skipped` = total.
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV6. Validação de duplicados (D4, CA7)
- **Passos:** `GET /api/v1/migration/database/duplicates?legacy_db=<banco>`.
- **Esperado:** lista as regras `analytics` (`invalid_type`, `invalid_records_total`,
  `missing_created_at`) quando houver linhas assim em `hist`; num banco sem elas, nenhuma violação
  `analytics`.
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV7. Volume e tempo (RNF1)
- **Passos:** num banco grande, anotar quantas linhas de `hist` foram migradas e quanto tempo a
  entidade `analytics` levou no job.
- **Esperado:** tempo aceitável para o volume; se alto, avaliar incluir `analytics` em
  `MIGRATION_ID_MAPPING_CACHE_SKIP` (fora desta spec).
- **Status:** pendente
- **Data:** —
- **Observações:** —
