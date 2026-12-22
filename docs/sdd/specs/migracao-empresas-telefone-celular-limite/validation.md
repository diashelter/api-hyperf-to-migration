# Validation: Telefone e celular da empresa — só números e alerta acima de 15

> Referência: [spec.md](./spec.md) · [tasks.md](./tasks.md)

## Medições de referência (antes)

Reprodução com o SQL real do `CompanySource` (código do commit `f4246a4`, antes da T2), pelo método da seção
"Validação com SQL real" do `tasks.md`: tabelas temporárias no container `postgres` de dev, entre `BEGIN` e
`ROLLBACK`. Arquivos auxiliares no scratchpad da sessão, fora do repositório.

Saída do source (`SELECT legacy_id, phone, phone_cell, LENGTH(phone_cell) FROM ( <sql do source> ) s`):

| `legacy_id` | `phone` | `phone_cell` | tamanho de `phone_cell` |
|---|---|---|---|
| 3 | `(19) 3891-8495 / (19) 3891-2036` | `NULL` | — |
| 4 | `NULL` | `1234567890123456` | 16 |
| 5 | `123456789012345` | `123456789012345` | 15 |
| 6 | `N/T` | `''` | 0 |
| 194 | `1997120399` | `(19) 9 9712-0399` | 16 |

A empresa 0 não aparece (`WHERE pk <> 0`). Os valores saem com a formatação do legado (C1).

`INSERT INTO destino (phone varchar(15), phone_cell varchar(15))` da empresa 194:

```
ERROR:  value too long for type character varying(15)
```

É o erro do log de 2026-12-16. Depois do `ROLLBACK`, `to_regclass('pg_temp.empresas')` e
`to_regclass('pg_temp.destino')` voltam `NULL`: nada ficou no banco.

## Execução

### T1 — 2026-12-21
- Testes: `ORCH_ROOT=/var/www/api-hyperf-to-migration ORCH_SLUG=migracao-empresas-telefone-celular-limite ~/.claude/skills/orquestrar-specs/scripts/container.sh vendor/bin/phpunit -c phpunit.unit.xml.dist test/Cases/Unit/PullMode/Source/CompanySourceTest.php test/Cases/Unit/Service/LegacyDuplicateValidationServiceTest.php`
  → `OK, but some tests were skipped! Tests: 20, Assertions: 85, Skipped: 5.`
- Skips: 3 alvos da T2 em `CompanySourceTest` (`testPhoneKeepsOnlyDigits`, `testPhoneCellKeepsOnlyDigits`,
  `testPhonesAreNotTruncated`) e 2 da T3 em `LegacyDuplicateValidationServiceTest`
  (`testCompanyRulesFlagPhoneAndPhoneCellAboveTheLimit`, `testCompanyPhoneRulesUseTheSameCleanupAsTheSource`).
- Caracterização verde: `entity()`/`targetTable()`, os 23 aliases do `SELECT` na ordem atual, o CNPJ com
  `LEFT(REGEXP_REPLACE(...), 14)`, `pk <> 0` em `sql()` e `countSql()`, e as 5 regras atuais de `companies`.
- A regex que extrai a expressão antes de `AS phone,`/`AS phone_cell,` (CA7) foi conferida à parte contra
  as linhas no formato da T2: captura `REGEXP_REPLACE(telefone, '[^0-9]', '', 'g')` e
  `REGEXP_REPLACE(celular, '[^0-9]', '', 'g')`.
- `git diff -- app`: nenhuma mudança desta task.
- SQL real (antes): ver "Medições de referência".

### T2 — 2026-12-21
- Testes: `ORCH_ROOT=/var/www/api-hyperf-to-migration ORCH_SLUG=migracao-empresas-telefone-celular-limite ~/.claude/skills/orquestrar-specs/scripts/container.sh vendor/bin/phpunit -c phpunit.unit.xml.dist test/Cases/Unit/PullMode/Source/CompanySourceTest.php`
  → `OK (7 tests, 12 assertions)`, sem skip.
