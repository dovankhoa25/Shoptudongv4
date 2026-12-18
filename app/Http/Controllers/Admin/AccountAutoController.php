<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{AccountAutoJob, Category, Server, ServerGameLogin, User};
use App\Enums\Permission;
use App\Services\AccountAutoBulk;
use App\Services\AccountAutoService;
use App\Services\NickPasswordCodes;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountAutoController extends Controller
{
    public function saveCode(Request $r)
    {
        abort_unless(NickPasswordCodes::allowed($r->user()), 403);
        $v = $r->validate([
            'code' => ['required', 'string', \Illuminate\Validation\Rule::in(NickPasswordCodes::CODES)],
            'account_password' => 'required|string|max:64',
        ]);
        NickPasswordCodes::save($r->user(), $v['code'], $v['account_password']);

        return response()->json(['success' => true, 'password_codes' => NickPasswordCodes::configured($r->user()),
            'password_codes_ready' => NickPasswordCodes::ready($r->user())])
            ->header('Cache-Control', 'no-store');
    }

    public function config(Request $r)
    {
        $user = $r->user();
        $canUse = NickPasswordCodes::allowed($user);
        $categories = Category::where('template', 'default')->where('status', 'active')
            ->whereIn('id', array_keys(AccountAutoService::TYPES))
            ->when(!$user->canViewAllAdminData(), fn ($q) =>
                $q->whereHas('users', fn ($u) => $u->where('users.id', $user->id)->where('category_user.can_post', true)))
            ->orderBy('id')->get(['id', 'name'])
            ->map(fn ($category) => ['id' => $category->id, 'name' => $category->name,
                'capture_type' => AccountAutoService::TYPES[$category->id]]);
        return response()->json(['success' => true, 'data' => ['categories' => $categories,
            'can_bulk_create' => !$user->isLocked() && ($user->hasRole('super-admin') || $user->can(Permission::NicksAutoBulk->value)),
            'can_use_password_codes' => $canUse, 'password_codes' => $canUse ? NickPasswordCodes::configured($user) : [],
            'password_codes_ready' => $canUse ? NickPasswordCodes::ready($user) : [],
            'loginServers' => ServerGameLogin::with('displayServer')->orderBy('id')->get()->map(fn ($server) => [
                ...$server->only(['id', 'name', 'ip', 'port', 'server_id']),
                'display_server_name' => $server->displayServer?->name_view ?: $server->displayServer?->name,
                'available' => $server->canAutoPublish(),
            ]),
            'servers' => Server::get(['id', 'name', 'name_view', 'status'])]])->header('Cache-Control', 'no-store');
    }

    private const ACTIVE = "status IN ('queued', 'processing', 'capturing', 'uploading')";
    private const ACTION_REQUIRED = "status IN ('waiting_retry', 'rejected', 'failed')";

    // Only these fixed predicates are used in SQL, both for the counters and for the selected list.
    private const FILTERS = [
        'all' => '1 = 1',
        'unpublished' => self::ACTIVE.' OR '.self::ACTION_REQUIRED,
        'active' => self::ACTIVE,
        'credentials' => self::ACTION_REQUIRED." AND error_code = 'invalid_credentials'",
        'no_character' => self::ACTION_REQUIRED." AND error_code = 'no_character'",
        'retry' => self::ACTION_REQUIRED." AND (error_code IS NULL OR error_code NOT IN ('invalid_credentials', 'no_character'))",
        'published' => "status = 'published'",
        'cancelled' => "status = 'cancelled'",
    ];

    public function index(Request $r, AccountAutoService $service)
    {
        $r->validate([
            'filter' => 'nullable|string|in:'.implode(',', array_keys(self::FILTERS)),
            'status' => 'nullable|string|in:queued,processing,capturing,uploading,waiting_retry,rejected,failed,published,cancelled',
            'q' => 'nullable|string|max:191',
            'server_game_id' => 'nullable|integer|min:1',
            'category_id' => 'nullable|integer|min:1',
            'page' => 'nullable|integer|min:1',
        ]);
        $service->expired();
        $query = AccountAutoJob::query()
            ->when(!$r->user()->canViewAllAdminData(), fn ($q) => $q->where('user_id', $r->user()->id))
            ->when($r->filled('server_game_id'), fn ($q) => $q->where('server_game_id', $r->integer('server_game_id')))
            ->when($r->filled('category_id'), fn ($q) => $q->where('category_id', $r->integer('category_id')));
        $search = trim((string) $r->input('q'));
        if (preg_match('/^#([0-9]+)$/D', $search, $match)) {
            $query->whereKey($match[1]);
        } elseif ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->whereRaw("account_name LIKE ? ESCAPE '!'", [$pattern]);
        }

        // Keep counters and page on the same snapshot while the worker updates jobs.
        return DB::transaction(function () use ($r, $query) {
            $counts = (clone $query)->toBase();
            foreach (self::FILTERS as $key => $condition) {
                $counts->selectRaw("COUNT(CASE WHEN $condition THEN 1 END) AS count_$key");
            }
            $row = $counts->first();
            $summary = [];
            foreach (array_keys(self::FILTERS) as $key) {
                $summary[$key] = (int) $row->{'count_'.$key};
            }

            $filter = $r->input('filter') ?: 'all';
            if ($filter !== 'all') {
                $query->whereRaw('('.self::FILTERS[$filter].')');
            }
            $total = $summary[$filter];
            if ($r->filled('status')) {
                $total = $query->where('status', $r->input('status'))->count();
            }
            $perPage = 25;
            $page = min($r->integer('page') ?: 1, max(1, (int) ceil($total / $perPage)));
            $jobs = $query->latest('id')->paginate($perPage, [
                'id', 'user_id', 'request_id', 'category_id', 'account_name', 'price', 'description', 'capture_type',
                'future_chest', 'server_game_id', 'server_id', 'server_index', 'status', 'phase', 'worker_instance',
                'lease_until', 'attempts', 'error_code', 'error_message', 'progress_message', 'nick_id', 'image_refresh_nick_id', 'created_at', 'updated_at',
            ], page: $page, total: $total)->withQueryString();
            $categories = Category::whereIn('id', $jobs->pluck('category_id'))->pluck('name', 'id');
            $creators = User::withTrashed()->whereIn('id', $jobs->pluck('user_id'))->get(['id', 'username'])->keyBy('id');
            $jobs->through(fn ($job) => [...$job->toArray(), 'categoryName' => $categories[$job->category_id] ?? '',
                'created_by' => isset($creators[$job->user_id])
                    ? $creators[$job->user_id]->only(['id', 'username']) : null]);

            return response()->json(['success' => true, 'data' => $jobs, 'summary' => $summary])->header('Cache-Control', 'no-store');
        });
    }

    public function store(Request $r, AccountAutoService $service)
    {
        $job = $service->create($r->user(), $r->all());
        return response()->json(['success' => true, 'data' => $job->makeHidden(['snapshot', 'manifest'])], 201)->header('Cache-Control', 'no-store');
    }

    public function bulkPreview(Request $r, AccountAutoBulk $bulk)
    {
        // Bulk text contains credentials: always return JSON, including validation errors.
        $r->headers->set('Accept', 'application/json');
        return response()->json(['success' => true, 'data' => $bulk->preview($r->user(), $r->all())])
            ->header('Cache-Control', 'no-store');
    }

    public function bulkStore(Request $r, AccountAutoBulk $bulk)
    {
        $r->headers->set('Accept', 'application/json');
        return response()->json(['success' => true, 'data' => $bulk->create($r->user(), $r->all())], 201)
            ->header('Cache-Control', 'no-store');
    }

    public function refreshImagesPreview(Request $r, \App\Services\AccountAutoImageRefresh $refresh)
    {
        $r->headers->set('Accept', 'application/json');
        return response()->json(['success' => true, 'data' => $refresh->preview($r->user(), $r->all())])->header('Cache-Control', 'no-store');
    }

    public function refreshImages(Request $r, \App\Services\AccountAutoImageRefresh $refresh)
    {
        $r->headers->set('Accept', 'application/json');
        return response()->json(['success' => true, 'data' => $refresh->create($r->user(), $r->all())], 201)->header('Cache-Control', 'no-store');
    }
    private function owned(Request $r, int $id): AccountAutoJob
    {
        return AccountAutoJob::whereKey($id)->when(!$r->user()->canViewAllAdminData(), fn ($q) => $q->where('user_id', $r->user()->id))
            ->lockForUpdate()->firstOrFail();
    }

    public function update(Request $r, int $id, AccountAutoService $service)
    {
        $result = DB::transaction(function () use ($r, $id, $service) {
            $job = $this->owned($r, $id);
            abort_if($job->image_refresh_nick_id, 409, 'Lượt chụp lại chỉ cập nhật ảnh; không sửa thông tin acc tại đây.');
            abort_if(in_array($job->status, ['published', 'processing'], true), 409, 'Không sửa acc đã đăng hoặc đang xử lý.');
            $owner = User::findOrFail($job->user_id);
            User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
            if ($job->password_code !== null || in_array($r->input('account_password'), NickPasswordCodes::CODES, true)) {
                abort_unless((int) $r->user()->id === (int) $owner->id, 403, 'Chỉ chủ mã được sửa acc dùng mã.');
            }
            $v = $service->input($owner, [...Arr::only($job->getAttributes(), ['account_name', 'price', 'description', 'category_id', 'future_chest', 'server_game_id']), ...$r->all()], true);
            unset($v['request_id']);
            if ($job->password_code !== null && !array_key_exists('account_password', $v)) {
                NickPasswordCodes::validateCode($owner, (int) $v['category_id'], $job->password_code, $job->account_password);
                abort_if($job->account_name !== $v['account_name'] || (int) $job->server_game_id !== (int) $v['server_game_id'],
                    422, 'Khi đổi acc hoặc server, hãy nhập lại thông tin đăng nhập của acc.');
            }
            \App\Services\NickHandover::ensureAvailable($owner->id, $v['account_name'], $v['server_game_id']);
            $key = $service->activeKey($owner, $v);
            if (AccountAutoJob::where('active_key', $key)->where('id', '!=', $id)->exists())
                throw ValidationException::withMessages(['account_name' => 'Acc này đã có một dòng khác đang xử lý.']);
            $job->forceFill([...$v, 'active_key' => $key, 'capture_key' => null, 'claim_key' => null, 'phase' => 'capture', 'lease_token' => null, 'worker_instance' => null,
                'lease_until' => null, 'result_hash' => null, 'manifest' => null, 'snapshot' => null])->save();
            return $job;
        });
        return response()->json(['success' => true, 'data' => $result->makeHidden(['snapshot', 'manifest'])])->header('Cache-Control', 'no-store');
    }

    public function retry(Request $r, int $id, AccountAutoService $service)
    {
        $service->expired();
        $result = DB::transaction(function () use ($r, $id, $service) {
            $job = $this->owned($r, $id);
            abort_if(in_array($job->status, ['published', 'processing'], true), 409, 'Acc đã đăng hoặc vẫn đang được xử lý.');
            if ($job->image_refresh_nick_id) {
                $refresh = app(\App\Services\AccountAutoImageRefresh::class);
                // Match purchase's Nick -> user lock order, then re-read the current
                // credential without changing this job's target or expected character.
                $refresh->assertTarget($job, true);
                $job->account_password = $refresh->retryPassword($r->user(), $job);
            }
            $owner = User::findOrFail($job->user_id);
            User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
            $v = $service->input($owner, [...Arr::only($job->getAttributes(), ['account_name', 'price', 'description', 'category_id', 'future_chest', 'server_game_id'])], true);
            \App\Services\NickHandover::ensureAvailable($owner->id, $v['account_name'], $v['server_game_id']);
            $key = $service->activeKey($owner, $v);
            NickPasswordCodes::checkJob($owner, $job);
            abort_if(AccountAutoJob::where('active_key', $key)->where('id', '!=', $id)->exists(), 409, 'Acc đang được xử lý ở một dòng khác.');
            $job->forceFill([...$v, 'status' => 'queued', 'active_key' => $key, 'capture_key' => null, 'claim_key' => null,
                'phase' => 'capture', 'error_code' => null, 'error_message' => null,
                'progress_message' => null, 'lease_token' => null, 'worker_instance' => null, 'lease_until' => null,
                'result_hash' => null, 'snapshot' => null,
                'manifest' => $job->image_refresh_nick_id ? ['autoCaptureRecovery' => true] : ($v['future_chest'] && $v['capture_type'] === 'mid' ? ['manualFutureRetry' => true] : null)])->save();
            return $job;
        });
        return response()->json(['success' => true, 'data' => $result->makeHidden(['snapshot', 'manifest'])])->header('Cache-Control', 'no-store');
    }
}
