<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Fictional example signers so a fresh install has something to try.
 * Replace them with your organization's real signers in the admin UI;
 * never commit real people's names as seed data.
 * Safe to run again: matched by name.
 */
class ExampleSignersSeeder extends Seeder
{
    private const SIGNERS = [
        ['name' => 'اسم مثال أول', 'title' => 'الأمين العام'],
        ['name' => 'اسم مثال ثانٍ', 'title' => 'رئيس المنظمة'],
    ];

    public function run(): void
    {
        foreach (self::SIGNERS as $signer) {
            DB::table('signers')->updateOrInsert(['name' => $signer['name']], ['title' => $signer['title'], 'active' => true]);
        }
    }
}
