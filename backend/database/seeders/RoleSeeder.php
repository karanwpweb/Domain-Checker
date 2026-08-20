<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

/**
 * Roles from task(20260819-055811).md §22. Permission granularity (e.g. per-action
 * gates within a role) is deliberately not modeled yet — add abilities to these
 * roles via Spatie's permission tables once the API endpoints exist to gate.
 */
class RoleSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['Admin', 'SEO Team Member', 'Viewer'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }
}
