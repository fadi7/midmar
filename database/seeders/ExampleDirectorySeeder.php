<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Fictional example organizations for trying the directory.
 * No logos are bundled: upload each organization's logo through the UI
 * (uploaded logos live in private storage, not in this repository).
 * Safe to run more than once.
 *
 * php artisan db:seed --class=ExampleDirectorySeeder
 */
class ExampleDirectorySeeder extends Seeder
{
    private const MEMBERS = ['اتحاد مثال أول', 'اتحاد مثال ثانٍ'];

    private const PARTNERS = ['جهة شريكة مثال أولى', 'جهة شريكة مثال ثانية'];

    public function run(): void
    {
        DB::transaction(function () {
            $this->seedGroup('اتحاد عضو', self::MEMBERS);
            $this->seedGroup('شريك', self::PARTNERS);
        });
    }

    private function seedGroup(string $tagName, array $organizations): void
    {
        $tagId = DB::table('organization_tags')->where('name', $tagName)->value('id')
            ?? DB::table('organization_tags')->insertGetId(['name' => $tagName]);

        foreach ($organizations as $name) {
            $organizationId = DB::table('organizations')->where('name', $name)->value('id')
                ?? DB::table('organizations')->insertGetId(['name' => $name, 'logo_path' => null]);
            DB::table('organization_tag_assignments')->insertOrIgnore(['organization_id' => $organizationId, 'tag_id' => $tagId]);
        }
    }
}
