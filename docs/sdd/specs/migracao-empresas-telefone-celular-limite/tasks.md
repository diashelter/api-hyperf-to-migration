# Tasks: Telefone e celular da empresa — só números e alerta acima de 15

> Referência: [spec.md](./spec.md)
> Slug: `migracao-empresas-telefone-celular-limite`
> Repositório: `/var/www/api-hyperf-to-migration` (a T4 é em `/var/www/conciliadorweb`)

Ordem: T1 (baseline) → T2 (replace no source) → T3 (regras de alerta) → T4 (rótulo no conciliadorweb) →
T5 (validação). A T2 sozinha já resolve o erro do log. A T4 não depende das outras e pode subir antes ou
depois.

Decisões já tomadas:
- **O alerta mede só os números**, depois do replace. `(19) 9 9712-0399` (formato `(xx) x xxxx-xxxx`, 16
  caracteres) vira `19997120399` e **não** gera alerta.
- **Acima de 15 números a migração continua falhando.** Nada de `LEFT(..., 15)` nem de `NULL`.
- **`contrato.telefone` fica fora** (`ContractSource.php:79`); está na spec `validacao-tamanho-campos-sources`.

Achados ao escrever as tasks (2026-12-16):
- **Erro reproduzido com o SQL real do `CompanySource`**, em tabelas temporárias no Postgres de dev: o `INSERT`
  da empresa 194 falha com `value too long for type character varying(15)`. Com o replace, grava
  `19997120399`. É o método da seção "Validação com SQL real".
- **O alerta lista no máximo 20 valores por campo** (`SAMPLE_GROUP_LIMIT`,
  `LegacyDuplicateValidationService.php:21`), e cada telefone diferente é um valor. Com mais de 20 empresas
  acusadas, o RF5 fica parcial: as demais entram só em `total_records`. É o comportamento de todas as regras;
  não mudar aqui.
- **A tela já tem teste do modal com violações** (`conciliadorweb:tests/Feature/Filament/Admin/Resources/DatabaseMigrationResourceTest.php`,
  "exibe modal com violações e samples ao verificar duplicidades"), que serve de molde para a T4.

Cuidados com a cópia de trabalho:
- No migrator, 30 arquivos aparecem como modificados **só por fim de linha** (CRLF). Nenhum é desta spec. Não
  normalizar, não descartar e não incluir no commit. Os arquivos da T1 à T3 estão em LF.
- No conciliadorweb há mudanças do usuário sem commit, inclusive em `DatabaseMigrationForm.php`. Não mexer.

**Banco legado:** o servidor é remoto. Nenhuma task o consulta nem dispara migração.

Testes: só os arquivos alterados ou criados, pela trava. O container `conciliador-migrator` estava parado em
2026-12-16; se continuar, suba antes com `docker start conciliador-migrator-postgres conciliador-migrator-redis
conciliador-migrator` (não suba o `conciliador-migrator-worker`, que processa a fila de migração).

```bash
ORCH_ROOT=/var/www/api-hyperf-to-migration ~/.claude/skills/orquestrar-specs/scripts/container.sh \
  vendor/bin/phpunit -c phpunit.unit.xml.dist <ARQUIVO>
```

Convenções (`docs/ai/testing.md`): classe `final`, estende `HyperfTest\UnitTestCase`, atributo
`#[CoversClass]`, métodos `test…`. Alvo que ainda falha: `$this->markTestSkipped('vale a partir da Tn')` na
primeira linha; a task indicada remove.

### Validação com SQL real

Os testes unitários usam mock de `Db` e só comparam texto. Para executar as consultas, use tabelas
temporárias no container `postgres` de dev, sempre entre `BEGIN` e `ROLLBACK`. Os arquivos auxiliares ficam no
scratchpad da sessão, não no repositório.

