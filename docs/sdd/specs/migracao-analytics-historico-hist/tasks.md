# Tasks: Migrar o histórico `hist` do legado para a tabela `analytics`

> Referência: [spec.md](./spec.md)
> Slug: `migracao-analytics-historico-hist`
> Repositório: `/var/www/api-hyperf-to-migration` (todos os caminhos são deste repositório, salvo os
> prefixados com `conciliadorweb:`)

Ordem: T1 (baseline) → T2 (classe, SQL e contagem) → T3 (`transformRow`) → T4 (`paginate` com o
`contract_name`) → T5 (registro) → T6 (regras de validação) → T7 (validação final).
T2 → T3 → T4 → T5 em sequência: o source só entra no registry (T5) depois de completo, para que
nenhuma execução grave linhas sem nome nem vínculo. A T6 só depende da T1 e pode rodar em qualquer
ponto antes da T7.

Decisões já tomadas (respostas da spec, 2026-12-18):
- **Resposta 1 (esquema de `hist`):** confirmado pela amostra CSV do usuário (spec → Evidências):
  `pk` inteiro e crescente, `inclusao`/`alteracao` com milissegundos, `fk_empresa`, `fk_layout`,
  `fk_usuario`, `lancamentos`, `tipo` em minúsculas. Linhas 51, 52, 56, 57 (e 53–55, iguais à 51)
  servem de dados dos testes.
- **Resposta 2 (`tipo`):** o legado só tem `imp` e `exp`. **RF7 descartado** (não há `LGN` no legado;
  nenhuma task trata login). Linha com outro `tipo` não é migrada (RF8) e aparece na validação (D4).
- **Resposta 3 + consulta atualizada:** a consulta é a do usuário (D1), com os ajustes obrigatórios
  marcados `-- (ajuste)` na spec: `UPPER(h.tipo)`, filtro `LOWER(h.tipo) IN ('imp', 'exp')` e
  keyset em `h.pk` (`:last_id`/`:limit`, padrão de `PlanItemSource.php:64-66`). A consulta devolve
  `NULL contract_name` e `false user_is_support`.
- **D5 (`contract_name`):** resolvido **uma vez por banco** em `paginate()` (o único método que
  recebe a conexão legada), guardado numa propriedade indexada pela conexão e injetado em cada linha.
  Fonte: a mesma expressão de `ContractSource.php:69` (`COALESCE(NULLIF(fantasia, ''), razaosocial)`
  de `contrato`, `pk <> 0`, `ORDER BY pk LIMIT 1`).
- **Resposta 4 (validação de duplicados):** sim → D4, método `analyticsRules()` em
  `LegacyDuplicateValidationService`, incluído em `rules()`.
- **Resposta 5 (texto de fallback):** o texto é o **nome** vindo dos joins; se nem o legado tiver o
  registro (join nulo), grava `DESCONHECIDO`. `fk_*` nulo ou `0` → FK e nome nulos (RF6).
- **Resposta 6 (layout das linhas `exp`):** `hist.fk_layout` é sempre o layout de **importação**,
  também nas linhas `exp`. Resolve pelo mapeamento `layouts` em `layout_id`, sem distinguir o tipo
  (a spec irmã grava o layout de importação na linha `EXP`). Nada de `layouts_admin`.
- **Schema de destino** (D1 da spec irmã `conciliadorweb:docs/sdd/specs/tabela-analytics-importacoes-exportacoes-logins/spec.md`):
  `id`, `contract_id`, `company_id`, `layout_id`, `user_id`, `contract_name`, `company_name`,
  `layout_name`, `user_name`, `user_is_support` (NOT NULL default false), `records_count` (NOT NULL,
  `CHECK >= 0`), `type` (`CHECK IN ('IMP','EXP','LGN')`), `created_at`, `updated_at`. **Não existe
  coluna `source_id`**: o registro que chega ao insert não pode ter nenhuma chave fora dessa lista
  (`ParallelInsertService.php:56` insere todas as chaves como colunas).

Pré-requisito externo (não é task deste repositório): a migration `create_analytics_table` do
conciliadorweb (spec irmã) precisa estar aplicada no banco de destino **antes** de migrar de verdade.
Sem ela, todo chunk falha e a entidade termina `completed_with_errors`
(`ParallelInsertService.php:63-69`). Os testes daqui não dependem dela (tudo em mock). Fica no roteiro
`manual-validation` como MV "Depois do deploy".

Achados ao escrever as tasks (conferidos no código em 2026-12-18; a spec não foi alterada):
- **`legacy_contract_id` não é resolvido pelo `fkMap`, e sim antes dele.** Com `hasContractId()`
  verdadeiro (padrão), `EntityMigrator.php:96-101` chama `recordPrepResolveContractIdFK`
  (`app/Trait/RecordPreparation.php:148-183`), que resolve `legacy_contract_id` em `contract_id` e
  remove o campo; a entrada do `fkMap` padrão (`AbstractLegacySource.php:92-97`) encontra o campo
  vazio e só faz `unset` (`RecordPreparation.php:126-128`). O resultado é o descrito em D1: **não
  sobrescrever `fkMap()`**. `CURRENT_DATABASE()` coincide com o escopo do job porque o
  `LegacyConnectionFactory` confere o banco na conexão (`LegacyConnectionFactory.php:72-95`).
