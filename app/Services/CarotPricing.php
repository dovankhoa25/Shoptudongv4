<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class CarotPricing
{
    public const AMOUNTS = [10000, 20000, 30000, 50000, 100000, 200000, 300000, 500000, 1000000];
    private const KEY = 'carot.prices.v1';

    public function data(): array
    {
        $stored = json_decode((string) Setting::get(self::KEY, '{}'), true);
        $prices = array_map(function (int $amount) use ($stored) {
            $value = is_array($stored) ? ($stored[$amount] ?? null) : null;
            return ['amount' => $amount, 'price' => is_int($value) && $value > 0 && $value <= 9999999999 ? $value : $amount];
        }, self::AMOUNTS);
        return ['prices' => $prices, 'version' => hash('sha256', json_encode($prices, JSON_THROW_ON_ERROR))];
    }

    public function save(array $input): array
    {
        $v = Validator::make($input, [
            'prices' => 'required|array|size:'.count(self::AMOUNTS),
            'prices.*' => 'required|array:amount,price',
            'prices.*.amount' => ['required', 'integer', 'distinct', Rule::in(self::AMOUNTS)],
            'prices.*.price' => 'required|integer|min:1|max:9999999999',
        ])->validate();
        $values = [];
        foreach ($v['prices'] as $row) $values[(int) $row['amount']] = (int) $row['price'];
        Setting::set(self::KEY, json_encode($values, JSON_THROW_ON_ERROR));
        return $this->data();
    }

    public function quote(array $items, ?string $version): array
    {
        $data = $this->data();
        $prices = array_column($data['prices'], 'price', 'amount');
        $custom = collect($items)->contains(fn ($item) => $prices[$item['amount']] !== $item['amount']);
        if (($version !== null && !hash_equals($data['version'], $version)) || ($version === null && $custom)) {
            throw new HttpResponseException(response()->json(['success' => false, 'code' => 'pricing_changed',
                'message' => 'Bảng giá nạp đã thay đổi. Vui lòng tải lại bảng giá và xác nhận số tiền mới.'], 409));
        }
        return array_map(fn ($item) => [...$item, 'charge_amount' => $prices[$item['amount']]], $items);
    }
}
