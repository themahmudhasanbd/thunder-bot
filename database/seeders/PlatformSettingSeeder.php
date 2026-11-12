<?php

namespace Database\Seeders;

use App\Models\PlatformSetting;
use Illuminate\Database\Seeder;

class PlatformSettingSeeder extends Seeder
{
    public function run(): void
    {
        PlatformSetting::updateOrCreate(
            ['key' => 'billing_payment_instructions'],
            ['value' => [
                'bkash' => '',
                'nagad' => '',
                'rocket' => '',
                'note' => '',
            ]],
        );
    }
}
