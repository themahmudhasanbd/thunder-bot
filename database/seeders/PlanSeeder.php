<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'name' => 'Free',
                'slug' => 'free',
                'description' => 'Try Thunder Bot with a small catalog and limited monthly usage.',
                'price_monthly' => 0,
                'currency' => 'BDT',
                'limits' => [
                    'messages_per_month' => 100,
                    'conversations_per_month' => 30,
                    'ai_tokens_per_month' => 50000,
                    'max_products' => 20,
                    'max_pages' => 1,
                ],
                'is_active' => true,
                'sort_order' => 0,
            ],
            [
                'name' => 'Basic',
                'slug' => 'basic',
                'description' => 'For growing shops: more conversations, products and AI usage.',
                'price_monthly' => 499,
                'currency' => 'BDT',
                'limits' => [
                    'messages_per_month' => 2000,
                    'conversations_per_month' => 500,
                    'ai_tokens_per_month' => 1000000,
                    'max_products' => 200,
                    'max_pages' => 3,
                ],
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'name' => 'Pro',
                'slug' => 'pro',
                'description' => 'For high-volume stores: generous limits across the board.',
                'price_monthly' => 1499,
                'currency' => 'BDT',
                'limits' => [
                    'messages_per_month' => 10000,
                    'conversations_per_month' => 2000,
                    'ai_tokens_per_month' => 5000000,
                    'max_products' => 1000,
                    'max_pages' => 10,
                ],
                'is_active' => true,
                'sort_order' => 2,
            ],
        ];

        foreach ($plans as $plan) {
            Plan::updateOrCreate(['slug' => $plan['slug']], $plan);
        }
    }
}
