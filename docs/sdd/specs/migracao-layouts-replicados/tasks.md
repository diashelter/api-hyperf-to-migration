# Tasks: Migrar os layouts replicados num source próprio, depois dos mestres

> Referência: [spec.md](./spec.md)
> Slug: `migracao-layouts-replicados`
> Repositório: `/var/www/api-hyperf-to-migration`

Ordem: T1 (baseline) → T2 (`LayoutSource`) → T3 (`idMappingEntity`) → T4 (`ReplicatedLayoutSource`) →
T5 (validação). T2 e T3 são independentes entre si. **T2 não deve ir para produção sem T3 e T4**: até
a T4, os replicados continuam sem ser migrados.

Decisões já tomadas:
- **Questão 1:** o `LayoutSource` deixa de resolver `reference_layout` (sai do `transformRow` e do
  `fkMap`). Só o `transformRow` do `ReplicatedLayoutSource` resolve.
- **Questão 2:** rótulo e ordem na tela ficam na spec irmã do conciliadorweb
  (`migracao-banco-entidade-layouts-replicados`). Nada do conciliadorweb muda aqui, e as duas podem
  subir em qualquer ordem.

Achados ao escrever as tasks (2026-12-15, conferidos no código e no container de dev):
- **A1 confirmada.** Rodei o `EntityMigrator::migrate()` atual com os serviços em mock e um layout com
  `reference_layout = 10`. O `transformRow` resolve o UUID, o pipeline chama
  `resolve('layouts', '<UUID>')`, que devolve `null`, e o registro chega ao `insertBatch` **sem** a
  chave `reference_layout`. A T1 transforma isso em teste.
- **O UUID chega ao insert em maiúsculas.** `recordPrepNormalizeStrings()`
  (`app/Trait/RecordPreparation.php:241-270`) aplica `mb_strtoupper` a todo campo texto que não
  termina em `_id`, e `reference_layout` não termina. Não é um problema: a coluna de destino é
  `uuid` (conferido em `layouts.reference_layout`), e o Postgres aceita maiúsculas e normaliza. Os
  testes do pipeline comparam sem diferenciar maiúsculas.
- **Replicados já migrados não são corrigidos.** Os que entraram pela versão antiga têm
  `reference_layout` nulo, e a deduplicação os pula (RF7). Uma nova execução não preenche o vínculo
  deles. Corrigir esses registros não está na spec.
- **`is_layout_master` e `is_default_layout`** saem `FALSE` para todos os layouts na cópia de trabalho
  (`LayoutSource.php:116-117`); no `main` eram calculados por `fk_layout_mestre`. O novo source herda
  as colunas como estão. Não mexer nisso nestas tasks.

Cuidados com a cópia de trabalho:
- `LayoutSource.php` tem a mudança do usuário **sem commit** (só mestres). As tasks partem dela: não
  descartar, não fazer stash.
- `EntityMetadataRegistry.php`, `docs/ai/architecture.md`, `docs/ai/workflows.md` e
  `MigrationOrchestratorTest.php` estão com **CRLF** no disco (o git tem LF). Manter o fim de linha
  que o arquivo tiver e conferir as mudanças com `git diff --ignore-space-at-eol`.

Banco legado: o servidor é **remoto**. Nenhuma task consulta esse servidor nem dispara migração. O que
depende dele está no roteiro do usuário (T5).

Testes: só os arquivos alterados ou criados, pela trava (ela aplica o contorno do `pgsql` do
container):

```bash
ORCH_ROOT=/var/www/api-hyperf-to-migration ~/.claude/skills/orquestrar-specs/scripts/container.sh \
  vendor/bin/phpunit -c phpunit.unit.xml.dist <ARQUIVO>
```

Convenções (`docs/ai/testing.md`): classe `final`, estende `HyperfTest\UnitTestCase`, atributo
`#[CoversClass]`, métodos `test…`, dependências com `#[Inject]` trocadas por `injectProperty()`. Alvo que
ainda falha: `$this->markTestSkipped('vale a partir da Tn')` na primeira linha; a task indicada remove.

## T1. Testes de baseline (`LayoutSource` e pipeline)