- SQL real (depois do replace), mesmo cenário e mesmo método das "Medições de referência":

  | `legacy_id` | `phone` | `phone_cell` |
  |---|---|---|
  | 3 | `19389184951938912036` | `NULL` |
  | 4 | `NULL` | `1234567890123456` |
  | 5 | `123456789012345` | `123456789012345` |
  | 6 | `''` | `''` |
  | 194 | `1997120399` | `19997120399` |

  (`NULL` x `''` conferido com `IS NULL`.) `INSERT` da 194 em `destino`: `INSERT 0 1`, gravou `1997120399` /
  `19997120399` (CA1). `INSERT` da 4: `ERROR: value too long for type character varying(15)` (CA8, decisão 2).
  Depois do `ROLLBACK`, as tabelas temporárias não existem mais.
- Cobre CA1, CA2 (`NULL` → `NULL`, `N/T` → `''`) e CA8.

### T3 — 2026-12-21
- Testes: `ORCH_ROOT=/var/www/api-hyperf-to-migration ORCH_SLUG=migracao-empresas-telefone-celular-limite ~/.claude/skills/orquestrar-specs/scripts/container.sh vendor/bin/phpunit -c phpunit.unit.xml.dist test/Cases/Unit/Service/LegacyDuplicateValidationServiceTest.php test/Cases/Unit/PullMode/Source/CompanySourceTest.php`
  → `OK (20 tests, 116 assertions)`, sem skip.
- Análise: `composer analyse` (pela trava) → 1 erro, o pré-existente
  `config/autoload/async_queue.php:36 Class Hyperf\AsyncQueue\Handler\FailedHandler not found`; nada nos arquivos
  da spec.
- SQL real: `samples_sql` e `totals_sql` das duas regras `phone_too_long`, obtidos por reflexão de
  `companyRules()` (script PHP no scratchpad), executados no mesmo cenário, entre `BEGIN` e `ROLLBACK`:

  | Regra / campo | Amostra (`value`) | `legacy_ids` | `total_groups` | `total_records` |
  |---|---|---|---|---|
  | `phone_too_long` / `phone` | `(19) 3891-8495 / (19) 3891-2036` | `3` | 1 | 1 |
  | `phone_too_long` / `phone_cell` | `1234567890123456` | `4` | 1 | 1 |

  As empresas 0 (`pk <> 0`), 5 (15 números, no limite), 6 (sem dígitos) e 194 (`(19) 9 9712-0399`, 11 números)
  não aparecem. Depois do `ROLLBACK`, a tabela temporária não existe mais.
- Cobre CA3, CA4, CA5, CA6 e CA7 (o teste `testCompanyPhoneRulesUseTheSameCleanupAsTheSource` exige na regra
  `LENGTH(<expressão do CompanySource>) > 15`). RNF2: duas regras novas.

