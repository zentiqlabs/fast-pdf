<?php

declare(strict_types=1);

use ZentiqLabs\FastPdf\FastPdf;
use ZentiqLabs\FastPdf\Services\WebSocketClient;

/**
 * @return array<string, mixed>
 */
function renderedOptions(Closure $configure): array
{
    $pdf     = FastPdf::fake();
    $builder = $pdf->fromHtml('<p>x</p>');
    $configure($builder);
    $builder->output();

    return $pdf->renderedCalls()[0]['options'];
}

/**
 * @return resource
 */
function frameStream(string $frames)
{
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $frames);
    rewind($stream);

    return $stream;
}

it('sends no header or footer unless asked', function (): void {
    $options = renderedOptions(fn () => null);

    expect($options['header_html'])->toBe('')
        ->and($options['footer_html'])->toBe('');
});

it('passes header and footer templates to the engine', function (): void {
    $options = renderedOptions(fn ($b) => $b->headerHtml('<b>H</b>')->footerHtml('<b>F</b>'));

    expect($options['header_html'])->toBe('<b>H</b>')
        ->and($options['footer_html'])->toBe('<b>F</b>');
});

it('builds a page number footer from the placeholders', function (): void {
    $options = renderedOptions(fn ($b) => $b->pageNumbers());

    expect($options['footer_html'])
        ->toContain('Page <span class="pageNumber"></span> of <span class="totalPages"></span>');
});

it('escapes the page number format', function (): void {
    $options = renderedOptions(fn ($b) => $b->pageNumbers('<script>{page}</script>'));

    expect($options['footer_html'])
        ->not->toContain('<script>')
        ->toContain('&lt;script&gt;<span class="pageNumber"></span>');
});

it('reads a short WebSocket text frame', function (): void {
    $client = WebSocketClient::fromStream(frameStream("\x81\x05hello"), microtime(true) + 5);

    expect($client->receive())->toBe('hello');
});

it('joins fragmented WebSocket frames', function (): void {
    $client = WebSocketClient::fromStream(frameStream("\x01\x03hel\x80\x02lo"), microtime(true) + 5);

    expect($client->receive())->toBe('hello');
});

it('reads a 64-bit length WebSocket frame', function (): void {
    $payload = str_repeat('a', 70_000);
    $client  = WebSocketClient::fromStream(
        frameStream("\x81\x7F" . pack('J', strlen($payload)) . $payload),
        microtime(true) + 5,
    );

    expect($client->receive())->toBe($payload);
});

it('prints page numbers with a real Chromium', function (): void {
    $pdf = new FastPdf(['binary' => getenv('FAST_PDF_BINARY')]);

    $bytes = $pdf->fromHtml('<p>One</p><p style="page-break-before:always">Two</p>')
        ->pageNumbers()
        ->output();

    expect($bytes)->toStartWith('%PDF')
        ->and(preg_match_all('#/Type\s*/Page\b#', $bytes))->toBe(2);
})->skip(fn () => ! is_executable((string) getenv('FAST_PDF_BINARY')), 'Chromium not available');