**Status:** concluída (2026-12-15)
**Notas de execução:** criado `LayoutSourceTest.php` (3 alvos em skip, T2) e ampliado
`EntityMigratorTest.php` (2 alvos em skip, T3), sem mudança em `app/`.
- O teste do RF7 já ficou escrito aqui, em skip. A T3 só precisa tirar os dois skips.
- `createSource()` e `runMigrate()` em `EntityMigratorTest.php` montam o source e executam o pipeline.
  O source comum chama `parent::idMappingEntity()`, para cobrir o padrão da classe base na T3.
- O hash das colunas do `SELECT` é calculado com os espaços normalizados: mudar só a indentação não
  quebra o teste.
**Objetivo:** fixar o comportamento atual antes de mexer. Nenhuma mudança em `app/`.

1. **Novo `test/Cases/Unit/PullMode/Source/LayoutSourceTest.php`** (molde:
   `PeopleVinculatedSourceTest.php`, na mesma pasta).

   Caracterização (passam hoje e continuam passando):
   - o `sql()`, com espaços normalizados (`preg_replace('/\s+/', ' ', …)`), termina exatamente no
     `FROM … ORDER BY layout.pk` atual (`LayoutSource.php:180-187`), e o trecho entre `SELECT DISTINCT`
     e `FROM public.layout` tem um hash fixo. Isso protege a extração da T2;
   - `entity()` e `targetTable()` são `'layouts'`;
   - `transformRow()`: código `< 1000` ou `> 5000` recebe `layouts_admin_id` do `LookupCacheService`
     (mock); código entre 1000 e 5000 não consulta o lookup; `day_to_add_when_import > 999` vira 999.

   Alvos (T2):
   - o `countSql()` usa os mesmos `FROM`/`JOIN`/`WHERE` do `sql()`, sem o `ORDER BY`;
   - `fkMap()` é só `['legacy_contract_id' => 'contracts']`;
   - `transformRow()` com `reference_layout` preenchido devolve o valor sem alterar e não usa o
     `IdMappingService`.

2. **`test/Cases/Unit/Service/EntityMigratorTest.php`** (existente; a classe já roda em processos
   separados). Criar um método privado que executa `EntityMigrator::migrate()` dentro de
   `\Swoole\Coroutine\run()`, porque o pipeline usa `Channel` e `Parallel`:
   - source anônimo estendendo `AbstractLegacySource` (ou `LayoutSource`), com `count()` e `paginate()`
     sobrescritos para devolver linhas fixas (`paginate()` devolve `[]` quando `$lastId !== null`);
   - mocks de `IdMappingService`, `MigrationJobService` e `ParallelInsertService`, que guardam as
     chamadas em arrays. As asserções ficam **fora** da corrotina.

   Caracterização:
   - source comum, com `entity() = 'layouts'`: `resolveMany`, `storeBatch` e `updateEntityProgress`
     recebem todos `'layouts'` (RF6);
   - **A1:** source anônimo sobre `AbstractLegacySource`, com `fkMap()` contendo
     `'reference_layout' => 'layouts'` e a linha já com o UUID do mestre → o registro chega ao
     `insertBatch` sem `reference_layout`. Esse teste documenta o comportamento do `fkMap` e continua
     válido depois da T2.

   Alvo (T3): source com `idMappingEntity()` diferente de `entity()` (detalhe na T3).

**Critério de pronto:** os dois arquivos verdes, com os alvos em skip. A falha de cada alvo sem o skip
está registrada no `validation.md` (criado aqui, já com a seção `manual-validation`).
**Dependências:** nenhuma.
**Cobre Critério de Aceite:** base para CA3, CA4 e CA6.

## T2. `LayoutSource`: extrair o `FROM`, alinhar o `countSql` e parar de resolver o mestre (D1 parcial, D3, D4)

**Status:** concluída (2026-12-15)
**Notas de execução:** os cinco passos foram feitos como descritos, e os 3 skips da T2 saíram.
- O `fromClause()` fica no fim da classe, depois dos métodos públicos (`ordered_class_elements`).
- O `TODO` do docblock ("ajustar nome da tabela legada") saiu: a tabela e os aliases já estão definidos.
- O `php-cs-fixer` ainda aponta espaços em branco e indentação que já estavam na cópia de trabalho do
  usuário (linhas 27, 30 e 48). Não foram corrigidos, por não fazerem parte da task.
