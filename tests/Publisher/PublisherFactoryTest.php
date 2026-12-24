<?php

namespace ESN\Publisher;

use ESN\Utils\Env;

class PublisherFactoryTest extends \PHPUnit\Framework\TestCase {

    const AMQP_CONFIG = ['host' => 'rabbitmq', 'port' => 5672];

    protected function setUp(): void {
        $this->resetSettings();
    }

    protected function tearDown(): void {
        $this->resetSettings();
    }

    private function resetSettings(): void {
        Env::reset();
        putenv(PublisherFactory::PUBLISH_URL_SETTING);
        putenv(PublisherFactory::PUBLISH_SECRET_SETTING);
    }

    function testUsesTheSideServiceWhenUrlAndSecretAreSet(): void {
        Env::init([
            'SIDE_SERVICE_PUBLISH_URL' => 'http://side-service:82/publish',
            'SIDE_SERVICE_PUBLISH_SECRET' => 'abcdef'
        ]);

        $this->assertInstanceOf(HttpPublisher::class, PublisherFactory::create(self::AMQP_CONFIG));
    }

    function testUsesTheSideServiceWithoutAmqpConfiguration(): void {
        Env::init([
            'SIDE_SERVICE_PUBLISH_URL' => 'http://side-service:82/publish',
            'SIDE_SERVICE_PUBLISH_SECRET' => 'abcdef'
        ]);

        $this->assertInstanceOf(HttpPublisher::class, PublisherFactory::create([]));
    }

    function testReadsTheSettingsFromTheProcessEnvironment(): void {
        putenv('SIDE_SERVICE_PUBLISH_URL=http://side-service:82/publish');
        putenv('SIDE_SERVICE_PUBLISH_SECRET=abcdef');

        $this->assertInstanceOf(HttpPublisher::class, PublisherFactory::create(self::AMQP_CONFIG));
    }

    function testFallsBackToAmqpWithoutUrl(): void {
        $this->assertInstanceOf(AMQPPublisher::class, PublisherFactory::create(self::AMQP_CONFIG));
    }

    function testFallsBackToAmqpWhenTheSecretIsMissing(): void {
        Env::init(['SIDE_SERVICE_PUBLISH_URL' => 'http://side-service:82/publish']);

        $this->assertInstanceOf(AMQPPublisher::class, PublisherFactory::create(self::AMQP_CONFIG));
    }

    function testPublishesNothingWithoutAnyConfiguration(): void {
        $this->assertNull(PublisherFactory::create([]));
    }

    function testPublishesNothingWithoutAmqpHostNorSecret(): void {
        Env::init(['SIDE_SERVICE_PUBLISH_URL' => 'http://side-service:82/publish']);

        $this->assertNull(PublisherFactory::create(['host' => '']));
    }
}
