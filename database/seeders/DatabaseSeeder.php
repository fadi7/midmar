<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed only fictional example data. Real signers, board members and
     * directory entries belong to each deployment, not to this repository.
     * Create the first real account with: php artisan archive:create-employee
     */
    public function run(): void
    {
        $this->call(ExampleSignersSeeder::class);

        // Optional fictional directory entries:
        // $this->call(ExampleDirectorySeeder::class);
    }
}