**Objetivo:** em `app/PullMode/Source/LayoutSource.php`, nesta ordem:

1. **Extração sem mudar o comportamento.** Criar `protected function fromClause(): string` com
   `FROM`/`JOIN`/`WHERE` (`:180-186`), sem o `ORDER BY`. O `sql()` passa a ser o `SELECT DISTINCT …` +
   `$this->fromClause()` + `ORDER BY layout.pk`. A caracterização do `sql()` da T1 continua verde.
2. **`countSql()` (D4, `:191-200`):** `SELECT COUNT(DISTINCT layout.pk) AS count` + `$this->fromClause()`.
   O `DISTINCT` é obrigatório, porque os `JOIN` repetem o layout por empresa e por filho.
3. **D3:** remover `'reference_layout' => 'layouts'` do `fkMap()` (`:47`) e o bloco do `transformRow()`
   que resolve `reference_layout` (`:58-60`). A coluna `fk_layout_mestre AS reference_layout` (`:118`)
   fica no `SELECT`.
4. A propriedade `$idMappingService` (`:30-31`) e o `use` deixam de ser usados aqui: remover. A T4 os
   declara no source novo.
5. Atualizar o docblock da classe (`:19-23`): ela lê só os mestres, e os replicados ficam no
   `ReplicatedLayoutSource`.

Remover os skips da T2 em `LayoutSourceTest.php`.

**Critério de pronto:** `LayoutSourceTest.php` verde, sem skip. Na lista de colunas do `SELECT`, nenhuma
mudança em relação à cópia de trabalho.
**Dependências:** T1.
**Cobre Critério de Aceite:** CA4 (c); parte do `LayoutSource` no CA5 (RNF2).

## T3. Separar a chave do mapeamento da chave do andamento (D2)

**Status:** concluída (2026-12-15)
**Notas de execução:** feito como descrito, sem desvios. Os 2 skips da T3 saíram, e o teste do source
comum passou sem alteração. Os apontamentos do `php-cs-fixer` em `EntityMigrator.php` e
`AbstractLegacySource.php` são anteriores à task e não foram corrigidos.
**Objetivo:**

1. `app/PullMode/Source/AbstractLegacySource.php`: logo após `entity()` (`:43`), criar
   `public function idMappingEntity(): string`, que devolve `$this->entity()`. Docblock: nome usado em
   `migration_id_mappings`; sobrescrever quando dois sources gravam na mesma tabela de destino. O
   docblock do `entity()` (`:41`) hoje diz "usado em migration_id_mappings": ajustar para "chave do
   andamento (`entity_progress`) e, por padrão, do mapeamento".
2. `app/Service/EntityMigrator.php`, método `migrate()`:
   - criar `$mappingEntity = $source->idMappingEntity();` junto de `$targetTable`, depois do desvio do
     `specialHandler()` (`:55-59`), e incluir no `use (…)` da corrotina do consumer (`:187-205`);
   - usar `$mappingEntity` em `recordPrepFilterDuplicates` (`:219-224`) e nas duas chamadas de
     `storeBatch` (`:242`, `:286`);
   - manter `$entity` em `getEntityProgress`, `updateEntityProgress`, `pushToChannel` e
     `reuseExistingUsersByEmail` (`:234-239`, que só age em `users`);
   - não mexer nos handlers especiais (`:655` em diante).
3. `EntityMigratorTest.php`: tirar o skip do alvo. Source com `entity() = 'replicated_layouts'`,
   `idMappingEntity() = 'layouts'` e `targetTable() = 'layouts'`:
   - `resolveMany` e `storeBatch` recebem só `'layouts'`;
   - `getEntityProgress` e `updateEntityProgress` recebem só `'replicated_layouts'`;
   - **RF7:** com `resolveMany` devolvendo o id já mapeado e o registro presente no destino,
     `insertBatch` e `storeBatch` não são chamados e `skipped = 1`. `restoreRecordsWithMissingTargets`
     (`:498-530`) consulta o destino: usar o mock `alias:Hyperf\DbConnection\Db`, como nos testes de
     `:34` e `:90`.

