<?php

declare(strict_types=1);

namespace Bunny\Test;

use Bunny\Channel;
use Bunny\Channels;
use Bunny\Client;
use Bunny\Configuration;
use Bunny\Connection;
use Bunny\Constants;
use Bunny\Exception\ChannelException;
use Bunny\Exception\ClientException;
use Bunny\Protocol\AbstractFrame;
use Bunny\Protocol\Buffer;
use Bunny\Protocol\MethodChannelCloseFrame;
use Bunny\Protocol\MethodChannelCloseOkFrame;
use Bunny\Protocol\MethodChannelOpenFrame;
use Bunny\Protocol\MethodChannelOpenOkFrame;
use Bunny\Protocol\MethodQueueDeclareOkFrame;
use Bunny\Protocol\ProtocolReader;
use Bunny\Protocol\ProtocolWriter;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use function React\Async\async;
use function React\Async\await;

final class ChannelCloseTest extends TestCase
{
    private bool $replacementOpened = false;

    public function testChannelIsClosedBeforeAnRpcFailureResumesTheCaller(): void
    {
        [, $channel, $socket] = $this->createChannel();
        $closed = false;
        $closedWhenRejected = false;
        $failure = null;
        $channel->on('close', static function () use (&$closed): void {
            $closed = true;
        });
        $operation = async(static function () use ($channel, &$closed, &$closedWhenRejected, &$failure): void {
            try {
                $channel->exchangeDeclare('test');
            } catch (ClientException $error) {
                $closedWhenRejected = $closed;
                $failure = $error;
            }
        })();

        $this->emitFrame($socket, $this->closeFrame());

        self::assertInstanceOf(ClientException::class, $failure);
        self::assertSame(406, $failure->getCode());
        self::assertSame('PRECONDITION_FAILED', $failure->getMessage());
        self::assertTrue($closedWhenRejected);
        await($operation);
    }

    public function testNextCommandIsRejectedWithoutWritingOnTheClosedChannel(): void
    {
        [, $channel, $socket] = $this->createChannel();
        $failure = null;
        $operation = async(static function () use ($channel, &$failure): void {
            try {
                $channel->exchangeDeclare('test');
            } catch (ClientException) {
                try {
                    $channel->queueDeclare('next', nowait: true);
                } catch (ChannelException $error) {
                    $failure = $error;
                }
            }
        })();
        $socket->clearWrittenData();

        $this->emitFrame($socket, $this->closeFrame());

        self::assertInstanceOf(ChannelException::class, $failure);
        self::assertSame('Channel is closed', $failure->getMessage());
        self::assertSame([MethodChannelCloseOkFrame::class], $this->writtenFrames($socket));
        await($operation);
    }

    public function testClosingOneChannelDoesNotRejectAnotherChannelsRpc(): void
    {
        [$connection, $channel, $socket, $channels, $client] = $this->createChannel();
        $other = new Channel($connection, $client, 2);
        $channels->set(2, $other);
        $failure = null;
        $result = null;
        $failedOperation = async(static function () use ($channel, &$failure): void {
            try {
                $channel->exchangeDeclare('test');
            } catch (ClientException $error) {
                $failure = $error;
            }
        })();
        $otherOperation = async(static function () use ($other, &$result): void {
            $result = $other->queueDeclare('healthy');
        })();

        $this->emitFrame($socket, $this->closeFrame());

        self::assertInstanceOf(ClientException::class, $failure);
        self::assertNull($result);

        $response = new MethodQueueDeclareOkFrame();
        $response->channel = 2;
        $response->queue = 'healthy';
        $response->messageCount = 0;
        $response->consumerCount = 0;
        $this->emitFrame($socket, $response);

        self::assertInstanceOf(MethodQueueDeclareOkFrame::class, $result);
        self::assertSame('healthy', $result->queue);
        await($failedOperation);
        await($otherOperation);
    }

