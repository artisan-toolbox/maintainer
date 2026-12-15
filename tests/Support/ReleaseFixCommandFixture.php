<?php

namespace Tests\Support;

use App\Support\Configuration\MaintainerConfiguration;
use App\Support\Quality\QualityCommand;
use App\Support\Quality\QualityCommandAvailability;
use App\Support\Quality\QualityTool;

final class ReleaseFixCommandFixture implements QualityCommand
{
    /** @var list<int> */
    private static array $exitCodes = [0];

    private static int $invocations = 0;

    public static function returnExitCodes(int ...$exitCodes): void
    {
        self::$exitCodes = $exitCodes;
        self::$invocations = 0;
    }

    public function name(): string
    {
        return 'release-fix';
    }

    public function label(): string
    {
        return 'Release formatter';
    }

    public function availability(string $projectRoot): QualityCommandAvailability
    {
        return QualityCommandAvailability::available();
    }

    public function configurationTool(): ?QualityTool
    {
        return null;
    }

    public function command(
        string $projectRoot,
        ?string $configurationPath,
        MaintainerConfiguration $configuration,
    ): array {
        $exitCode = self::$exitCodes[self::$invocations] ?? 0;
        self::$invocations++;

        return [
            PHP_BINARY,
            '-r',
            '$path = $argv[1].\'/CHANGELOG.md\'; $contents = file_get_contents($path); if (str_contains($contents, \'<!-- formatted before release commit -->\')) { echo "CHECKED_FORMATTED_CHANGELOG\\n"; } else { file_put_contents($path, rtrim($contents)."\\n\\n<!-- formatted before release commit -->\\n"); } exit((int) $argv[2]);',
            $projectRoot,
            (string) $exitCode,
        ];
    }
}
