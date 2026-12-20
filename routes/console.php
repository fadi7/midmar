<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

Artisan::command('archive:create-employee {--role=* : admin, approver, clerk or viewer (repeatable)}', function () {
    $first = ! User::query()->exists();
    $roles = array_values(array_unique($this->option('role')));
    if ($first) {
        // The first account always administers the archive.
        $roles = array_values(array_unique(['admin', ...$roles]));
    } elseif ($roles === []) {
        $this->error('Give at least one --role (admin, approver, clerk, viewer) for additional employees.');

        return 1;
    }

    $data = Validator::make([
        'name' => $this->ask('Name'),
        'email' => $this->ask('Email'),
        'password' => $this->secret('Password'),
        'roles' => $roles,
    ], [
        'name' => 'required|string|max:180',
        'email' => 'required|email|max:254|unique:users,email',
        'password' => 'required|string|min:8|max:72',
        'roles' => 'required|array|min:1',
        'roles.*' => ['required', Rule::in(User::ROLES)],
    ])->validate();

    DB::transaction(function () use ($data) {
        $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
        $user->syncRoles($data['roles']);
    });
    $this->info('Employee account created with roles: '.implode(', ', $data['roles']).'.');

    return 0;
})->purpose('Create an archive employee account (the first one is an admin)');

Schedule::command('archive:deadline-alerts')->dailyAt('07:00')->timezone('Asia/Dubai');