- **`normalizeStrings()` (padrão `true`) roda depois do `paginate()` e do `transformRow()`**
  (`RecordPreparation.php:207-208`, `:241-266`): aplica `mb_strtoupper` a todo campo texto que não
  termina em `_id`. Efeitos: `type` já sairia em maiúsculas (o `UPPER` do SQL fica redundante, mas o
  **filtro** continua necessário); `company_name`, `layout_name`, `user_name` e `contract_name` saem
  em maiúsculas (A4). O `contract_name` continua igual a `contracts.name`, porque o `ContractSource`
  também não sobrescreve `normalizeStrings()`. `DESCONHECIDO` já está em maiúsculas; datas não mudam;
  `user_is_support` é booleano e não é tocado. Não sobrescrever `normalizeStrings()`.
- **Assinatura de `paginate` confere com D5:** `paginate(string $connection, ?string $lastId, int $limit): array`
  (`AbstractLegacySource.php:234`). Dois cuidados: (1) o source é obtido por
  `$this->container->get($sourceClass)` (`MigrationOrchestrator.php:89`), ou seja, a **mesma
  instância** atende todos os jobs do worker; por isso o cache tem de ser indexado pela conexão, e o
  nome da conexão é único por banco (`LegacyConnectionFactory.php:54-65`). Efeito colateral aceito:
  se o nome do contrato mudar no legado entre dois jobs no mesmo processo, vale o nome lido no
  primeiro. (2) O `paginate` roda dentro de `withTransientDatabaseRetry` (`EntityMigrator.php:139-141`):
  uma repetição não deve reler o nome (o cache cobre).
- **`IdMappingService` entra por `#[Inject]` em propriedade**, como em
  `ReplicatedLayoutSource.php:28-29` e `RuleSource.php:26-27`. Nada de construtor: o source é criado
  com `new $class()` em `EntityMetadataRegistry::entityNames()` (`EntityMetadataRegistry.php:102-108`)
  e em `MigrationOrchestratorTest.php:211-216`. Nos testes, `injectProperty()`. `resolve()` guarda em
  cache também o resultado nulo (`IdMappingService.php:123-148`), então cada id legado distinto custa
  uma consulta por execução.
- **`empresas` tem a linha `pk = 0`** (o `CompanySource` a pula, `CompanySource.php:72`): o
  `LEFT JOIN` traz um `company_name` para `fk_empresa = 0`. O `transformRow` precisa **forçar o nome
  nulo** quando a FK é `0`/nula, não só a FK (RF6).
- **D4 `invalid_type` precisa de `tipo IS NULL` explícito.** O filtro do source
  (`LOWER(h.tipo) IN (...)`) também descarta `tipo` nulo, mas `NULL NOT IN (...)` é nulo em SQL, e a
  regra não pegaria essas linhas sem o `OR tipo IS NULL`.
- **`inclusao` nula não quebra o insert:** `recordPrepPrepare` grava `created_at = agora`
  (`RecordPreparation.php:222`). A regra `missing_created_at` (D4) avisa que a data migrada seria a
  da migração; o source não muda isso.
- **Usuário de suporte:** o `UserSource` não migra `suporte@integradorcontabil.net.br`
  (`UserSource.php:64`). As linhas de `hist` desse usuário ficam com `user_id` nulo, `user_name` do
  legado e `user_is_support = false` (fixo na consulta, D1). É o que a spec define; nenhuma task muda.
- **`lancamentos` nulo ou negativo quebra o chunk inteiro** (NOT NULL / `CHECK` do destino). A spec
  aceita o risco e só avisa pela regra `invalid_records_total` (D4); o source não faz `COALESCE`.

Banco legado: os bancos `cont_*` são **remotos**. Nenhuma task consulta esses bancos nem dispara
migração; tudo que depende deles está no roteiro `manual-validation` (T7).

Testes: só os arquivos alterados ou criados, nunca a suíte inteira, pela trava do orquestrador (ela
aplica o container `conciliador-migrator` e o contorno do `pgsql` quebrado — `exec_setup` monta
`/tmp/confd` sem `00_pgsql.ini` e o `exec` usa `PHP_INI_SCAN_DIR=/tmp/confd`, ver
`~/.claude/skills/orquestrar-specs/repos.json`):

```bash
ORCH_ROOT=/var/www/api-hyperf-to-migration ~/.claude/skills/orquestrar-specs/scripts/container.sh \
  vendor/bin/phpunit -c phpunit.unit.xml.dist <ARQUIVOS>
```

Análise estática: mesmo prefixo com `composer analyse` (PHPStan, `app/` e `config/`). Não rodar
`composer cs-fix` no repositório inteiro (há mudanças de outras specs sem commit na cópia de trabalho);
seguir `docs/ai/styleguide.md` à mão nos arquivos tocados (cabeçalho Hyperf, `declare(strict_types=1)`,
`! $x`, aspas simples, `ordered_class_elements`).

Convenções de teste (`docs/ai/testing.md`): classe `final`, estende `HyperfTest\UnitTestCase`,
`#[CoversClass]`, métodos `test…`, dependências `#[Inject]` trocadas por `injectProperty()`. Não há
banco nos unit tests (`phpunit.unit.xml.dist` só carrega `vendor/autoload.php`): o `Db` é simulado com
`Mockery::mock('alias:Hyperf\DbConnection\Db')`, e o teste que faz isso roda em processo separado
(`#[RunInSeparateProcess]` + `#[PreserveGlobalState(false)]` no método, molde
`LegacyDuplicateValidationServiceTest.php:76-77`). Alvo que ainda não vale: `$this->markTestSkipped('vale a partir da Tn')`
na primeira linha; a task indicada remove o skip.

