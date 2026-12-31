<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Small one-page PDF writer (A4, Helvetica) for plain documents such as receipts.
 * Coordinates are in points from the top left corner.
 */
class SimplePdf
{
    public const WIDTH = 595.28;

    public const HEIGHT = 841.89;

    private const REGULAR_WIDTHS = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    ];

    private const BOLD_WIDTHS = [
        278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
        975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
        333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
        611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584,
    ];

    private string $content = '';

    public function __construct(private readonly string $title = '') {}

    public function text(float $x, float $y, string $text, float $size = 10, bool $bold = false, string $color = '#0b1326', string $align = 'left'): self
    {
        if ($align === 'right') {
            $x -= $this->textWidth($text, $size, $bold);
        }

        $this->content .= sprintf(
            "BT %s rg /%s %s Tf %s %s Td (%s) Tj ET\n",
            $this->rgb($color),
            $bold ? 'F2' : 'F1',
            $this->number($size),
            $this->number($x),
            $this->number(self::HEIGHT - $y),
            $this->escape($this->encode($text)),
        );

        return $this;
    }

    /**
     * Writes text on as many lines as it needs and returns the baseline below the last one.
     */
    public function paragraph(float $x, float $y, float $width, string $text, float $size = 10, bool $bold = false, string $color = '#0b1326', float $lineHeight = 1.45, int $maxLines = 40): float
    {
        foreach (array_slice($this->wrap($text, $width, $size, $bold), 0, $maxLines) as $line) {
            $this->text($x, $y, $line, $size, $bold, $color);
            $y += $size * $lineHeight;
        }

        return $y;
    }

    public function line(float $x1, float $y1, float $x2, float $y2, string $color = '#dfe4ee', float $width = 0.8): self
    {
        $this->content .= sprintf(
            "%s RG %s w %s %s m %s %s l S\n",
            $this->rgb($color),
            $this->number($width),
            $this->number($x1),
            $this->number(self::HEIGHT - $y1),
            $this->number($x2),
            $this->number(self::HEIGHT - $y2),
        );

        return $this;
    }

    public function roundedRect(float $x, float $y, float $width, float $height, float $radius, string $color): self
    {
        $k = $radius * 0.5523;
        $points = [
            ['m', [$x + $radius, $y]],
            ['l', [$x + $width - $radius, $y]],
            ['c', [$x + $width - $radius + $k, $y, $x + $width, $y + $radius - $k, $x + $width, $y + $radius]],
            ['l', [$x + $width, $y + $height - $radius]],
            ['c', [$x + $width, $y + $height - $radius + $k, $x + $width - $radius + $k, $y + $height, $x + $width - $radius, $y + $height]],
            ['l', [$x + $radius, $y + $height]],
            ['c', [$x + $radius - $k, $y + $height, $x, $y + $height - $radius + $k, $x, $y + $height - $radius]],
            ['l', [$x, $y + $radius]],
            ['c', [$x, $y + $radius - $k, $x + $radius - $k, $y, $x + $radius, $y]],
        ];

        $path = '';
        foreach ($points as [$operator, $values]) {
            foreach ($values as $index => $value) {
                $path .= $this->number($index % 2 === 0 ? $value : self::HEIGHT - $value).' ';
            }
            $path .= $operator.' ';
        }
        $this->content .= $this->rgb($color)." rg {$path}h f\n";

        return $this;
    }

    /**
     * Draws an SVG made only of filled rounded rectangles and straight "M x y L x y … Z" paths, in order.
     */
    public function logo(string $svg, float $x, float $y, float $size, float $viewBox = 32): self
    {
        $scale = $size / $viewBox;
        preg_match_all('/<(rect|path)\b([^>]*)>/', $svg, $tags, PREG_SET_ORDER);

        foreach ($tags as [, $tag, $body]) {
            preg_match_all('/([a-z]+)="([^"]*)"/', $body, $pairs);
            $attributes = array_combine($pairs[1], $pairs[2]);
            $fill = $attributes['fill'] ?? '';
            if (preg_match('/\A#[0-9A-Fa-f]{6}\z/', $fill) !== 1) {
                continue;
            }

            if ($tag === 'rect') {
                $this->roundedRect(
                    $x + (float) ($attributes['x'] ?? 0) * $scale,
                    $y + (float) ($attributes['y'] ?? 0) * $scale,
                    (float) ($attributes['width'] ?? 0) * $scale,
                    (float) ($attributes['height'] ?? 0) * $scale,
                    (float) ($attributes['rx'] ?? 0) * $scale,
                    $fill,
                );

                continue;
            }

            preg_match_all('/([ML])\s*(-?[\d.]+)\s+(-?[\d.]+)/', $attributes['d'] ?? '', $points, PREG_SET_ORDER);
            $drawn = '';
            foreach ($points as $point) {
                $drawn .= $this->number($x + (float) $point[2] * $scale).' '
                    .$this->number(self::HEIGHT - $y - (float) $point[3] * $scale).' '
                    .strtolower($point[1]).' ';
            }
            if ($drawn !== '') {
                $this->content .= $this->rgb($fill)." rg {$drawn}h f\n";
            }
        }

        return $this;
    }

    public function textWidth(string $text, float $size, bool $bold = false): float
    {
        $widths = $bold ? self::BOLD_WIDTHS : self::REGULAR_WIDTHS;
        $total = 0;

        foreach (mb_str_split($text) as $character) {
            // Accented letters are as wide as the plain one in Helvetica.
            $plain = strlen($character) === 1 ? $character : substr(Str::ascii($character), 0, 1);
            $total += $widths[ord($plain !== '' ? $plain : 'o') - 32] ?? 556;
        }

        return $total * $size / 1000;
    }

    public function output(): string
    {
        $info = '/Producer (GetCloud) /Title ('.$this->escape($this->encode($this->title)).')';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::WIDTH.' '.self::HEIGHT.'] /Contents 4 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> >>',
            '<< /Length '.strlen($this->content)." >>\nstream\n".$this->content."\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
            '<< '.$info.' >>',
        ];

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }

        $start = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf."trailer\n<< /Size {$count} /Root 1 0 R /Info 7 0 R >>\nstartxref\n{$start}\n%%EOF\n";
    }

    /**
     * @return list<string>
     */
    private function wrap(string $text, float $width, float $size, bool $bold): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', trim($text)) ?: [] as $block) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($block)) ?: [] as $word) {
                $candidate = $line === '' ? $word : $line.' '.$word;
                if ($this->textWidth($candidate, $size, $bold) <= $width) {
                    $line = $candidate;

                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                }
                // A single word wider than the column is cut into pieces.
                $line = '';
                foreach (mb_str_split($word) as $character) {
                    if ($line !== '' && $this->textWidth($line.$character, $size, $bold) > $width) {
                        $lines[] = $line;
                        $line = '';
                    }
                    $line .= $character;
                }
            }
            $lines[] = $line;
        }

        return $lines;
    }

    private function encode(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);

        return (string) mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
    }

    private function escape(string $text): string
    {
        return strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    }

    private function rgb(string $hex): string
    {
        return implode(' ', array_map(
            fn (string $part): string => $this->number(hexdec($part) / 255),
            str_split(ltrim($hex, '#'), 2),
        ));
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
