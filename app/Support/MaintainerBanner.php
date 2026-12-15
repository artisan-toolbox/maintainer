<?php

namespace App\Support;

use ArtisanToolbox\Maintainer\Maintainer;
use Symfony\Component\Console\Color;

final readonly class MaintainerBanner
{
    private const int FACE_WIDTH = 18;

    private const int ART_WIDTH = 22;

    private const int PROMPT_CONTENT_WIDTH = 60;

    private const int FRAME_WIDTH = self::PROMPT_CONTENT_WIDTH + 4;

    private const string SIDE = '▉';

    private const array MARK = [
        ['#FFD27F', '#72C7FF', '      ███▄    ▄███'],
        ['#FFAC68', '#729BFF', '╺━╸  ▄█████▄▄████▌'],
        ['#FF8754', '#8277FF', '     ███ ▀██▀ ███'],
        ['#FF5947', '#A270FF', ' ╺╸ ▐██▌     ▐██▌'],
        ['#EF4771', '#D173FF', '    ███      ███'],
    ];

    private const array TURN = [
        [12, -2], [14, -2], [16, -1], [17, -1], [18, 0],
        [17, 1], [15, 2], [13, 2], [10, 2], [11, 2],
        [13, 2], [15, 1], [17, 1], [18, 0], [18, 0],
    ];

    private const array SPARKS = [
        [0, 4], [0, 6], [0, 9], [0, 13], [0, 17],
        [0, 20], [1, 20], [2, 20], [3, 19], [4, 17],
        [4, 14], [4, 11], [4, 8], [3, 4],
    ];

    public function __construct(private string $version = Maintainer::VERSION) {}

    public function render(int $width = 80, bool $decorated = false): string
    {
        return $this->frames($width, $decorated, animate: false)[0];
    }

    /**
     * @return non-empty-list<string>
     */
    public function frames(int $width, bool $decorated, bool $animate): array
    {
        $badge = ' '.str_pad($this->version, 8).' ';
        $nameAndVersion = 'Maintainer  '.$badge;
        $titleWidth = mb_strwidth($nameAndVersion);
        $space = self::PROMPT_CONTENT_WIDTH - self::ART_WIDTH - 1 - $titleWidth;

        if ($width < self::FRAME_WIDTH || $space < 0) {
            $name = $decorated ? new Color('#FF5947')->apply('MAINTAINER') : 'MAINTAINER';
            $version = 'v'.$this->version;

            return [$name.'  '.($decorated ? new Color(options: ['bold'])->apply($version) : $version)];
        }

        $border = new Color($decorated ? '#807B8A' : '');
        $top = $border->apply('┌'.str_repeat('─', self::FRAME_WIDTH - 2).'┐');
        $bottom = $border->apply('└'.str_repeat('─', self::FRAME_WIDTH - 2).'┘');
        $leftPadding = intdiv($space, 2);
        $left = $border->apply('│').str_repeat(' ', 1 + $leftPadding);
        $right = str_repeat(' ', 1 + $space - $leftPadding).$border->apply('│');
        $title = $decorated
            ? new Color(options: ['bold'])->apply('Maintainer').'  '
                .new Color('#FFD27F', '#241D29', ['bold'])->apply($badge)
            : $nameAndVersion;
        $slogan = 'Check it. Ship it.';
        $copy = [
            1 => $title,
            3 => str_pad($slogan, $titleWidth),
        ];

        $frames = [];
        $poses = $animate && $decorated ? self::TURN : [array_key_last(self::TURN) => [self::FACE_WIDTH, 0]];

        foreach ($poses as $tick => [$faceWidth, $depth]) {
            $lines = [$top];

            foreach (self::MARK as $row => [$warm, $cool, $mark]) {
                $art = $this->project($mark, $faceWidth, $depth);
                $spark = self::SPARKS[$tick] ?? null;

                if ($spark !== null && $spark[0] === $row && $art[$spark[1]] === ' ') {
                    $art[$spark[1]] = $tick < 7 ? '·' : '•';
                }

                $light = $tick * 2 - 4;
                $icon = $decorated ? $this->colorize($art, $light, $warm, $cool) : implode('', $art);
                $lines[] = $left.$icon.' '.($copy[$row] ?? str_repeat(' ', $titleWidth)).$right;
            }

            $lines[] = $bottom;
            $frames[] = implode(PHP_EOL, $lines);
        }

        return $frames;
    }

    /**
     * @return array<int, string>
     */
    private function project(string $mark, int $width, int $depth): array
    {
        $face = mb_str_split(mb_str_pad($mark, self::FACE_WIDTH));
        $cells = array_fill(0, self::ART_WIDTH, ' ');
        $offset = intdiv(self::ART_WIDTH - $width, 2);
        $projection = [];

        for ($column = 0; $column < $width; $column++) {
            $glyph = $face[intdiv($column * self::FACE_WIDTH + intdiv($width, 2), $width)];

            if ($glyph !== ' ') {
                $projection[$offset + $column] = $glyph;
            }
        }

        foreach ($projection as $column => $glyph) {
            $side = $column + $depth;

            if (isset($cells[$side]) && ! str_contains('╺━╸', $glyph)) {
                $cells[$side] = self::SIDE;
            }
        }

        foreach ($projection as $column => $glyph) {
            $cells[$column] = $glyph;
        }

        return $cells;
    }

    /**
     * @param  array<int, string>  $art
     */
    private function colorize(array $art, int $light, string $warm, string $cool): string
    {
        $face = new Color($warm);
        $backlit = new Color($cool);
        $reflection = new Color('#FFF0CA');
        $side = new Color('#8E4C91');
        $farSpark = new Color('#8480B9');
        $nearSpark = new Color('#9FE9FF');
        $line = '';

        foreach ($art as $column => $glyph) {
            $line .= match (true) {
                $glyph === ' ' => $glyph,
                $glyph === self::SIDE => $side->apply($glyph),
                $glyph === '·' => $farSpark->apply($glyph),
                $glyph === '•' => $nearSpark->apply($glyph),
                $column < $light => $face->apply($glyph),
                $column < $light + 3 => $reflection->apply($glyph),
                default => $backlit->apply($glyph),
            };
        }

        return $line;
    }
}