1. Cenário (`base.sql`). A empresa 5 está no limite e a 0 deve ser ignorada:

   ```sql
   \set ON_ERROR_STOP on
   BEGIN;
   CREATE TEMP TABLE empresas (pk int, codigoexterno varchar, razaosocial varchar, cnpj varchar,
     telefone varchar, endereco varchar, numero varchar, complemento varchar, cidade varchar, cep varchar,
     uf varchar, ramoatividade varchar, celular varchar, email varchar, fk_pcontasconc int,
     fk_plano_contas int, tributacao varchar, utilizaparticipante int, hab_centrocusto boolean,
     auto_pessoa boolean, auto_pessoa_wizard boolean) ON COMMIT DROP;
   CREATE TEMP TABLE destino (phone varchar(15), phone_cell varchar(15)) ON COMMIT DROP;
   INSERT INTO empresas (pk, telefone, celular) VALUES
     (0,   '12345678901234567890',            '12345678901234567890'),
     (3,   '(19) 3891-8495 / (19) 3891-2036', NULL),
     (4,   NULL,                              '1234567890123456'),
     (5,   '123456789012345',                 '123456789012345'),
     (6,   'N/T',                             ''),
     (194, '1997120399',                      '(19) 9 9712-0399');
   ```

2. SQL do source, extraído do arquivo (`source.sql`):

   ```bash
   awk "/<<<'SQL'/{f=1;next} /^ *SQL;/{f=0} f" app/PullMode/Source/CompanySource.php
   ```

   Use como subconsulta: `SELECT legacy_id, phone, phone_cell FROM ( … ) s;` e
   `INSERT INTO destino SELECT phone, phone_cell FROM ( … ) s WHERE legacy_id = 194;`.

3. SQL das regras: um script PHP que carrega `vendor/autoload.php`, chama `companyRules()` por reflexão (o
   método não acessa banco) e imprime `samples_sql` e `totals_sql` das regras `phone_too_long`.

4. Execução: junte os arquivos, termine com `ROLLBACK;` e envie para
   `docker exec -i postgres sh -c 'psql -X -U "${POSTGRES_USER:-postgres}" -d "${POSTGRES_DB:-postgres}"'`.

## T1. Testes de baseline (`CompanySource` e `companyRules`)

**Status:** concluída (2026-12-21)
**Notas de execução:** criado `test/Cases/Unit/PullMode/Source/CompanySourceTest.php` (4 de caracterização,
3 alvos da T2 em skip) e acrescentados em `LegacyDuplicateValidationServiceTest.php` os helpers privados
`companyRules()` (reflexão) e `normalizeSql()`, 1 teste de caracterização e 2 alvos da T3 em skip. Os aliases do
`SELECT` são lidos por regex linha a linha (`AS <alias>,` no fim da linha). Os alvos da T3 conferem
`SELECT telefone AS value`/`SELECT celular AS value`, `pk <> 0` e `) > 15` em `samples_sql` e `totals_sql`; o CA7
extrai do `CompanySource::sql()` a expressão antes de `AS phone,`/`AS phone_cell,` e exige `LENGTH(<expressão>) > 15`
na regra (espaços normalizados). Na T3, a lista de `testCompanyRulesKeepTheCurrentRulesInOrder` ganha as duas
`phone_too_long` depois de `invalid_tax_regime`. Erro reproduzido com o SQL real (antes) em `validation.md`.
**Objetivo:** fixar o comportamento atual e escrever os alvos. Nenhuma mudança em `app/`.

1. **Novo `test/Cases/Unit/PullMode/Source/CompanySourceTest.php`** (molde: `PeopleSourceTest.php`, na mesma
   pasta). Compare o `sql()` com os espaços normalizados (`preg_replace('/\s+/', ' ', …)`).

   Caracterização (passam hoje e continuam passando):
   - `entity()` e `targetTable()` são `'companies'`;
   - a lista de aliases do `SELECT`, na ordem atual, de `legacy_id` a
     `use_auto_register_of_people_in_rules_accounting` (protege o RF8);
   - o CNPJ continua `LEFT(REGEXP_REPLACE(cnpj, '[^0-9]', '', 'g'), 14) AS cpf_cnpj`;
   - `sql()` e `countSql()` filtram `pk <> 0`.

   Alvos (T2):
   - contém `REGEXP_REPLACE(telefone, '[^0-9]', '', 'g') AS phone,`;
   - contém `REGEXP_REPLACE(celular, '[^0-9]', '', 'g') AS phone_cell,`;
   - nenhum dos dois está dentro de `LEFT(` (CA8).

