<?php
namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class NroAccountImport
{
    public function __construct(private NroAccountRegistration $registration) {}

    private function resolve(Collection $rows, string $value, array $names, string $label): object
    {
        $matches = ctype_digit($value) ? $rows->where('id', (int) $value) : $rows->filter(fn ($row) => collect($names)->contains(fn ($name) => Str::lower(trim((string) ($row->$name ?? ''))) === Str::lower($value)));
        NroShopService::require($value !== '' && $matches->count() === 1, "$label không tồn tại, không được phép dùng hoặc tên bị trùng. Hãy nhập ID.");
        return $matches->first();
    }

    public function run(User $user, string $text, bool $commit): array
    {
        $lines = preg_split('/\r\n|\n|\r/', preg_replace('/^\xEF\xBB\xBF/', '', $text));
        NroShopService::require(count(array_filter($lines, fn ($line) => trim($line) !== '')) <= 200, 'Mỗi lần nhập tối đa 200 acc.');
        $servers = DB::table('servers')->where('status', true)->get(['id', 'name', 'name_view']);
        $loginServers = DB::table('server_game_login')->get(['id', 'name']);
        $rows = []; $seen = [];
        foreach ($lines as $index => $line) {
            if (trim($line) === '') continue;
            $row = ['line' => $index + 1, 'status' => 'invalid', 'message' => ''];
            try {
                $parts = str_getcsv($line, '|', '"', '');
                NroShopService::require(count($parts) >= 4 && count($parts) <= 9, 'Nhập tài khoản|mật khẩu|server hiển thị|server đăng nhập.');
                [$username, $password, $svView, $svLogin] = $parts;
                // Older warehouse TXT files used a fifth column of 1 and up to four empty columns.
                NroShopService::require(count($parts) === 4 || (trim($parts[4]) === '1' && !array_filter(array_slice($parts, 5), fn ($cell) => trim($cell) !== '')),
                    'Chỉ nhập acc kho đồ tại đây. Để đăng nick, vào mục Đăng acc tự động.');
                // Password is intentionally not trimmed, included in preview, logs or error messages.
                $username = trim($username);
                $server = $this->resolve($servers, trim($svView), ['name_view', 'name'], 'Server hiển thị');
                $login = $this->resolve($loginServers, trim($svLogin), ['name'], 'Server đăng nhập');
                $input = ['username' => $username, 'password' => $password, 'serverId' => $server->id, 'serverGameId' => $login->id, 'usageType' => 'warehouse'];
                $this->registration->validate($user, $input);
                $key = Str::lower($username).'|'.$login->id;
                NroShopService::require(!isset($seen[$key]), 'Acc và server bị lặp trong danh sách này.');
                DB::transaction(fn () => $this->registration->available($username, $login->id));
                $seen[$key] = true;
                $row += ['username' => $username, 'serverName' => $server->name_view ?: $server->name, 'loginServerName' => $login->name, 'usageType' => $input['usageType']];
                if ($commit) {
                    $account = $this->registration->create($user, $input);
                    $row['accountId'] = $account->id;
                }
                $row['status'] = $commit ? 'created' : 'valid';
                $row['message'] = $commit ? 'Đã thêm, đang chờ tool lấy dữ liệu.' : 'Hợp lệ';
            } catch (ValidationException $e) {
                $row['message'] = collect($e->errors())->flatten()->implode(' ');
            } catch (HttpExceptionInterface $e) {
                $row['message'] = 'Không có quyền thực hiện hoặc dữ liệu không còn tồn tại.';
            } catch (\Throwable $e) {
                // Do not log exceptions containing SQL bindings/credentials from imported rows.
                $row['message'] = 'Không thể lưu dòng này. Kiểm tra lại dữ liệu và thử lại.';
            }
            $rows[] = $row;
        }
        NroShopService::require(count($rows) > 0, 'Danh sách đang trống.');
        return ['rows' => $rows, 'valid' => count(array_filter($rows, fn ($r) => in_array($r['status'], ['valid', 'created']))), 'invalid' => count(array_filter($rows, fn ($r) => $r['status'] === 'invalid'))];
    }
}
