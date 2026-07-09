<?php

namespace Database\Seeders;

use App\Models\SystemSetting;
use Illuminate\Database\Seeder;

class SystemSettingSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $settings = [
            'daily_lead_count_target' => '2',
            'staff_password_change_limit' => '3',
            'points_for_target_achievement' => '2',
            'points_for_half_achievement' => '0.5',
            'minus_points_for_no_leads' => '-1',
        ];

        foreach ($settings as $key => $value) {
            SystemSetting::firstOrCreate(
                ['key' => $key],
                ['value' => $value]
            );
        }

    }
}