2. **`test/Cases/Unit/Service/LegacyDuplicateValidationServiceTest.php`** (existente). Criar um método privado
   `companyRules()` que chama o do serviço por reflexão, como em
   `testPeopleRulesTreatCpfcnpjEmptyAndNullAsNoCpf`.

   Caracterização: as regras atuais de `companies`, na ordem: `invalid_cpf_cnpj`, `invalid_tax_regime`,
   `duplicate_code`, `missing_plan_reference`, `missing_rules_sharing_reference`. A T3 acrescenta as novas.

   Alvos (T3):
   - há exatamente duas regras `phone_too_long`, com `field` `phone` e `phone_cell`, `entity` `companies` e
     `table` `empresas`;
   - em cada uma, `samples_sql` e `totals_sql` contêm `pk <> 0`, o limite `> 15` e a coluna original
     (`telefone` ou `celular`) como `value`;
   - **expressão única (CA7):** extrair do `CompanySource::sql()`, por regex, a expressão que vem antes de
     `AS phone,` e de `AS phone_cell,`, e conferir que a regra contém `LENGTH(<expressão>) > 15`. Se um dos
     lados mudar sozinho, o teste falha.

**Critério de pronto:** os dois arquivos passam, com os alvos em skip indicando a task; `git diff -- app` não
mostra mudança desta task. `validation.md` criado pelo template, com a reprodução do erro (SQL real, antes) e o
roteiro inicial de `manual-validation`.
**Dependências:** nenhuma.
**Cobre Critério de Aceite:** CA6 (parte dos testes existentes); prepara CA1 a CA5, CA7 e CA8.

## T2. Trazer só os números no `CompanySource` (D1)

**Status:** concluída (2026-12-21)
**Notas de execução:** só as linhas de `phone` e `phone_cell` mudaram em `CompanySource.php`, no padrão do
`cnpj` e com os aliases alinhados; sem `LEFT`, `COALESCE` nem `::text`. Removidos os 3 skips da T2 em
`CompanySourceTest`. SQL real conferido com a tabela do critério de pronto: a 194 grava `19997120399` e a 4 falha com
`value too long`, como decidido.
**Objetivo:** em `app/PullMode/Source/CompanySource.php`, trocar as linhas `:50` e `:58`, mantendo o
alinhamento dos aliases:

```sql
REGEXP_REPLACE(telefone, '[^0-9]', '', 'g')         AS phone,
REGEXP_REPLACE(celular, '[^0-9]', '', 'g')          AS phone_cell,
```

- Sem `LEFT` e sem `COALESCE`: `NULL` continua `NULL` e texto sem dígito vira `''`.
- Não usar `::text` por precaução. Se o usuário informar que a coluna do legado não é texto, acrescentar no
  source **e** na regra da T3.
- Nada mais muda no arquivo, inclusive `validationRules()`, que o pipeline não chama.
- Remover o skip dos alvos da T2.

**Critério de pronto:** `CompanySourceTest` verde, sem skip. Pela "Validação com SQL real", o source devolve:

| `legacy_id` | `phone` | `phone_cell` |
|---|---|---|
| 3 | `19389184951938912036` | `NULL` |
| 4 | `NULL` | `1234567890123456` |
| 5 | `123456789012345` | `123456789012345` |
| 6 | `''` | `''` |
| 194 | `1997120399` | `19997120399` |

O `INSERT` da empresa 194 em `destino` passa; o da empresa 4 falha com `value too long` (decisão de manter a
falha).
**Dependências:** T1.
**Cobre Critério de Aceite:** CA1, CA2, CA8.

## T3. Alertar telefone e celular acima de 15 números (D2)

**Status:** concluída (2026-12-21)
**Notas de execução:** constante `COMPANY_PHONE_MAX_LENGTH = 15` e método privado
`buildCompanyPhoneTooLongRule(string $field, string $legacyColumn)` na própria classe, chamado duas vezes em
`companyRules()` logo depois de `invalid_tax_regime` (`phone`/`telefone`, `phone_cell`/`celular`); heredoc `<<<SQL`
interpolando a coluna e o limite. Removidos os 2 skips da T3; o teste de caracterização foi renomeado para
`testCompanyRulesKeepTheRulesInOrder` e ganhou as duas `phone_too_long`. `MigrationJobControllerTest` usa mock do
serviço e não depende da lista. SQL real conferido: `phone` → `(19) 3891-8495 / (19) 3891-2036`, ids `3`, total 1;
`phone_cell` → `1234567890123456`, ids `4`, total 1; 0, 5, 6 e 194 fora. `composer analyse`: só o erro antigo de
`config/autoload/async_queue.php:36`.
**Objetivo:** em `app/Service/LegacyDuplicateValidationService.php`:

1. Constante `private const COMPANY_PHONE_MAX_LENGTH = 15;` junto das demais (`:21-25`), com comentário dizendo
   que espelha `companies.phone` e `companies.phone_cell` no conciliadorweb.
