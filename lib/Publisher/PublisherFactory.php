<?php
namespace ESN\Publisher;

use ESN\Utils\Env;

class PublisherFactory {

    const PUBLISH_URL_SETTING = 'SIDE_SERVICE_PUBLISH_URL';
    const PUBLISH_SECRET_SETTING = 'SIDE_SERVICE_PUBLISH_SECRET';

    /**
     * The side service publish API when configured, else a direct AMQP connection when AMQP is configured,
     * else null: nothing is published.
     */
    static function create($amqpConfig) {
        $url = Env::getString(self::PUBLISH_URL_SETTING);
        if ($url) {
            $secret = Env::getString(self::PUBLISH_SECRET_SETTING);
            if ($secret) {
                return new HttpPublisher($url, $secret);
            }
            error_log('PublisherFactory: ' . self::PUBLISH_URL_SETTING . ' is set without '
                . self::PUBLISH_SECRET_SETTING . ', publishing over AMQP instead');
        }

        if (!empty($amqpConfig['host'])) {
            return new AMQPPublisher($amqpConfig);
        }
        return null;
    }
}
