<?php

namespace App\Commands;

use App\Support\AnimatedMenuPrompt;
use App\Support\MaintainerBanner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Laravel\Prompts\Prompt;
use Laravel\Prompts\SelectPrompt;
use LaravelZero\Framework\Commands\Command;
use LogicException;
use Throwable;

use function Laravel\Prompts\clear;
use function Laravel\Prompts\note;
use function Laravel\Prompts\select;

#[Signature('maintainer')]
#[Description('Open the Maintainer workflow menu')]
final class MaintainerCommand extends Command
{
    private const string BACK_SIGNAL = '__maintainer_back__';

    private const string SUBMENU_HINT = 'Press Ctrl+C to return to the main menu.';

    /**
     * @var array<string, string>
     */
    private const array SECTIONS = [
        'quality' => '1 - Code Quality',
        'configuration' => '2 - Configuration',
        'deployment' => '3 - Deployment',
        'versioning' => '4 - Versioning',
        'exit' => '5 - Exit',
    ];

    /**
     * @var array<string, string>
     */
    private const array VERSIONING_WORKFLOWS = [
        'commit' => '1 - New Git commit',
        'diff:html' => '2 - View Git diff',
        'release:create' => '3 - GitHub releases',
        'readme:update' => '4 - Update README header',
        'push' => '5 - Push pending Git commits',
    ];

    /**
     * @var array<string, string>
     */
    private const array CONFIGURATION_WORKFLOWS = [
        'config:publish' => '1 - Publish configuration files',
        'ssh:key' => '2 - SSH private key',
        'ssh:public' => '3 - SSH public key',
    ];

    /**
     * @var array<string, string>
     */
    private const array CODE_QUALITY_WORKFLOWS = [
        'quality:fix' => '1 - Fix',
        'quality:check' => '2 - CI Check',
    ];

    /**
     * @var array<string, string>
     */
    private const array DEPLOYMENT_WORKFLOWS = [
        'deploy' => '1 - Deploy the project with Deployer',
        'deploy:unlock' => '2 - Unlock a failed deployment',
        'deploy:run' => '3 - Choose a Deployer task',
    ];

    /**
     * Execute the console command.
     */
    public function handle(MaintainerBanner $banner): int
    {
        if (! $this->input->isInteractive()) {
            $this->components->error('The maintainer command requires interactive input. Run release:create for a GitHub release or config:publish to publish configuration files.');

            return self::FAILURE;
        }

        $menu = [
            'label' => 'What would you like to manage?',
            'options' => self::SECTIONS,
            'default' => 'quality',
            'scroll' => count(self::SECTIONS),
        ];
        $firstVisit = true;

        while (true) {
            $frames = $this->renderScreen($banner, 'Main Menu', $firstVisit);
            $firstVisit = false;

            $section = $frames === []
                ? select(...$menu)
                : new AnimatedMenuPrompt($frames, ...$menu)->prompt();

            if ($section === 'exit') {
                return self::SUCCESS;
            }

            $exitCode = match ($section) {
                'versioning' => $this->runWorkflowMenu($banner, 'Main Menu › Versioning', 'Choose a versioning workflow', self::VERSIONING_WORKFLOWS),
                'configuration' => $this->runWorkflowMenu($banner, 'Main Menu › Configuration', 'Choose a configuration workflow', self::CONFIGURATION_WORKFLOWS),
                'quality' => $this->runWorkflowMenu($banner, 'Main Menu › Code Quality', 'Choose a code-quality workflow', self::CODE_QUALITY_WORKFLOWS),
                'deployment' => $this->runWorkflowMenu($banner, 'Main Menu › Deployment', 'Choose a deployment workflow', self::DEPLOYMENT_WORKFLOWS),
                default => throw new LogicException('The selected Maintainer section is not supported.'),
            };

            if ($exitCode !== null) {
                return $exitCode;
            }
        }
    }

    /**
     * @param  array<string, string>  $workflows
     */
    private function runWorkflowMenu(
        MaintainerBanner $banner,
        string $breadcrumb,
        string $label,
        array $workflows,
    ): ?int {
        $this->renderScreen($banner, $breadcrumb);
        Prompt::cancelUsing(static fn (): string => self::BACK_SIGNAL);

        try {
            $workflow = select(
                label: $label,
                options: $workflows,
                scroll: count($workflows),
                hint: self::SUBMENU_HINT,
            );
        } finally {
            Prompt::cancelUsing(null);
        }

        throw_unless(is_string($workflow), LogicException::class, 'The selected Maintainer workflow is not supported.');

        return $workflow === self::BACK_SIGNAL
            ? null
            : $this->call($workflow);
    }

    /**
     * @return list<string> Remaining banner frames to play while the menu is active.
     */
    private function renderScreen(MaintainerBanner $banner, string $breadcrumb, bool $firstVisit = false): array
    {
        $cleared = $this->clearTerminalWhenSupported();
        $terminal = Prompt::terminal();
        $animate = $firstVisit && $cleared && $terminal->lines() >= 20
            && defined('STDIN') && stream_isatty(STDIN)
            && function_exists('stream_select') && function_exists('shell_exec')
            && ! SelectPrompt::shouldFallback() && Prompt::theme() === 'default'
            && getenv('NO_COLOR') === false && getenv('CI') === false;

        $frames = $banner->frames($terminal->cols() - 2, $this->output->isDecorated(), $animate);
        note(array_shift($frames));
        note($breadcrumb, 'info');

        return $frames;
    }

    private function clearTerminalWhenSupported(): bool
    {
        if (! $this->output->isDecorated() || ! Prompt::terminal()->isOutputTty($this->output->getOutput()) || getenv('TERM') === 'dumb') {
            return false;
        }

        if (PHP_OS_FAMILY === 'Windows' && ! sapi_windows_vt100_support(STDOUT)) {
            return false;
        }

        try {
            clear();

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
