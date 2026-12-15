<?php

namespace App\Services;

use App\Models\AccountAutoJob;
use Illuminate\Support\Facades\{DB, Storage, Validator};
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileNameNotAllowed;
use Spatie\MediaLibrary\MediaCollections\FileAdder;

/** Both upload formats share one lease, one position per PNG and the same retry rules. */
final class AccountAutoImages
{
    private const MAX_BODY = 32 * 1024 * 1024;
    private const MAX_METADATA = 512 * 1024;

    public function __construct(private readonly AccountAutoService $jobs) {}

    public static function limit(): int
    {
        $phpLimit = ini_parse_quantity((string) ini_get('post_max_size'));

        return $phpLimit > 0 ? min($phpLimit, self::MAX_BODY) : self::MAX_BODY;
    }

    /** The media package defaults to 10 MiB. Only these validated PNGs can use the full 20 MiB. */
    public static function withImageLimit(callable $store): mixed
    {
        $original = config('media-library.max_file_size');
        config(['media-library.max_file_size' => AccountAutoService::MAX_IMAGE_BYTES]);
        try {
            return $store();
        } finally {
            config(['media-library.max_file_size' => $original]);
        }
    }

    public static function fileName(string $name): string
    {
        abort_unless(strlen($name) <= 255 && basename(str_replace('\\', '/', $name)) === $name
            && !preg_match('/\p{C}/u', $name) && strlen($name) > 4 && str_ends_with(strtolower($name), '.png'),
            422, 'Tên ảnh không hợp lệ.');
        try {
            return app(FileAdder::class)->defaultSanitizer($name);
        } catch (FileNameNotAllowed) {
            abort(422, 'Tên ảnh không hợp lệ.');
        }
    }

    public function single(int $id, array $v): int
    {
        $bytes = base64_decode($v['base64'], true);
        abort_unless(is_string($bytes), 422, 'Ảnh sai nội dung.');
        $image = ['index' => (int) $v['index'], 'sha256' => $v['sha256'], 'name' => $v['name'], 'bytes' => strlen($bytes)];

        return $this->store($id, $v, [$image], $bytes, 0)[0]['id'];
    }

    /** Signed raw body = uint32be JSON length, UTF-8 metadata, concatenated PNGs. */
    public function batch(int $id, string $body): array
    {
        $length = strlen($body);
        abort_if($length > self::limit(), 413, 'Bộ ảnh vượt giới hạn một lần tải.');
        abort_if($length < 5, 422, 'Thiếu thông tin bộ ảnh.');
        $header = unpack('Nsize', $body)['size'];
        abort_unless($header > 0 && $header <= self::MAX_METADATA && $header + 4 < $length, 422, 'Độ dài thông tin bộ ảnh không hợp lệ.');
        $meta = json_decode(substr($body, 4, $header), true, 8);
        $images = $meta['images'] ?? null;
        abort_unless(is_array($images) && array_is_list($images) && count($images) >= 1
            && count($images) <= AccountAutoService::MAX_IMAGES, 422, 'Số ảnh không hợp lệ.');
        $lease = Validator::make($meta, ['workerInstance' => 'required|uuid', 'leaseToken' => 'required|uuid'])->validate();

        return $this->store($id, $lease, $images, $body, 4 + $header);
    }

    private function store(int $id, array $lease, array $images, string $body, int $offset): array
    {
        // Keep offsets, not two full galleries in memory. Check every PNG before touching storage.
        $entries = [];
        foreach ($images as $image) {
            $index = $image['index'] ?? null;
            $size = $image['bytes'] ?? null;
            $hash = $image['sha256'] ?? null;
            abort_unless(is_int($index) && $index >= 0 && $index < AccountAutoService::MAX_IMAGES && !isset($entries[$index])
                && is_int($size) && $size > 0 && $size <= AccountAutoService::MAX_IMAGE_BYTES && $offset + $size <= strlen($body)
                && is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash) && is_string($image['name'] ?? null),
                422, 'Vị trí, kích thước hoặc thông tin ảnh không hợp lệ.');
            $name = self::fileName($image['name']);
            $bytes = substr($body, $offset, $size);
            abort_unless(hash_equals($hash, hash('sha256', $bytes)), 422, 'Nội dung ảnh không khớp SHA-256.');
            $dimensions = @getimagesizefromstring($bytes);
            abort_unless($dimensions && ($dimensions['mime'] ?? null) === 'image/png'
                && $dimensions[0] > 0 && $dimensions[1] > 0 && $dimensions[0] <= 16384 && $dimensions[1] <= 16384
                && $dimensions[0] * $dimensions[1] <= 40000000 && str_ends_with($bytes, "\x00\x00\x00\x00IEND\xaeB\x60\x82"),
                422, 'Ảnh phải là PNG đầy đủ, tối đa 40 triệu pixel.');
            unset($bytes);
            $entries[$index] = compact('offset', 'size', 'hash', 'name');
            $offset += $size;
        }
        abort_unless($offset === strlen($body), 422, 'Kích thước bộ ảnh không khớp.');

        return DB::transaction(function () use ($id, $lease, $entries, $body) {
            $job = AccountAutoJob::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->jobs->assertLease($job, $lease);
            $staged = $job->media()->where('collection_name', 'capture-images')
                ->where('custom_properties->capture_lease_token', $lease['leaseToken'])
                ->get()->keyBy(fn ($media) => (int) $media->getCustomProperty('position'));
            // A conflicting retry must fail before writing even the first new file.
            foreach ($entries as $index => $entry) {
                $existing = $staged->get($index);
                if ($existing) {
                    abort_unless(hash_equals((string) $existing->getCustomProperty('sha256'), $entry['hash'])
                        && $existing->file_name === $entry['name'] && $existing->disk === 'nick-staging',
                        409, 'Vị trí ảnh đã có nội dung khác.');
                }
            }

            $result = [];
            $count = $staged->count();
            $disk = Storage::disk('nick-staging');
            foreach ($entries as $index => $entry) {
                $media = $staged->get($index);
                if (!$media) {
                    $media = self::withImageLimit(fn () => $job->addMediaFromString(substr($body, $entry['offset'], $entry['size']))
                        ->usingName($entry['name'])->usingFileName($entry['name'])
                        ->withCustomProperties(['capture_lease_token' => $lease['leaseToken'], 'position' => $index, 'sha256' => $entry['hash']])
                        ->setOrder($index + 1)->toMediaCollection('capture-images', 'nick-staging'));
                    $count++;
                } elseif (!$disk->exists($media->getPathRelativeToRoot())) {
                    abort_unless($disk->put($media->getPathRelativeToRoot(), substr($body, $entry['offset'], $entry['size'])),
                        503, 'Chưa khôi phục được ảnh. Hãy gửi lại.');
                }
                $result[] = ['index' => $index, 'id' => $media->id];
            }
            $this->jobs->phase($job, 'upload');
            $job->forceFill(['progress_message' => "Đã nhận {$count} ảnh.", 'lease_until' => now()->addMinutes(AccountAutoService::LEASE_MINUTES)])->save();

            return $result;
        }, 3);
    }
}
