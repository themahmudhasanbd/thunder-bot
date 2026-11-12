<?php

namespace App\Console\Commands;

use App\Models\Page;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ConfigureMessengerProfile extends Command
{
    protected $signature = 'thunderbot:messenger-profile
        {page : Page database ID or Meta page_id}
        {--show : Show the current Messenger profile without changing it}
        {--defaults : Push the default Thunder Bot profile (Get Started + ice breakers + menu)}
        {--ice-breakers= : JSON array of ice breaker questions, max 4}
        {--menu= : JSON array of menu items, e.g. \'[{"title":"Shop","payload":"browse"}]\' (max 3)}';

    protected $description = "Read or configure a Page's Messenger profile (Get Started button, ice breakers, persistent menu)";

    public function handle(): int
    {
        $arg = (string) $this->argument('page');
        // Page::find() with a non-UUID argument throws on Postgres, so only
        // try the DB id when the argument actually looks like a UUID.
        $page = Str::isUuid($arg) ? Page::find($arg) : null;
        $page ??= Page::where('page_id', $arg)->first();

        if (! $page) {
            $this->error('Page not found.');

            return self::FAILURE;
        }

        $client = $page->messengerClient();
        $wantsShow = (bool) $this->option('show');
        $hasChanges = (bool) $this->option('defaults')
            || $this->option('ice-breakers') !== null
            || $this->option('menu') !== null;

        if ($wantsShow || ! $hasChanges) {
            try {
                $profile = $client->getMessengerProfile();
            } catch (\Throwable $e) {
                $this->error('Could not read profile: '.$e->getMessage());

                return self::FAILURE;
            }

            $this->info('Get Started: '.(isset($profile['get_started']) ? 'yes' : 'no'));
            foreach ($profile['ice_breakers'] ?? [] as $i => $action) {
                $this->info('Ice breaker '.($i + 1).': '.($action['question'] ?? '?').' -> '.($action['payload'] ?? '?'));
            }
            foreach ($profile['persistent_menu'][0]['call_to_actions'] ?? [] as $i => $action) {
                $this->info('Menu '.($i + 1).': '.($action['title'] ?? '?').' -> '.($action['payload'] ?? '?'));
            }

            return self::SUCCESS;
        }

        if ($this->option('defaults')) {
            $payload = [
                'ice_breakers' => [
                    ['question' => 'Shop products', 'payload' => 'browse'],
                    ['question' => 'Track my order', 'payload' => 'track_order'],
                    ['question' => 'Talk to a human', 'payload' => 'human_handoff'],
                ],
                'persistent_menu' => [
                    ['title' => 'Shop', 'payload' => 'browse'],
                    ['title' => 'Track order', 'payload' => 'track_order'],
                    ['title' => 'Talk to human', 'payload' => 'human_handoff'],
                ],
            ];
        } else {
            $payload = [];
            $breakersJson = $this->option('ice-breakers');
            if ($breakersJson !== null) {
                $breakers = json_decode($breakersJson, true);
                if (! is_array($breakers)) {
                    $this->error('Invalid --ice-breakers JSON.');

                    return self::FAILURE;
                }
                $payload['ice_breakers'] = $breakers;
            }
            $menuJson = $this->option('menu');
            if ($menuJson !== null) {
                $menu = json_decode($menuJson, true);
                if (! is_array($menu)) {
                    $this->error('Invalid --menu JSON.');

                    return self::FAILURE;
                }
                $payload['persistent_menu'] = $menu;
            }
        }

        try {
            $client->updateMessengerProfile($payload);
        } catch (\Throwable $e) {
            $this->error('Could not update profile: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Messenger profile updated for page '.$page->page_id.'.');

        return self::SUCCESS;
    }
}
