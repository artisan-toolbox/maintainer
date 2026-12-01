<?php

namespace App\Support\Ai;

final readonly class ReleaseDiffContext
{
    /**
     * @param  list<string>  $chunks
     * @param  list<list<string>>  $paths  File paths in each chunk, including continuations of a large file.
     * @param  list<string>  $omittedFiles
     * @param  list<bool>  $groups  Group classification for each chunk.
     */
    public function __construct(
        public array $chunks,
        public array $omittedFiles,
        public bool $truncated,
        public bool $hasAnalyzableChanges,
        public array $paths,
        public array $groups,
    ) {}
}
