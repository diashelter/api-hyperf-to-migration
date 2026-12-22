# Tasks: Log SQL só com `FULL_LOG_APPLICATION` e erro por entidade no log da migração

> Referência: [spec.md](./spec.md)
> Slug: `log-sql-volumoso-migracao-import-records`
> Repositório: `/var/www/api-hyperf-to-migration` (Hyperf 3.1 / Swoole, PHPUnit). Caminhos relativos a ele.

Ordem sugerida: T1 (baseline) → T2 (flag no listener) → T3 (erro por entidade) → T4 (docs) → T5
(validação). T2 e T3 são independentes entre si (arquivos diferentes); T2 sozinha já entrega o ganho
inteiro de tamanho do log.

Decisões já tomadas (respostas do usuário no spec, 2026-11-28):
- O **único objetivo** é reduzir o tamanho do log. Por padrão, o log fica só com erros e o resultado de
  cada entidade (`starting entity X` / `entity X done: status=… inserted=… failed=… skipped=…`).
- **Não apagar** o `DbQueryExecutedListener`: o log SQL passa a depender de `FULL_LOG_APPLICATION` no
  `.env`, **padrão `false`**. (O usuário escreveu "full-log-aplication"; o nome adotado segue o padrão
  de variável de ambiente do repositório.) Ligado, loga exatamente como hoje.
- A flag de skip do crontab (`DbQueryExecutedListener::SKIP_LOG_CONTEXT_KEY`) **fica** como está.
- Descartados: D1 (resolver FK `rules` por lote — é performance, não log), D3 (interpolação linear),
  D4 (`pgsql` em dev). Com isso saem RF1, RF2, RNF1, RNF4, CA1, CA2, CA4. Nenhuma task trata deles.
- D5 entra: quando uma entidade termina com falhas **sem abortar** o job, logar um `error` com o motivo.
- 2026-12-21 (fonte: usuário, via orquestrador) — CA6/T5 passo 5: opção **B**, re-rodar o `cont_fisconsult`
  (idempotente; a comparação de tempo com 1.307 s não é equivalente, pois o re-run não insere); o
  `conciliador-migrator-worker` pode ser ligado e fica ligado ao final.

Regras do repositório: `CLAUDE.md` e `docs/ai/` (`testing.md`, `styleguide.md`). Testes estendem
`HyperfTest\UnitTestCase`; variáveis de ambiente nos testes **só** via `$this->setEnvValue()`
(`test/UnitTestCase.php:55`, restaura no `tearDown`). Nunca usar `.env.prod`/`.env.staging` para rodar nada.

Testes: rodar só os arquivos alterados/criados, pela trava do orquestrador:

```bash
ORCH_ROOT=/var/www/api-hyperf-to-migration ~/.claude/skills/orquestrar-specs/scripts/container.sh \
  vendor/bin/phpunit -c phpunit.unit.xml.dist <ARQUIVOS>
```

(O `exec` de `repos.json` usa `PHP_INI_SCAN_DIR=/tmp/confd` para contornar a extensão `pgsql`
quebrada do container; o `container.sh` já faz o preparo.) Análise estática dos arquivos tocados:
`container.sh vendor/bin/phpstan analyse --memory-limit 300M <ARQUIVOS>`.

## T1. Testes de baseline (comportamento e alvo)

**Status:** concluída (2026-12-21)
**Notas de execução:** 17 testes nos dois arquivos: 12 verdes, 5 testes-alvo não verdes só pela asserção
(3 `never()` do listener → T2; 2 `once()` de `error` do orchestrator → T3). `testProcessLogsWhenFullLogApplicationIsOne`
passa já hoje (o listener loga sempre) — fica como guarda de que `'1'` liga o log após T2. Desvio: para não
duplicar ~60 linhas de arranjo, `testRunAbortsWhenContractsEntityFails` passou a usar o helper privado
`runContractsAbortScenario(LoggerInterface)` (mesmas expectativas), também usado por `testRunLogsSingleErrorWhenContractsAbort`.
Os testes do listener sem flag usam o helper `assertListenerDoesNotLog()`. Containers `conciliador-migrator`,
`-postgres` e `-redis` estavam parados e foram iniciados (`docker start`); worker não iniciado. `validation.md` criado.
**Objetivo:** fixar o comportamento atual e escrever os testes-alvo antes de mexer no código.

