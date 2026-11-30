<?php
namespace ESN\Publisher;

use \PhpAmqpLib\Connection\AMQPStreamConnection;
use \PhpAmqpLib\Connection\AMQPSSLConnection;
use \PhpAmqpLib\Message\AMQPMessage;

/**
 * Deferred, lazy AMQP Publisher
 *
 * publish() only queues the message. The queue is sent by flush(), which
 * esn.php triggers once the response has been handed back to the client (see
 * finishRequestThenFlush()), so that no write waits for the TCP connect and
 * the AMQP handshake. The connection is opened only when there is something
 * to send, so read-only requests never open one.
 *
 * Publishing is best effort: connection and publication errors are logged and
 * the messages dropped, as they were when publishing was synchronous.
 */
class AMQPPublisher implements Publisher {

    protected $config;
    protected $connection = null;
    protected $channel = null;
    private $pendingMessages = [];

    function __construct($amqpConfig) {
        $this->config = $amqpConfig;

        if (empty($this->config) || empty($this->config['host'])) {
            error_log('AMQPPublisher: No AMQP configuration provided');
        }
    }

    /**
     * Queue a message, sent later by flush()
     */
    function publish($topic, $message) {
        $this->pendingMessages[] = ['topic' => $topic, 'message' => $message];
    }

    /**
     * Ends the HTTP response when running under FastCGI, then sends the queue.
     * The client gets its response without waiting for RabbitMQ.
     */
    function finishRequestThenFlush() {
        if (empty($this->pendingMessages)) {
            return;
        }

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        $this->flush();
    }

    /**
     * Send every queued message, in publication order (opens the connection lazily)
     */
    function flush() {
        if (empty($this->pendingMessages)) {
            return;
        }

        $messages = $this->pendingMessages;
        $this->pendingMessages = [];

        $channel = $this->getChannel();

        if (!$channel) {
            error_log('AMQPPublisher: Cannot publish, no channel available, dropping ' . count($messages) . ' message(s)');
            return;
        }

        array_walk($messages, fn($pending) => $this->send($channel, $pending['topic'], $pending['message']));
    }

    private function send($channel, $topic, $message) {
        try {
            $channel->basic_publish(new AMQPMessage($message), $topic);
        } catch (\Exception $e) {
            error_log('AMQPPublisher: Failed to publish message: ' . $e->getMessage());
        }
    }

    /**
     * Get or create AMQP channel (lazy loading)
     */
    private function getChannel() {
        if ($this->channel !== null) {
            return $this->channel;
        }

        // No config, return null
        if (empty($this->config) || empty($this->config['host'])) {
            return null;
        }

        try {
            $this->channel = $this->openChannel();
        } catch (\Exception $e) {
            error_log('AMQPPublisher: Failed to connect to AMQP: ' . $e->getMessage());
            return null;
        }

        return $this->channel;
    }

    /**
     * Open the AMQP connection and a channel on it
     */
    protected function openChannel() {
        $login = !empty($this->config['login']) ? $this->config['login'] : 'guest';
        $password = !empty($this->config['password']) ? $this->config['password'] : 'guest';
        $vhost = !empty($this->config['vhost']) ? $this->config['vhost'] : '/';
        $sslEnabled = !empty($this->config['sslEnabled']) ? $this->config['sslEnabled'] : false;
        $sslTrustAll = !empty($this->config['sslTrustAllCerts']) ? $this->config['sslTrustAllCerts'] : false;

        if ($sslEnabled) {
            $sslOptions = [];
            if ($sslTrustAll) {
                $sslOptions = [
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                    'allow_self_signed' => true
                ];
            }
            $this->connection = new AMQPSSLConnection(
                $this->config['host'],
                $this->config['port'],
                $login,
                $password,
                $vhost,
                $sslOptions
            );
        } else {
            $this->connection = new AMQPStreamConnection(
                $this->config['host'],
                $this->config['port'],
                $login,
                $password,
                $vhost
            );
        }

        return $this->connection->channel();
    }

    /**
     * Send what is still queued, then close the connection at the end of the request
     */
    function __destruct() {
        $this->flush();

        if ($this->channel !== null) {
            try {
                $this->channel->close();
            } catch (\Exception $e) {
                // Ignore close errors
            }
        }

        if ($this->connection !== null) {
            try {
                $this->connection->close();
            } catch (\Exception $e) {
                // Ignore close errors
            }
        }
    }
}