### T4 — 2026-12-21 (conciliadorweb)
- Testes (pela trava do conciliadorweb, um arquivo por vez: o `--parallel` não aceita dois caminhos):
  - `php ./vendor/bin/pest --compact --parallel --processes=4 tests/Unit/App/Enums/DatabaseMigrationRuleEnumTest.php`
    → `2 passed (3 assertions)`.
  - `php ./vendor/bin/pest --compact --parallel --processes=4 tests/Feature/Filament/Admin/Resources/DatabaseMigrationResourceTest.php`
    → `5 failed, 45 passed (281 assertions)`. O teste novo ("exibe o rótulo em português da regra de
    telefone/celular acima do limite") passa. As 5 falhas são antigas: com o enum de volta ao HEAD elas continuam
    (linhas 332 `Aguardando dados`, 541 `action [create] is disabled`, 579, 612 e 689 com `assertSee` de textos do
    modal).
- Contraprova: com o enum do HEAD (sem `PHONE_TOO_LONG`), o teste novo falha (`Failed asserting that two arrays are
  identical`): ele depende do rótulo.
- Estado do modal com a resposta simulada: `rule` = "Telefone/celular com mais de 15 caracteres" nas duas violações,
  `field` `phone` e `phone_cell`, amostras `Valor: (19) 3891-8495 / (19) 3891-2036 | Qtd: 1 | IDs: 3` e
  `Valor: 1234567890123456 | Qtd: 1 | IDs: 4`. CA9 por teste; a tela é conferida na T5.
- Caches: `php artisan optimize:clear` e `php artisan icons:cache` (pela trava).

### T5 — 2026-12-21 (validação final)
- **Testes:**
  - migrator: `container.sh vendor/bin/phpunit -c phpunit.unit.xml.dist test/Cases/Unit/PullMode/Source/CompanySourceTest.php test/Cases/Unit/Service/LegacyDuplicateValidationServiceTest.php`
    → `OK (20 tests, 116 assertions)`.
  - conciliadorweb: `pest --compact --parallel --processes=4 tests/Unit/App/Enums/DatabaseMigrationRuleEnumTest.php`
    → `2 passed (3 assertions)`; `pest --compact --parallel --processes=4 tests/Feature/Filament/Admin/Resources/DatabaseMigrationResourceTest.php`
    → `5 failed, 45 passed (281 assertions)`. As 5 falhas são **pré-existentes** e fora desta spec (linhas 332, 541,
    579, 612, 689; ver T4); o teste desta spec passa.
- **SQL real, antes × depois** (um único script, entre `BEGIN` e `ROLLBACK`; o "antes" usa o SQL do
  `CompanySource` do `HEAD` via `git show`, o "depois" o arquivo atual; as regras vêm de `companyRules()` por
  reflexão):
  - antes: source devolve `(19) 9 9712-0399` na 194; `INSERT` da 194 → `ERROR: value too long for type character varying(15)`;
  - depois: source devolve a tabela da T2 (194 → `1997120399` / `19997120399`); `INSERT` da 194 → `INSERT 0 1`;
    `INSERT` da 4 → `value too long` (decisão 2);
  - regras: `phone` → `(19) 3891-8495 / (19) 3891-2036`, ids `3`, `total_records` 1; `phone_cell` →
    `1234567890123456`, ids `4`, `total_records` 1; 0, 5, 6 e 194 fora;
  - depois do `ROLLBACK`, `to_regclass('pg_temp.empresas')` e `to_regclass('pg_temp.destino')` são `NULL`: nada
    ficou no banco.
- **Tela (CA9), Playwright:** login de admin de dev em `/admin/database-migration-resource/database-migrations/create`,
  banco `cont_teste_telefone`, "Verificar duplicidades". Resposta simulada por um servidor Python temporário na
  porta 9501 (o `conciliador-migrator`, ligado nesta sessão, ficou parado só durante o passo, com autorização do
  orquestrador; `-worker`, `-postgres` e `-redis` não foram tocados). O modal mostrou duas violações: "Entidade"
  Empresas, "Tabela" empresas, "Regra" **Telefone/celular com mais de 15 caracteres**, "Campo" `phone` e
  `phone_cell`, "Samples" `Valor: (19) 3891-8495 / (19) 3891-2036 | Qtd: 1 | IDs: 3` e
  `Valor: 1234567890123456 | Qtd: 1 | IDs: 4`. O código `phone_too_long` não aparece. Console sem erros;
  `/livewire/update` 200. Screenshot: `/var/www/conciliadorweb/.playwright-mcp/migracao-phone-too-long-modal.png`
  (ignorado pelo git). Formulário não enviado: nenhuma `database_migrations` com esse banco. Ao fim, servidor
  temporário encerrado (porta 9501 livre), `docker start conciliador-migrator` e `GET /health` → 200
  `{"status":"ok"}`. Não foi preciso `octane:reload`.
- **`docs/ai/architecture.md`:** a seção "Validação" (`:302`) fala só de `validationRules()`, que não mudou; o
  arquivo não descreve as regras do `LegacyDuplicateValidationService` nem as colunas do `CompanySource`. Sem
  alteração.
- **RNF1:** coberto por `testCompanyPhoneRulesUseTheSameCleanupAsTheSource`. **RNF2:** duas regras novas
  (`phone_too_long` × `phone`/`phone_cell`), ou seja, duas consultas a mais (quatro com violação, por causa dos
  totais).
- **Critérios de aceite:** CA1, CA2, CA8 (T2 + SQL real); CA3, CA4, CA5 (T3 + SQL real); CA6 (testes existentes do
  `LegacyDuplicateValidationServiceTest` verdes e empresa 0 fora); CA7 (teste de expressão única); CA9 (teste da T4 +
  tela).

## Medições finais (depois)

| Cenário | Métrica | Antes | Depois | Meta | OK? |
|---|---|---|---|---|---|
| Empresa 194, celular `(19) 9 9712-0399` | `INSERT` em `varchar(15)` | falha (`value too long`) | grava `19997120399` (T2) | grava `19997120399` | sim |
| Empresa 4, celular com 16 números | `INSERT` em `varchar(15)` | falha | falha (T2) | continua falhando (decisão 2) | sim |
| Regras `phone_too_long` no cenário | empresas acusadas | — (regra não existia) | `phone`: 3; `phone_cell`: 4 | só as com mais de 15 números | sim |
| Tela "Verificar duplicidades" | texto da coluna "Regra" | `phone_too_long` (código cru) | "Telefone/celular com mais de 15 caracteres" | rótulo em português | sim |

## manual-validation

Validações manuais do usuário. O roteiro abaixo foi montado a partir dos RFs e CAs do spec. Quem
preenche **Status**, **Data** e **Observações** é o usuário; o agente não marca nenhum item como
`ok`. Status possíveis: `pendente`, `ok`, `falhou` (descreva o que viu) ou `n/a` (com o motivo).

### MV1. Tipo das colunas e empresas acima do limite no legado (Riscos, RF3, RF4)
- **Passos:** no banco legado de um contrato real (o do erro de 2026-12-16, por exemplo), rodar a consulta de
  conferência:

  ```sql
  SELECT pk, razaosocial, telefone, celular, pg_typeof(telefone), pg_typeof(celular)
  FROM empresas
  WHERE pk <> 0
    AND (LENGTH(REGEXP_REPLACE(telefone, '[^0-9]', '', 'g')) > 15
      OR LENGTH(REGEXP_REPLACE(celular, '[^0-9]', '', 'g')) > 15)
  ORDER BY pk;
  ```
- **Esperado:** a consulta roda sem erro e `pg_typeof` mostra um tipo texto (`character varying` ou `text`).
  As linhas listadas são as empresas que a verificação prévia vai acusar.
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV2. "Verificar duplicidades" acusa telefone/celular acima de 15 números (CA3, CA4, CA5, CA9)
- **Passos:** depois do deploy do migrator e do conciliadorweb, no Admin, criar migração, informar o banco do
  contrato do MV1 e clicar em "Verificar duplicidades".
- **Esperado:** as mesmas empresas do MV1 aparecem com a regra "Telefone/celular com mais de 15 caracteres",
  campo `phone` ou `phone_cell`, o valor original do legado e o código da empresa. Um celular como
  `(19) 9 9712-0399` não aparece.
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV3. Celular no formato `(xx) x xxxx-xxxx` migra completo (CA1, RF1)
- **Passos:** depois do deploy, migrar um contrato que tenha empresa com celular no formato
  `(xx) x xxxx-xxxx` (o do erro de 2026-12-16, se já corrigido o que o MV2 apontar) e abrir a tela de Empresas
  no conciliadorweb.
- **Esperado:** a migração de empresas não falha com `value too long`; o celular aparece completo, com a
  máscara da tela (`(19) 99712-0399`).
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV4. Telefone com mais de 15 números continua barrando o lote (RF7, decisão 2)
- **Passos:** depois do deploy, se o MV1 listar alguma empresa, corrigir o telefone/celular dela no legado (deixar
  um número só) **antes** de migrar o contrato. Se migrar sem corrigir, conferir o resultado da entidade Empresas na
  tela da migração.
- **Esperado:** com a correção, as empresas migram sem erro. Sem a correção, a entidade Empresas falha com
  `value too long for type character varying(15)` e o lote daquela empresa não entra (comportamento mantido de
  propósito; o lote perdido não é retomado, agravante A1 fora do escopo).
- **Status:** pendente
- **Data:** —
- **Observações:** —