Cuidados com a cópia de trabalho: há muitas mudanças de outras specs sem commit (ver `git status`).
Não descartar, não fazer stash, não tocar em arquivos fora das tasks. `docs/ai/architecture.md` está
com **CRLF** no disco (git com LF): manter CRLF e conferir com `git diff --ignore-space-at-eol`. Os
demais arquivos tocados estão em LF.

## T1. Testes de baseline (caracterização e alvos em skip)

**Status:** concluída (2026-12-21)
**Notas de execução:** caracterização verde antes de qualquer mudança (42 tests, 140 assertions;
nenhuma falha pré-existente). Criado `test/Cases/Unit/PullMode/Source/AnalyticsSourceTest.php` com
27 alvos em skip (T2 6, T3 17 com data sets, T4 3, T5 1); `EntityMigratorTest.php` ganhou 2 alvos da
T3 e o helper `createAnalyticsSource()`; `LegacyDuplicateValidationServiceTest.php` ganhou 2 alvos da
T6. A extensão da condição de `runMigrate()` (`|| $source instanceof AnalyticsSource`) já foi feita
aqui (item 3), não na T3: `instanceof` com classe inexistente devolve `false`, sem erro; na T3 resta
só tirar os skips. `#[CoversClass(AnalyticsSource::class)]` mantido: o PHPUnit não acusou nada com a
classe inexistente. No T3, as chamadas a `resolve` são gravadas pelo mock (`sourceWithMappings`, com
`$calls` por referência) e conferidas depois, em vez de `shouldNotReceive` por entidade (o Mockery
cairia na expectativa genérica e não falharia). Sem o skip: 26 errors de classe inexistente + 1
failure (registry) em `AnalyticsSourceTest`, 2 errors em `EntityMigratorTest`, 1 error
(`ReflectionException`) + 1 failure em `LegacyDuplicateValidationServiceTest`. `validation.md` criado
com a seção `manual-validation` (MV1–MV7). Nenhum arquivo em `app/` alterado.
**Objetivo:** fixar o que passa hoje e escrever os testes-alvo antes do código. Nenhuma mudança em `app/`.

1. **Caracterização (passam hoje, devem continuar verdes até o fim):** rodar e registrar o resultado de
   - `test/Cases/Unit/PullMode/Source/ReplicatedLayoutSourceTest.php` (ordem no registry
     `:73-80`, unicidade de `entityNames()` `:82-88`);
   - `test/Cases/Unit/Service/MigrationOrchestratorTest.php` (instancia todo source do registry com
     `new $sourceClass()`, `:211-216`; o `container->get` conta as classes, `:219-222`);
   - `test/Cases/Unit/Service/EntityMigratorTest.php` (pipeline com mocks; `runMigrate()` `:463-530`);
   - `test/Cases/Unit/Service/LegacyDuplicateValidationServiceTest.php` (os testes de `validate()`
     contam as regras dinamicamente, `:82` e `:140`, e continuam verdes com regras novas).
   Se algum já falhar antes de qualquer mudança, registrar a saída em `validation.md` como falha
   pré-existente e seguir.