1. `test/Cases/Unit/Listener/DbQueryExecutedListenerTest.php`
   - Adicionar `setUp()` (com `parent::setUp()`) chamando
     `$this->setEnvValue('FULL_LOG_APPLICATION', 'true')`, para que os 5 testes atuais
     (`testListenReturnsTheQueryExecutedEvent`, `testProcessInterpolatesPositionalBindingsBeforeLogging`,
     `testProcessKeepsSqlUntouchedForAssociativeBindings`, `testProcessDoesNotLogWhenSkipFlagIsSetInContext`,
     `testProcessLogsAgainAfterSkipFlagIsRemoved`) descrevam o modo **ligado** e continuem verdes depois
     de T2. Hoje passam (a variável é ignorada).
   - Novos testes-alvo (**falham hoje, passam em T2**; anotar no docblock "alvo: T2"):
     - `testProcessDoesNotLogWhenFullLogApplicationIsNotSet` — `setEnvValue('FULL_LOG_APPLICATION', null)`
       **antes** de `createListener()`; logger `expects($this->never())->method('info')`; processar um
       `QueryExecuted('select * from users where id = ?', [1], 1.0, …)`.
     - `testProcessDoesNotLogWhenFullLogApplicationIsFalse` — valor `'false'`.
     - `testProcessDoesNotLogWhenFullLogApplicationIsInvalid` — valor `'talvez'`.
     - `testProcessLogsWhenFullLogApplicationIsOne` — valor `'1'`, espera um `info` com
       `"[1] select * from users where id = '1'"`.
   - Atenção: `createListener()` usa `expects($this->once())` em `LoggerFactory::get('sql')` e em
     `ContainerInterface::get`. Manter — T2 continua obtendo o logger no construtor.
2. `test/Cases/Unit/Service/MigrationOrchestratorTest.php`
   - Alterar o helper `createSuccessfulRunDependencies()` (`:198`) para devolver também o `$logger` como
     **índice 6** (atualizar o `@return` do docblock em `:196`). Os testes que desestruturam 6 itens
     continuam funcionando.
   - Novo teste-alvo (**falha hoje, passa em T3**):
     `testRunLogsErrorWhenNonCriticalEntityCompletesWithErrors` — resultado de `users`:
     `['status' => 'completed_with_errors', 'inserted' => 1, 'failed' => 3, 'skipped' => 0, 'error_message' => 'x']`
     (mesmo arranjo de `testRunSyncsContractModulesEvenWhenAnEntityCompletesWithErrors`, `:135`);
     `$logger->shouldReceive('error')->once()->with(Mockery::on(fn ($m) => str_contains($m, 'job-1') && str_contains($m, 'users') && str_contains($m, 'x')))`;
     `markCompleted` com `['users' => 'x']`, `markFailed` nunca.
   - Novo teste-alvo (**falha hoje, passa em T3**): `testRunLogsDefaultErrorMessageWhenEntityFailsWithoutMessage`
     — `users` com `status => 'completed', failed => 2` e **sem** `error_message`; espera um `error`
     contendo `Entity finished with status=completed failed=2` (texto de
     `app/Service/MigrationOrchestrator.php:107-108`).
   - Novo teste de caracterização (**passa hoje e deve continuar**):
     `testRunLogsSingleErrorWhenContractsAbort` — no arranjo de `testRunAbortsWhenContractsEntityFails`
     (`:38`), trocar o `error` byDefault por `shouldReceive('error')->once()` com mensagem contendo
     `Critical entity 'contracts' failed` (garante que T3 não duplica o log no abort).
   - Novo teste de caracterização (**passa hoje**): `testRunDoesNotLogErrorWhenAllEntitiesComplete` —
     arranjo de `testRunSyncsContractModulesWhenAllEntitiesCompleteWithoutErrors` (`:114`) com
     `$logger->shouldReceive('error')->never()`.
