<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\ServerGameLogin\ServerGameLoginResource;
use App\Models\{AccountAutoJob, Bot, GemBot, NroAccount, Server, ServerGameLogin};
use App\Support\AdminTableSearch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB, Redirect};
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ServerGameLoginController extends Controller
{
    public function index(Request $request)
    {
        $servers = ServerGameLogin::with('displayServer')
            ->when($request->filled('search'), fn ($query) => AdminTableSearch::applyPreset($query, $request->input('search'), 'serverGameLogins'))
            ->orderBy('id')->paginate(20)->withQueryString();
        return Inertia::render('Admin/ServerGameLogins/Index', [
            'servers' => ServerGameLoginResource::collection($servers), 'filters' => $request->only('search'),
            'displayServers' => Server::orderBy('id')->get(['id', 'name', 'name_view', 'status']),
        ]);
    }

    private function validated(Request $request, ?ServerGameLogin $server = null): array
    {
        $request->merge(['name' => trim((string) $request->input('name')), 'ip' => mb_strtolower(rtrim(trim((string) $request->input('ip')), '.'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('server_game_login', 'name')->ignore($server?->id)],
            'ip' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9.:-]+$/iD'],
            'port' => 'required|integer|min:1|max:65535',
            'server_id' => 'nullable|integer|exists:servers,id',
        ]);
        $duplicate = ServerGameLogin::where('port', (string) (int) $data['port'])
            ->when($server, fn ($q) => $q->where('id', '!=', $server->id))->pluck('ip')
            ->contains(fn ($host) => mb_strtolower(rtrim(trim((string) $host), '.')) === $data['ip']);
        if ($duplicate) throw ValidationException::withMessages(['port' => 'IP và port này đã có trong danh sách. Có thể dùng chung IP với port khác.']);
        return [...$data, 'port' => (string) (int) $data['port'], 'server_id' => $data['server_id'] ?? null];
    }

    public function store(Request $request)
    {
        Cache::lock('admin:server-game-login:write', 15)->block(5, fn () => DB::transaction(function () use ($request) {
            $data = $this->validated($request);
            $server = new ServerGameLogin($data);
            $server->id = (int) ServerGameLogin::max('id') + 1;
            $server->save();
        }));
        return Redirect::route('admin.server-game-logins.index')->with('success', 'Đã tạo server đăng nhập game.');
    }

    public function update(Request $request, ServerGameLogin $server)
    {
        Cache::lock('admin:server-game-login:write', 15)->block(5, fn () => DB::transaction(function () use ($request, $server) {
            $data = $this->validated($request, $server);
            $server->fill($data);
            if ($server->isDirty(['ip', 'port', 'server_id']) && AccountAutoJob::where('server_game_id', $server->id)->where('status', 'processing')->exists())
                throw ValidationException::withMessages(['server_id' => 'Đang có acc được chụp trên server này. Đợi xử lý xong trước khi đổi kết nối hoặc server hiển thị.']);
            $server->save();
        }));
        return Redirect::route('admin.server-game-logins.index')->with('success', 'Đã cập nhật server đăng nhập game.');
    }

    public function destroy(ServerGameLogin $server)
    {
        $inUse = Bot::where('server_game_id', $server->id)->exists() || GemBot::where('server_game_id', $server->id)->exists()
            || NroAccount::where('server_game_id', $server->id)->exists() || AccountAutoJob::where('server_game_id', $server->id)->exists();
        if ($inUse) return back()->with('error', 'Không thể xóa server đang được bot, acc kho hoặc lịch sử đăng acc sử dụng.');
        $server->delete();
        return Redirect::route('admin.server-game-logins.index')->with('success', 'Đã xóa server đăng nhập game.');
    }
}
