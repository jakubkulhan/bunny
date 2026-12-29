<?php

declare(strict_types=1);

namespace Bunny\Test;

use Bunny\Channel;
use Bunny\Test\Library\ClientFactory;
use PHPUnit\Framework\TestCase;
use React\Promise\Deferred;
use ReflectionProperty;
use function React\Async\await;
use function React\Promise\Timer\timeout;

final class ServerChannelCloseTest extends TestCase
{
    public function testChannelIdCanBeReusedAfterServerClosedTheChannel(): void
    {
        /** @var Deferred<null> $closed */
        $closed = new Deferred();

        $client = ClientFactory::createClient(['heartbeat' => 0]);
        $client->on('error', static function (): void {
            // The reason for closing the channel is of no interest here.
        });
        $channel = $client->channel();
        self::assertInstanceOf(Channel::class, $channel);
        (new ReflectionProperty($client, 'channelMax'))->setValue($client, 1);
        $channel->once('close', static function () use ($closed): void {
            $closed->resolve(null);
        });
        $channel->publish('hi', exchange: 'this_exchange_does_not_exist');
        await(timeout($closed->promise(), 5));

        $reused = $client->channel();
        self::assertInstanceOf(Channel::class, $reused);
        self::assertSame($channel->getChannelId(), $reused->getChannelId());
        self::assertNotSame('', $reused->queueDeclare(exclusive: true)->queue);

        $client->disconnect();
    }
}