2. **Novo `test/Cases/Unit/PullMode/Source/AnalyticsSourceTest.php`** (molde:
   `ReplicatedLayoutSourceTest.php`, mesma pasta), `#[CoversClass(AnalyticsSource::class)]`. Todos
   os testes em skip com a task em que passam a valer. Constantes: `CONTRACT_ID = 'cont_plustech'`
   (escopo), UUIDs fixos de usuário/empresa/layout. Helper privado `histRow(array $overrides = []): array`
   devolvendo a linha 51 da amostra **no formato que o `paginate` devolve** (aliases do SQL do D1):
   `legacy_id 51`, `legacy_contract_id 'cont_plustech'`, `legacy_company_id 280`,
   `legacy_layout_id 20`, `legacy_user_id 3`, `contract_name null`, `company_name`, `layout_name`,
   `user_name` (nomes fictícios), `user_is_support false`, `records_count 765`, `type 'IMP'`,
   `created_at '2024-12-17 16:38:50.590'`, `updated_at '2024-12-17 16:39:05.286'`. Normalizar espaços
   do SQL com `preg_replace('/\s+/', ' ', …)` antes de comparar.

   Alvos **T2**:
   - `testSqlPaginatesByKeysetOnHistPk`: contém `h.pk > COALESCE(CAST(NULLIF(:last_id, '') AS INTEGER), 0)`,
     `ORDER BY h.pk` e `LIMIT :limit`;
   - `testSqlFiltersAndUppercasesType`: contém `UPPER(h.tipo) "type"` e `WHERE LOWER(h.tipo) IN ('imp', 'exp')`;
   - `testSqlSelectsDestinationColumnNames`: os aliases `legacy_id`, `legacy_contract_id`,
     `legacy_company_id`, `legacy_layout_id`, `legacy_user_id`, `contract_name`, `company_name`,
     `layout_name`, `user_name`, `user_is_support`, `records_count`, `"type"`, `created_at`,
     `updated_at`; **não** contém `records_total` nem `source_id`; tem os três `LEFT JOIN`
     (`empresas`, `layout`, `usuarios`);
   - `testCountSqlUsesSameTypeFilter`: `countSql()` igual a
     `SELECT COUNT(*) AS count FROM hist WHERE LOWER(tipo) IN ('imp', 'exp')`;
   - `testEntityMappingAndTargetAreAnalytics`: `entity()`, `idMappingEntity()` e `targetTable()` são `'analytics'`;
   - `testFkMapOnlyResolvesContract`: `fkMap()` é `['legacy_contract_id' => 'contracts']`.

   Alvos **T3** (`IdMappingService` mockado e injetado com `injectProperty($source, 'idMappingService', …)`;
   `resolve` recebe o id legado como **string** e o escopo, ex.: `->with('users', '3', 'cont_plustech')`):
   - `testTransformRowResolvesMappedLinksAndKeepsLegacyNames`: os três mapeados → `user_id`,
     `company_id`, `layout_id` com o UUID e os três nomes do join mantidos;
   - `testTransformRowKeepsLegacyNameWhenLinkWasNotMigrated`: `resolve` devolve `null` → FK nula e o
     nome do join;
   - `testTransformRowWritesDesconhecidoWhenLegacyHasNoRecord` (DataProvider por par
     usuário/empresa/layout): FK não mapeada e nome do join `null` → FK nula e nome `'DESCONHECIDO'`;
   - `testTransformRowClearsLinkAndNameWhenLegacyFkIsEmpty` (DataProvider `null`, `0`, `'0'`, por
     par): FK e nome nulos, **mesmo com nome no join** (caso `empresas.pk = 0`), e `resolve` não é
     chamado (`shouldNotReceive('resolve')` para aquela entidade);
   - `testTransformRowResolvesExportLayoutByImportLayoutMapping`: linha `type 'EXP'` resolve o layout
     com `resolve('layouts', '20', …)` em `layout_id`;
   - `testTransformRowLeavesOnlyDestinationColumnsAndPipelineKeys`: as chaves do resultado são
     exatamente `legacy_id`, `legacy_contract_id` (os dois o pipeline remove) + colunas do destino;
     nenhum `legacy_company_id`/`legacy_layout_id`/`legacy_user_id`;
   - `testTransformRowWithSampleRows`: linhas 51 (tudo mapeado), 52 (layout 1023 não mapeado, nome do
     join) e 57 (layout 1025 sem registro no legado → `DESCONHECIDO`, `records_count 8`).

   Alvos **T4** (cada um com `#[RunInSeparateProcess]` + `#[PreserveGlobalState(false)]`, alias mock
   de `Db`; a conexão mock atende `select($sql, ['last_id' => …, 'limit' => …])` devolvendo
   `stdClass` e `selectOne($sql)` devolvendo `(object) ['name' => 'PLUSTECH TECNOLOGIA']`):
   - `testPaginateReadsContractNameOnceAndInjectsItInEveryRow`: duas chamadas (`lastId null`, depois
     `'52'`) → `selectOne` **uma** vez, `select` duas, e toda linha das duas páginas com
     `contract_name = 'PLUSTECH TECNOLOGIA'`; o `select` recebe `last_id ''` na primeira e `'52'` na
     segunda;
   - `testPaginateCachesContractNamePerConnection`: duas conexões diferentes → `selectOne` uma vez
     por conexão, cada uma com o seu nome;
   - `testPaginateKeepsContractNameNullWhenContractIsMissing`: `selectOne` devolve `null` →
     `contract_name null` e, numa segunda página, `selectOne` não é chamado de novo.

   Alvo **T5**:
   - `testRegistryRunsAnalyticsLastAfterItsDependencies`: `AnalyticsSource::class` é o último de
     `EntityMetadataRegistry::sources()` e vem depois de `UserSource`, `LayoutSource`,
     `ReplicatedLayoutSource` e `CompanySource`; `'analytics'` está em `entityNames()`.

3. **`test/Cases/Unit/Service/EntityMigratorTest.php`** (a classe já roda em processos separados,
   `:37-38`). Alvos **T3**, no molde de `testMigrateKeepsMasterReferenceOfReplicatedLayout` (`:369-391`):
   source anônimo `new class extends AnalyticsSource` com `count()` = 1 e `paginate()` devolvendo a
   linha 51 (com `contract_name` já preenchido) quando `$lastId === null` e `[]` depois. Em
   `runMigrate()` (`:522-524`), injetar o `idMappingService` também quando
   `$source instanceof AnalyticsSource` (estender a condição; mudança só no teste).
   - `testMigrateInsertsAnalyticsRowWithDestinationColumnsOnly`: mapeamentos `users`/`companies`/`layouts`
     da linha → `insertBatch` recebe um registro com `contract_id = CONTRACT_UUID`, `records_count 765`,
     `type 'IMP'`, FKs com os UUIDs, nomes em maiúsculas, `id` uuid v7, e **nenhuma** chave começando
     com `legacy_`; `storeBatch` recebe `'analytics'`;
   - `testMigrateSkipsAnalyticsRowAlreadyMapped` (CA5): `resolveMany('analytics')` devolve a linha 51 já
     mapeada e o destino a tem (alias mock de `Db` como em `testMigrateSkipsRecordAlreadyMappedUnderMappingEntity`,
     `:344-367`, com `table('analytics')`) → `skipped = 1`, `insertBatch` e `storeBatch` vazios.

4. **`test/Cases/Unit/Service/LegacyDuplicateValidationServiceTest.php`**. Alvos **T6**:
   - `testAnalyticsRulesCheckHistRowsTheSourceCannotMigrate`: invocar `analyticsRules` por reflexão
     (molde `testPeopleRulesTreatCpfcnpjEmptyAndNullAsNoCpf`, `:174-191`): três regras, nesta ordem,
     `invalid_type`, `invalid_records_total`, `missing_created_at`, todas com `entity 'analytics'` e
     `table 'hist'`; o `samples_sql` de `invalid_type` contém `tipo IS NULL` e
     `LOWER(tipo) NOT IN ('imp', 'exp')`; o de `invalid_records_total` contém `lancamentos IS NULL` e
     `lancamentos < 0`; o de `missing_created_at` contém `inclusao IS NULL`;
   - `testRulesIncludeAnalyticsRules` (`#[RunInSeparateProcess]` + `#[PreserveGlobalState(false)]`,
     usa `mockDbWithLayoutsAdmin()` e `serviceRules()`, `:251-289`): as regras de `rules()` com
     `entity 'analytics'` são as três acima.

