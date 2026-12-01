<?php

namespace App\Commands\Configuration;

use ArtisanToolbox\Maintainer\Ssh\MaintainerSshKeys;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

#[Signature('ssh:public {--raw : Print only the SSH public key line}')]
#[Description('Derive and print the Maintainer SSH Ed25519 public key')]
final class SshPublicKeyCommand extends Command
{
    public function handle(MaintainerSshKeys $keys): int
    {
        try {
            $publicKey = $keys->publicKey();
        } catch (RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $publicKey = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $publicKey) ?? $publicKey;
        if (! $this->option('raw')) {
            $this->output->writeln('# Maintainer deployer key');
        }

        $this->output->writeln($publicKey, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
