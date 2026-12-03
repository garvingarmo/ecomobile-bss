<?php

namespace App\Console\Commands;

use App\Models\Channel;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Creates (or gives a new secret to) a channel that may call the BSS API.
 *
 * The secret is written to a file readable only by the current user, never printed, so it does not end up in a
 * terminal history or a pasted output. The owner moves it into the calling system's secret store and deletes the file.
 */
class ChannelCreate extends Command
{
    protected $signature = 'channel:create {code : portal, myaccount, activate, ...} {name} {--rotate : new secret for an existing channel} {--out= : file for the secret}';

    protected $description = 'Create a channel for the BSS API, or rotate its secret';

    public function handle(): int
    {
        $code = strtolower((string) $this->argument('code'));
        if (! preg_match('/^[a-z][a-z0-9_-]{1,29}$/', $code)) {
            $this->error('Code: 2-30 letters, digits, _ or -, starting with a letter.');

            return self::FAILURE;
        }

        $channel = Channel::where('code', $code)->first();
        if ($channel && ! $this->option('rotate')) {
            $this->error("Channel {$code} exists. Use --rotate for a new secret.");

            return self::FAILURE;
        }

        $secret = Str::random(64);
        $channel ??= new Channel(['code' => $code, 'key_id' => 'bss_'.Str::lower(Str::random(24))]);
        $channel->fill(['name' => (string) $this->argument('name'), 'secret' => $secret, 'active' => true])->save();

        $out = (string) ($this->option('out') ?: storage_path("app/private/channel-{$code}.secret"));
        @mkdir(dirname($out), 0700, true);
        $old = umask(0077);
        file_put_contents($out, "BSS_KEY_ID={$channel->key_id}\nBSS_SECRET={$secret}\n");
        umask($old);
        chmod($out, 0600);

        $this->info("Channel {$code}: key ID {$channel->key_id}.");
        $this->line("Key ID and secret written to {$out} (mode 600). Move them to the calling system's secret store, then delete the file.");

        return self::SUCCESS;
    }
}
