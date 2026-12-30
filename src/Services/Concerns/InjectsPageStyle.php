<?php

declare(strict_types=1);

namespace ZentiqLabs\FastPdf\Services\Concerns;

trait InjectsPageStyle
{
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
}