5. Criar `docs/sdd/specs/migracao-analytics-historico-hist/validation.md` com o template da skill:
   entrada da T1 (comando, resultado da caracterização, lista dos alvos em skip e, para cada grupo, a
   falha que dá sem o skip — classe inexistente / método inexistente) e a seção `## manual-validation`
   com o roteiro inicial (MVs listados na T7).

Se o PHPUnit acusar `#[CoversClass]` apontando para classe inexistente, retirar o atributo do
`AnalyticsSourceTest` na T1 e recolocá-lo na T2 (anotar nas notas de execução).

**Critério de pronto:** os quatro arquivos de teste verdes (alvos em skip); `validation.md` criado
com a seção `manual-validation` por último. Nenhum arquivo em `app/` alterado (`git status`).
**Dependências:** nenhuma.
**Cobre Critério de Aceite:** base para CA1–CA8.

## T2. Criar `AnalyticsSource`: entidade, SQL com keyset e contagem (D1; RF1 parcial, RF2, RF8, RNF1)

**Status:** concluída (2026-12-21)
**Notas de execução:** criado `app/PullMode/Source/AnalyticsSource.php` com `entity()`/`targetTable()`
`'analytics'`, `sql()` igual ao D1 (sem os comentários `-- (ajuste)`) e `countSql()`; nada mais
sobrescrito (`fkMap`, `normalizeStrings` etc. herdados). Fora do registry. Tirados os 6 skips da T2.
`composer analyse`: 1 erro pré-existente, fora desta spec (`config/autoload/async_queue.php:36`,
`Hyperf\AsyncQueue\Handler\FailedHandler` não encontrada); nenhum erro no arquivo novo.
`php-cs-fixer --dry-run` (só nos arquivos da spec): `AnalyticsSource.php` limpo; aplicado em
`AnalyticsSourceTest.php` (só moveu os data providers `links()`/`emptyLegacyFks()` para depois do
teste que os usa).
**Objetivo:** novo `app/PullMode/Source/AnalyticsSource.php`, `class AnalyticsSource extends AbstractLegacySource`
(cabeçalho Hyperf + `declare(strict_types=1)`; docblock da classe em português: lê `hist`, grava em
`analytics`, usuário/empresa/layout resolvidos no `transformRow` com nome de fallback, `contract_name`
lido uma vez por conexão no `paginate`). Nesta task, só:
- `entity()` → `'analytics'`; `targetTable()` → `'analytics'`; `idMappingEntity()` herdado.
- `sql()`: exatamente a consulta do D1 da spec (consulta do usuário + os quatro `-- (ajuste)`), em
  heredoc `<<<'SQL'`, sem os comentários `-- (ajuste)`:
  `h.pk AS legacy_id`, `CURRENT_DATABASE() AS legacy_contract_id`, `h.fk_empresa legacy_company_id`,
  `h.fk_layout legacy_layout_id`, `h.fk_usuario legacy_user_id`, `NULL contract_name`,
  `e.razaosocial company_name`, `l.nome layout_name`, `u.nome user_name`, `false user_is_support`,
  `h.lancamentos records_count`, `UPPER(h.tipo) "type"`, `h.inclusao created_at`,
  `h.alteracao updated_at`, `FROM hist h`, `LEFT JOIN empresas e ON e.pk = h.fk_empresa`,
  `LEFT JOIN layout l ON l.pk = h.fk_layout`, `LEFT JOIN usuarios u ON u.pk = h.fk_usuario`,
  `WHERE LOWER(h.tipo) IN ('imp', 'exp') AND h.pk > COALESCE(CAST(NULLIF(:last_id, '') AS INTEGER), 0)`,
  `ORDER BY h.pk`, `LIMIT :limit`. `:last_id` e `:limit` aparecem uma vez cada (o
  `AbstractLegacySource::paginate`, `:238-244`, só usa keyset com os dois).
- `countSql()` → `SELECT COUNT(*) AS count FROM hist WHERE LOWER(tipo) IN ('imp', 'exp')`.
- **Não** sobrescrever `fkMap()` (o padrão `['legacy_contract_id' => 'contracts']` já atende, ver
  achados), `normalizeStrings()`, `chunkSize()`, `paginationKey()`, `hasContractId()` nem `useCopy()`.

Tirar os skips da T2 em `AnalyticsSourceTest.php`.

**Critério de pronto:** alvos da T2 verdes em `AnalyticsSourceTest.php`; `composer analyse` sem erro
novo em `app/PullMode/Source/AnalyticsSource.php`. O source ainda **não** está no registry.
**Dependências:** T1.
**Cobre Critério de Aceite:** CA1 (SQL com `:last_id`/`:limit`), CA6 (filtro e `UPPER`), parte de CA2
(aliases `records_count`/`type`).

## T3. `transformRow`: resolver usuário, empresa e layout com nome de fallback (D2; RF3, RF4, RF5, RF6)

