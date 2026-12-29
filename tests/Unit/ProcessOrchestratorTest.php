<?php

declare(strict_types=1);

use ZentiqLabs\FastPdf\Exceptions\BinaryNotFoundException;
use ZentiqLabs\FastPdf\Exceptions\PdfGenerationFailedException;
use ZentiqLabs\FastPdf\Services\ProcessOrchestrator;

/**
 * Build an orchestrator that accepts a binaryOverride so tests never need
 * a real Chromium installation.
 *
 * @param  array<int, string> $extraFlags
 */
function makeOrchestrator(
    array $discoveryPaths = [],
    ?string $binaryOverride = null,
    int $timeout = 10,
    array $extraFlags = ['--no-sandbox'],
    bool $allowLocalFileAccess = false,
): ProcessOrchestrator {
    return new ProcessOrchestrator(
        discoveryPaths: $discoveryPaths,
        extraFlags: $extraFlags,
        timeout: $timeout,
        tempDir: sys_get_temp_dir(),
        binaryOverride: $binaryOverride,
        allowLocalFileAccess: $allowLocalFileAccess,
    );
}

/**
 * Invoke the private buildCommand method via reflection and return the
 * resulting argument array so tests can assert on the exact CLI flags
 * without executing a real Chromium process.
 *
 * @param  array<string, mixed> $options
 * @return array<int, string>
 */
function inspectCommand(ProcessOrchestrator $orchestrator, array $options = []): array
{
    $method = new ReflectionMethod(ProcessOrchestrator::class, 'buildCommand');

    return $method->invoke(
        $orchestrator,
        '/tmp/input.html',
        '/tmp/output.pdf',
        $options,
    );
}

// ------------------------------------------------------------------
// Binary discovery
// ------------------------------------------------------------------

it('throws BinaryNotFoundException when no candidate path exists', function (): void {
    makeOrchestrator(discoveryPaths: ['/nonexistent/chromium', '/also/not/here']);
})->throws(BinaryNotFoundException::class);

it('BinaryNotFoundException message lists every probed path', function (): void {
    expect(fn () => makeOrchestrator(['/x/y', '/a/b']))
        ->toThrow(BinaryNotFoundException::class, '/x/y');
});

it('accepts a binaryOverride without probing discovery paths', function (): void {
    $o = makeOrchestrator(
        discoveryPaths: ['/nonexistent/path'],
        binaryOverride: '/usr/bin/true',
    );

    expect($o->getBinary())->toBe('/usr/bin/true');
})->skipOnWindows();

it('treats an empty-string binaryOverride as absent', function (): void {
    expect(fn () => makeOrchestrator(
        discoveryPaths: [],
        binaryOverride: '',
    ))->toThrow(BinaryNotFoundException::class);
});

// ------------------------------------------------------------------
// Security: local file access hardening (default-off)
// ------------------------------------------------------------------

it('includes --disable-local-file-access by default', function (): void {
    $o       = makeOrchestrator(binaryOverride: '/usr/bin/chromium');
    $command = inspectCommand($o);

    expect($command)->toContain('--disable-local-file-access');
});

it('includes --allow-file-access-from-files=false by default', function (): void {
    $o       = makeOrchestrator(binaryOverride: '/usr/bin/chromium');
    $command = inspectCommand($o);

    expect($command)->toContain('--allow-file-access-from-files=false');
});

it('includes --disable-web-security=false by default', function (): void {
    $o       = makeOrchestrator(binaryOverride: '/usr/bin/chromium');
    $command = inspectCommand($o);

    expect($command)->toContain('--disable-web-security=false');
});

it('omits all three hardening flags when allowLocalFileAccess is true', function (): void {
    $o       = makeOrchestrator(binaryOverride: '/usr/bin/chromium', allowLocalFileAccess: true);
    $command = inspectCommand($o);

    expect($command)
        ->not->toContain('--disable-local-file-access')
        ->not->toContain('--allow-file-access-from-files=false')
        ->not->toContain('--disable-web-security=false');
});

it('isLocalFileAccessAllowed() reflects the constructor argument', function (): void {
    $locked = makeOrchestrator(binaryOverride: '/usr/bin/chromium', allowLocalFileAccess: false);
    $open   = makeOrchestrator(binaryOverride: '/usr/bin/chromium', allowLocalFileAccess: true);

    expect($locked->isLocalFileAccessAllowed())->toBeFalse()
        ->and($open->isLocalFileAccessAllowed())->toBeTrue();
});

// ------------------------------------------------------------------
// Command structure
// ------------------------------------------------------------------

it('command begins with the binary path', function (): void {
    $o       = makeOrchestrator(binaryOverride: '/usr/bin/chromium');
    $command = inspectCommand($o);

    expect($command[0])->toBe('/usr/bin/chromium');
});

