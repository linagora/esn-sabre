<?php
namespace ESN\Publisher;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;

class FakeChannelAMQPPublisher extends AMQPPublisher {
    public $openedChannels = 0;
    private $fakeChannel;

    function __construct($fakeChannel) {
        parent::__construct(['host' => 'rabbitmq', 'port' => 5672]);
        $this->fakeChannel = $fakeChannel;
    }

    protected function openChannel() {
        $this->openedChannels++;
        if ($this->fakeChannel instanceof \Exception) {
            throw $this->fakeChannel;
        }
        return $this->fakeChannel;
    }
}

class AMQPPublisherTest extends \PHPUnit\Framework\TestCase {

    private $channel;
    private $published;
    private $publisher;

    function setUp(): void {
        $this->published = [];
        $this->channel = $this->createStub(AMQPChannel::class);
        $this->channel->method('basic_publish')
            ->willReturnCallback(function(AMQPMessage $message, $exchange) {
                $this->published[] = [$exchange, $message->getBody()];
            });
        $this->publisher = new FakeChannelAMQPPublisher($this->channel);
    }

    function testPublishDoesNotOpenTheConnection() {
        $this->publisher->publish('calendar:event:updated', 'message');

        $this->assertEquals(0, $this->publisher->openedChannels);
        $this->assertEquals([], $this->published);
    }

    function testFlushSendsQueuedMessagesInOrder() {
        $this->publisher->publish('topic1', 'message1');
        $this->publisher->publish('topic2', 'message2');

        $this->publisher->flush();

        $this->assertEquals([['topic1', 'message1'], ['topic2', 'message2']], $this->published);
        $this->assertEquals(1, $this->publisher->openedChannels);
    }

    function testFlushEmptiesTheQueue() {
        $this->publisher->publish('topic', 'message');

        $this->publisher->flush();
        $this->publisher->flush();

        $this->assertEquals([['topic', 'message']], $this->published);
    }

    function testFlushWithoutMessageDoesNotOpenTheConnection() {
        $this->publisher->flush();

        $this->assertEquals(0, $this->publisher->openedChannels);
    }

    function testFinishRequestThenFlushSendsQueuedMessages() {
        $this->publisher->publish('topic', 'message');

        $this->publisher->finishRequestThenFlush();

        $this->assertEquals([['topic', 'message']], $this->published);
    }

    function testConnectionIsReusedAcrossFlushes() {
        $this->publisher->publish('topic1', 'message1');
        $this->publisher->flush();
        $this->publisher->publish('topic2', 'message2');
        $this->publisher->flush();

        $this->assertEquals(1, $this->publisher->openedChannels);
        $this->assertCount(2, $this->published);
    }

    function testDestructionSendsMessagesStillQueued() {
        $this->publisher->publish('topic', 'message');

        $this->publisher = null;

        $this->assertEquals([['topic', 'message']], $this->published);
    }

    function testPublicationErrorDoesNotPreventNextMessages() {
        $channel = $this->createStub(AMQPChannel::class);
        $channel->method('basic_publish')
            ->willReturnCallback(function(AMQPMessage $message, $exchange) {
                if ($exchange === 'failing') {
                    throw new \Exception('publication failed');
                }
                $this->published[] = [$exchange, $message->getBody()];
            });
        $publisher = new FakeChannelAMQPPublisher($channel);
        $publisher->publish('failing', 'message1');
        $publisher->publish('topic', 'message2');

        $publisher->flush();

        $this->assertEquals([['topic', 'message2']], $this->published);
    }

    function testConnectionErrorDropsTheQueue() {
        $publisher = new FakeChannelAMQPPublisher(new \Exception('connection refused'));
        $publisher->publish('topic', 'message');

        $publisher->flush();
        $publisher->flush();

        $this->assertEquals(1, $publisher->openedChannels);
    }
}