**Status:** concluída (2026-12-21)
**Notas de execução:** `AnalyticsSource` ganhou `#[Inject] IdMappingService`, `UNKNOWN_NAME`, a
constante privada `LINKS` (campo legado => mapeamento, coluna FK, coluna nome) e `transformRow()`,
que percorre `LINKS` e chama o privado `resolveLink()` com a regra da task (`empty` → FK e nome
nulos, sem `resolve`; senão uuid ou null + nome do join ou `DESCONHECIDO`; sempre `unset` do
`legacy_*`). A condição de `runMigrate()` em `EntityMigratorTest` já tinha sido estendida na T1; aqui
só saíram os skips (7 em `AnalyticsSourceTest`, 2 em `EntityMigratorTest`). `php-cs-fixer --dry-run`
limpo nos dois arquivos; `composer analyse` só com o erro pré-existente de `async_queue.php`.
**Objetivo:** em `app/PullMode/Source/AnalyticsSource.php`:
- `#[Inject] protected IdMappingService $idMappingService;` (`use App\Service\IdMappingService;`,
  `use Hyperf\Di\Annotation\Inject;`), como em `ReplicatedLayoutSource.php:28-29`.
- Constante `public const UNKNOWN_NAME = 'DESCONHECIDO';`.
- `transformRow(array $row, string $contractId): array` aplica, para cada par (na ordem usuário,
  empresa, layout):

  | Campo legado | Mapeamento (`resolve`) | Coluna FK | Coluna nome |
  |---|---|---|---|
  | `legacy_user_id` | `users` | `user_id` | `user_name` |
  | `legacy_company_id` | `companies` | `company_id` | `company_name` |
  | `legacy_layout_id` | `layouts` (linhas `IMP` e `EXP`) | `layout_id` | `layout_name` |

  Regra por par, num método privado (ex.: `resolveLink(array $row, string $legacyField, string $mappingEntity, string $idField, string $nameField, string $contractId): array`):
  - `empty($row[$legacyField])` (cobre `null`, `0`, `'0'`) → `$row[$idField] = null`,
    `$row[$nameField] = null`, sem chamar `resolve` (RF6; força o nome nulo mesmo que o join tenha
    trazido um, caso `empresas.pk = 0`);
  - senão → `$row[$idField] = $this->idMappingService->resolve($mappingEntity, (string) $row[$legacyField], $contractId)`
    (uuid ou `null`) e `$row[$nameField]` = nome do join quando não for `null` nem vazio após `trim`,
    senão `self::UNKNOWN_NAME` (RF4: o nome é gravado também quando a FK resolve);
  - sempre `unset($row[$legacyField])`.
- Não tocar em `legacy_id` nem `legacy_contract_id` (o pipeline remove: `RecordPreparation.php:211-212`
  e `:153-166`), nem em `type`, `records_count`, datas, `contract_name` e `user_is_support`.
- Não usar o `fkMap` para esses três campos (`EntityMigratorTest.php:304-324` documenta que um campo
  já resolvido no `fkMap` some do registro).

Em `test/Cases/Unit/Service/EntityMigratorTest.php`: estender a condição de `runMigrate()`
(`:522-524`) para injetar o `idMappingService` também em `AnalyticsSource` e tirar os skips da T3.
Tirar os skips da T3 em `AnalyticsSourceTest.php`.

**Critério de pronto:** alvos da T3 verdes em `AnalyticsSourceTest.php` e `EntityMigratorTest.php`;
os demais testes de `EntityMigratorTest.php` continuam verdes.
**Dependências:** T2.
**Cobre Critério de Aceite:** CA2, CA3, CA4, CA5 (parte unitária: reexecução pula a linha mapeada).

## T4. `paginate`: `contract_name` lido uma vez por conexão e injetado em cada linha (D5; RF9)

**Status:** concluída (2026-12-21)
**Notas de execução:** `AnalyticsSource` ganhou `CONTRACT_NAME_SQL` (constante privada, mesma
expressão do `ContractSource`), `private array $contractNames = []`, `paginate()` (chama o
`parent::paginate`, devolve `[]` sem ler o nome quando vazio, senão grava `contract_name` em todas
as linhas) e o privado `contractName()` (cache por conexão com `array_key_exists`, guarda também
`null`; `Db::connection($connection)->selectOne(...)`, `$result->name ?? null`). Tirados os 3 skips
da T4 (testes em processo separado com alias mock de `Db`). `php-cs-fixer --dry-run` limpo;
`composer analyse` só com o erro pré-existente de `async_queue.php`. Uma execução do
`composer analyse` ficou ~3 min esperando a trava; repetida em seguida, mesmo resultado.
**Objetivo:** em `app/PullMode/Source/AnalyticsSource.php`:
- Propriedade `private array $contractNames = [];` (`array<string, ?string>`, chave = nome da
  conexão). Sem construtor (a classe é instanciada sem argumentos).
- `paginate(string $connection, ?string $lastId, int $limit): array` (mesma assinatura de
  `AbstractLegacySource.php:234`): `$rows = parent::paginate($connection, $lastId, $limit);` se vazio,
  devolve `[]` sem ler o nome; senão obtém o nome por `contractName($connection)` e grava
  `$row['contract_name']` em todas as linhas.
- `private function contractName(string $connection): ?string`: se `array_key_exists($connection, $this->contractNames)`,
  devolve o guardado (inclusive `null`); senão roda uma vez
  `Db::connection($connection)->selectOne(<SQL>)` com

  ```sql
  SELECT COALESCE(NULLIF(fantasia, ''), razaosocial) AS name
  FROM contrato
  WHERE pk <> 0
  ORDER BY pk
  LIMIT 1
  ```

  (mesma expressão de `ContractSource.php:69`), guarda `$result->name ?? null` (resultado `null` →
  `null`) e devolve. Guardar a SQL numa constante privada (`CONTRACT_NAME_SQL`).
