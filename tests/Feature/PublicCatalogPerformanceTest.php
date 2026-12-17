<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\CategoryController;
use App\Models\Category;
use App\Models\GameType;
use App\Models\Nick;
use App\Models\ServiceOrder;
use App\Models\User;
use App\Services\FrontendClientRegistry;
use App\Support\ApiCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PublicCatalogPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_catalog_counts_available_and_sold_nicks_per_category(): void
    {
        $game = GameType::create(['name' => 'Game', 'sort_order' => 0]);
        $first = $this->category($game, 'First', 'default');
        $second = $this->category($game, 'Second', 'default');
        $legacy = $this->category($game, 'Legacy', null);
        $empty = $this->category($game, 'Empty', 'default');

        foreach (['not_sold', 'not_sold', 'sold', 'pending', 'hide', 'deleted', 'return'] as $status) {
            $this->nick($first, $status);
        }
        foreach (['not_sold', 'sold', 'sold'] as $status) {
            $this->nick($second, $status);
        }
        $this->nick($legacy, 'not_sold');
        $this->nick($legacy, 'sold');

        Cache::flush();
        $categories = $this->catalogCategories();

        $this->assertCounts($categories[$first->id], 2, 1);
        $this->assertCounts($categories[$second->id], 1, 2);
        $this->assertCounts($categories[$legacy->id], 1, 1);
        $this->assertCounts($categories[$empty->id], 0, 0);
    }

    public function test_service_catalog_counts_orders_across_assigned_services_and_shared_categories(): void
    {
        $game = GameType::create(['name' => 'Game', 'sort_order' => 0]);
        $first = $this->category($game, 'First service', 'service');
        $second = $this->category($game, 'Second service', 'service');
        $empty = $this->category($game, 'Empty service', 'service');
        $default = $this->category($game, 'Nick category', 'default');
        $shared = $this->service([$first, $second, $default]);
        $firstOnly = $this->service([$first]);
        $secondOnly = $this->service([$second]);
        $unassigned = $this->service([]);
        $this->service([$empty]);

        foreach (['pending', 'approved', 'completed', 'rejected'] as $status) {
            $this->serviceOrder($shared, $status);
        }
        foreach (['approved', 'completed', 'completed', 'rejected'] as $status) {
            $this->serviceOrder($firstOnly, $status);
        }
        foreach (['pending', 'completed'] as $status) {
            $this->serviceOrder($secondOnly, $status);
        }
        $this->serviceOrder($unassigned, 'pending');
        $this->serviceOrder($unassigned, 'completed');
        // Data for another template must not contribute to the service badges.
        $this->nick($first, 'not_sold');
        $this->nick($first, 'sold');

        Cache::flush();
        $categories = $this->catalogCategories();

        $this->assertCounts($categories[$first->id], 3, 3);
        $this->assertCounts($categories[$second->id], 3, 2);
        $this->assertCounts($categories[$empty->id], 0, 0);
        $this->assertCounts($categories[$default->id], 0, 0);
    }

    public function test_public_counts_do_not_depend_on_the_authenticated_sellers_ownership_scopes(): void
    {
        $game = GameType::create(['name' => 'Game', 'sort_order' => 0]);
        $default = $this->category($game, 'Nick category', 'default');
        $serviceCategory = $this->category($game, 'Service category', 'service');
        $service = $this->service([$serviceCategory]);
        $viewer = User::factory()->create();
        $otherSeller = User::factory()->create();

        foreach ([$viewer, $otherSeller] as $seller) {
            $this->nick($default, 'not_sold', $seller->id);
            $this->nick($default, 'sold', $seller->id);
            $this->serviceOrder($service, 'approved', $seller->id);
            $this->serviceOrder($service, 'completed', $seller->id);
        }

        Cache::flush();
        $guest = $this->catalogCategories();
        $this->assertCounts($guest[$default->id], 2, 2);
        $this->assertCounts($guest[$serviceCategory->id], 2, 2);

        $this->actingAs($viewer);
        // Prove that rebuilding shared public data also works when admin ownership
        // scopes are active on the request that invokes the catalog producer.
        $this->app->instance('request', Request::create('/admin/catalog-preview'));
        $this->assertSame(2, Nick::query()->count());
        $this->assertSame(2, ServiceOrder::query()->count());
        Cache::flush();

        $this->assertSame($guest, $this->catalogCategories());
    }

    public function test_catalog_batches_counts_and_media_and_cache_hit_runs_no_queries(): void
    {
        $game = GameType::create(['name' => 'Game', 'sort_order' => 0]);
        $service = $this->service([]);
        $this->serviceOrder($service, 'pending');
        $this->serviceOrder($service, 'completed');

        for ($i = 0; $i < 20; $i++) {
            $category = $this->category($game, 'Nick category '.$i, 'default', $i * 2);
            $serviceCategory = $this->category($game, 'Service category '.$i, 'service', $i * 2 + 1);
            $this->nick($category, 'not_sold');
            $this->nick($category, 'sold');
            DB::table('category_service')->insert(['category_id' => $serviceCategory->id, 'service_id' => $service]);
            $category->media()->create([
                'collection_name' => 'image', 'name' => 'cover', 'file_name' => 'cover.jpg',
                'mime_type' => 'image/jpeg',
                'disk' => 'public', 'size' => 100, 'manipulations' => [],
                'custom_properties' => [], 'generated_conversions' => [], 'responsive_images' => [],
            ]);
        }
        Cache::flush();
        DB::enableQueryLog();
        $first = app(CategoryController::class)->index();
        $queries = DB::getQueryLog();
        $this->assertCount(40, $first['data'][0]['categories']);
        foreach ($first['data'][0]['categories'] as $item) {
            $this->assertCounts($item, 1, 1);
        }
        $this->assertStringContainsString('cover.jpg', $first['data'][0]['categories'][0]['image']);
        $this->assertLessThanOrEqual(5, count($queries), 'Catalog query count must stay bounded as categories grow.');
        $this->assertCount(1, array_filter($queries, fn ($query) => str_contains($query['query'], 'from "media"')));

        DB::flushQueryLog();
        $this->assertSame($first, app(CategoryController::class)->index());
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_cached_counts_refresh_after_five_minutes_or_catalog_invalidation(): void
    {
        $game = GameType::create(['name' => 'Game', 'sort_order' => 0]);
        $default = $this->category($game, 'Nick category', 'default');
        $serviceCategory = $this->category($game, 'Service category', 'service');
        $service = $this->service([$serviceCategory]);
        $this->nick($default, 'not_sold');
        $this->serviceOrder($service, 'pending');
        Cache::flush();

        $this->travelTo(now()->startOfSecond());
        try {
            $first = $this->catalogCategories();
            $this->assertCounts($first[$default->id], 1, 0);
            $this->assertCounts($first[$serviceCategory->id], 1, 0);

            $this->nick($default, 'sold');
            $this->serviceOrder($service, 'completed');
            $this->travel(299)->seconds();
            $this->assertSame($first, $this->catalogCategories());

            $this->travel(2)->seconds();
            $expired = $this->catalogCategories();
            $this->assertCounts($expired[$default->id], 1, 1);
            $this->assertCounts($expired[$serviceCategory->id], 1, 1);

            $this->nick($default, 'not_sold');
            $this->serviceOrder($service, 'approved');
            $this->assertSame($expired, $this->catalogCategories());
            ApiCache::clearGroup('public:catalog');
            $invalidated = $this->catalogCategories();
            $this->assertCounts($invalidated[$default->id], 2, 1);
            $this->assertCounts($invalidated[$serviceCategory->id], 2, 1);
        } finally {
            $this->travelBack();
        }
    }

    public function test_cors_cache_hit_does_not_check_database_schema(): void
    {
        Cache::flush();
        $registry = app(FrontendClientRegistry::class);
        $origins = $registry->allowedOrigins();
        DB::enableQueryLog();
        $this->assertSame($origins, $registry->allowedOrigins());
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
    }

    private function category(GameType $game, string $name, ?string $template, int $sortOrder = 0): Category
    {
        return Category::create([
            'game_type_id' => $game->id, 'name' => $name, 'template' => $template, 'sort_order' => $sortOrder,
        ]);
    }

    private function nick(Category $category, string $status, int $sellerId = 1): void
    {
        DB::table('nicks')->insert([
            'category_id' => $category->id, 'user_id' => $sellerId,
            'account_name' => 'catalog-fixture', 'account_password' => 'fixture-password',
            'price' => 1000, 'status' => $status,
        ]);
    }

    private function service(array $categories): int
    {
        $id = DB::table('services')->insertGetId(['name' => 'Catalog service', 'default_price' => 1000]);
        foreach ($categories as $category) {
            DB::table('category_service')->insert(['category_id' => $category->id, 'service_id' => $id]);
        }

        return $id;
    }

    private function serviceOrder(int $serviceId, string $status, int $receiverId = 1): void
    {
        DB::table('service_orders')->insert([
            'service_id' => $serviceId, 'user_id' => 1, 'receiver_id' => $receiverId,
            'account' => 'catalog-fixture', 'password' => 'fixture-password',
            'service_price' => 1000, 'status' => $status,
        ]);
    }

    private function catalogCategories(): array
    {
        return collect(app(CategoryController::class)->index()['data'])
            ->flatMap(fn (array $game) => $game['categories'])
            ->keyBy('id')
            ->all();
    }

    private function assertCounts(array $category, int $available, int $history): void
    {
        $this->assertSame($available, $category['serverCount']);
        $this->assertSame($history, $category['historyCount']);
    }
}
