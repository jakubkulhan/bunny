<?php

declare(strict_types=1);

namespace Bunny\Test;

use Bunny\Channel;
use Bunny\Channels;
use Bunny\Client;
use Bunny\Configuration;
use Bunny\Connection;
use Bunny\Constants;
use Bunny\Exception\ProtocolException;
use Bunny\Protocol\Buffer;
use Bunny\Protocol\ProtocolReader;
use Bunny\Protocol\ProtocolWriter;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;
use function React\Async\async;
use function ksort;

final class ConfirmDeliveryTagTest extends TestCase
{
    public function testConfirmDeliveryTagsFollowTheOrderOfPublishing(): void
    {
        $socketConnection = new MockConnectionInterface(true);
        $channel = $this->createConfirmChannel($socketConnection);

        $tags = [];
        $publish = async(static function (string $body) use ($channel, &$tags): void {
            $tags[$body] = $channel->publish($body);
        });

        // On 'drain' the first message returns before the second one, and the third one does not have to wait.
        $publish('a')->then(static function () use ($publish): void {
            $publish('c');
        });
        $publish('b');
        $socketConnection->setFullBuffer(false);
        $socketConnection->emit('drain');

        ksort($tags);
        self::assertSame(['a' => 1, 'b' => 2, 'c' => 3], $tags);
    }

    public function testFailedPublishDoesNotUseUpDeliveryTag(): void
    {
        $channel = $this->createConfirmChannel(new MockConnectionInterface());

        try {
            $channel->publish('hi', ['x-object' => new stdClass()]);
            self::fail('Expected exception was not thrown.');
        } catch (ProtocolException) {
            self::assertSame(1, $channel->publish('hi'));
        }
    }

    private function createConfirmChannel(MockConnectionInterface $socketConnection): Channel
    {
        $connection = new Connection(
            new MockClientInterface(),
            $socketConnection,
            new Buffer(),
            new Buffer(),
            new ProtocolReader(),
            new ProtocolWriter(),
            new Channels(),
            new Configuration(heartbeat: 0),
            static fn (): int => Constants::FRAME_MAX,
        );
        $channel = new Channel($connection, new Client(), 1);
        (new ReflectionMethod($channel, 'enterConfirmMode'))->invoke($channel);

        return $channel;
    }
}