3. Rodar os dois arquivos e registrar em `validation.md` (criar com o template do spec-atividade):
   quais passam, quais falham e por quê (falhas esperadas = só os testes-alvo de T2/T3).

**Critério de pronto:** testes existentes dos dois arquivos verdes; testes-alvo falhando apenas pela
ausência do comportamento (asserção de `never`/`once`), não por erro de montagem; registro em
`validation.md`.
**Dependências:** nenhuma.
**Cobre Critério de Aceite:** base para CA3, CA5, CA7, CA8.

## T2. Log SQL condicionado a `FULL_LOG_APPLICATION` (D2)

**Status:** concluída (2026-12-21)
**Notas de execução:** implementado como planejado (propriedade `$enabled` lida no construtor por
`fullLogEnabled()`, constante `ENV_FULL_LOG`, retorno antecipado em `process()`, docblock da classe) e
bloco `FULL_LOG_APPLICATION=false` no `.env.example` após `LOG_MAX_FILES=7`. `.env`, `.env.staging`,
`.env.prod` e `docker-compose*.yml` não foram tocados. Testes: 18/18 verdes (listener 9, seed e
logger config sem alteração); phpstan no listener sem erros.
**Objetivo:**
- `app/Listener/DbQueryExecutedListener.php`:
  - nova propriedade `private bool $enabled;` lida **no construtor** (`:39-42`), depois de obter o
    logger: `$this->enabled = self::fullLogEnabled();`
  - método privado estático `fullLogEnabled(): bool` com a mesma conversão de
    `AbstractLegacySource::envBool` (`app/PullMode/Source/AbstractLegacySource.php:185-196`):
    `$value = env('FULL_LOG_APPLICATION', false)`; `bool` → retorna; senão
    `filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false`. Importar
    `function Hyperf\Support\env;`. (O `env()` do Hyperf já converte `'true'`/`'false'` para bool,
    `vendor/hyperf/support/src/Functions.php:46-58`.)
  - constante pública `ENV_FULL_LOG = 'FULL_LOG_APPLICATION'` para o nome (usada pelo listener e pelos
    testes, se quiserem).
  - `process()` (`:54`): primeira linha `if (! $this->enabled) { return; }`, antes da checagem de
    `SKIP_LOG_CONTEXT_KEY` (`:56`). O resto do método **não muda** (RF6).
  - `listen()` continua retornando `[QueryExecuted::class]` (o teste `testListenReturnsTheQueryExecutedEvent`
    continua valendo).
  - Docblock da classe: uma frase dizendo que o log SQL só é gravado com `FULL_LOG_APPLICATION=true`
    (padrão `false`) e que a leitura acontece no boot (mudar o `.env` exige reiniciar).
- `.env.example`: depois de `LOG_MAX_FILES=7` (`:73`), adicionar
  ```env
  # true grava toda query SQL no canal sql (diagnóstico). Desligado por padrão: numa migração grande
  # o log SQL passa de 1 GB. Mudar exige reiniciar o servidor e o worker.
  FULL_LOG_APPLICATION=false
  ```
- **Não** alterar `.env`, `.env.staging`, `.env.prod` nem `docker-compose*.yml` (sem a variável, o
  padrão já é `false`).

**Critério de pronto:** `DbQueryExecutedListenerTest` inteiro verde (5 existentes + 4 alvo de T1);
`SeedLayoutsAdminLookupTaskTest` (`test/Cases/Unit/Crontab/SeedLayoutsAdminLookupTaskTest.php`) verde sem
alteração; `test/Cases/Unit/Config/LoggerConfigTest.php` verde; phpstan sem erro novo no listener.
**Dependências:** T1.
**Cobre Critério de Aceite:** CA3, CA5.

## T3. `error` quando a entidade termina com falhas sem abortar (D5)

