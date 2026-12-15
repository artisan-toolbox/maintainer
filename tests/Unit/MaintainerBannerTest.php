<?php

use App\Support\MaintainerBanner;
use ArtisanToolbox\Maintainer\Maintainer;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Helper;

it('shows the running version beside the name and aligns the slogan below it', function () {
    $banner = (new MaintainerBanner)->render();
    $lines = explode(PHP_EOL, $banner);

    expect($lines)->toHaveCount(7)
        ->and($lines[1])->toContain('███▄    ▄███')
        ->and($lines[5])->toContain('███      ███')
        ->and($lines[2])->toContain('Maintainer   '.Maintainer::VERSION)
        ->and($lines[4])->toContain('Check it. Ship it.')
        ->and(mb_strpos($lines[2], 'Maintainer'))->toBe(mb_strpos($lines[4], 'Check it.'))
        ->and(substr_count($banner, Maintainer::VERSION))->toBe(1)
        ->and($banner)->not->toContain("\033");
});

it('centers the mark and copy as one group', function () {
    $banner = new MaintainerBanner('1.123.12')->render(64);
    $title = explode(PHP_EOL, $banner)[2];

    expect($title)->toMatch('/^│( +)╺━╸.+1\.123\.12\1│$/u');
});

it('keeps the version badge in the same columns as the release number grows', function () {
    $short = new MaintainerBanner('1.14.0')->render();
    $long = new MaintainerBanner('1.123.12')->render();

    expect($short)->toContain(' 1.14.0   ')
        ->and(str_replace('1.14.0  ', '1.123.12', $short))->toBe($long);
});

it('matches the default prompt box width and switches to one line below it', function (string $version) {
    $banner = new MaintainerBanner($version);
    $full = $banner->render(64);

    expect($full)->toContain($version, 'Check it. Ship it.')
        ->and(array_unique(array_map(mb_strwidth(...), explode(PHP_EOL, $full))))->toBe([64])
        ->and($banner->render(120))->toBe($full)
        ->and($banner->render(63))->toBe('MAINTAINER  v'.$version);
})->with(['1.14.0', '1.123.12', '1.123.12-beta.10']);

it('shows a version that exceeds the framed title on one line', function () {
    $version = '1.123.12-beta.20261215.feature.abcdef';

    expect(new MaintainerBanner($version)->render(120))->toBe('MAINTAINER  v'.$version);
});

it('adds terminal colors without changing the lettering or the version', function (int $width) {
    $banner = new MaintainerBanner;
    $colored = $banner->render($width, decorated: true);

    expect($colored)->toContain("\033[")
        ->and(Helper::removeDecoration(new OutputFormatter, $colored))->toBe($banner->render($width));
})->with([80, 32]);

it('turns the mark inside a stationary box and settles on the original face', function () {
    $banner = new MaintainerBanner;
    $frames = $banner->frames(80, decorated: true, animate: true);
    $formatter = new OutputFormatter;
    $plainFrames = array_map(fn (string $frame): string => Helper::removeDecoration($formatter, $frame), $frames);
    $settled = explode(PHP_EOL, $banner->render());

    expect(count(array_unique($plainFrames)))->toBeGreaterThan(2)
        ->and(implode('', $plainFrames))->toContain('▉', '·', '•')
        ->and($banner->render())->not->toContain('▉', '·', '•')
        ->and(array_last($frames))->toBe($banner->render(80, decorated: true));

    foreach ($plainFrames as $frame) {
        $lines = explode(PHP_EOL, $frame);

        expect($lines)->toHaveCount(7)
            ->and($lines[0])->toBe($settled[0])
            ->and($lines[6])->toBe($settled[6])
            ->and(mb_strpos($lines[2], 'Maintainer'))->toBe(mb_strpos($settled[2], 'Maintainer'))
            ->and(mb_strpos($lines[4], 'Check it.'))->toBe(mb_strpos($settled[4], 'Check it.'))
            ->and(array_unique(array_map(mb_strwidth(...), $lines)))->toBe([mb_strwidth($settled[0])]);
    }
});

it('keeps plain and compact output static even on first entry', function (int $width, bool $decorated) {
    $banner = new MaintainerBanner;

    expect($banner->frames($width, $decorated, animate: true))->toBe([$banner->render($width, $decorated)]);
})->with([[80, false], [63, true], [63, false]]);
