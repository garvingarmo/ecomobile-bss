<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Staff\TrustedDevices;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Creates a staff account for the BSS staff site, or gives an existing one a new temporary password / new two-factor.
 *
 * The temporary password is written to a file readable only by the current user, never printed. At first sign-in the
 * staff member sets up two-factor and must choose a new password.
 */
class StaffCreate extends Command
{
    protected $signature = 'staff:create {email} {name?} {--role=csr : admin, csr_manager, csr or inventory} {--set-role : change the role of an existing account to --role}
        {--reset-password : new temporary password for an existing account}
        {--reset-2fa : the account must set up two-factor again}
        {--disable : switch the account off} {--enable : switch it back on}
        {--out= : file for the temporary password}';

    protected $description = 'Create or manage a BSS staff account (password written to a private file)';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Not an email address.');

            return self::FAILURE;
        }

        $role = (string) $this->option('role');
        if (! in_array($role, User::ROLES, true)) {
            $this->error('Role: '.implode(', ', User::ROLES).'.');

            return self::FAILURE;
        }

        $user = User::where('email', $email)->first();

        if ($user === null && ($this->option('disable') || $this->option('enable') || $this->option('reset-password') || $this->option('reset-2fa'))) {
            $this->error("No account with the email {$email}.");

            return self::FAILURE;
        }

        if ($user !== null && ($this->option('disable') || $this->option('enable'))) {
            $user->forceFill(['active' => (bool) $this->option('enable')])->save();
            if (! $user->active) {
                app(TrustedDevices::class)->forgetAll($user);
            }
            $this->info("{$email}: ".($user->active ? 'switched on' : 'switched off').'.');

            return self::SUCCESS;
        }

        if ($user !== null && $this->option('set-role')) {
            $user->forceFill(['role' => $role])->save();
            $this->info("{$email}: role is now ".(User::ROLE_LABELS[$role] ?? $role).'.');

            return self::SUCCESS;
        }

        if ($user !== null && $this->option('reset-2fa')) {
            $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
            app(TrustedDevices::class)->forgetAll($user);
            $this->info("{$email}: two-factor will be set up again at the next sign-in.");
            if (! $this->option('reset-password')) {
                return self::SUCCESS;
            }
        }

        if ($user !== null && ! $this->option('reset-password')) {
            $this->error("{$email} exists. Use --set-role, --reset-password, --reset-2fa, --disable or --enable.");

            return self::FAILURE;
        }

        $password = Str::password(20);

        if ($user === null) {
            if (! $this->argument('name')) {
                $this->error('Give the person\'s name for a new account.');

                return self::FAILURE;
            }
            $user = User::create(['email' => $email, 'name' => (string) $this->argument('name'), 'password' => $password,
                'role' => $role, 'active' => true, 'must_change_password' => true]);
            $this->info("Created {$email} ({$role}).");
        } else {
            $user->forceFill(['password' => $password, 'must_change_password' => true])->save();
            app(TrustedDevices::class)->forgetAll($user);
            $this->info("{$email}: new temporary password.");
        }

        $out = (string) ($this->option('out') ?: storage_path('app/private/staff-'.Str::slug($email).'.password'));
        @mkdir(dirname($out), 0700, true);
        $old = umask(0077);
        file_put_contents($out, $password."\n");
        umask($old);
        chmod($out, 0600);

        $this->line("Temporary password written to {$out} (mode 600). Give it to the person privately, then delete the file.");
        $this->line('At first sign-in they set up two-factor (authenticator app) and choose a new password.');

        return self::SUCCESS;
    }
}
