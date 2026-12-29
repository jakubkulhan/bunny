<?php

declare(strict_types=1);

namespace Bunny\Test;

use Bunny\Exception\ChannelException;
use Bunny\Exception\ProtocolException;
use Bunny\Message;
use Bunny\Test\Library\ClientFactory;
use PHPUnit\Framework\TestCase;
use React\Promise\Deferred;
use stdClass;
use function React\Async\await;
use function React\Promise\Timer\timeout;

final class ConsumeNowaitTest extends TestCase
{
    public function testConsumeNowait(): void
    {
        /** @var Deferred<string> $deferred */
        $deferred = new Deferred();

        $client = ClientFactory::createClient();
        $channel = $client->channel();
        $queue = $channel->queueDeclare(exclusive: true)->queue;

        $consumeOk = $channel->consume(static function (Message $message) use ($deferred): void {
            $deferred->resolve($message->content);
        }, $queue, 'nowait_tag', noAck: true, nowait: true);
        self::assertSame('nowait_tag', $consumeOk->consumerTag);

        $channel->publish('hi', routingKey: $queue);
        self::assertSame('hi', await(timeout($deferred->promise(), 5)));

        $client->disconnect();
    }

    public function testConsumeNowaitRequiresConsumerTag(): void
    {
        $client = ClientFactory::createClient();
        $channel = $client->channel();
        $queue = $channel->queueDeclare(exclusive: true)->queue;

        try {
            $channel->consume(static function (): void {
            }, $queue, nowait: true);
            self::fail('Expected exception was not thrown.');
        } catch (ChannelException $exception) {
            self::assertStringContainsString('requires a consumer tag', $exception->getMessage());
        }

        self::assertSame(0, $channel->queueDeclare($queue, passive: true)->consumerCount);

        $client->disconnect();
    }

    public function testFailedConsumeNowaitCanBeRepeated(): void
    {
        /** @var Deferred<string> $deferred */
        $deferred = new Deferred();

        $client = ClientFactory::createClient();
        $channel = $client->channel();
        $queue = $channel->queueDeclare(exclusive: true)->queue;
        $callback = static function (Message $message) use ($deferred): void {
            $deferred->resolve($message->content);
        };

        try {
            $channel->consume($callback, $queue, 'nowait_tag', noAck: true, nowait: true, arguments: ['x-object' => new stdClass()]);
            self::fail('Expected exception was not thrown.');
        } catch (ProtocolException) {
            // The failed call must not occupy the tag.
            $channel->consume($callback, $queue, 'nowait_tag', noAck: true, nowait: true);
        }

        try {
            $channel->consume(static function (): void {
            }, $queue, 'nowait_tag', noAck: true, nowait: true);
            self::fail('Expected exception was not thrown.');
        } catch (ChannelException $exception) {
            self::assertStringContainsString('already in use', $exception->getMessage());
        }

        // The first consumer is still in place.
        $channel->publish('hi', routingKey: $queue);
        self::assertSame('hi', await(timeout($deferred->promise(), 5)));

        $client->disconnect();
    }
}
