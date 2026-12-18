<?php

namespace App\Http\Controllers\AppAuto\VersionThree;

use App\Http\Controllers\Controller;
use App\Services\AccountAutoSync;
use Illuminate\Http\Request;

final class AccountAutoSyncController extends Controller
{
    public function sync(Request $r, AccountAutoSync $sync)
    {
        $v = $r->validate([
            'instance' => 'required|uuid', 'limit' => 'required|integer|min:0|max:100',
            'captureRetryVersion' => 'sometimes|integer|in:1',
            'pausedServers' => 'sometimes|array|list|max:100',
            'pausedServers.*.host' => ['required', 'string', 'max:253', 'regex:/^[a-zA-Z0-9.\-:\[\]]+$/'],
            'pausedServers.*.port' => 'required|integer|min:1|max:65535',
            'pausedServers.*.until' => 'required|string|max:64|date',
            'active' => 'present|array|list|max:500', 'active.*.id' => 'required|integer|min:1|distinct',
            'active.*.workerInstance' => 'required|uuid', 'active.*.leaseToken' => 'required|uuid',
            'active.*.phase' => 'required|in:capture,upload', 'active.*.message' => 'nullable|string|max:250',
        ]);
        $data = $sync->run($v['instance'], (int) $v['limit'], $v['active'], (int) ($v['captureRetryVersion'] ?? 0), $v['pausedServers'] ?? []);
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'no-store');
    }

    public function resumeUpload(Request $r, int $id, AccountAutoSync $sync)
    {
        $v = $r->validate([
            'instance' => 'required|uuid', 'workerInstance' => 'required|uuid', 'leaseToken' => 'required|uuid',
            'captureComplete' => 'required|accepted',
        ]);
        $data = $sync->resumeUpload($v['instance'], $id, $v);
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'no-store');
    }
}
