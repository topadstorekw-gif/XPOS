<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class LicenseKeygen extends Command
{
    protected $signature = 'license:keygen {--force : Overwrite an existing key in .env}';

    protected $description = 'Generate the Ed25519 key pair used to sign license answers';

    public function handle(): int
    {
        if (config('license.private_key') && ! $this->option('force')) {
            $this->error('A key already exists. Rotating it breaks every installed client. Use --force if you really mean it.');

            return self::FAILURE;
        }

        $pair = sodium_crypto_sign_keypair();
        $secret = base64_encode(sodium_crypto_sign_secretkey($pair));
        $public = base64_encode(sodium_crypto_sign_publickey($pair));

        $env = base_path('.env');
        $content = file_exists($env) ? file_get_contents($env) : '';
        foreach (['LICENSE_PRIVATE_KEY' => $secret, 'LICENSE_PUBLIC_KEY' => $public] as $k => $v) {
            $content = preg_match("/^{$k}=.*$/m", $content)
                ? preg_replace("/^{$k}=.*$/m", "{$k}={$v}", $content)
                : rtrim($content)."\n{$k}={$v}\n";
        }
        file_put_contents($env, $content);

        $this->info('Keys written to .env');
        $this->line('PUBLIC KEY (put it in the client build: XPOS_LICENSE_PUBLIC_KEY / scripts/build-encrypted.sh):');
        $this->line($public);
        $this->warn('Never share LICENSE_PRIVATE_KEY. Back it up safely.');

        return self::SUCCESS;
    }
}
