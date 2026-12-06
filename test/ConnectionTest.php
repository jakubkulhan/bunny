<?php

declare(strict_types=1);

namespace Bunny\Test;

use Bunny\Channels;
use Bunny\ClientInterface;
use Bunny\Configuration;
use Bunny\Connection;
use Bunny\Constants;
use Bunny\Exception\ClientException;
use Bunny\Protocol\Buffer;
use Bunny\Protocol\HeartbeatFrame;
use Bunny\Protocol\MethodConnectionCloseFrame;
use Bunny\Protocol\ProtocolReader;
use Bunny\Protocol\ProtocolWriter;
use Bunny\Test\Library\ClientFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Promise\Deferred;
use RuntimeException;
use Throwable;
use function React\Async\async;
use function React\Async\await;
use function base64_decode;
use function count;
use function substr_count;

final class ConnectionTest extends TestCase
{
    private LoopInterface $previousLoop;

    protected function setUp(): void
    {
        $this->previousLoop = Loop::get();
        Loop::set(new StreamSelectLoop());
    }

    protected function tearDown(): void
    {
        Loop::set($this->previousLoop);
    }

    private function createConnection(
        MockConnectionInterface $socketConnection,
        ?ClientInterface $client = null,
        ?Configuration $configuration = null,
    ): Connection {
        return new Connection(
            $client ?? new MockClientInterface(),
            $socketConnection,
            new Buffer(),
            new Buffer(),
            new ProtocolReader(),
            new ProtocolWriter(),
            new Channels(),
            $configuration ?? new Configuration(),
            static function (): int {
                return Constants::FRAME_MAX;
            },
        );
    }

    public function testThrowOn(): void
    {
        self::expectException(ClientException::class);
        self::expectExceptionMessage('blaat');

        $socketConnection = new MockConnectionInterface();
        $buffer = new Buffer();
        $frame = new MethodConnectionCloseFrame();
        $frame->replyCode = Constants::STATUS_REPLY_SUCCESS;
        $frame->replyText = 'blaat';
        $frame->closeClassId = Constants::CLASS_CONNECTION;
        $frame->closeMethodId = Constants::METHOD_CONNECTION_CLOSE;
        (new ProtocolWriter())->appendFrame($frame, $buffer);
        $connection = $this->createConnection($socketConnection, ClientFactory::createClient());

        $deferred = new Deferred();
        Loop::addTimer(0.1, async(static function () use ($deferred, $connection): void {
            try {
                $connection->awaitAck(666);
                $deferred->reject(new RuntimeException('We should not reach this line'));
            } catch (Throwable $exception) {
                $deferred->reject($exception);
            }
        }));
        Loop::addTimer(0.2, async(static function () use ($socketConnection, $buffer): void {
            $line = $buffer->consume($buffer->getLength());
            $socketConnection->emit('data', [$line]);
        }));
        Loop::addTimer(0.3, async(static function () use ($socketConnection): void {
            $socketConnection->emit('drain');
        }));
        Loop::addTimer(1, async(static function (): void {
            Loop::stop();
        }));

        Loop::run();
        await($deferred->promise());
    }

    public function testNoMethodConnectionCloseOkFrameIsWrittenWhenConnectionIsCloseWhenDisconnectionWithActiveConnection(): void
    {
        $socketConnection = new MockConnectionInterface();
        $connection = $this->createConnection($socketConnection, ClientFactory::createClient());

        self::assertSame('', $socketConnection->getWrittenData());

        $deferred = new Deferred();
        Loop::addTimer(0.1, async(static function () use ($deferred, $connection): void {
            try {
                $connection->disconnect(0, '');
            } catch (Throwable $exception) {
                $deferred->reject($exception);
            }
        }));
        Loop::addTimer(0.3, async(static function () use ($socketConnection): void {
            $socketConnection->emit('drain');
        }));
        Loop::addTimer(1, async(static function () use ($deferred): void {
            Loop::stop();
            $deferred->resolve(null);
        }));

        Loop::run();
        await($deferred->promise());

        self::assertSame(base64_decode('AQAAAAAACwAKADIAAAAAAAAAzg=='), $socketConnection->getWrittenData());
    }

