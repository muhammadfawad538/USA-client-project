<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates a view-only account for someone reviewing the platform.
 *
 * A command rather than a screen because these are made rarely and by whoever has
 * server access, and because handing out a generated password beats letting someone
 * choose a weak one for an account that can see every supplier and every order.
 */
class CreateViewerAccount extends Command
{
    protected $signature = 'admin:create-viewer
                            {email : The reviewer\'s email address}
                            {--name= : Display name, defaults to the part before the @}
                            {--reset : Reissue the password if the account already exists}';

    protected $description = 'Create a view-only admin account for client review';

    public function handle(): int
    {
        $email = strtolower(trim($this->argument('email')));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('That is not a valid email address.');

            return self::FAILURE;
        }

        $existing = User::where('email', $email)->first();

        if ($existing && ! $this->option('reset')) {
            $this->warn(sprintf(
                'An account already exists for %s with %s. Use --reset to reissue its password.',
                $email,
                $existing->accessLabel()
            ));

            return self::FAILURE;
        }

        // Generated rather than prompted. This account can see every supplier
        // balance and every order, so it should not be behind a password someone
        // picked in a hurry.
        $password = Str::password(20, symbols: false);

        $user = User::updateOrCreate(
            ['email' => $email],
            [
                'name'     => $this->option('name') ?: Str::title(Str::before($email, '@')),
                'password' => Hash::make($password),
                'role'     => User::ROLE_VIEWER,
            ]
        );

        $this->newLine();
        $this->info($existing ? 'Password reissued.' : 'View-only account created.');
        $this->table(['Field', 'Value'], [
            ['Login', route('admin.login')],
            ['Email', $user->email],
            ['Password', $password],
            ['Access', $user->accessLabel()],
        ]);

        $this->warn('The password is shown once. It is stored hashed and cannot be recovered.');
        $this->line('This account can open every screen and change nothing.');

        return self::SUCCESS;
    }
}