**Critério de pronto:** `EntityMigratorTest.php` e `MigrationOrchestratorTest.php` verdes, sem skip da
T3. O teste do source comum, da T1, passa sem alteração.
**Dependências:** T1.
**Cobre Critério de Aceite:** CA3, CA6.

## T4. Criar e registrar o `ReplicatedLayoutSource` (D1, D3)

**Status:** concluída (2026-12-15)
**Notas de execução:** feito como descrito, com um acréscimo no `transformRow()`.
- Mestre vazio (`0` ou `''`) também vira `null`, sem consultar o mapeamento. O `IS NOT NULL` do SQL deixa
  passar um `fk_layout_mestre = 0`, e o `fkMap` não descarta mais esse valor; sem isso, o `0` quebraria o
  insert na coluna `uuid`.
- Os três arquivos com CRLF (`EntityMetadataRegistry.php`, `architecture.md`, `workflows.md`) continuam
  com CRLF em todas as linhas.
**Objetivo:**

1. **Novo `app/PullMode/Source/ReplicatedLayoutSource.php`**, `class ReplicatedLayoutSource extends
   LayoutSource`:
   - `#[Inject] protected IdMappingService $idMappingService`;
   - `entity()` → `'replicated_layouts'`; `idMappingEntity()` → `'layouts'`; `targetTable()` herdado;
   - `fromClause()`:

     ```sql
     FROM public.layout
     JOIN layout_empresa ON layout.pk = layout_empresa.fk_layoutimp
     WHERE layout.visivel = 1
       AND layout.tipo = 'IMP'
       AND layout.fk_layout_mestre IS NOT NULL
     ```

     `sql()` e `countSql()` são herdados e já usam esse trecho. Não é preciso sobrescrever o
     `countSql()`, como o D1 previa;
   - `transformRow()`: chama `parent::transformRow()` e, se `reference_layout` não for vazio, troca por
     `$this->idMappingService->resolve('layouts', (string) $row['reference_layout'], $contractId)`.
     Mestre não mapeado → `null`. Nunca deixar o pk legado passar: ele quebraria o insert na coluna
     `uuid`.
2. **`app/Service/EntityMetadataRegistry.php`:** `use` em ordem alfabética e
   `ReplicatedLayoutSource::class` logo após `LayoutSource::class` (`:67`). Arquivo com CRLF.
3. **Novo `test/Cases/Unit/PullMode/Source/ReplicatedLayoutSourceTest.php`:**
   - CA1: o `sql()` tem `JOIN layout_empresa` sem `LEFT` e `fk_layout_mestre IS NOT NULL`, e não tem
     `layout_filho`. O trecho do `SELECT` é idêntico ao do `LayoutSource`. O `countSql()` usa
     `COUNT(DISTINCT layout.pk)` e o mesmo filtro;
   - CA2: a posição no registro é a do `LayoutSource` + 1, e `entityNames()` tem `replicated_layouts`
     uma vez só e nenhum nome repetido;
   - CA4 (a, b, c): mestre mapeado → UUID; não mapeado → `null`, sem exceção; `fkMap()` sem
     `reference_layout`; as regras herdadas (`layouts_admin_id`, 999) continuam valendo.
4. **`EntityMigratorTest.php`**, CA4 (a) de ponta a ponta: `ReplicatedLayoutSource` com `count()` e
   `paginate()` sobrescritos → o registro chega ao `insertBatch` com `reference_layout` igual ao UUID do
   mestre (`assertEqualsIgnoringCase`).
5. **Docs (CRLF):**
   - `docs/ai/architecture.md`: na tabela "Sources ativas" (`:309-321`), linha do
     `ReplicatedLayoutSource` depois do `LayoutSource`, renumerando as seguintes, e a observação do
     `LayoutSource` passa a "só mestres". Em "Pipeline de entidade" (`:215-226`), incluir
     `idMappingEntity()`. A tabela já estava desatualizada em outras entidades: não corrigir o resto
     aqui;
   - `docs/ai/workflows.md`, "Adicionar uma nova entidade" (`:99-109`): quando dois sources gravam na
     mesma tabela, usar `entity()` distinto e o mesmo `idMappingEntity()`.

