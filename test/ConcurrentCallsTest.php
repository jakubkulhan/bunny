<?php

declare(strict_types=1);

namespace Bunny\Test;

use Bunny\Test\Library\ClientFactory;
use PHPUnit\Framework\TestCase;
use Throwable;
use function React\Async\async;
use function React\Async\await;
use function React\Promise\all;

final class ConcurrentCallsTest extends TestCase
{
    public function testConcurrentCallsReceiveTheirOwnResponse(): void
    {
        $client = ClientFactory::createClient();
        $errors = [];
        $client->on('error', static function (Throwable $error) use (&$errors): void {
            $errors[] = $error->getMessage();
        });
        $channel = $client->channel();

        $queues = await(all([
            async(static fn () => $channel->queueDeclare('concurrent_a', exclusive: true)->queue)(),
            async(static fn () => $channel->queueDeclare('concurrent_b', exclusive: true)->queue)(),
        ]));
        self::assertSame(['concurrent_a', 'concurrent_b'], $queues);

        $channel->publish('a', routingKey: 'concurrent_a');
        $channel->publish('b', routingKey: 'concurrent_b');

        $messages = await(all([
            async(static fn () => $channel->get('concurrent_a', noAck: true)?->content)(),
            async(static fn () => $channel->get('concurrent_b', noAck: true)?->content)(),
        ]));
        self::assertSame(['a', 'b'], $messages);
        self::assertSame([], $errors);

        $client->disconnect();
    }
}
