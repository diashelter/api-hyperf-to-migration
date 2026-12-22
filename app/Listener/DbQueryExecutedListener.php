<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace App\Listener;

use Hyperf\Collection\Arr;
use Hyperf\Context\Context;
use Hyperf\Database\Events\QueryExecuted;
use Hyperf\Event\Annotation\Listener;
use Hyperf\Event\Contract\ListenerInterface;
use Hyperf\Logger\LoggerFactory;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

use function Hyperf\Support\env;

/**
 * Grava cada query do Query Builder no canal `sql`, só com `FULL_LOG_APPLICATION=true` no `.env`
 * (padrão `false`). A flag é lida no boot: mudar o `.env` exige reiniciar o servidor e o worker.
 */
#[Listener]
class DbQueryExecutedListener implements ListenerInterface
{
    /**
     * Com esta chave verdadeira no Context da corrotina, as queries não são logadas.
     * Usada por tarefas de crontab que rodam a cada minuto (RNF4 da spec
     * agendamento-seed-lookup-layouts-admin); o log SQL do resto da aplicação não muda.
     */
    public const SKIP_LOG_CONTEXT_KEY = 'db_query_log.skip';

    /**
     * Variável de ambiente que liga o log SQL completo (diagnóstico).
     */
    public const ENV_FULL_LOG = 'FULL_LOG_APPLICATION';

    /**
     * @var LoggerInterface
     */
    private $logger;

    private bool $enabled;

    public function __construct(ContainerInterface $container)
    {
        $this->logger = $container->get(LoggerFactory::class)->get('sql');
        $this->enabled = self::fullLogEnabled();
    }

    public function listen(): array
    {
        return [
            QueryExecuted::class,
        ];
    }

    /**
     * @param QueryExecuted $event
     */
    public function process(object $event): void
    {
        if (! $this->enabled) {
            return;
        }

        if (Context::get(self::SKIP_LOG_CONTEXT_KEY) === true) {
            return;
        }

        if ($event instanceof QueryExecuted) {
            $sql = $event->sql;
            if (! Arr::isAssoc($event->bindings)) {
                $position = 0;
                foreach ($event->bindings as $value) {
                    $position = strpos($sql, '?', $position);
                    if ($position === false) {
                        break;
                    }
                    $value = "'{$value}'";
                    $sql = substr_replace($sql, $value, $position, 1);
                    $position += strlen($value);
                }
            }

            $this->logger->info(sprintf('[%s] %s', $event->time, $sql));
        }
    }

    private static function fullLogEnabled(): bool
    {
        $value = env(self::ENV_FULL_LOG, false);

        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;
    }
}