    public function testNoMethodConnectionCloseOkFrameIsWrittenWhenConnectionIsCloseWhenDisconnectionWithInactiveConnection(): void
    {
        $socketConnection = new MockConnectionInterface();
        $connection = $this->createConnection($socketConnection, ClientFactory::createClient());

        self::assertSame('', $socketConnection->getWrittenData());

        $deferred = new Deferred();
        Loop::addTimer(0.1, async(static function () use ($deferred, $connection): void {
            try {
                $connection->disconnect(0, '', ClientInterface::RAW_CONNECTION_INACTIVE);
            } catch (Throwable $exception) {
                $deferred->reject($exception);
            }
        }));
        Loop::addTimer(0.3, async(static function () use ($socketConnection): void {
            $socketConnection->emit('drain');
        }));
        Loop::addTimer(1, async(static function () use ($deferred): void {
            Loop::stop();
            $deferred->resolve(null);
        }));

        Loop::run();
        await($deferred->promise());

        self::assertSame('', $socketConnection->getWrittenData());
    }

    public function testConnectingEmittingCloseWillResultInFastClosure(): void
    {
        $client = new MockClientInterface();
        $socketConnection = new MockConnectionInterface();
        $this->createConnection($socketConnection, $client);

        $socketConnection->emit('close');

        self::assertSame(0, $client->getIsConnectedCount());
        self::assertSame(1, $client->getCanDisconnectCount());
        self::assertSame(1, $client->getDisconnectCount());
    }

    public function testConnectingEmittingCloseWillResultInFastClosureButNotWhenNotConnected(): void
    {
        $client = new MockClientInterface(isConnected: false, canDisconnect: false);
        $socketConnection = new MockConnectionInterface();
        $this->createConnection($socketConnection, $client);

        $socketConnection->emit('close');

        self::assertSame(0, $client->getIsConnectedCount());
        self::assertSame(1, $client->getCanDisconnectCount());
        self::assertSame(0, $client->getDisconnectCount());
    }

    public function testIncomingHeartbeatDoesNotEmitError(): void
    {
        $client = new MockClientInterface();
        $socketConnection = new MockConnectionInterface();
        $connection = $this->createConnection($socketConnection, $client);

        $errors = [];
        $connection->on('error', static function (Throwable $error) use (&$errors): void {
            $errors[] = $error;
        });

        $buffer = new Buffer();
        (new ProtocolWriter())->appendFrame(new HeartbeatFrame(), $buffer);
        $socketConnection->emit('data', [$buffer->consume($buffer->getLength())]);

        self::assertSame([], $errors);
        self::assertSame(0, $client->getDisconnectCount());
    }

