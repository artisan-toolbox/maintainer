<?php

namespace App\Support;

use Laravel\Prompts\SelectPrompt;
use Laravel\Prompts\Support\Result;
use Laravel\Prompts\Themes\Default\SelectPromptRenderer;
use Override;

use function Laravel\Prompts\select;

final class AnimatedMenuPrompt extends SelectPrompt
{
    private const int FRAME_NANOSECONDS = 95_000_000;

    /**
     * @param  list<string>  $frames
     * @param  array<string, string>  $options
     */
    public function __construct(
        private readonly array $frames,
        string $label,
        array $options,
        string $default,
        int $scroll,
    ) {
        parent::__construct($label, $options, $default, $scroll);
    }

    #[Override]
    protected function getRenderer(): callable
    {
        return new SelectPromptRenderer($this);
    }

    #[Override]
    public function fallback(): mixed
    {
        return select($this->label, $this->options, $this->default, $this->scroll);
    }

    #[Override]
    public function runLoop(callable $callable): mixed
    {
        $terminal = self::terminal();
        $size = $terminal->lines().' '.$terminal->cols();
        $deadline = hrtime(true);

        foreach ($this->frames as $frame) {
            $deadline += self::FRAME_NANOSECONDS;

            while (($remaining = $deadline - hrtime(true)) > 0) {
                $read = [STDIN];
                $write = $except = null;
                $ready = @stream_select($read, $write, $except, 0, (int) ceil($remaining / 1000));

                if ($ready === false) {
                    return parent::runLoop($callable);
                }

                if ($ready === 0) {
                    break;
                }

                $key = $terminal->read();
                if ($key !== '' && ($result = $callable($key)) instanceof Result) {
                    return $result->value;
                }
            }

            // Symfony pins COLUMNS and LINES at startup. Stop drawing if the live TTY changes.
            if (trim((string) @shell_exec('stty size 2>/dev/null')) !== $size) {
                break;
            }

            // Preserve the menu cursor and clear only the rows occupied by the header.
            $header = str_replace(PHP_EOL, "\e[K\r\n ", $frame);
            self::writeDirectly("\e7\e[H ".$header."\e[K\e8");
        }

        return parent::runLoop($callable);
    }
}