**Status:** concluída (2026-12-21)
**Notas de execução:** implementado como planejado, com uma variável local `$shouldAbort` para não chamar
`shouldAbortAfterEntity()` duas vezes; mensagem `[job %s] entity %s finished with errors: %s`. Abort de
`contracts` e caminho `catch` inalterados. Testes 8/8 verdes; phpstan no orchestrator sem erros.
**Objetivo:** em `app/Service/MigrationOrchestrator.php`, `run()` (`:57`), bloco `try` de `:100-126`:
depois do `info` "done" (`:111-119`) e **antes** de `if ($this->shouldAbortAfterEntity(...))` (`:121`),
quando `isset($errorSummary[$entity])` **e** `! $this->shouldAbortAfterEntity($entity, $resultStatus, $failed)`:

```php
$this->logger->error(sprintf(
    '[job %s] entity %s finished with errors: %s',
    $jobId,
    $entity,
    $errorSummary[$entity]
));
```

Quando aborta (`contracts`), nada muda: continua só o `error` de `:124`. O caminho de exceção
(`catch`, `:127-140`) já loga `crashed` e não muda. Nenhum outro log é alterado (RF3).

**Critério de pronto:** `MigrationOrchestratorTest` inteiro verde (existentes + 4 de T1);
phpstan sem erro novo no orchestrator.
**Dependências:** T1.
**Cobre Critério de Aceite:** CA7, CA8.

## T4. Documentação

**Status:** concluída (2026-12-21)
**Notas de execução:** `overview.md` ganhou um bloco **Log** novo depois do **Tuning** (`LOG_MAX_FILES` e
`FULL_LOG_APPLICATION`, com referência a `workflows.md`); `workflows.md` (seção Infraestrutura) explica o
conteúdo padrão do log, o `error` por entidade de T3, a flag e o restart dos dois containers;
`architecture.md` (crontab/logs) passou a dizer que o SQL só é logado com a flag e que o skip do seed vale
mesmo ligado. Greps do critério de pronto conferidos.
**Objetivo:**
- `docs/ai/overview.md`, seção "Variáveis de ambiente" (bloco **Tuning**, `:47-63`, ou um bloco
  **Log** novo logo depois): `FULL_LOG_APPLICATION=false   # true grava toda query SQL no canal sql`.
- `docs/ai/workflows.md:16-18`: trocar "O log da aplicação (inclusive o SQL do canal `sql`) fica em…"
  por texto dizendo que, por padrão, o log tem os resultados por entidade (`starting`/`done` com
  `inserted`/`failed`/`skipped`), warnings e erros; o SQL de cada query só com
  `FULL_LOG_APPLICATION=true` + restart de `conciliador-migrator` e `conciliador-migrator-worker`.
