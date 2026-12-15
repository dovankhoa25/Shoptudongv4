<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{AccountAutoJob, Category, Server, ServerGameLogin, User};
use App\Services\AccountAutoService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountAutoController extends Controller
{
    public function config(Request $r)
    {
        $user = $r->user();
        $categories = Category::where('template', 'default')->where('status', 'active')
            ->whereIn('id', array_keys(AccountAutoService::TYPES))
            ->when(!$user->canViewAllAdminData(), fn ($q) =>
                $q->whereHas('users', fn ($u) => $u->where('users.id', $user->id)->where('category_user.can_post', true)))
            ->orderBy('id')->get(['id', 'name'])
            ->map(fn ($category) => ['id' => $category->id, 'name' => $category->name,
                'capture_type' => AccountAutoService::TYPES[$category->id]]);
        return response()->json(['success' => true, 'data' => ['categories' => $categories,
            'loginServers' => ServerGameLogin::with('displayServer')->orderBy('id')->get()->map(fn ($server) => [
                ...$server->only(['id', 'name', 'ip', 'port', 'server_id']),
                'display_server_name' => $server->displayServer?->name_view ?: $server->displayServer?->name,
                'available' => $server->canAutoPublish(),
            ]),
            'servers' => Server::get(['id', 'name', 'name_view', 'status'])]])->header('Cache-Control', 'no-store');
    }

    public function index(Request $r, AccountAutoService $service)
    {
        $service->expired();
        $r->validate(['status' => 'nullable|in:queued,processing,waiting_retry,rejected,failed,published', 'page' => 'nullable|integer|min:1']);
        $jobs = AccountAutoJob::query()->when(!$r->user()->canViewAllAdminData(), fn ($q) => $q->where('user_id', $r->user()->id))
            ->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))
            ->latest('id')->paginate(25);
        $categories = Category::whereIn('id', $jobs->pluck('category_id'))->pluck('name', 'id');
        $jobs->through(fn ($job) => [...$job->makeHidden(['snapshot', 'manifest'])->toArray(), 'categoryName' => $categories[$job->category_id] ?? '']);
        return response()->json(['success' => true, 'data' => $jobs])->header('Cache-Control', 'no-store');
    }

    public function store(Request $r, AccountAutoService $service)
    {
        $job = $service->create($r->user(), $r->all());
        return response()->json(['success' => true, 'data' => $job->makeHidden(['snapshot', 'manifest'])], 201)->header('Cache-Control', 'no-store');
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
            abort_if(in_array($job->status, ['published', 'processing'], true), 409, 'Không sửa acc đã đăng hoặc đang xử lý.');
            $owner = User::findOrFail($job->user_id);
            User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
            $v = $service->input($owner, [...Arr::only($job->getAttributes(), ['account_name', 'price', 'description', 'category_id', 'future_chest', 'server_game_id']), ...$r->all()], true);
            unset($v['request_id']);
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
            $owner = User::findOrFail($job->user_id);
            User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
            $v = $service->input($owner, [...Arr::only($job->getAttributes(), ['account_name', 'price', 'description', 'category_id', 'future_chest', 'server_game_id'])], true);
            $key = $service->activeKey($owner, $v);
            abort_if(AccountAutoJob::where('active_key', $key)->where('id', '!=', $id)->exists(), 409, 'Acc đang được xử lý ở một dòng khác.');
            $job->forceFill([...$v, 'status' => 'queued', 'active_key' => $key, 'capture_key' => null, 'claim_key' => null,
                'phase' => 'capture', 'error_code' => null, 'error_message' => null,
                'progress_message' => null, 'lease_token' => null, 'worker_instance' => null, 'lease_until' => null,
                'result_hash' => null, 'manifest' => null, 'snapshot' => null])->save();
            return $job;
        });
        return response()->json(['success' => true, 'data' => $result->makeHidden(['snapshot', 'manifest'])])->header('Cache-Control', 'no-store');
    }
}