it('command ends with the file:// input path', function (): void {
    $o       = makeOrchestrator(binaryOverride: '/usr/bin/chromium');
    $command = inspectCommand($o);

    expect(end($command))->toBe('file:///tmp/input.html');
});

it('does not emit paper, margin or media flags that Chromium ignores', function (): void {
    $o       = makeOrchestrator(binaryOverride: '/usr/bin/chromium');
    $command = inspectCommand($o, [
        'dimensions'    => [8.27, 11.69],
        'landscape'     => true,
        'margins'       => ['top' => 1.0, 'right' => 1.0, 'bottom' => 1.0, 'left' => 1.0],
        'emulate_media' => 'print',
    ]);

    foreach ($command as $flag) {
        expect($flag)
            ->not->toStartWith('--paper-')
            ->not->toStartWith('--margin-')
            ->not->toStartWith('--emulate-media-type');
    }
});

// ------------------------------------------------------------------
// Page style injection (paper size, orientation, margins via @page)
// ------------------------------------------------------------------

/**
 * @param  array<string, mixed> $options
 */
function injectPageStyle(string $html, array $options = []): string
{
    $o      = makeOrchestrator(binaryOverride: '/usr/bin/chromium');
    $method = new ReflectionMethod(ProcessOrchestrator::class, 'injectPageStyle');

    return $method->invoke($o, $html, $options);
}

it('writes portrait dimensions and margins into an @page rule', function (): void {
    $out = injectPageStyle('<html><head></head><body></body></html>', [
        'dimensions' => [8.27, 11.69],
        'landscape'  => false,
        'margins'    => ['top' => 0.3937, 'right' => 0.5, 'bottom' => 0.3937, 'left' => 0.5],
    ]);

    expect($out)->toContain('@page{size:8.27in 11.69in;margin:0.3937in 0.5in 0.3937in 0.5in;}');
});

it('swaps width and height in the @page rule for landscape', function (): void {
    $out = injectPageStyle('<html><head></head><body></body></html>', [
        'dimensions' => [8.27, 11.69],
        'landscape'  => true,
    ]);

    expect($out)->toContain('@page{size:11.69in 8.27in;}');
});

it('emits zero margins as 0in', function (): void {
    $out = injectPageStyle('<html><head></head></html>', [
        'dimensions' => [8.5, 11.0],
        'margins'    => ['top' => 0, 'right' => 0, 'bottom' => 0, 'left' => 0],
    ]);

    expect($out)->toContain('size:8.5in 11in;margin:0in 0in 0in 0in');
});

it('inserts the style at the start of an existing head so author @page rules win', function (): void {
    $out = injectPageStyle(
        '<html><head><title>x</title><style>@page{size:A5}</style></head><body></body></html>',
        ['dimensions' => [8.27, 11.69]],
    );

    expect(strpos($out, '@page{size:8.27in'))->toBeLessThan(strpos($out, '@page{size:A5}'));
});

it('does not mistake a header element for a head tag', function (): void {
    $out = injectPageStyle('<body><header>Hi</header></body>', ['dimensions' => [8.27, 11.69]]);

    expect($out)->toStartWith('<head><style>')
        ->and($out)->toContain('<body><header>Hi</header>');
});

it('wraps a style in a head when only a body exists', function (): void {
    $out = injectPageStyle('<body class="x">Hi</body>', ['dimensions' => [8.27, 11.69]]);

    expect($out)->toStartWith('<head><style>@page{')
        ->and($out)->toContain('</head><body class="x">Hi</body>');
});

it('prepends the style to a bare fragment', function (): void {
    $out = injectPageStyle('<h1>Hi</h1>', ['dimensions' => [8.27, 11.69]]);

    expect($out)->toStartWith('<style>@page{')
        ->and($out)->toEndWith('<h1>Hi</h1>');
});

it('extra flags are appended to the command', function (): void {
    $o       = makeOrchestrator(
        binaryOverride: '/usr/bin/chromium',
        extraFlags: ['--custom-flag=1', '--another-flag'],
    );
    $command = inspectCommand($o);

    expect($command)->toContain('--custom-flag=1')
        ->and($command)->toContain('--another-flag');
});

// ------------------------------------------------------------------
// Exception factories
// ------------------------------------------------------------------

it('PdfGenerationFailedException carries the exit code', function (): void {
    $e = PdfGenerationFailedException::fromProcessError('stderr text', 127);

    expect($e->getCode())->toBe(127)
        ->and($e->getMessage())->toContain('127');
});

it('PdfGenerationFailedException timeout message names the duration', function (): void {
    $e = PdfGenerationFailedException::timeout(45);

    expect($e->getMessage())->toContain('45');
});

it('PdfGenerationFailedException wraps a previous throwable', function (): void {
    $prev = new \RuntimeException('root cause');
    $e    = PdfGenerationFailedException::fromProcessError('err', 1, $prev);

    expect($e->getPrevious())->toBe($prev);
});
