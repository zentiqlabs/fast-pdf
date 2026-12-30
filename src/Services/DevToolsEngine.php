<?php

declare(strict_types=1);

namespace ZentiqLabs\FastPdf\Services;

use Symfony\Component\Process\Process;
use ZentiqLabs\FastPdf\Contracts\PdfEngineInterface;
use ZentiqLabs\FastPdf\Exceptions\PdfGenerationFailedException;
use ZentiqLabs\FastPdf\Services\Concerns\InjectsPageStyle;

/**
 * Renders through the DevTools Protocol, which unlike the command line
 * supports header and footer templates.
 */
final class DevToolsEngine implements PdfEngineInterface
{
    use InjectsPageStyle;

    private int $messageId = 0;

    /** @var array<int, string> */
    private array $events = [];

    /**
     * @param array<int, string> $extraFlags
     */
    public function __construct(
        private readonly string $binary,
        private readonly array $extraFlags,
        private readonly int $timeout,
        private readonly string $tempDir,
    ) {
    }

    public function render(string $html, array $options = []): string
    {
        $workDir = rtrim($this->tempDir, '/\\') . DIRECTORY_SEPARATOR . 'fast_pdf_' . bin2hex(random_bytes(8));

        if (! mkdir($workDir, 0700)) {
            throw $this->failure("Could not create temporary directory: {$workDir}");
        }

        $inputPath = $workDir . DIRECTORY_SEPARATOR . 'document.html';
        file_put_contents($inputPath, $this->injectPageStyle($html, $options));

        $process = new Process(array_merge(
            [
                $this->binary,
                '--headless=new',
                '--disable-gpu',
                '--no-first-run',
                '--remote-debugging-port=0',
                "--user-data-dir={$workDir}" . DIRECTORY_SEPARATOR . 'profile',
            ],
            $this->extraFlags,
            ['about:blank'],
        ), timeout: null);
        $socket = null;

        try {
            $deadline = microtime(true) + $this->timeout;
            $process->start();

            [$port, $path] = $this->waitForDevTools($process, $workDir, $deadline);
            $socket        = WebSocketClient::connect($port, $path, $deadline);

            return $this->printPage($socket, $inputPath, $options);
        } finally {
            $this->shutDown($process, $socket);
            // Child processes can outlive the parent by a few milliseconds.
            for ($attempt = 0; $attempt < 20 && is_dir($workDir); $attempt++) {
                $this->removeDirectory($workDir);
                clearstatcache();

                if (is_dir($workDir)) {
                    usleep(50_000);
                }
            }
        }
    }

    /**
     * Ask Chromium to quit so its child processes stop writing to the profile
     * before it is deleted.
     */
    private function shutDown(Process $process, ?WebSocketClient $socket): void
    {
        if ($socket !== null) {
            try {
                $this->call($socket, 'Browser.close');
            } catch (PdfGenerationFailedException) {
                // The process is stopped below either way.
            }

            $socket->close();
        }

        $until = microtime(true) + 3.0;

        while ($process->isRunning() && microtime(true) < $until) {
            usleep(10_000);
        }

        $process->stop(1.0);
    }

    /**
     * @return array{int, string}
     */
    private function waitForDevTools(Process $process, string $workDir, float $deadline): array
    {
        $file = $workDir . DIRECTORY_SEPARATOR . 'profile' . DIRECTORY_SEPARATOR . 'DevToolsActivePort';

        while (microtime(true) < $deadline) {
            clearstatcache(true, $file);

            if (is_file($file)) {
                $lines = explode("\n", trim((string) file_get_contents($file)));

                if (count($lines) === 2) {
                    return [(int) $lines[0], trim($lines[1])];
                }
            }

            if (! $process->isRunning()) {
                throw $this->failure('Chromium exited before DevTools was ready. ' . $this->errorTail($process));
            }

            usleep(20_000);
        }

        throw $this->failure(
            "Chromium DevTools was not ready within {$this->timeout} seconds. Snap builds of Chromium use a "
            . 'private /tmp and need temp_dir set to a folder in your home directory. ' . $this->errorTail($process),
        );
    }

    private function errorTail(Process $process): string
    {
        return trim(substr($process->getErrorOutput(), -1000));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function printPage(WebSocketClient $socket, string $inputPath, array $options): string
    {
        $this->messageId = 0;
        $this->events    = [];

        $target  = $this->call($socket, 'Target.createTarget', ['url' => 'about:blank']);
        $attach  = $this->call($socket, 'Target.attachToTarget', [
            'targetId' => $target['targetId'] ?? '',
            'flatten'  => true,
        ]);
        $session = is_string($attach['sessionId'] ?? null) ? $attach['sessionId'] : '';

        $this->call($socket, 'Page.enable', [], $session);
        $this->call($socket, 'Page.navigate', ['url' => $this->fileUrl($inputPath)], $session);
        $this->waitForEvent($socket, 'Page.loadEventFired');
        $this->call($socket, 'Runtime.evaluate', [
            'expression'   => 'document.fonts.ready.then(() => true)',
            'awaitPromise' => true,
        ], $session);

        $header = is_string($options['header_html'] ?? null) ? $options['header_html'] : '';
        $footer = is_string($options['footer_html'] ?? null) ? $options['footer_html'] : '';

        $result = $this->call($socket, 'Page.printToPDF', [
            'preferCSSPageSize'   => true,
            'printBackground'     => true,
            'displayHeaderFooter' => $header !== '' || $footer !== '',
            // An empty template would make Chromium print its default date and title.
            'headerTemplate'      => $header !== '' ? $header : '<span></span>',
            'footerTemplate'      => $footer !== '' ? $footer : '<span></span>',
        ], $session);

        $pdf = base64_decode(is_string($result['data'] ?? null) ? $result['data'] : '', true);

        if ($pdf === false || $pdf === '') {
            throw $this->failure('Chromium returned an empty PDF.');
        }

        return $pdf;
    }

    /**
     * @param  array<string, mixed> $params
     * @return array<mixed>
     */
    private function call(WebSocketClient $socket, string $method, array $params = [], string $session = ''): array
    {
        $id      = ++$this->messageId;
        $request = ['id' => $id, 'method' => $method, 'params' => (object) $params];

        if ($session !== '') {
            $request['sessionId'] = $session;
        }

        $socket->send(json_encode($request, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        while (true) {
            $message = $this->readMessage($socket);

            if (($message['id'] ?? null) !== $id) {
                continue;
            }

            if (isset($message['error'])) {
                throw $this->failure("{$method} failed: " . json_encode($message['error']));
            }

            return is_array($message['result'] ?? null) ? $message['result'] : [];
        }
    }

    private function waitForEvent(WebSocketClient $socket, string $event): void
    {
        while (! in_array($event, $this->events, true)) {
            $this->readMessage($socket);
        }
    }

    /**
     * @return array<mixed>
     */
    private function readMessage(WebSocketClient $socket): array
    {
        $message = json_decode($socket->receive(), true);

        if (! is_array($message)) {
            throw $this->failure('Invalid DevTools response.');
        }

        if (is_string($message['method'] ?? null)) {
            $this->events[] = $message['method'];
        }

        return $message;
    }

    private function fileUrl(string $path): string
    {
        $path = str_replace(['\\', '%', '#', '?', ' '], ['/', '%25', '%23', '%3F', '%20'], $path);

        return 'file:///' . ltrim($path, '/');
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;

            if (is_dir($path) && ! is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }

    private function failure(string $message): PdfGenerationFailedException
    {
        return PdfGenerationFailedException::fromProcessError($message, 1);
    }
}
