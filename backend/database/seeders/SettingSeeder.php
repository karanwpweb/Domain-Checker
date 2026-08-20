<?php

namespace Database\Seeders;

use App\Models\Setting;
use App\Services\Qualification\QualificationThresholds;
use Illuminate\Database\Seeder;

class SettingSeeder extends Seeder
{
    public function run(): void
    {
        Setting::firstOrCreate(
            ['key' => 'qualification_thresholds'],
            ['value' => (new QualificationThresholds)->toArray()],
        );

        Setting::firstOrCreate(
            ['key' => 'cache_duration_days'],
            ['value' => ['content' => 30, 'metrics' => 30]],
        );
    }
}
