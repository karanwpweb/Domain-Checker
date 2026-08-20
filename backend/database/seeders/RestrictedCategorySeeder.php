<?php

namespace Database\Seeders;

use App\Models\RestrictedCategory;
use Illuminate\Database\Seeder;

/**
 * Default categories + seed keywords from task(20260819-055811).md §2/§11/§30.
 * These are a starting point for the rules-layer of the detection cascade
 * (PLAN.md §3, stage 1) — expected to grow as real batches surface false negatives.
 */
class RestrictedCategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            'casino' => [
                'label' => 'Casino',
                'keywords' => ['casino', 'slots', 'slot machine', 'roulette', 'blackjack', 'baccarat'],
            ],
            'gambling' => [
                'label' => 'Gambling',
                'keywords' => ['gambling', 'wagering', 'bookmaker', 'lottery'],
            ],
            'betting' => [
                'label' => 'Betting',
                'keywords' => ['betting', 'sportsbook', 'odds comparison', 'bet now'],
            ],
            'crypto' => [
                'label' => 'Crypto',
                'keywords' => ['cryptocurrency', 'bitcoin', 'web3', 'nft', 'defi', 'altcoin', 'crypto mining'],
            ],
            'pornography' => [
                'label' => 'Pornography',
                'keywords' => ['porn', 'xxx', 'nsfw'],
            ],
            'adult' => [
                'label' => 'Adult Content',
                'keywords' => ['escort', 'cam girls', 'hookup', 'adult dating'],
            ],
        ];

        foreach ($categories as $slug => $data) {
            $category = RestrictedCategory::firstOrCreate(
                ['slug' => $slug],
                ['label' => $data['label'], 'enabled' => true],
            );

            foreach ($data['keywords'] as $term) {
                $category->keywords()->firstOrCreate(['term' => $term, 'type' => 'keyword']);
            }
        }
    }
}