2. Em `companyRules()` (`:401`), logo depois de `invalid_tax_regime`, duas chamadas a `buildInvalidRowsRule`:
   `entity: 'companies'`, `table: 'empresas'`, `rule: 'phone_too_long'`, `field: 'phone'` (coluna `telefone`) e
   `field: 'phone_cell'` (coluna `celular`). Consulta:

   ```sql
   SELECT telefone AS value, COALESCE(pk::text, '') AS legacy_id
   FROM empresas
   WHERE pk <> 0
     AND LENGTH(REGEXP_REPLACE(telefone, '[^0-9]', '', 'g')) > 15
   ```

   O heredoc precisa interpolar a constante: leia-a para uma variável e use `<<<SQL` (sem aspas).
   `'[^0-9]'` não tem `$`, então não há o que escapar. Se usar um método privado para montar as duas regras,
   ele fica nesta classe. Não criar um construtor genérico de tamanho: isso é o D1 da spec
   `validacao-tamanho-campos-sources`.
3. Remover o skip dos alvos da T3 e atualizar a lista de regras da caracterização com as duas novas.

Nada muda em `validate()`, `buildSummaryPayload()` nem no controller.

**Critério de pronto:** `LegacyDuplicateValidationServiceTest` verde, sem skip. Pela "Validação com SQL real":
- `phone`: uma amostra, `(19) 3891-8495 / (19) 3891-2036`, `legacy_ids` `3`, `total_records` 1;
- `phone_cell`: uma amostra, `1234567890123456`, `legacy_ids` `4`, `total_records` 1;
- as empresas 0, 5, 6 e 194 não aparecem.

**Dependências:** T2 (o teste de expressão única lê o `CompanySource` já alterado).
**Cobre Critério de Aceite:** CA3, CA4, CA5, CA6, CA7.

## T4. Rótulo da regra no conciliadorweb (D3)

**Status:** concluída (2026-12-21) — com 5 falhas antigas no arquivo do Resource, fora desta spec
**Notas de execução:** antes de editar, `git status --porcelain` dos três arquivos no conciliadorweb veio vazio
(nenhum alterado por outra pessoa; `DatabaseMigrationForm.php` também estava limpo e não foi tocado). Caso
`PHONE_TOO_LONG` e rótulo acrescentados depois de `INVALID_TAX_REGIME`; criado
`tests/Unit/App/Enums/DatabaseMigrationRuleEnumTest.php` (2 testes). **Desvio do molde:** o teste novo do Resource
usa `mountFormComponentAction` e confere o estado da ação montada (`mountedActions.0.data`) em vez de
`callFormComponentAction` + `assertSee`: os campos do modal são ligados por `wire:model`, então o valor não está no
HTML do servidor, e `callFormComponentAction` executa e fecha o modal. No estado aparecem o rótulo nas duas
violações, `phone`/`phone_cell` e as amostras, e `phone_too_long` não aparece; sem o caso no enum o teste falha.
**Falhas antigas:** 5 testes do `DatabaseMigrationResourceTest.php` já falhavam sem a mudança do enum (conferido
voltando o enum ao HEAD): "placeholders na tabela" (`Aguardando dados`), "mantém ação create desabilitada", e os três
do modal que usam `callFormComponentAction` + `assertSee` (inclusive o molde "exibe modal com violações e samples").
Não corrigidos: fora do escopo. Rodados `optimize:clear` e `icons:cache` no conciliadorweb (sem efeito nessas falhas).
**Repositório:** `/var/www/conciliadorweb` (regras em `AGENTS.md`; commit próprio).
**Objetivo:**
1. Em `app/Enums/DatabaseMigration/DatabaseMigrationRuleEnum.php`, logo depois de `INVALID_TAX_REGIME`, o caso
   `PHONE_TOO_LONG = 'phone_too_long'` e, no `getLabel()`, `'Telefone/celular com mais de 15 caracteres'`.
2. Novo `tests/Unit/App/Enums/DatabaseMigrationRuleEnumTest.php` (molde: `DatabaseMigrationEntityEnumTest.php`,
   na mesma pasta): `optionalFrom('phone_too_long')` devolve o rótulo, e uma regra desconhecida devolve o
   próprio código.
