<?php

declare(strict_types=1);

namespace Bunny\Test;

use Bunny\Channel;
use Bunny\Message;
use Bunny\Test\Library\ClientFactory;
use PHPUnit\Framework\TestCase;
use React\Promise\Deferred;
use RuntimeException;
use Throwable;
use function React\Async\await;
use function React\Promise\Timer\sleep;
use function React\Promise\Timer\timeout;
use function restore_error_handler;
use function set_error_handler;

final class ConsumeCallbackTest extends TestCase
{
    public function testConsumeContinuesAfterCallbackThrows(): void
    {
        /** @var Deferred<null> $deferred */
        $deferred = new Deferred();

        $client = ClientFactory::createClient();
        $errors = [];
        $client->on('error', static function (Throwable $error) use (&$errors): void {
            $errors[] = $error->getMessage();
        });
        $channel = $client->channel();
        $queue = $channel->queueDeclare(exclusive: true)->queue;

        $contents = [];
        $channel->consume(static function (Message $message) use (&$contents, $deferred): void {
            $contents[] = $message->content;
            if ($message->content === '1') {
                throw new RuntimeException('Cannot handle 1');
            }

            if ($message->content === '3') {
                $deferred->resolve(null);
            }
        }, $queue, noAck: true);

        foreach (['1', '2', '3'] as $content) {
            $channel->publish($content, routingKey: $queue);
        }

        await(timeout($deferred->promise(), 5));
        self::assertSame(['1', '2', '3'], $contents);
        self::assertSame(['Cannot handle 1'], $errors);

        $client->disconnect();
    }

    public function testCancelInsideCallback(): void
    {
        /** @var Deferred<null> $deferred */
        $deferred = new Deferred();

        $client = ClientFactory::createClient();
        $channel = $client->channel();
        $queue = $channel->queueDeclare(exclusive: true)->queue;

        $contents = [];
        $channel->consume(static function (Message $message, Channel $channel) use (&$contents, $deferred): void {
            $contents[] = $message->content;
            $channel->cancel('cancel_tag', nowait: true);
            $deferred->resolve(null);
        }, $queue, 'cancel_tag', noAck: true);

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $channel->publish('1', routingKey: $queue);
            await(timeout($deferred->promise(), 5));
            await(sleep(0.1));
        } finally {
            restore_error_handler();
        }

        self::assertSame(['1'], $contents);
        self::assertSame([], $warnings);

        $client->disconnect();
    }
}