    public function testCloseHandlerCanOpenAReplacementWithTheSameId(): void
    {
        [$connection, $channel, $socket, $channels, $client] = $this->createChannel();
        $failure = null;
        $channel->on('close', async(function () use ($connection, $channels, $client): void {
            $channels->set(1, new Channel($connection, $client, 1));
            $connection->channelOpen(1);
            $this->replacementOpened = true;
        }));
        $operation = async(static function () use ($channel, &$failure): void {
            try {
                $channel->exchangeDeclare('test');
            } catch (ClientException $error) {
                $failure = $error;
            }
        })();
        $socket->clearWrittenData();

        $this->emitFrame($socket, $this->closeFrame());

        self::assertInstanceOf(ClientException::class, $failure);
        self::assertFalse($this->replacementOpened);
        self::assertSame([MethodChannelCloseOkFrame::class, MethodChannelOpenFrame::class], $this->writtenFrames($socket));

        $response = new MethodChannelOpenOkFrame();
        $response->channel = 1;
        $response->channelId = '';
        $this->emitFrame($socket, $response);

        self::assertTrue($this->replacementOpened);
        await($operation);
    }

    public function testRpcFailureIsSettledEvenIfAnErrorListenerThrows(): void
    {
        [$connection, $channel, $socket] = $this->createChannel();
        $failure = null;
        $channel->on('error', static function (): void {
            throw new RuntimeException('Listener failed');
        });
        $connection->on('error', static function (): void {
            throw new RuntimeException('Listener failed');
        });
        $operation = async(static function () use ($channel, &$failure): void {
            try {
                $channel->exchangeDeclare('test');
            } catch (ClientException $error) {
                $failure = $error;
            }
        })();
        $listenerFailure = null;
        try {
            $this->emitFrame($socket, $this->closeFrame());
        } catch (RuntimeException $error) {
            $listenerFailure = $error;
        }

        self::assertInstanceOf(RuntimeException::class, $listenerFailure);
        self::assertSame('Listener failed', $listenerFailure->getMessage());
        self::assertInstanceOf(ClientException::class, $failure);
        self::assertSame(406, $failure->getCode());
        self::assertSame('PRECONDITION_FAILED', $failure->getMessage());
        await($operation);
    }

    /** @return array{Connection, Channel, MockConnectionInterface, Channels, Client} */
    private function createChannel(): array
    {
        $socket = new MockConnectionInterface();
        $channels = new Channels();
        $client = new Client();
        $connection = new Connection(
            new MockClientInterface(),
            $socket,
            new Buffer(),
            new Buffer(),
            new ProtocolReader(),
            new ProtocolWriter(),
            $channels,
            new Configuration(),
            static fn (): int => Constants::FRAME_MAX,
        );
        $channel = new Channel($connection, $client, 1);
        $channels->set(1, $channel);

        return [$connection, $channel, $socket, $channels, $client];
    }

    private function closeFrame(): MethodChannelCloseFrame
    {
        $frame = new MethodChannelCloseFrame();
        $frame->channel = 1;
        $frame->replyCode = 406;
        $frame->replyText = 'PRECONDITION_FAILED';
        $frame->closeClassId = Constants::CLASS_EXCHANGE;
        $frame->closeMethodId = Constants::METHOD_EXCHANGE_DECLARE;

        return $frame;
    }

    private function emitFrame(MockConnectionInterface $socket, AbstractFrame $frame): void
    {
        $buffer = new Buffer();
        (new ProtocolWriter())->appendFrame($frame, $buffer);
        $socket->emit('data', [$buffer->consume($buffer->getLength())]);
    }

    /** @return list<class-string<AbstractFrame>> */
    private function writtenFrames(MockConnectionInterface $socket): array
    {
        $buffer = new Buffer();
        $buffer->append($socket->getWrittenData());
        $reader = new ProtocolReader();
        $frames = [];
        while (($frame = $reader->consumeFrame($buffer)) !== null) {
            $frames[] = $frame::class;
        }

        return $frames;
    }
}
