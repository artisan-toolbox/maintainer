<?php

namespace App\Support\Ssh;

use phpseclib3\Common\Functions\Strings;
use phpseclib3\Crypt\EC;
use RuntimeException;
use Symfony\Component\Filesystem\Path;
use Throwable;

final readonly class Ed25519KeyImporter
{
    public function fromFile(string $path): string
    {
        $path = Path::canonicalize($path);
        $contents = is_file($path) ? @file_get_contents($path) : false;
        throw_if($contents === false, RuntimeException::class, 'Unable to read the SSH private key file. Check its path and permissions.');

        $contents = str_replace("\r\n", "\n", trim($contents));
        $invalidKey = 'Use a valid OpenSSH Ed25519 private key without a passphrase.';
        throw_unless(
            preg_match('/\A-----BEGIN OPENSSH PRIVATE KEY-----\n([A-Za-z0-9+\/=\n]+)\n-----END OPENSSH PRIVATE KEY-----\z/', $contents, $matches) === 1,
            RuntimeException::class,
            $invalidKey,
        );

        $decoded = base64_decode($matches[1], strict: true);
        $unencryptedHeader = "openssh-key-v1\0".Strings::packSSH2('sss', 'none', 'none', '');
        throw_unless($decoded !== false && str_starts_with($decoded, $unencryptedHeader), RuntimeException::class, $invalidKey);

        try {
            $key = EC::loadPrivateKeyFormat('OpenSSH', $contents);
        } catch (Throwable) {
            throw new RuntimeException($invalidKey);
        }

        throw_unless($key instanceof EC\PrivateKey && $key->getCurve() === 'Ed25519', RuntimeException::class, $invalidKey);

        return $contents."\n";
    }
}