3. Em `tests/Feature/Filament/Admin/Resources/DatabaseMigrationResourceTest.php`, um teste no molde de "exibe
   modal com violações e samples ao verificar duplicidades", com `Http::fake` devolvendo duas violações
   `phone_too_long` (`phone` e `phone_cell`). O modal mostra o rótulo e não mostra `phone_too_long`.

Não alterar `DatabaseMigrationForm.php`.

```bash
ORCH_ROOT=/var/www/conciliadorweb ~/.claude/skills/orquestrar-specs/scripts/container.sh \
  php ./vendor/bin/pest --compact --parallel --processes=4 <ARQUIVO>
```

**Critério de pronto:** os dois arquivos de teste verdes.
**Dependências:** nenhuma.
**Cobre Critério de Aceite:** CA9 (por teste; a tela é conferida na T5).

## T5. Validação final

**Status:** concluída (2026-12-21)
**Notas de execução:** testes finais verdes no migrator (20/20) e no enum do conciliadorweb (2/2); no
`DatabaseMigrationResourceTest.php`, 45 passam e 5 falham por motivo antigo, fora da spec (ver T4). SQL real antes ×
depois num único script com `ROLLBACK`, sem nada no banco. Tela conferida no Playwright com resposta simulada na
porta 9501: o `conciliador-migrator` (ligado nesta sessão) foi parado só durante o passo, com autorização do
orquestrador, e religado no fim (`/health` 200); servidor temporário encerrado; formulário não enviado.
`docs/ai/architecture.md` sem trecho desatualizado. `manual-validation` revisado: MV1–MV3 mantidos e MV4 acrescentado
(telefone com mais de 15 números continua barrando o lote).
**Objetivo:**
1. **Testes:** rodar `CompanySourceTest.php` e `LegacyDuplicateValidationServiceTest.php` no migrator e os dois
   arquivos da T4 no conciliadorweb.
2. **SQL real:** repetir a "Validação com SQL real" com o código final e registrar antes × depois em
   `validation.md`: hoje o `INSERT` da empresa 194 falha; depois passa. Confirmar que nada ficou no banco.
3. **Tela (CA9), com a skill `ui-browser-validation`:** no Admin, criar migração, informar um nome de banco e
   clicar em "Verificar duplicidades". Como o migrator consultaria o servidor remoto, use uma resposta
   **simulada**: em dev, `MIGRATION_API_URL` é `http://host.docker.internal:9501`, então basta um servidor
   temporário nessa porta que responda a `GET /api/v1/migration/database/duplicates` com o mesmo JSON do teste
   da T4.
   - A porta 9501 é a do `conciliador-migrator`. Se ele estiver de pé e foi você quem subiu, pare-o antes; se já
     estava, peça ao usuário.
   - Não alterar o `.env`, não enviar o formulário (criaria uma migração) e encerrar o servidor no fim.
   - Se a tela ainda mostrar `phone_too_long`, recarregar o Octane no container
     (`php artisan octane:reload`).
   - Conferir: "Regra" com o rótulo em português, "Campo" com `phone` e `phone_cell`, e a amostra com o valor e
     o código da empresa.
4. **`docs/ai/architecture.md`:** conferir se algum trecho ficou desatualizado. Hoje a seção "Validação" (`:302`)
   só fala de `validationRules()`, que não muda. O arquivo está em CRLF: se editar, manter.
5. **Roteiro `manual-validation`:** revisar, com pelo menos:
   - MV1: rodar no banco legado de um contrato a consulta de conferência (abaixo) e confirmar que os dois campos
     são texto;
   - MV2: depois do deploy, "Verificar duplicidades" nesse contrato lista as mesmas empresas;
   - MV3: migrar um contrato com celular no formato `(xx) x xxxx-xxxx` e ver o número completo na tela de
     Empresas.

   ```sql
   SELECT pk, razaosocial, telefone, celular, pg_typeof(telefone), pg_typeof(celular)
   FROM empresas
   WHERE pk <> 0
     AND (LENGTH(REGEXP_REPLACE(telefone, '[^0-9]', '', 'g')) > 15
       OR LENGTH(REGEXP_REPLACE(celular, '[^0-9]', '', 'g')) > 15)
   ORDER BY pk;
   ```

**Critério de pronto:** todos os CAs verificados e registrados; RNF2 conferido (duas regras novas); nenhum
servidor temporário de pé; `git status` só com os arquivos desta spec além do que já estava modificado.
**Dependências:** T1 a T4.
**Cobre Critério de Aceite:** todos.
