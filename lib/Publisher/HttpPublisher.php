<?php
namespace ESN\Publisher;

/**
 * Publishes through the publish API of the Twake Calendar side service, which publishes on its own pooled RabbitMQ
 * connection and channels: no AMQP connection is opened per request (#946).
 *
 * The messages of a request are gathered and sent at its end, in one call whatever their count and exchanges: one
 * newline delimited JSON line per message, `{"exchange": ..., "body": ...}`. The side service publishes each line as
 * soon as it reads it. Best effort, as AMQPPublisher: a failure is logged and the messages are dropped.
 */
class HttpPublisher implements Publisher {

    const CONNECT_TIMEOUT_MS = 1000;
    const TIMEOUT_MS = 2000;

    private $lines = [];

    function __construct(private string $url, private string $secret) {
    }

    /**
     * @param string $message a JSON object, put as is in the line
     */
    function publish($topic, $message) {
        $exchange = json_encode((string) $topic, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        // json_encode never writes a raw line break: in valid JSON one can only be whitespace, safe to drop
        $body = str_replace(["\r", "\n"], '', (string) $message);

        $this->lines[] = '{"exchange":' . $exchange . ',"body":' . $body . '}';
    }

    /**
     * Sends the gathered messages, if any. Called at the end of the request.
     */
    function flush() {
        if (empty($this->lines)) {
            return;
        }
        $count = count($this->lines);
        $body = implode("\n", $this->lines) . "\n";
        $this->lines = [];

        $handle = curl_init($this->url);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->secret,
                'Content-Type: application/x-ndjson',
                // curl sends 'Expect: 100-continue' above 1 KiB, costing a round trip for nothing
                'Expect:'
            ],
            CURLOPT_RETURNTRANSFER => true,
            // Never forward the secret through a redirect
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT_MS => self::CONNECT_TIMEOUT_MS,
            CURLOPT_TIMEOUT_MS => self::TIMEOUT_MS
        ]);

        $response = curl_exec($handle);
        if ($response === false) {
            error_log('HttpPublisher: Failed to publish ' . $count . ' messages: ' . curl_error($handle));
        } else {
            $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if ($status !== 202) {
                // A 400 names the lines that were not published, the others were
                error_log('HttpPublisher: Failed to publish some of ' . $count . ' messages: HTTP ' . $status . ' ' . \ESN\Utils\Utils::quoted(substr((string) $response, 0, 1000)));
            }
        }
        curl_close($handle);
    }

    function __destruct() {
        try {
            $this->flush();
        } catch (\Throwable $e) {
            error_log('HttpPublisher: Failed to publish messages: ' . $e->getMessage());
        }
    }
}