    /**
     * A frame awaited when the socket closes will never arrive. The wait fails instead of hanging the fiber for good,
     * whether the client was still connected or already on its way out.
     */
    #[DataProvider('provideCloseRejectsAwaitedFrames')]
    public function testCloseRejectsAwaitedFrames(bool $canDisconnect): void
    {
        $socketConnection = new MockConnectionInterface();
        $connection = $this->createConnection($socketConnection, new MockClientInterface(canDisconnect: $canDisconnect));

        $reasons = [];
        foreach ([1, 2] as $channelId) {
            async(static fn () => $connection->channelOpen($channelId))()->catch(static function (Throwable $reason) use (&$reasons): void {
                $reasons[] = $reason;
            });
        }

        $socketConnection->emit('close');

        self::assertCount(2, $reasons);
        foreach ($reasons as $reason) {
            self::assertInstanceOf(ClientException::class, $reason);
            self::assertSame('Connection lost.', $reason->getMessage());
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideCloseRejectsAwaitedFrames(): iterable
    {
        yield 'connected' => [true];
        yield 'disconnecting' => [false];
    }

    /**
     * A full socket that closes never emits 'drain'. A publish waiting for it fails instead of hanging the fiber for
     * good, or, outside a fiber, failing with an Error from react/async once the loop runs out of work.
     */
    public function testCloseRejectsAPendingDrainWait(): void
    {
        $socketConnection = new MockConnectionInterface(fullBuffer: true);
        $connection = $this->createConnection($socketConnection);

        $reason = null;
        $connection->appendProtocolHeader();
        async(static fn () => $connection->flushWriteBuffer())()->catch(static function (Throwable $error) use (&$reason): void {
            $reason = $error;
        });
        $socketConnection->close();

        self::assertInstanceOf(ClientException::class, $reason);
        self::assertSame('Connection lost.', $reason->getMessage());
    }

    public function testFlushingToAClosedSocketFailsAtOnce(): void
    {
        $socketConnection = new MockConnectionInterface();
        $connection = $this->createConnection($socketConnection);
        $socketConnection->close();
        $connection->appendProtocolHeader();

        self::expectException(ClientException::class);
        self::expectExceptionMessage('Connection lost.');

        $connection->flushWriteBuffer();
    }

    public function testDrainedWaitLeavesNoListenersBehind(): void
    {
        $socketConnection = new MockConnectionInterface(fullBuffer: true);
        $connection = $this->createConnection($socketConnection);
        $listenersBefore = [count($socketConnection->listeners('drain')), count($socketConnection->listeners('close'))];

        $connection->appendProtocolHeader();
        $flushed = async(static fn () => $connection->flushWriteBuffer())();
        $socketConnection->emit('drain');
        await($flushed);

        self::assertSame(
            $listenersBefore,
            [count($socketConnection->listeners('drain')), count($socketConnection->listeners('close'))],
        );
    }

    public function testDisconnectCancelsHeartbeatTimer(): void
    {
        $socketConnection = new MockConnectionInterface();
        $connection = $this->createConnection($socketConnection, configuration: new Configuration(heartbeat: 0.1));

        $deferred = new Deferred();
        Loop::addTimer(0.01, async(static function () use ($connection): void {
            $connection->appendProtocolHeader();
            $connection->flushWriteBuffer();
            $connection->startHeartbeatTimer();
        }));
        Loop::addTimer(0.05, async(static function () use ($connection): void {
            $connection->disconnect(0, '', ClientInterface::RAW_CONNECTION_INACTIVE);
        }));
        Loop::addTimer(0.3, async(static function () use ($deferred): void {
            Loop::stop();
            $deferred->resolve(null);
        }));

        Loop::run();
        await($deferred->promise());

        $heartbeatFrame = "\x08\x00\x00\x00\x00\x00\x00\xCE";
        self::assertStringNotContainsString($heartbeatFrame, $socketConnection->getWrittenData());
    }

    public function testZeroHeartbeatSendsNoHeartbeats(): void
    {
        $socketConnection = new MockConnectionInterface();
        $connection = $this->createConnection($socketConnection, configuration: new Configuration(heartbeat: 0));

        $connection->startHeartbeatTimer();
        Loop::addTimer(0.05, static function (): void {
            Loop::stop();
        });
        Loop::run();

        self::assertSame('', $socketConnection->getWrittenData());
    }

    public function testStartHeartbeatTimerCancelsExistingTimerSoDisconnectCancelsAll(): void
    {
        $socketConnection = new MockConnectionInterface();
        $connection = $this->createConnection($socketConnection, configuration: new Configuration(heartbeat: 0.1));

        $deferred = new Deferred();
        Loop::addTimer(0.01, async(static function () use ($connection): void {
            $connection->appendProtocolHeader();
            $connection->flushWriteBuffer();
            $connection->startHeartbeatTimer();
            $connection->startHeartbeatTimer();
        }));
        Loop::addTimer(0.05, async(static function () use ($connection): void {
            $connection->disconnect(0, '', ClientInterface::RAW_CONNECTION_INACTIVE);
        }));
        Loop::addTimer(0.3, async(static function () use ($deferred): void {
            Loop::stop();
            $deferred->resolve(null);
        }));

        Loop::run();
        await($deferred->promise());

        $heartbeatFrame = "\x08\x00\x00\x00\x00\x00\x00\xCE";
        self::assertStringNotContainsString($heartbeatFrame, $socketConnection->getWrittenData());
    }

    public function testDrainEventDuringPendingHeartbeatTimerDoesNotLeakTimer(): void
    {
        $socketConnection = new MockConnectionInterface();
        $connection = $this->createConnection($socketConnection, configuration: new Configuration(heartbeat: 0.1));

        $deferred = new Deferred();
        Loop::addTimer(0.01, async(static function () use ($connection): void {
            $connection->appendProtocolHeader();
            $connection->flushWriteBuffer();
            $connection->startHeartbeatTimer();
        }));
        Loop::addTimer(0.05, async(static function () use ($socketConnection): void {
            $socketConnection->emit('drain');
        }));
        Loop::addTimer(0.06, async(static function () use ($connection): void {
            $connection->disconnect(0, '', ClientInterface::RAW_CONNECTION_INACTIVE);
        }));
        Loop::addTimer(0.3, async(static function () use ($deferred): void {
            Loop::stop();
            $deferred->resolve(null);
        }));

        Loop::run();
        await($deferred->promise());

        $heartbeatFrame = "\x08\x00\x00\x00\x00\x00\x00\xCE";
        self::assertStringNotContainsString($heartbeatFrame, $socketConnection->getWrittenData());
    }

    public function testHeartbeatTimerFiresExactlyOnceWhenStartedTwice(): void
    {
        $socketConnection = new MockConnectionInterface();
        $connection = $this->createConnection($socketConnection, configuration: new Configuration(heartbeat: 0.15));

        $deferred = new Deferred();
        Loop::addTimer(0.01, async(static function () use ($connection): void {
            $connection->appendProtocolHeader();
            $connection->flushWriteBuffer();
            $connection->startHeartbeatTimer();
            $connection->startHeartbeatTimer();
        }));
        Loop::addTimer(0.28, async(static function () use ($deferred): void {
            Loop::stop();
            $deferred->resolve(null);
        }));

        Loop::run();
        await($deferred->promise());

        $heartbeatFrame = "\x08\x00\x00\x00\x00\x00\x00\xCE";
        $heartbeatCount = substr_count($socketConnection->getWrittenData(), $heartbeatFrame);
        self::assertSame(1, $heartbeatCount);
    }

    public function testOnHeartbeatDoesNotAwaitWhenWriteBufferIsFull(): void
    {
        $socketConnection = new MockConnectionInterface(fullBuffer: true);
        $connection = $this->createConnection($socketConnection, configuration: new Configuration(heartbeat: 0.1));

        $connection->appendProtocolHeader();
        $connection->flushWriteBuffer(awaitDrain: false);
        $socketConnection->clearWrittenData();

        $connection->startHeartbeatTimer();

        $deferred = new Deferred();
        Loop::addTimer(0.3, async(static function () use ($deferred, $connection): void {
            $connection->disconnect(0, '', ClientInterface::RAW_CONNECTION_INACTIVE);
            $deferred->resolve(null);
        }));
        Loop::addTimer(1, async(static function (): void {
            Loop::stop();
        }));

        Loop::run();

        await($deferred->promise());

        $writtenData = $socketConnection->getWrittenData();
        self::assertNotSame('', $writtenData, 'Heartbeat data should have been written to the connection');

        $verifyBuffer = new Buffer();
        $verifyBuffer->append($writtenData);
        $frame = (new ProtocolReader())->consumeFrame($verifyBuffer);
        self::assertInstanceOf(HeartbeatFrame::class, $frame);
    }

    public function testOnHeartbeatCallsHeartbeatCallback(): void
    {
        $callbackCalled = false;
        $socketConnection = new MockConnectionInterface();
        $connection = $this->createConnection($socketConnection, configuration: new Configuration(
            heartbeat: 0.1,
            heartbeatCallback: static function () use (&$callbackCalled): void {
                $callbackCalled = true;
            },
        ));

        $connection->appendProtocolHeader();
        $connection->flushWriteBuffer();

        $connection->startHeartbeatTimer();

        $deferred = new Deferred();
        Loop::addTimer(0.3, async(static function () use ($deferred, $connection): void {
            $connection->disconnect(0, '', ClientInterface::RAW_CONNECTION_INACTIVE);
            $deferred->resolve(null);
        }));
        Loop::addTimer(1, async(static function (): void {
            Loop::stop();
        }));

        Loop::run();

        await($deferred->promise());

        self::assertTrue($callbackCalled, 'Heartbeat callback should have been called');
    }
}