- Comentário curto no `paginate` explicando por que o cache é por conexão: a instância vem do
  container (`MigrationOrchestrator.php:89`) e atende vários jobs; o nome da conexão é único por banco.

Tirar os skips da T4 em `AnalyticsSourceTest.php`.

**Critério de pronto:** alvos da T4 verdes (cada um em processo separado); os testes de T2/T3 do mesmo
arquivo continuam verdes; `composer analyse` sem erro novo no arquivo.
**Dependências:** T3.
**Cobre Critério de Aceite:** CA8 (parte unitária: lido uma vez, mesmo nome em todas as linhas; a
igualdade com `contracts.name` real fica no MV).

## T5. Registrar `AnalyticsSource` no fim do registry e documentar (D3; RF1)

**Status:** concluída (2026-12-21)
**Notas de execução:** `AnalyticsSource::class` entrou como último item de `sources()` (bloco próprio,
depois de `ConfrontationConciliationSource`) e o `use` em ordem alfabética. Linha `última` acrescentada
no fim da tabela "Sources ativas" de `docs/ai/architecture.md`. Desvio: o arquivo já está em **LF** no
disco (0 `\r`, sem diff pendente), não em CRLF como os achados diziam; mantido LF, o `git diff` mostra
só a linha nova. Tirado o skip da T5. `php-cs-fixer --dry-run` limpo no teste; no registry acusa só
`static fn(` → `static fn (` em `entityNames()`, linha pré-existente que esta task não tocou (não
corrigido). `composer analyse` só com o erro pré-existente de `async_queue.php`.
**Objetivo:**
- `app/Service/EntityMetadataRegistry.php`: `use App\PullMode\Source\AnalyticsSource;` (em ordem
  alfabética, antes de `CompanyLayoutFixedAccountSource`, `:16`) e `AnalyticsSource::class` como
  **último** item de `sources()`, depois de `ConfrontationConciliationSource::class` (`:92`), numa linha
  própria precedida de linha em branco (padrão de agrupamento do arquivo).
- `docs/ai/architecture.md` (CRLF): na tabela "Sources ativas" (`:308-323`), acrescentar uma linha
  no fim — Ordem `última`, `AnalyticsSource`, `analytics`, `hist` (+ `empresas`, `layout`,
  `usuarios`), `analytics`, observação: "usuário, empresa e layout resolvidos no `transformRow()` com
  nome do legado ou `DESCONHECIDO` quando não mapeados; `contract_name` lido uma vez por conexão no
  `paginate()`". Não renumerar nem corrigir o resto da tabela.
- Tirar o skip da T5 em `AnalyticsSourceTest.php`.

**Critério de pronto:** verdes `AnalyticsSourceTest.php`, `ReplicatedLayoutSourceTest.php` (ordem e
unicidade de entidades) e `MigrationOrchestratorTest.php` (instancia todos os sources sem argumentos);
`git diff --ignore-space-at-eol docs/ai/architecture.md` mostra só a linha nova.
**Dependências:** T4.
**Cobre Critério de Aceite:** CA1.

## T6. Regras de `hist` na validação de duplicados (D4)

**Status:** concluída (2026-12-21)
**Notas de execução:** `analyticsRules()` criado logo depois de `openFinanceRules()` com as três
`buildInvalidRowsRule` da task (`invalid_type` com `tipo IS NULL OR LOWER(tipo) NOT IN (...)`,
`invalid_records_total`, `missing_created_at`), `entity 'analytics'`, `table 'hist'`, e incluído
como último item de `rules()`. Tirados os 2 skips da T6. `composer analyse` só com o erro
pré-existente de `async_queue.php`. `php-cs-fixer --dry-run` acusa nos dois arquivos só estilo
antigo, em linhas que esta spec não tocou (`fn(` → `fn (`, `string|null` → `null|string` nos
docblocks, `$rules =`/`return`, `<<<SQL` → `<<<'SQL'`, `$x++` → `++$x`); não corrigido para não
mexer em código fora da task. O docblock novo segue o padrão do arquivo (`string|null`).
**Objetivo:** em `app/Service/LegacyDuplicateValidationService.php`:
- Novo `private function analyticsRules(): array` (docblock `@return array<int, array<string, string|null>>`),
  no padrão de `ignoredConciliationTermRules()` (`:895-929`), com três `buildInvalidRowsRule(...)`
  (`:1237-1256`; colunas `value` e `legacy_id` como texto), `entity: 'analytics'`, `table: 'hist'`:
  1. `rule: 'invalid_type'`, `field: 'type'`:
     `SELECT COALESCE(tipo::text, '(nulo)') AS value, pk::text AS legacy_id FROM hist WHERE tipo IS NULL OR LOWER(tipo) NOT IN ('imp', 'exp')`
     (linhas que o source pula; o `tipo IS NULL` é obrigatório, ver achados);
  2. `rule: 'invalid_records_total'`, `field: 'records_count'`:
     `SELECT COALESCE(lancamentos::text, '(nulo)') AS value, pk::text AS legacy_id FROM hist WHERE LOWER(tipo) IN ('imp', 'exp') AND (lancamentos IS NULL OR lancamentos < 0)`
     (quebrariam o chunk pelo NOT NULL/`CHECK` do destino);
  3. `rule: 'missing_created_at'`, `field: 'created_at'`:
     `SELECT 'inclusao nula' AS value, pk::text AS legacy_id FROM hist WHERE LOWER(tipo) IN ('imp', 'exp') AND inclusao IS NULL`
     (a linha migra com a data da migração, `RecordPreparation.php:222`).
