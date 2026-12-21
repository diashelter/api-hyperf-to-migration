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

namespace HyperfTest\Cases\Unit\Listener;

use App\Listener\DbQueryExecutedListener;
use Hyperf\Context\Context;
use Hyperf\Database\Connection;
use Hyperf\Database\ConnectionInterface;
use Hyperf\Database\Events\QueryExecuted;
use Hyperf\Logger\LoggerFactory;
use HyperfTest\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * @internal
 */
#[CoversClass(DbQueryExecutedListener::class)]
final class DbQueryExecutedListenerTest extends UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Os testes abaixo descrevem o modo ligado (log SQL completo); os de flag desligada sobrescrevem.
        $this->setEnvValue('FULL_LOG_APPLICATION', 'true');
    }

    public function testListenReturnsTheQueryExecutedEvent(): void
    {
        $listener = $this->createListener($this->createStub(LoggerInterface::class));

        $this->assertSame([QueryExecuted::class], $listener->listen());
    }

    public function testProcessInterpolatesPositionalBindingsBeforeLogging(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('info')
            ->with("[12.5] select * from users where id = '1' and status = 'active'");

        $listener = $this->createListener($logger);

        $listener->process(
            new QueryExecuted(
                'select * from users where id = ? and status = ?',
                [1, 'active'],
                12.5,
                $this->createConnection()
            )
        );
    }

    public function testProcessKeepsSqlUntouchedForAssociativeBindings(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('info')
            ->with('[7.1] select * from users where id = :id');

        $listener = $this->createListener($logger);

        $listener->process(
            new QueryExecuted(
                'select * from users where id = :id',
                ['id' => 1],
                7.1,
                $this->createConnection()
            )
        );
    }

    public function testProcessDoesNotLogWhenSkipFlagIsSetInContext(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('info');

        $listener = $this->createListener($logger);

        Context::set(DbQueryExecutedListener::SKIP_LOG_CONTEXT_KEY, true);
        try {
            $listener->process(
                new QueryExecuted('select 1', [], 1.0, $this->createConnection())
            );
        } finally {
            Context::destroy(DbQueryExecutedListener::SKIP_LOG_CONTEXT_KEY);
        }
    }

    public function testProcessLogsAgainAfterSkipFlagIsRemoved(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('[1] select 1');

        $listener = $this->createListener($logger);

        Context::set(DbQueryExecutedListener::SKIP_LOG_CONTEXT_KEY, true);
        Context::destroy(DbQueryExecutedListener::SKIP_LOG_CONTEXT_KEY);

        $listener->process(
            new QueryExecuted('select 1', [], 1.0, $this->createConnection())
        );
    }

    /**
     * Alvo: T2 — sem FULL_LOG_APPLICATION no ambiente, o log SQL fica desligado (padrão false).
     */
    public function testProcessDoesNotLogWhenFullLogApplicationIsNotSet(): void
    {
        $this->setEnvValue('FULL_LOG_APPLICATION', null);

        $this->assertListenerDoesNotLog();
    }

    /**
     * Alvo: T2.
     */
    public function testProcessDoesNotLogWhenFullLogApplicationIsFalse(): void
    {
        $this->setEnvValue('FULL_LOG_APPLICATION', 'false');

        $this->assertListenerDoesNotLog();
    }

    /**
     * Alvo: T2 — valor que não é booleano conta como desligado.
     */
    public function testProcessDoesNotLogWhenFullLogApplicationIsInvalid(): void
    {
        $this->setEnvValue('FULL_LOG_APPLICATION', 'talvez');

        $this->assertListenerDoesNotLog();
    }

    /**
     * Alvo: T2 — '1' liga o log SQL como 'true'.
     */
    public function testProcessLogsWhenFullLogApplicationIsOne(): void
    {
        $this->setEnvValue('FULL_LOG_APPLICATION', '1');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('info')
            ->with("[1] select * from users where id = '1'");

        $listener = $this->createListener($logger);

        $listener->process(
            new QueryExecuted('select * from users where id = ?', [1], 1.0, $this->createConnection())
        );
    }

    private function assertListenerDoesNotLog(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('info');

        $listener = $this->createListener($logger);

        $listener->process(
            new QueryExecuted('select * from users where id = ?', [1], 1.0, $this->createConnection())
        );
    }

    private function createListener(LoggerInterface $logger): DbQueryExecutedListener
    {
        $loggerFactory = $this->createMock(LoggerFactory::class);
        $loggerFactory->expects($this->once())
            ->method('get')
            ->with('sql')
            ->willReturn($logger);

        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->once())
            ->method('get')
            ->with(LoggerFactory::class)
            ->willReturn($loggerFactory);

        return new DbQueryExecutedListener($container);
    }

    private function createConnection(): ConnectionInterface
    {
        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getName'])
            ->getMock();
        $connection->method('getName')->willReturn('default');

        return $connection;
    }
}
