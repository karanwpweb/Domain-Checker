<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RestrictedCategory;
use App\Models\RestrictedKeyword;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Full management of restricted categories and their match terms (spec §11: add, edit,
 * remove, enable/disable a category; add keywords, phrases, aliases and exclusions).
 *
 * These are the highest-leverage settings in the tool — a missed casino domain is usually
 * a missing term — so they are editable at runtime rather than living in a seeder.
 */
class RestrictedCategoryController extends Controller
{
    /** Match strategies a term can use. */
    private const TERM_TYPES = ['keyword', 'phrase', 'url_pattern', 'exclusion'];

    public function index()
    {
        return response()->json(['data' => $this->payload()]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'enabled' => ['sometimes', 'boolean'],
        ]);

        $slug = Str::slug($validated['label'], '_');

        if ($slug === '' || RestrictedCategory::query()->where('slug', $slug)->exists()) {
            return response()->json([
                'message' => $slug === ''
                    ? 'That label does not produce a usable identifier.'
                    : 'A category with that name already exists.',
            ], 422);
        }

        RestrictedCategory::create([
            'slug' => $slug,
            'label' => $validated['label'],
            'enabled' => $validated['enabled'] ?? true,
        ]);

        return response()->json(['data' => $this->payload()], 201);
    }

    public function update(Request $request, RestrictedCategory $restrictedCategory)
    {
        $validated = $request->validate([
            'label' => ['sometimes', 'string', 'max:120'],
            'enabled' => ['sometimes', 'boolean'],
        ]);

        // The slug is deliberately immutable: past verdicts recorded it as the reason a
        // domain was rejected, and renaming it would rewrite that history.
        $restrictedCategory->update($validated);

        return response()->json(['data' => $this->payload()]);
    }

    public function destroy(RestrictedCategory $restrictedCategory)
    {
        $restrictedCategory->keywords()->delete();
        $restrictedCategory->delete();

        return response()->json(['data' => $this->payload()]);
    }

    public function storeKeyword(Request $request, RestrictedCategory $restrictedCategory)
    {
        $validated = $request->validate([
            'term' => ['required', 'string', 'max:190'],
            'type' => ['sometimes', Rule::in(self::TERM_TYPES)],
        ]);

        $term = trim($validated['term']);
        $type = $validated['type'] ?? 'keyword';

        $exists = $restrictedCategory->keywords()
            ->whereRaw('lower(term) = ?', [mb_strtolower($term)])
            ->where('type', $type)
            ->exists();

        if ($exists) {
            return response()->json(['message' => 'That term is already on this category.'], 422);
        }

        $restrictedCategory->keywords()->create(['term' => $term, 'type' => $type]);

        return response()->json(['data' => $this->payload()], 201);
    }

    public function destroyKeyword(RestrictedKeyword $restrictedKeyword)
    {
        $restrictedKeyword->delete();

        return response()->json(['data' => $this->payload()]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function payload(): array
    {
        return RestrictedCategory::query()
            ->with('keywords')
            ->orderBy('label')
            ->get()
            ->map(fn (RestrictedCategory $category) => [
                'id' => $category->id,
                'slug' => $category->slug,
                'label' => $category->label,
                'enabled' => (bool) $category->enabled,
                'terms' => $category->keywords
                    ->sortBy([['type', 'asc'], ['term', 'asc']])
                    ->values()
                    ->map(fn (RestrictedKeyword $k) => [
                        'id' => $k->id,
                        'term' => $k->term,
                        'type' => $k->type,
                    ])->all(),
            ])->all();
    }
}
