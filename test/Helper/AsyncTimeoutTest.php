<?php

declare(strict_types=1);

namespace Bunny\Test\Helper;

use Bunny\Configuration;
use Bunny\Helper\Async;
use Bunny\Message;
use Bunny\Test\Library\Paths;
use Bunny\Test\MockConnectionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\Promise\Timer\TimeoutException;
use React\Socket\ConnectorInterface;
use RuntimeException;
use function React\Async\async;
use function React\Async\await;
use function React\Promise\Timer\sleep;
use function React\Promise\race;
use function React\Promise\resolve;
use function escapeshellarg;
use function exec;
use function implode;
use function microtime;
use function sprintf;
use const PHP_BINARY;

final class AsyncTimeoutTest extends TestCase
{
    /**
     * @return iterable<string, array{callable(Async): mixed}>
     */
    public static function provideTimeoutCalls(): iterable
    {
        yield 'publish' => [static fn (Async $async): int|bool => $async->publish('hi', timeout: 0.1)];
        yield 'get' => [static fn (Async $async): ?Message => $async->get('queue', timeout: 0.1)];
    }

    /**
     * @param callable(Async): mixed $call
     */
    #[DataProvider('provideTimeoutCalls')]
    public function testTimeoutIsEnforced(callable $call): void
    {
        // Accepts the connection, but never answers the protocol header.
        $connector = $this->createMock(ConnectorInterface::class);
        $connector->method('connect')->willReturn(resolve(new MockConnectionInterface()));
        $async = new Async(new Configuration(connector: $connector));

        self::expectException(TimeoutException::class);

        await(race([
            async(static fn (): mixed => $call($async))(),
            sleep(2)->then(static function (): void {
                throw new RuntimeException('The timeout had no effect.');
            }),
        ]));
    }

    public function testTimeoutDoesNotKeepTheProcessAlive(): void
    {
        $start = microtime(true);
        exec(sprintf('%s %s', escapeshellarg(PHP_BINARY), escapeshellarg(Paths::getTestsRootPath() . '/scripts/bunny-helper-publish.php')), $output, $exitCode);

        self::assertSame(0, $exitCode, implode("\n", $output));
        self::assertLessThan(5, microtime(true) - $start);
    }
}
