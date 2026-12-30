<?php

namespace App\Domains\Accounts\Console;

use App\Domains\Accounts\Application\MfaService;
use App\Domains\Accounts\Models\User;
use Illuminate\Console\Command;

/**
 * Issue a single-use break-glass code for an account when both the
 * authenticator device and recovery codes are unavailable.
 */
class GenerateMfaEmergencyCode extends Command
{
    protected $signature = 'mfa:emergency-code
        {email : Email address of the staff user}
        {--minutes=15 : Validity in minutes}';

    protected $description = 'Generate a single-use emergency MFA code for a staff account (MFA stays enabled).';

    public function handle(MfaService $mfa): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if ($user === null) {
            $this->components->error("User [{$email}] was not found.");

            return self::FAILURE;
        }

        $minutes = max(1, (int) $this->option('minutes'));
        $code = $mfa->generateEmergencyCode($user, $minutes);

        $this->components->info("Emergency code for {$user->email} (single-use, valid {$minutes} min):");
        $this->line("  <fg=green;options=bold>{$code}</>");
        $this->components->warn('Enter it in the recovery / emergency code field on the login screen. MFA remains enabled.');

        return self::SUCCESS;
    }
}