- `docs/ai/architecture.md:473-476`: ajustar a frase final ("O comando manual, as migrações e o resto da
  aplicação continuam logando SQL normalmente") para "…só logam SQL com `FULL_LOG_APPLICATION=true`";
  a flag de skip do seed continua valendo mesmo ligado.
- Regra de ouro do repo: cada regra mora em **um** arquivo de `docs/ai/`; não duplicar o texto entre os
  três — `workflows.md` explica, os outros referenciam.

**Critério de pronto:** `grep -rn "FULL_LOG_APPLICATION" docs/ai .env.example` mostra as três
menções e a do `.env.example`; nenhum doc afirma mais que o SQL é sempre logado
(`grep -rn "continuam logando SQL\|inclusive o SQL" docs/ai` vazio).
**Dependências:** T2, T3.
**Cobre Critério de Aceite:** — (documentação; spec "Arquivos envolvidos").

## T5. Validação final no container e medição

**Status:** concluída (2026-12-21)
**Notas de execução:** 2026-12-21 — passo 5 (decisão B): worker ligado sem pegar job antigo (fila `waiting`
vazia; 6 mensagens antigas só na lista `timeout`, não recarregada). Job `01a299a3-cf6d-72a1-9726-96f079422527`
`completed`; ao contrário do previsto, **inseriu** (495.826 `import_records`, o destino de dev não tinha o contrato),
então o tempo é comparável: 1.015 s contra 1.127 s proporcionais. Log +9,7 KB, 0 linhas `sql.`, 25/25 `starting`/`done`.
Ficam o registro do job e os dados migrados do `cont_fisconsult` no destino de dev; worker deixado ligado.
Passos 1 a 4 feitos: 26/26 testes e phpstan ok; CA9 confirmado (flag
ausente: 0 linhas `sql.`; `true`: 1 linha `sql.INFO` por chamada). Só o `conciliador-migrator` foi reiniciado
(worker parado por decisão do orquestrador). `.env` de dev restaurado (`grep -c` = 0, hash igual ao inicial).
**Objetivo:** repetir as medições do spec com o código novo e registrar antes/depois em `validation.md`.
Sem navegador (`navegador: false`).

1. **Testes dos arquivos tocados** (um comando):
   `DbQueryExecutedListenerTest.php`, `MigrationOrchestratorTest.php`, `SeedLayoutsAdminLookupTaskTest.php`,
   `LoggerConfigTest.php`; e phpstan em `app/Listener/DbQueryExecutedListener.php` e
   `app/Service/MigrationOrchestrator.php`.
2. **Restart** para carregar o código e o `.env`: `docker restart conciliador-migrator conciliador-migrator-worker`
   (o `.env` de dev não tem `FULL_LOG_APPLICATION` → padrão `false`). Aguardar `GET /health` responder.
3. **CA9 — flag desligada:** anotar `wc -c runtime/logs/hyperf-$(date +%F).log`; chamar
   `curl -s -H "X-Api-Key: $MIGRATION_API_KEY" http://localhost:9501/api/v1/migration/jobs`
   (porta 9501 do `docker-compose.yml:14`; chave do `.env` de dev lida na hora, **sem** escrever a chave em arquivo/resposta);
   confirmar que nenhuma linha `sql.` nova apareceu (`grep -c " sql\." …` antes/depois).
4. **CA9 — flag ligada:** acrescentar `FULL_LOG_APPLICATION=true` ao `.env` de dev, restart, repetir a
   chamada e confirmar linhas `sql.INFO` novas; **remover** a linha do `.env` e restart de novo.
   Conferir com `grep -c FULL_LOG_APPLICATION .env` = 0 ao final.
5. **CA6 — migração:** **confirmar com o usuário antes** qual `legacy_db` usar. Opções: um legado ainda
   não migrado com ≥ 500 mil `import_records`; ou re-rodar o `cont_fisconsult` (idempotente: o dedup
   pula o que existe, mas ainda lê ~1,43 milhão de linhas e executa as queries de dedup por lote). Disparar
   `POST /api/v1/migration/database` com `{"legacy_db": "<escolhido>"}` e acompanhar
   `GET /api/v1/migration/job/<id>` até `completed`. Medir:
   - crescimento do `runtime/logs/hyperf-AAAA-MM-DD.log` durante o job (meta ≤ 100 KB, RNF2);
   - `grep -c " sql\."` no trecho do job (meta 0, RNF3);
   - presença das linhas `starting entity`/`entity … done` de cada entidade;
   - tempo da fase `import_records` (`starting entity import_records` → `done`) e linhas inseridas/puladas;
     comparar com a referência 1.307 s / 574.966 inseridos (RNF5). Se foi re-run sem inserções, registrar
     que a comparação de tempo não é equivalente e não tirar conclusão dela.
6. **Limpeza:** nenhum dado de teste deve ficar além do registro em `migration_jobs` do job disparado
   (anotar o id em `validation.md`). `.env` de dev igual ao início.
7. `validation.md`: tabela antes (spec, cenário B: 654 MB, 578.011 linhas `sql`) × depois.

**Critério de pronto:** testes do passo 1 verdes; CA6 e CA9 com números em `validation.md`; `.env` de dev
restaurado.
**Dependências:** T2, T3, T4.
**Cobre Critério de Aceite:** CA6, CA9 (e reconfirma CA3, CA5, CA7, CA8).
