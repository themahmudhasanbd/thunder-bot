<?php

namespace Database\Seeders;

use App\Models\ProductSource;
use App\Models\Workspace;
use Illuminate\Database\Seeder;

/**
 * Seed a neutral demo workspace with a manually managed catalog.
 *
 * This is the DEFAULT seed: no client is hardcoded, no real Page token,
 * no external API dependency. Real client pages are connected later via
 * the dashboard (Facebook OAuth onboarding); client data lives in the DB.
 */
class ThunderBotSeeder extends Seeder
{
    public function run(): void
    {
        $workspace = Workspace::firstOrCreate(
            ['slug' => 'demo-store'],
            ['name' => 'Demo Store']
        );

        ProductSource::updateOrCreate(
            ['workspace_id' => $workspace->id, 'type' => 'manual'],
            [
                'name' => 'Demo Catalog',
                'config' => [
                    'catalog' => [
                        [
                            'id' => 'demo-1',
                            'name' => 'Demo Backpack',
                            'price' => 1499,
                            'original_price' => 1999,
                            'currency' => '৳',
                            'description' => 'A sturdy everyday backpack with padded laptop sleeve.',
                            'category' => 'Bags',
                            'brand' => 'Demo',
                            'image_url' => null,
                            'stock' => 25,
                        ],
                        [
                            'id' => 'demo-2',
                            'name' => 'Demo Ceramic Mug',
                            'price' => 349,
                            'original_price' => null,
                            'currency' => '৳',
                            'description' => 'Hand-glazed ceramic mug, 350ml.',
                            'category' => 'Home',
                            'brand' => 'Demo',
                            'image_url' => null,
                            'stock' => 100,
                        ],
                        [
                            'id' => 'demo-3',
                            'name' => 'Demo Wireless Earbuds',
                            'price' => 2499,
                            'original_price' => 2999,
                            'currency' => '৳',
                            'description' => 'Bluetooth 5.3 earbuds with charging case.',
                            'category' => 'Electronics',
                            'brand' => 'Demo',
                            'image_url' => null,
                            'stock' => 40,
                        ],
                    ],
                ],
                'bot_persona' => 'You are Thunder Bot for Demo Store — a warm, friendly neighborhood shop assistant. '
                    .'Concise and helpful, never pushy. You help customers discover products, answer price and '
                    .'availability questions honestly, place cash-on-delivery orders, and track orders.',
                'knowledge_base' => [
                    [
                        'q' => 'Do you offer cash on delivery?',
                        'a' => 'Yes — cash on delivery (COD) is available on all orders.',
                    ],
                    [
                        'q' => 'How long does delivery take?',
                        'a' => 'Orders are typically delivered within 2-4 working days.',
                    ],
                    [
                        'q' => 'What is your return or exchange policy?',
                        'a' => '7-day easy exchange for unused items in original packaging.',
                    ],
                ],
            ]
        );

        $this->command->info('Thunder Bot seeded: Demo Store workspace + manual demo catalog (no client hardcoded).');
    }
}
