<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\ApiGameTypeResource;
use App\Models\Category;
use App\Models\GameType;
use App\Support\ApiCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CategoryController extends Controller
{
    public function index()
    {
        return ApiCache::rememberJson(
            'public:catalog',
            ApiCache::key('game-types', 'with-categories-json-v3'),
            300,
            function () {
                $gameTypes = GameType::with(['categories' => function ($query) {
                    $query->with('media')->orderBy('sort_order');
                }])
                    ->orderBy('sort_order')
                    ->get();

                $this->loadCategoryCounts($gameTypes->flatMap(fn (GameType $game) => $game->categories));

                return ApiGameTypeResource::collection($gameTypes)->response()->getData(true);
            }
        );
    }

    private function loadCategoryCounts(Collection $categories): void
    {
        $defaultIds = $categories
            ->filter(fn (Category $category) => ($category->template ?? 'default') === 'default')
            ->pluck('id')->all();
        $serviceIds = $categories->where('template', 'service')->pluck('id')->all();

        // Aggregate once per template, independently of the requesting user's ownership scopes.
        $nickCounts = $defaultIds === [] ? collect() : DB::table('nicks')
            ->select('category_id')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS server_count', ['not_sold'])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS history_count', ['sold'])
            ->whereIn('category_id', $defaultIds)
            ->whereIn('status', ['not_sold', 'sold'])
            ->groupBy('category_id')
            ->get()->keyBy('category_id');

        // Orders record a service, so shared services contribute to each assigned category.
        $serviceCounts = $serviceIds === [] ? collect() : DB::table('category_service as cs')
            ->join('service_orders as orders', 'orders.service_id', '=', 'cs.service_id')
            ->select('cs.category_id')
            ->selectRaw('SUM(CASE WHEN orders.status IN (?, ?) THEN 1 ELSE 0 END) AS server_count', ['pending', 'approved'])
            ->selectRaw('SUM(CASE WHEN orders.status = ? THEN 1 ELSE 0 END) AS history_count', ['completed'])
            ->whereIn('cs.category_id', $serviceIds)
            ->whereIn('orders.status', ['pending', 'approved', 'completed'])
            ->groupBy('cs.category_id')
            ->get()->keyBy('category_id');

        foreach ($categories as $category) {
            $template = $category->template ?? 'default';
            if (! in_array($template, ['default', 'service'], true)) {
                continue;
            }

            $counts = ($template === 'service' ? $serviceCounts : $nickCounts)->get($category->id);
            $category->setAttribute('catalog_server_count', (int) ($counts->server_count ?? 0));
            $category->setAttribute('catalog_history_count', (int) ($counts->history_count ?? 0));
        }
    }

    // public function servicesBySlug($slug)
    // {
    //     $category = Category::where('slug', $slug)
    //         ->with([
    //             'categoryTemplate',
    //             'services' => function ($q) {
    //                 $q->select([
    //                     'services.id',
    //                     'name',
    //                     'default_price',
    //                     'original_price',
    //                     'description',
    //                     'status',
    //                     'is_popular',
    //                     'processing_time',
    //                     'warranty',

    //                 ])
    //                     ->with(['fields' => function ($q) {
    //                         $q->select(['fields.id', 'label', 'field_key', 'type', 'options']);
    //                     }]);
    //             }
    //         ])
    //         ->firstOrFail();

    //     // Ẩn pivot giữa category ↔ services
    //     $category->services->each->makeHidden('pivot');

    //     // Ẩn pivot giữa service ↔ fields (nếu có)
    //     foreach ($category->services as $service) {
    //         $service->fields->each->makeHidden('pivot');
    //     }

    //     return response()->json([
    //         'category' => $category->only(['id', 'name', 'slug']),
    //         'categoryTemplate' => $category->categoryTemplate,
    //         'services' => $category->services,
    //     ]);
    // }

    public function servicesBySlug($slug)
    {
        return ApiCache::rememberJson(
            'public:catalog',
            ApiCache::key('game-type-services', $slug),
            120,
            function () use ($slug) {
                $category = Category::where('slug', $slug)
                    ->with([
                        'categoryTemplate',
                        'services' => function ($q) {
                            $q->where('status', true)
                                ->select([
                                    'services.id',
                                    'name',
                                    'default_price',
                                    'original_price',
                                    'description',
                                    'status',
                                    'is_popular',
                                    'processing_time',
                                    'warranty',
                                ])
                                ->with(['fields' => function ($q) {
                                    $q->select(['fields.id', 'label', 'field_key', 'type', 'options']);
                                }]);
                        }
                    ])
                    ->firstOrFail();

                // Ẩn pivot giữa category ↔ services
                $category->services->each->makeHidden('pivot');

                // Ẩn pivot giữa service ↔ fields (nếu có)
                foreach ($category->services as $service) {
                    $service->fields->each->makeHidden('pivot');
                }

                return [
                    'category' => $category->only(['id', 'name', 'slug']),
                    'categoryTemplate' => $category->categoryTemplate,
                    'services' => $category->services,
                ];
            }
        );
    }
}
