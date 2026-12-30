<?php

declare(strict_types=1);

namespace ZentiqLabs\FastPdf\Services;

use ZentiqLabs\FastPdf\Exceptions\PdfGenerationFailedException;

/**
 * Minimal RFC 6455 client for the local Chromium DevTools socket.
 * Text messages only, no extensions, no TLS.
 *
 * @internal
 */
final class WebSocketClient
{
    /**
     * @param resource $stream
     */
    private function __construct(private $stream, private readonly float $deadline)
    {
    }

    public static function connect(int $port, string $path, float $deadline): self
    {
        $stream = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 5.0);

        if ($stream === false) {
            throw self::failure("Could not connect to Chromium DevTools: {$error}");
        }

        $client = new self($stream, $deadline);
        $client->handshake($port, $path);

        return $client;
    }

    /**
     * Wrap an already open stream. Used by tests.
     *
     * @param resource $stream
     */
    public static function fromStream($stream, float $deadline): self
    {
        return new self($stream, $deadline);
    }

    public function send(string $message): void
    {
        $this->writeFrame(0x1, $message);
    }

    public function receive(): string
    {
        $message = '';

        while (true) {
            $header = $this->read(2);
            $final  = (ord($header[0]) & 0x80) !== 0;
            $opcode = ord($header[0]) & 0x0F;
            $length = ord($header[1]) & 0x7F;

            if ($length === 126) {
                $length = (ord($this->read(1)) << 8) | ord($this->read(1));
            } elseif ($length === 127) {
                $extended = $this->read(8);
                $length   = 0;

                for ($i = 0; $i < 8; $i++) {
                    $length = ($length << 8) | ord($extended[$i]);
                }
            }

            $payload = $length > 0 ? $this->read($length) : '';

            if ($opcode === 0x8) {
                throw self::failure('Chromium closed the DevTools connection.');
            }

            if ($opcode === 0x9) {
                $this->writeFrame(0xA, $payload);
                continue;
            }

            if ($opcode === 0xA) {
                continue;
            }

            $message .= $payload;

            if ($final) {
                return $message;
            }
        }
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    private function handshake(int $port, string $path): void
    {
        $key = base64_encode(random_bytes(16));

        $this->write(
            "GET {$path} HTTP/1.1\r\n"
            . "Host: 127.0.0.1:{$port}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n",
        );

        $response = '';

        while (! str_ends_with($response, "\r\n\r\n")) {
            $response .= $this->read(1);
        }

        if (! str_starts_with($response, 'HTTP/1.1 101')) {
            throw self::failure('Chromium rejected the DevTools WebSocket handshake.');
        }
    }

    private function writeFrame(int $opcode, string $payload): void
    {
        $length = strlen($payload);
        $frame  = chr(0x80 | $opcode);

        if ($length < 126) {
            $frame .= chr(0x80 | $length);
        } elseif ($length <= 0xFFFF) {
            $frame .= chr(0x80 | 126) . pack('n', $length);
        } else {
            $frame .= chr(0x80 | 127) . pack('J', $length);
        }

        $mask = random_bytes(4);

        if ($length > 0) {
            $repeated = str_repeat($mask, intdiv($length, 4) + 1);
            $payload  = $payload ^ substr($repeated, 0, $length);
        }

        $this->write($frame . $mask . $payload);
    }

    private function write(string $data): void
    {
        while ($data !== '') {
            $this->applyTimeout();
            $written = @fwrite($this->stream, $data);

            if ($written === false || $written === 0) {
                throw self::failure('Could not write to Chromium DevTools.');
            }

            $data = substr($data, $written);
        }
    }

    private function read(int $length): string
    {
        $data = '';

        while (strlen($data) < $length) {
            $this->applyTimeout();
            $chunk = fread($this->stream, max(1, $length - strlen($data)));

            if ($chunk === false || $chunk === '') {
                throw self::failure('Chromium DevTools stopped responding.');
            }

            $data .= $chunk;
        }

        return $data;
    }

    private function applyTimeout(): void
    {
        $remaining = $this->deadline - microtime(true);

        if ($remaining <= 0) {
            throw self::failure('Timed out waiting for Chromium DevTools.');
        }

        stream_set_timeout($this->stream, (int) $remaining, (int) (fmod($remaining, 1.0) * 1_000_000));
    }

    private static function failure(string $message): PdfGenerationFailedException
    {
        return PdfGenerationFailedException::fromProcessError($message, 1);
    }
}