- Incluir `...$this->analyticsRules(),` como **último** item de `rules()` (`:102-123`, depois de
  `openFinanceRules()`), na mesma ordem do registry.
- Empresa, layout ou usuário inexistentes **não** viram regra (RF4).

Tirar os skips da T6 em `LegacyDuplicateValidationServiceTest.php`.

**Critério de pronto:** `LegacyDuplicateValidationServiceTest.php` inteiro verde (os testes de
`validate()` contam as regras e continuam verdes); `composer analyse` sem erro novo no arquivo.
**Dependências:** T1.
**Cobre Critério de Aceite:** CA7.

## T7. Validação final por testes e comandos, e roteiro manual

**Status:** concluída (2026-12-21)
**Notas de execução:** validação só por testes e comandos (sem navegador, sem migração real nem
chamada aos endpoints; os MVs ficam com o usuário). Os 5 arquivos de teste: OK, 73 tests,
311 assertions, 0 skipped; greps de skip e de `source_id` vazios; `composer analyse` só com o erro
pré-existente de `async_queue.php`. Tabela CA × evidência em `validation.md`; roteiro
`manual-validation` (MV1–MV7) revisado, sem mudanças.
**Objetivo:** sem navegador (`navegador: false` no `repos.json`).
- Rodar, pela trava, os arquivos tocados:
  `test/Cases/Unit/PullMode/Source/AnalyticsSourceTest.php`,
  `test/Cases/Unit/PullMode/Source/ReplicatedLayoutSourceTest.php`,
  `test/Cases/Unit/Service/EntityMigratorTest.php`,
  `test/Cases/Unit/Service/MigrationOrchestratorTest.php`,
  `test/Cases/Unit/Service/LegacyDuplicateValidationServiceTest.php`
  — nenhum skip restante de T2–T6 (`grep -n "vale a partir da T" test/Cases/Unit` vazio).
- Rodar `composer analyse` pela trava; registrar o resultado. Erro que já existia antes (fora dos
  arquivos desta spec) é anotado como pré-existente, não corrigido.
- Conferir que o registro que chega ao insert só tem colunas do schema D1 da spec irmã (teste
  `testMigrateInsertsAnalyticsRowWithDestinationColumnsOnly`) e que não há `source_id` em lugar nenhum
  (`grep -rn source_id app/PullMode/Source/AnalyticsSource.php` vazio).
- Registrar em `validation.md`: comandos, números (testes/asserções), resultado do `analyse`, e uma
  tabela CA × evidência (teste ou MV) para CA1–CA8.
- Revisar a seção `## manual-validation` (última do arquivo; não preencher Status/Data/Observações),
  com pelo menos:
  - **MV1. Depois do deploy — tabela `analytics` existe** (pré-requisito): a migration
    `create_analytics_table` do conciliadorweb aplicada no banco de destino do ambiente; o migrator
    com esta versão no ar (`conciliador-migrator` e workers reiniciados).
  - **MV2. Migrar um banco `cont_*` e conferir contagens** (RF1, RF2, CA1, CA6): disparar
    `POST /api/v1/migration/database` com o `legacy_db`; no job, entidade `analytics` `completed`, com
    `target` = `SELECT COUNT(*) FROM hist WHERE LOWER(tipo) IN ('imp', 'exp')` no legado e `inserted`
    igual a esse total; no destino, `SELECT type, COUNT(*) FROM analytics WHERE contract_id = <uuid> GROUP BY type`
    bate com `SELECT UPPER(tipo), COUNT(*) FROM hist GROUP BY 1` (só `IMP`/`EXP`); `records_count`
    igual a `lancamentos` em uma amostra de `legacy_id`.
  - **MV3. Nomes e vínculos** (RF3, RF4, RF6, CA3, CA4): amostra com usuário/empresa/layout migrados
    (FK preenchida + nome); uma linha cujo layout não foi migrado (ex.: layout invisível ou sem
    empresa) → `layout_id` nulo e nome do legado; se houver, `fk_*` sem registro no legado →
    `DESCONHECIDO`; `fk_empresa = 0`/`fk_layout = 0` → FK e nome nulos; linhas `EXP` com `layout_id`
    do layout de importação.
  - **MV4. `contract_name`** (RF9, CA8): `SELECT DISTINCT contract_name FROM analytics WHERE contract_id = <uuid>`
    devolve uma linha só, igual a `contracts.name` do contrato.
  - **MV5. Rodar duas vezes não duplica** (RF5, CA5): disparar um segundo job para o mesmo banco;
    `analytics` do contrato com o mesmo total; no job, `analytics` com `inserted = 0` e `skipped` =
    total.
  - **MV6. Validação de duplicados** (D4, CA7): `GET /api/v1/migration/database/duplicates?legacy_db=<banco>`
    lista as regras `analytics` (`invalid_type`, `invalid_records_total`, `missing_created_at`) quando
    houver linhas assim; num banco sem elas, nenhuma violação `analytics`.
  - **MV7. Volume e tempo** (RNF1): anotar quantas linhas de `hist` e quanto tempo a entidade levou num
    banco grande; se o volume for alto, avaliar incluir `analytics` em `MIGRATION_ID_MAPPING_CACHE_SKIP`
    (fora desta spec).

**Critério de pronto:** todos os arquivos acima verdes, `analyse` registrado, `validation.md` com a
execução e a seção `manual-validation` revisada como última seção.
**Dependências:** T1–T6.
**Cobre Critério de Aceite:** todos (CA5 e CA8 completos só pelos MVs depois do deploy).
