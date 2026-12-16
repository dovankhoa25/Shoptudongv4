<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NickOrder;
use App\Services\NickHandover;
use App\Services\NickHandoverCapture;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class NickHandoverController extends Controller
{
    public function review(Request $request, int $order): JsonResponse
    {
        abort_unless(NickHandover::canManage($request->user()), 403);
        $data = $request->validate(['review' => 'required|string|in:clear,flagged,unknown,failed']);
        DB::transaction(function () use ($request, $order, $data) {
            $row = NickOrder::whereKey($order)->lockForUpdate()->firstOrFail();
            NickHandover::review($row, $data['review'], $request->user()->id);
        }, 3);

        return response()->json(['success' => true])->header('Cache-Control', 'no-store');
    }

    public function inventory(Request $request, int $order): JsonResponse
    {
        abort_unless(NickHandover::canManage($request->user()), 403);
        $data = $request->validate(['manifest' => 'required|file|max:2048', 'snapshot' => 'required|file|max:2048']);
        $manifest = NickHandoverCapture::read($data['manifest'], 'manifest');
        $snapshot = NickHandoverCapture::read($data['snapshot'], 'snapshot');
        $message = DB::transaction(function () use ($request, $order, $manifest, $snapshot) {
            $row = NickOrder::whereKey($order)->lockForUpdate()->firstOrFail();
            NickHandover::reviewCapture($row, $request->user(), $manifest, $snapshot);
            return NickHandover::reason($row);
        }, 3);

        return response()->json(['success' => true, 'message' => $message])->header('Cache-Control', 'no-store');
    }

    public function complete(Request $request, int $order): JsonResponse
    {
        abort_unless(NickHandover::canManage($request->user()), 403);
        $data = $request->validate([
            'confirmed' => 'required|accepted',
            'account_password' => 'required|string|max:64|confirmed',
        ]);
        $delivered = DB::transaction(function () use ($request, $order, $data) {
            $row = NickOrder::whereKey($order)->lockForUpdate()->firstOrFail();
            return NickHandover::complete($row, $request->user(), $data['account_password']);
        }, 3);
        abort_unless($delivered, 409, 'Dữ liệu kho đã thay đổi. Hãy kiểm tra lại đơn trước khi bàn giao.');

        return response()->json(['success' => true])->header('Cache-Control', 'no-store');
    }
}
