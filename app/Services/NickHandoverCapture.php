<?php

namespace App\Services;

use App\Models\{AccountAutoJob, NickOrder, ServerGameLogin};
use DateTimeImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Inspect an admin-supplied export without storing either file or creating a listing. */
final class NickHandoverCapture
{
    public static function read(UploadedFile $file, string $field): array
    {
        if ($file->getClientOriginalName() !== $field.'.json') {
            throw ValidationException::withMessages([$field => "Chọn đúng tệp $field.json."]);
        }
        try {
            $json = $file->getContent();
            $document = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
            if (!is_object($document)) throw new \JsonException();
            if ($field === 'snapshot') {
                // JSON objects (including {}) must not become empty slot arrays after decoding.
                foreach (['bag', 'equipped', 'chest'] as $section) {
                    if (!is_array($document->$section ?? null) || count($document->$section) > 1000) {
                        throw ValidationException::withMessages([$field => 'Thiếu dữ liệu hành trang, trang bị hoặc rương.']);
                    }
                    foreach ($document->$section as $item) {
                        if (!is_int($item->templateId ?? null) || $item->templateId < 0
                            || !is_array($item->options ?? null) || count($item->options) > 100) {
                            throw ValidationException::withMessages([$field => 'Thiếu thông tin vật phẩm hoặc chỉ số.']);
                        }
                        foreach ($item->options as $option) {
                            if (!is_int($option->id ?? null) || $option->id < 0 || !is_int($option->param ?? null)
                                || isset($option->optionId)) {
                                throw ValidationException::withMessages([$field => 'Chỉ số vật phẩm không hợp lệ.']);
                            }
                        }
                    }
                }
            }
            return json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withMessages([$field => "Không đọc được dữ liệu JSON trong $field.json."]);
        }
    }

    private static function time(mixed $value): DateTimeImmutable
    {
        if (is_string($value) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,7})?(?:Z|[+-]\d\d:\d\d)$/D', $value)) {
            try {
                $date = new DateTimeImmutable($value);
                if (DateTimeImmutable::getLastErrors() === false) return $date;
            } catch (\Exception) {
                // Fall through to the same validation error for all invalid timestamps.
            }
        }
        throw ValidationException::withMessages(['snapshot' => 'Thiếu thời điểm đọc kho hợp lệ. Hãy dùng dữ liệu mới từ web_auto 1.9.4 trở lên.']);
    }

    public static function inspect(NickOrder $order, AccountAutoJob $job, array $manifest, array $snapshot,
        ?\DateTimeInterface $lastWarehouseRead): string
    {
        $captureId = $manifest['captureId'] ?? null;
        if (!is_string($captureId) || !Str::isUuid($captureId) || $captureId !== ($snapshot['captureId'] ?? null)
            || ($manifest['snapshot'] ?? null) !== 'snapshot.json' || ($manifest['status'] ?? null) !== 'complete'
            || ($manifest['imageSource'] ?? null) !== 'native_game_framebuffer'
            || ($manifest['listingReady'] ?? null) !== true || !empty($manifest['error']) || !empty($manifest['warnings'])
            || ($snapshot['inventoryPartial'] ?? null) !== false) {
            throw ValidationException::withMessages(['manifest' => 'Cần hai tệp đầy đủ từ cùng lượt chụp mới bằng web_auto 1.9.4 trở lên.']);
        }
        $id = (int) ($job->snapshot['id'] ?? 0);
        $name = $job->snapshot['name'] ?? null;
        $server = $manifest['server'] ?? null;
        if ($id <= 0 || !is_string($name) || $name === '' || ($manifest['characterId'] ?? null) !== $id
            || ($snapshot['id'] ?? null) !== $id || ($manifest['character'] ?? null) !== $name
            || ($snapshot['name'] ?? null) !== $name || ($manifest['captureType'] ?? null) !== 'mid'
            || ($snapshot['captureType'] ?? null) !== 'mid' || !is_string($server) || trim($server) === ''
            || ($snapshot['server'] ?? null) !== $server
            || ServerGameLogin::where('name', trim($server))->pluck('id')->map(fn ($id) => (int) $id)->all() !== [(int) $job->server_game_id]) {
            throw ValidationException::withMessages(['snapshot' => 'Nhân vật, server đăng nhập hoặc kiểu chụp không khớp đơn này.']);
        }

        $started = self::time($manifest['startedAt'] ?? null);
        $ended = self::time($manifest['updatedAt'] ?? null);
        if ($started > $ended || $ended > now() || $started->getTimestamp() <= $order->created_at->getTimestamp()
            || ($order->recheck_at && $started < $order->recheck_at)) {
            throw ValidationException::withMessages(['manifest' => 'Thời điểm chụp phải sau khi mua, đủ thời gian chờ và không nằm trong tương lai.']);
        }
        // A player can open the bag before starting a capture. Check each actual read.
        foreach (['bag', 'equipped', 'chest'] as $section) {
            $at = self::time($snapshot['inventoryReadAt'][$section] ?? null);
            if ($at > $ended || $at->getTimestamp() <= $order->created_at->getTimestamp()
                || ($order->recheck_at && $at < $order->recheck_at)
                || ($order->reviewed_at && $order->inventory_review !== 'unknown' && $at <= $order->reviewed_at)
                || ($lastWarehouseRead && $at < $lastWarehouseRead)) {
                throw ValidationException::withMessages(['snapshot' => 'Dữ liệu kho đã cũ. Cần đọc lại cả ba phần sau khi mua hoặc khi đến hạn kiểm tra lại.']);
            }
        }
        $review = NickHandoverInventory::inspect($snapshot);
        if ($review === 'unknown') {
            throw ValidationException::withMessages(['snapshot' => 'Chưa xác định đủ thông tin đồ trong kho. Hãy kiểm tra thủ công.']);
        }
        return $review;
    }
}
