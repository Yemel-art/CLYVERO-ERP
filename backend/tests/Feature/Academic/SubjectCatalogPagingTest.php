<?php

declare(strict_types=1);

namespace Tests\Feature\Academic;

use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The class page's "add subject" picker loads the subject catalogue page by
 * page. Every subject, including those named after the letter O, must be
 * reachable through the page/per_page/last_page contract it relies on.
 */
final class SubjectCatalogPagingTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_subject_is_reachable_page_by_page_with_the_class_page_filters(): void
    {
        $this->seed();
        $admin = User::query()->whereHas('role', fn ($query) => $query->where('name', 'administrator'))->firstOrFail();
        Sanctum::actingAs($admin, ['*']);

        $existing = Subject::query()->where('school_id', $admin->school_id)
            ->where('is_active', true)->whereIn('education_system', ['both', 'secondary_general'])->count();

        // 130 subjects spread A..Z, e.g. "T Subject 120" for Technology-like names.
        foreach (range(0, 129) as $i) {
            Subject::query()->create([
                'school_id' => $admin->school_id,
                'name' => chr(65 + intdiv($i, 5)).sprintf(' Subject %03d', $i),
                'code' => sprintf('PG%03d', $i),
                'coefficient' => 1,
                'color' => '#2563EB',
                'education_system' => $i % 2 === 0 ? 'secondary_general' : 'both',
                'is_active' => true,
            ]);
        }
        $expected = $existing + 130;

        $first = $this->getJson('/api/v1/subjects?is_active=true&education_system=secondary_general&per_page=100&page=1')
            ->assertOk();
        $this->assertSame($expected, $first->json('meta.total'));
        $this->assertSame((int) ceil($expected / 100), $first->json('meta.last_page'));
        $this->assertCount(100, $first->json('data'));

        // Follow the pages exactly as the frontend does.
        $names = [];
        for ($page = 1; $page <= $first->json('meta.last_page'); $page++) {
            $response = $this->getJson("/api/v1/subjects?is_active=true&education_system=secondary_general&per_page=100&page={$page}")
                ->assertOk();
            array_push($names, ...array_column($response->json('data'), 'name'));
        }

        $this->assertCount($expected, $names);
        $this->assertCount($expected, array_unique($names));
        $this->assertContains('T Subject 095', $names);
        $this->assertContains('Z Subject 129', $names);

        // Without per_page the API still defaults to 50, which is why the old
        // single-request picker stopped around the letter O.
        $this->getJson('/api/v1/subjects?is_active=true')->assertOk()->assertJsonCount(50, 'data');
    }
}
