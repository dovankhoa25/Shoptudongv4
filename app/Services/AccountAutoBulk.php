<?php

namespace App\Services;

use App\Enums\Permission;
use App\Models\{AccountAutoJob, Category, ServerGameLogin, User};
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\{Rule, ValidationException};
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class AccountAutoBulk
{
    public const MAX_ROWS = 200;
    public const FORMATS = [
        'full', 'account_server_password_price', 'account_server_password',
        'account_password_server_price', 'account_password_server',
    ];

    private function authorize(User $user): void
    {
        abort_unless(!$user->isLocked() && ($user->hasRole('super-admin')
            || $user->can(Permission::NicksAutoBulk->value)), 403);
    }

    /** Keep exact passwords. Only surrounding whitespace in non-secret columns is normalized. */
    private function rows(array $input): array
    {
        $v = Validator::make($input, [
            'text' => 'required|string|max:2200000',
            'format' => ['sometimes', 'required', 'string', Rule::in(self::FORMATS)],
            'default_price' => 'nullable|integer|min:1|max:9999999999',
            'default_category_id' => 'nullable|integer|min:1',
            'future_chest' => 'sometimes|boolean',
        ])->validate();
        $format = $v['format'] ?? 'full';
        $text = preg_replace('/^\x{FEFF}/u', '', $v['text']);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (substr_count($text, "\n") >= 5000)
            throw ValidationException::withMessages(['text' => 'Danh sách có quá nhiều dòng trống. Tối đa 200 tài khoản mỗi lần.']);
        $rows = []; $errors = []; $seen = [];
        foreach (explode("\n", $text) as $offset => $line) {
            if (trim($line) === '') continue;
            $number = $offset + 1;
            if (count($rows) >= self::MAX_ROWS)
                throw ValidationException::withMessages(['text' => 'Tối đa 200 tài khoản mỗi lần. Hãy chia danh sách thành nhiều lượt.']);
            $parts = explode('|', $line, $format === 'full' ? 6 : 5);
            $price = null; $description = ''; $category = $v['default_category_id'] ?? null;
            $validCount = $format === 'full' ? count($parts) >= 4 && count($parts) <= 6
                : (str_ends_with($format, '_price') ? in_array(count($parts), [3, 4], true) : count($parts) === 3);
            if (!$validCount) {
                $errors["rows.$number.format"] = ["Dòng $number: Số cột không khớp định dạng đã chọn."];
                $rows[] = ['line' => $number, 'input' => []];
                continue;
            }
            $account = trim($parts[0]);
            if ($format === 'full') {
                [, $password, $server, $category] = $parts;
                if (count($parts) === 6) {
                    $price = trim($parts[4]); $description = $parts[5];
                } elseif (count($parts) === 5) {
                    $fifth = trim($parts[4]);
                    // A numeric-looking price is validated as price, never silently treated as a description.
                    if ($fifth === '' || preg_match('/^[+-]?\d[\d.,]*$/D', $fifth)) $price = $fifth;
                    else $description = $parts[4];
                }
            } elseif (str_starts_with($format, 'account_server_password')) {
                [, $server, $password] = $parts;
                $price = isset($parts[3]) ? trim($parts[3]) : null;
            } else {
                [, $password, $server] = $parts;
                $price = isset($parts[3]) ? trim($parts[3]) : null;
            }
            $row = ['account_name' => $account, 'account_password' => $password,
                'server_game_id' => trim((string) $server), 'category_id' => trim((string) $category),
                'price' => $price === null || $price === '' ? ($v['default_price'] ?? null) : $price,
                'description' => $description];
            $check = Validator::make($row, [
                'account_name' => 'required|string|max:191', 'account_password' => 'required|string|min:1|max:64',
                'server_game_id' => 'required|integer|min:1', 'category_id' => 'required|integer|min:1',
                'price' => 'required|integer|min:1|max:9999999999', 'description' => 'nullable|string|max:10000',
            ], ['price.required' => 'Dòng thiếu giá: hãy nhập giá riêng hoặc giá chung.',
                'category_id.required' => 'Dòng thiếu danh mục: hãy chọn danh mục chung.',
                'price.integer' => 'Giá phải là số nguyên, không dùng dấu phân cách.']);
            if ($check->fails()) {
                $this->addErrors($errors, $number, $check->errors()->toArray());
            } else {
                $row = [...$row, 'server_game_id' => (int) $row['server_game_id'],
                    'category_id' => (int) $row['category_id'], 'price' => (int) $row['price']];
                $key = $row['server_game_id'].'|'.mb_strtolower($row['account_name']);
                if (isset($seen[$key]))
                    $errors["rows.$number.account_name"] = ["Dòng $number: Tài khoản trùng với dòng ".$seen[$key].' trên cùng server.'];
                else $seen[$key] = $number;
            }
            $row['future_chest'] = ($v['future_chest'] ?? false) && (int) $row['category_id'] === 1;
            $rows[] = ['line' => $number, 'input' => $row];
        }
        if ($rows === []) $errors['text'] = ['Nhập ít nhất một tài khoản, mỗi dòng một tài khoản.'];
        if ($errors !== []) throw ValidationException::withMessages($errors);
        return $rows;
    }

    private function addErrors(array &$errors, int $line, array $messages): void
    {
        foreach ($messages as $field => $items) {
            $errors["rows.$line.$field"] = array_map(fn ($message) => "Dòng $line: $message", (array) $items);
        }
    }

    private function validateRows(User $user, array $rows, string $requestId): array
    {
        $service = app(AccountAutoService::class); $validated = []; $errors = [];
        foreach ($rows as $index => $row) {
            try {
                $value = $service->input($user, [...$row['input'],
                    'request_id' => Uuid::uuid5($requestId, 'account-auto-bulk/'.$index)->toString()]);
                $service->assertAvailable($user, $value);
                $validated[] = ['line' => $row['line'], 'input' => $row['input'], 'value' => $value];
            } catch (ValidationException $error) {
                $this->addErrors($errors, $row['line'], $error->errors());
            } catch (HttpExceptionInterface $error) {
                if (!in_array($error->getStatusCode(), [403, 404], true)) throw $error;
                $field = in_array($row['input']['account_password'], NickPasswordCodes::CODES, true)
                    && !NickPasswordCodes::allowed($user) ? 'account_password' : 'category_id';
                $this->addErrors($errors, $row['line'], [$field => ['Bạn chưa có quyền đăng danh mục hoặc sử dụng mã mật khẩu này.']]);
            }
        }
        if ($errors !== []) throw ValidationException::withMessages($errors);
        return $validated;
    }

    public function preview(User $user, array $input): array
    {
        $this->authorize($user);
        $rows = $this->validateRows($user, $this->rows($input), Uuid::uuid4()->toString());
        $categories = Category::whereIn('id', array_column(array_column($rows, 'value'), 'category_id'))->pluck('name', 'id');
        $servers = ServerGameLogin::whereIn('id', array_column(array_column($rows, 'value'), 'server_game_id'))->pluck('name', 'id');
        return ['count' => count($rows), 'rows' => array_map(fn ($row) => [
            'line' => $row['line'], 'account_name' => $row['value']['account_name'],
            'server_game_id' => $row['value']['server_game_id'], 'server_name' => $servers[$row['value']['server_game_id']] ?? '',
            'category_id' => (int) $row['value']['category_id'], 'category_name' => $categories[$row['value']['category_id']] ?? '',
            'price' => (int) $row['value']['price'], 'description' => $row['value']['description'],
            'password_code' => $row['value']['password_code'] ?? null,
        ], $rows)];
    }

    public function create(User $user, array $input): array
    {
        $this->authorize($user);
        $requestId = strtolower(Validator::make($input, ['request_id' => 'required|uuid'])->validate()['request_id']);
        $rows = $this->rows($input);
        // Bind the entire ordered semantic payload. No raw credentials are stored in the receipt.
        $fingerprint = hash_hmac('sha256', json_encode(array_column($rows, 'input'), JSON_THROW_ON_ERROR),
            app('encrypter')->getKey());
        return DB::transaction(function () use ($user, $requestId, $rows, $fingerprint) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $receipt = DB::table('account_auto_batches')->where('user_id', $user->id)->where('request_id', $requestId)->first();
            if ($receipt) {
                abort_unless(hash_equals($receipt->fingerprint, $fingerprint), 409, 'Mã lượt đăng đã dùng với danh sách khác. Hãy tạo lượt mới.');
                $ids = json_decode($receipt->job_ids, true, 512, JSON_THROW_ON_ERROR);
                $jobs = AccountAutoJob::where('user_id', $user->id)->whereIn('id', $ids)->get(['id', 'account_name', 'status'])->keyBy('id');
                abort_unless(count($ids) === count($rows) && $jobs->count() === count($ids), 409, 'Biên nhận không còn đầy đủ. Hãy tải lại danh sách để kiểm tra.');
                return ['count' => count($ids), 'jobs' => array_map(fn ($id) => $jobs[$id]->only(['id', 'account_name', 'status']), $ids)];
            }
            $validated = $this->validateRows($user, $rows, $requestId);
            $service = app(AccountAutoService::class); $jobs = [];
            foreach ($validated as $row) {
                try {
                    $job = $service->create($user, [...$row['input'], 'request_id' => $row['value']['request_id']]);
                } catch (ValidationException $error) {
                    $errors = []; $this->addErrors($errors, $row['line'], $error->errors());
                    throw ValidationException::withMessages($errors);
                }
                $jobs[] = $job->only(['id', 'account_name', 'status']);
            }
            DB::table('account_auto_batches')->insert(['user_id' => $user->id, 'request_id' => $requestId,
                'fingerprint' => $fingerprint, 'job_ids' => json_encode(array_column($jobs, 'id'), JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now()]);
            return ['count' => count($jobs), 'jobs' => $jobs];
        });
    }
}
