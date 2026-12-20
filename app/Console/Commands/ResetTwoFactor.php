<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\UserSessions;
use Illuminate\Console\Command;

/** For an admin who lost their phone: clears Google Authenticator so they set it up again at next sign-in. */
class ResetTwoFactor extends Command
{
    protected $signature = 'archive:reset-two-factor {email : Email of the account}';

    protected $description = 'Clear an account\'s Google Authenticator setup and sign it out everywhere';

    public function handle(): int
    {
        $user = User::query()->where('email', $this->argument('email'))->first();
        if ($user === null) {
            $this->error('No account has this email.');

            return self::FAILURE;
        }
        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null])->save();
        UserSessions::endAll($user->id);
        $this->info("Two-factor cleared for {$user->email}. They set up Google Authenticator again after signing in.");

        return self::SUCCESS;
    }
}
