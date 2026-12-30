<?php

namespace App\Domains\Accounts\Console;

use App\Domains\Accounts\Application\MfaService;
use App\Domains\Accounts\Models\User;
use Illuminate\Console\Command;

/**
 * Break-glass CLI reset: disables TOTP, wipes recovery codes and deletes
 * every registered passkey for the given staff user.
 */
class ResetUserMfa extends Command
{
    protected $signature = 'mfa:reset
        {email : Email address of the staff user}
        {--force : Skip confirmation prompt}';

    protected $description = 'Reset all MFA methods (TOTP, recovery codes, and passkeys) for a staff account.';

    public function handle(MfaService $mfa): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if ($user === null) {
            $this->components->error("User [{$email}] was not found.");

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm("Reset ALL MFA methods (TOTP, recovery codes, passkeys) for {$user->email}?")) {
            $this->components->info('Cancelled.');

            return self::SUCCESS;
        }

        $mfa->resetAllMfa($user);

        $this->components->info("All MFA methods have been reset for {$user->email}.");

        return self::SUCCESS;
    }
}
