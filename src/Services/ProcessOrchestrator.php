<?php

declare(strict_types=1);

namespace ZentiqLabs\FastPdf\Services;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use ZentiqLabs\FastPdf\Contracts\PdfEngineInterface;
use ZentiqLabs\FastPdf\Exceptions\BinaryNotFoundException;
use ZentiqLabs\FastPdf\Exceptions\PdfGenerationFailedException;

class ProcessOrchestrator implements PdfEngineInterface
{
    private readonly string $binary;

    /**
     * @param  array<int, string> $discoveryPaths
     * @param  array<int, string> $extraFlags       Caller-supplied flags appended verbatim
     *                                               (e.g. --no-sandbox for container environments).
     * @param  bool               $allowLocalFileAccess  When false (default) the hardened flag set
     *                                               prevents the rendered page from accessing
     *                                               file:// URIs other than the document itself.
     *                                               Set to true only when you intentionally
     *                                               render templates that load local disk assets.
     */
    public function __construct(
        private readonly array $discoveryPaths,
        private readonly array $extraFlags,
        private readonly int $timeout,
        private readonly string $tempDir,
        ?string $binaryOverride = null,
        private readonly bool $allowLocalFileAccess = false,
    ) {
        $this->binary = $binaryOverride !== null && $binaryOverride !== ''
            ? $binaryOverride
            : $this->discoverBinary();
    }

    /**
     * {@inheritDoc}
     */
    public function render(string $html, array $options = []): string
    {
        $inputPath  = $this->writeTemp($this->injectPageStyle($html, $options), 'html');
        $outputPath = $this->tempPath('pdf');

        try {
            $command = $this->buildCommand($inputPath, $outputPath, $options);
            $process = new Process($command, timeout: $this->timeout);
            $process->run();

            if (! $process->isSuccessful()) {
                throw PdfGenerationFailedException::fromProcessError(
                    $process->getErrorOutput(),
                    $process->getExitCode() ?? 1,
                );
            }

            if (! is_file($outputPath) || filesize($outputPath) === 0) {
                throw PdfGenerationFailedException::fromProcessError(
                    'Output PDF was not written or is empty.',
                    1,
                );
            }

            return (string) file_get_contents($outputPath);
        } catch (ProcessTimedOutException) {
            throw PdfGenerationFailedException::timeout($this->timeout);
        } finally {
            $this->cleanUp($inputPath, $outputPath);
        }
    }

    public function getBinary(): string
    {
        return $this->binary;
    }

    public function isLocalFileAccessAllowed(): bool
    {
        return $this->allowLocalFileAccess;
    }

    /**
     * @param  array<string, mixed> $options
     * @return array<int, string>
     */
    private function buildCommand(string $inputPath, string $outputPath, array $options): array
    {
        $command = [
            $this->binary,
            '--headless=new',
            '--disable-gpu',
            '--run-all-compositor-stages-before-draw',
            '--print-to-pdf-no-header',
            '--no-pdf-header-footer',
        ];

        // Security hardening: prevent the rendered page from reading arbitrary
        // local filesystem paths (e.g. <iframe src="file:///etc/passwd">).
        // These flags are emitted unconditionally unless the caller has
        // explicitly opted in via allowLocalFileAccess = true.
        if (! $this->allowLocalFileAccess) {
            $command[] = '--disable-local-file-access';
            $command[] = '--allow-file-access-from-files=false';
            $command[] = '--disable-web-security=false';
        }

        foreach ($this->extraFlags as $flag) {
            $command[] = $flag;
        }

        $command[] = "--print-to-pdf={$outputPath}";
        $command[] = 'file://' . $inputPath;

        return $command;
    }

    /**
     * Chromium's CLI print mode ignores paper size and margin flags, but it
     * honours CSS @page. The rule is inserted at the start of <head> so any
     * @page rule in the caller's own template still takes precedence.
     *
     * @param array<string, mixed> $options
     */
    private function injectPageStyle(string $html, array $options): string
    {
        /** @var array{float, float} $dims */
        $dims = isset($options['dimensions']) && is_array($options['dimensions'])
            ? $options['dimensions']
            : [8.27, 11.69];

        $width  = (float) $dims[0];
        $height = (float) $dims[1];

        if (! empty($options['landscape'])) {
            [$width, $height] = [$height, $width];
        }

        $css = '@page{size:' . $this->inches($width) . ' ' . $this->inches($height);

        if (isset($options['margins']) && is_array($options['margins'])) {
            /** @var array{top: float, right: float, bottom: float, left: float} $m */
            $m    = $options['margins'];
            $css .= ';margin:' . $this->inches((float) $m['top'])
                . ' ' . $this->inches((float) $m['right'])
                . ' ' . $this->inches((float) $m['bottom'])
                . ' ' . $this->inches((float) $m['left']);
        }

        $style = '<style>' . $css . ';}</style>';

        if (preg_match('/<head(\s[^>]*)?>/i', $html) === 1) {
            return (string) preg_replace('/(<head(\s[^>]*)?>)/i', '$1' . $style, $html, 1);
        }

        if (preg_match('/<body[\s>]/i', $html) === 1) {
            return (string) preg_replace('/(<body[\s>])/i', '<head>' . $style . '</head>$1', $html, 1);
        }

        if (preg_match('/<html(\s[^>]*)?>/i', $html) === 1) {
            return (string) preg_replace('/(<html(\s[^>]*)?>)/i', '$1<head>' . $style . '</head>', $html, 1);
        }

        return $style . $html;
    }

    private function inches(float $value): string
    {
        $formatted = rtrim(rtrim(sprintf('%.4F', $value), '0'), '.');

        return ($formatted === '' ? '0' : $formatted) . 'in';
    }

    private function discoverBinary(): string
    {
        foreach ($this->discoveryPaths as $path) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        throw BinaryNotFoundException::forPaths($this->discoveryPaths);
    }

    private function writeTemp(string $content, string $ext): string
    {
        $path = $this->tempPath($ext);
        file_put_contents($path, $content);

        return $path;
    }

    private function tempPath(string $ext): string
    {
        return rtrim($this->tempDir, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . 'fast_pdf_' . bin2hex(random_bytes(8)) . '.' . $ext;
    }

    private function cleanUp(string ...$paths): void
    {
        foreach ($paths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
}
