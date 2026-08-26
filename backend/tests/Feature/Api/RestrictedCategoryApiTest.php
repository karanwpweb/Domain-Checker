<?php

namespace Tests\Feature\Api;

use App\Models\RestrictedCategory;
use App\Models\User;
use App\Services\ContentAnalysis\CategoryRulesRepository;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestrictedCategoryApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin, 'sanctum');
    }

    public function test_a_category_can_be_created_edited_and_removed(): void
    {
        $create = $this->postJson('/api/restricted-categories', ['label' => 'Payday Loans']);
        $create->assertCreated();

        $category = RestrictedCategory::query()->where('slug', 'payday_loans')->firstOrFail();
        $this->assertTrue($category->enabled);

        $this->patchJson("/api/restricted-categories/{$category->id}", ['enabled' => false])->assertOk();
        $this->assertFalse($category->fresh()->enabled);

        $this->deleteJson("/api/restricted-categories/{$category->id}")->assertOk();
        $this->assertNull(RestrictedCategory::query()->find($category->id));
    }

    public function test_duplicate_categories_are_rejected(): void
    {
        $this->postJson('/api/restricted-categories', ['label' => 'Payday Loans'])->assertCreated();
        $this->postJson('/api/restricted-categories', ['label' => 'payday loans'])->assertUnprocessable();
    }

    /**
     * The point of the feature: a missed casino domain is usually a missing term, so the
     * team must be able to add one and have the next check use it without a deploy.
     */
    public function test_a_new_term_is_picked_up_by_the_detection_rules(): void
    {
        $category = RestrictedCategory::create([
            'slug' => 'casino', 'label' => 'Casino', 'enabled' => true,
        ]);

        $this->postJson("/api/restricted-categories/{$category->id}/terms", [
            'term' => 'sportsbook',
            'type' => 'keyword',
        ])->assertCreated();

        $rules = app(CategoryRulesRepository::class)->enabledCategories();
        $casino = collect($rules)->firstWhere('slug', 'casino');

        $this->assertContains('sportsbook', $casino->keywords);
    }

    public function test_each_term_type_lands_in_its_own_bucket(): void
    {
        $category = RestrictedCategory::create([
            'slug' => 'casino', 'label' => 'Casino', 'enabled' => true,
        ]);

        foreach ([
            ['free spins bonus', 'phrase'],
            ['/casino/', 'url_pattern'],
            ['regulation', 'exclusion'],
        ] as [$term, $type]) {
            $this->postJson("/api/restricted-categories/{$category->id}/terms", [
                'term' => $term, 'type' => $type,
            ])->assertCreated();
        }

        $casino = collect(app(CategoryRulesRepository::class)->enabledCategories())
            ->firstWhere('slug', 'casino');

        $this->assertContains('free spins bonus', $casino->phrases);
        $this->assertContains('/casino/', $casino->urlPatterns);
        $this->assertContains('regulation', $casino->exclusions);
    }

    public function test_duplicate_terms_are_rejected_and_terms_can_be_removed(): void
    {
        $category = RestrictedCategory::create([
            'slug' => 'casino', 'label' => 'Casino', 'enabled' => true,
        ]);

        $this->postJson("/api/restricted-categories/{$category->id}/terms", ['term' => 'baccarat'])->assertCreated();
        $this->postJson("/api/restricted-categories/{$category->id}/terms", ['term' => 'BACCARAT'])->assertUnprocessable();

        $termId = $category->keywords()->firstOrFail()->id;
        $this->deleteJson("/api/restricted-terms/{$termId}")->assertOk();
        $this->assertSame(0, $category->keywords()->count());
    }

    public function test_an_unknown_term_type_is_rejected(): void
    {
        $category = RestrictedCategory::create([
            'slug' => 'casino', 'label' => 'Casino', 'enabled' => true,
        ]);

        $this->postJson("/api/restricted-categories/{$category->id}/terms", [
            'term' => 'x', 'type' => 'not_a_type',
        ])->assertUnprocessable();
    }

    public function test_non_admins_cannot_change_categories(): void
    {
        $member = User::factory()->create();
        $member->assignRole('SEO Team Member');
        $this->actingAs($member, 'sanctum');

        $this->postJson('/api/restricted-categories', ['label' => 'Payday Loans'])->assertForbidden();
    }
}
