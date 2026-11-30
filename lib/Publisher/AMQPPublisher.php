<?php
namespace ESN\Publisher;

/**
 * AMQP publisher on a connection kept by the PHP-FPM worker.
 *
 * The connection is opened lazily, on the first publish() of the worker, with
 * the amqp extension's pconnect(): the next requests served by the same worker
 * reuse it, so a write no longer waits for a TCP connect and the AMQP handshake
 * before its response (#946). Read-only requests never touch RabbitMQ.
 *
 * Publishing stays best effort: a failure is logged and the message dropped.
 * A connection the broker closed while the worker was idle is only found out
 * when it is used, so a failed publish reopens the connection and is retried
 * once.
 */
class AMQPPublisher {

    protected $config;
    protected $connection = null;
    protected $channel = null;
    protected $exchanges = [];

    function __construct($amqpConfig) {
        $this->config = $amqpConfig;

        if (empty($this->config) || empty($this->config['host'])) {
            error_log('AMQPPublisher: No AMQP configuration provided');
        }
    }

    /**
     * Publish message (opens, or reuses, the worker's connection)
     */
    function publish($topic, $message) {
        if (empty($this->config) || empty($this->config['host'])) {
            error_log('AMQPPublisher: Cannot publish, no channel available');
            return;
        }

        try {
            $this->getExchange($topic)->publish($message);
            return;
        } catch (\AMQPException $e) {
            // The kept connection may have been closed by the broker (restart,
            // idle timeout of a proxy): open a new one and retry once.
            $this->reset(true);
        }

        try {
            $this->getExchange($topic)->publish($message);
        } catch (\AMQPException $e) {
            error_log('AMQPPublisher: Failed to publish message: ' . $e->getMessage());
            $this->reset(true);
        }
    }

    private function getExchange($topic) {
        if (!isset($this->exchanges[$topic])) {
            $exchange = new \AMQPExchange($this->getChannel());
            $exchange->setName($topic);
            $this->exchanges[$topic] = $exchange;
        }

        return $this->exchanges[$topic];
    }

    private function getChannel() {
        if ($this->channel !== null && $this->channel->isConnected()) {
            return $this->channel;
        }

        $this->exchanges = [];
        $this->channel = new \AMQPChannel($this->getConnection());

        return $this->channel;
    }

    private function getConnection() {
        if ($this->connection !== null && $this->connection->isConnected()) {
            return $this->connection;
        }

        $this->connection = new \AMQPConnection($this->connectionParameters());
        $this->connection->pconnect();

        return $this->connection;
    }

    /**
     * Forget the channel; with $disconnect, also close the kept connection so
     * that the next pconnect() opens a fresh one instead of the broken one.
     */
    private function reset($disconnect) {
        $this->exchanges = [];
        $this->channel = null;

        if ($disconnect && $this->connection !== null) {
            try {
                $this->connection->pdisconnect();
            } catch (\AMQPException $e) {
                // Already gone
            }
            $this->connection = null;
        }
    }

    protected function connectionParameters() {
        $parameters = [
            'host' => $this->config['host'],
            'port' => !empty($this->config['port']) ? (int) $this->config['port'] : 5672,
            'login' => !empty($this->config['login']) ? $this->config['login'] : 'guest',
            'password' => !empty($this->config['password']) ? $this->config['password'] : 'guest',
            'vhost' => !empty($this->config['vhost']) ? $this->config['vhost'] : '/',
            // No heartbeat: PHP cannot send one while the worker waits for a
            // request, and the broker would close the idle connection.
            'heartbeat' => 0,
            'connect_timeout' => 5,
            'read_timeout' => 5,
            'write_timeout' => 5,
        ];

        if (!empty($this->config['sslEnabled'])) {
            // The amqp extension switches to TLS when a CA file is given.
            $parameters['cacert'] = self::systemCaFile();
            $parameters['verify'] = empty($this->config['sslTrustAllCerts']);
        }

        return $parameters;
    }

    private static function systemCaFile() {
        $candidates = [
            ini_get('openssl.cafile'),
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/cert.pem',
        ];
        foreach ($candidates as $candidate) {
            if (!empty($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return '/etc/ssl/certs/ca-certificates.crt';
    }

    /**
     * Close the channel of this request; the connection stays open for the
     * next request of the worker.
     */
    function __destruct() {
        $this->reset(false);
    }
}