**Critério de pronto:** `ReplicatedLayoutSourceTest.php`, `LayoutSourceTest.php`,
`EntityMigratorTest.php` e `MigrationOrchestratorTest.php` verdes, sem nenhum skip.
**Dependências:** T2, T3.
**Cobre Critério de Aceite:** CA1, CA2, CA4, CA6.

## T5. Validação final

**Status:** concluída (2026-12-15)
**Notas de execução:** passos 1 a 4 feitos; resultados no `validation.md`. O cenário do banco temporário
ganhou um replicado com `fk_layout_mestre = 0` (ver T4). O banco `tmp_layouts_replicados` foi apagado.
**O CA5 continua pendente:** depende do banco legado remoto e fica com o usuário (MV1 a MV4).
**Objetivo:** sem tela neste repositório (`navegador: false`).

1. Rodar os quatro arquivos de teste da T4 e a análise (`composer analyse`, pela trava). Na análise,
   comparar com o resultado sem as mudanças: só importam os erros novos.
2. **SQL de verdade, em banco local descartável (RNF1, RNF2).** Os testes unitários só comparam texto.
   No container `conciliador-migrator-postgres`, criar o banco `tmp_layouts_replicados` com as tabelas
   `layout` (as colunas citadas no `SELECT`: `integer` nas comparadas com número, `boolean` em
   `confronto_banco`, `text` nas demais) e `layout_empresa` (`pk`, `fk_layoutimp`), e estes layouts
   `IMP`:

   | Caso | Sai em |
   |---|---|
   | mestre com duas empresas | `layouts`, uma vez |
   | mestre sem empresa, com dois filhos | `layouts`, uma vez |
   | mestre sem empresa e sem filho | nenhum |
   | replicado com duas empresas | `replicated_layouts`, uma vez |
   | replicado sem empresa | nenhum |
   | replicado invisível, com empresa | nenhum |
   | replicado `EXP`, com empresa | nenhum |

   Executar o `sql()` e o `countSql()` dos dois sources: as linhas batem com a tabela, a contagem é
   igual ao número de linhas em cada source e nenhum `legacy_id` aparece nos dois. No fim, apagar **só**
   o banco `tmp_layouts_replicados` e confirmar que ele sumiu.
3. Registrar tudo no `validation.md`.
4. Revisar a seção `manual-validation`, com o que depende do banco legado remoto e é do usuário:
   - **MV — Volumes:** num banco legado, a contagem dos dois `countSql()` (incluir as duas consultas
     prontas para copiar);
   - **MV — Migração em dev (CA5):** num escopo de dev ainda não migrado, `layouts` e
     `replicated_layouts` terminam com `target = inserted + skipped + failed`. Os replicados têm
     `reference_layout` preenchido (exceto os de mestre não migrado) e o `company_layout` deles tem
     layout;
   - **MV — Segunda execução (RF7):** um novo job no mesmo escopo tem `inserted = 0` em
     `replicated_layouts`;
   - **MV — Depois do deploy:** reiniciar `migrator` e `migrator-worker` (o código fica em memória no
     Swoole) e conferir a entidade nova no andamento da primeira migração.

**Critério de pronto:** passos 1 e 2 com resultado registrado, banco temporário apagado e roteiro manual
completo. O CA5 fica pendente até o usuário executar os MVs; registrar assim, sem marcar como
verificado.
**Dependências:** T1–T4.
**Cobre Critério de Aceite:** RNF1 e RNF2 em banco local; CA5 pelo roteiro manual.

## T6. Validação do legado por source (D5)

**Status:** concluída (2026-12-15)
**Objetivo:** incluída depois da T5, a pedido do usuário. Em `LegacyDuplicateValidationService`, montar as
regras de layout de importação a partir do `fromClause()` de cada source e incluir a entidade
`replicated_layouts`.
**Critério de pronto:** `LegacyDuplicateValidationServiceTest.php` verde e regras executadas em Postgres
local.
**Dependências:** T4.
**Cobre Critério de Aceite:** CA7.
**Notas de execução:** `fromClause()` passou a público nos dois sources. `missing_layouts_imp_in_ccweb`
não olhava `visivel`; agora só acusa layouts visíveis, os que são migrados. Dois testes do serviço já
falhavam antes (as regras consultam `layouts_admin` ao serem montadas) e foram corrigidos com o mock do
destino.
