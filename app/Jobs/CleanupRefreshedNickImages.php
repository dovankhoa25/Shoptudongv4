<?php

namespace App\Jobs;

use App\Models\Nick;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** Keep old public URLs alive while storefront caches refresh. */
final class CleanupRefreshedNickImages implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 90;
    public array $backoff = [60, 300, 900];

    public function __construct(public int $nickId, public array $mediaIds, public int $notBefore)
    {
        // Reuse the existing Redis media worker; never run inline by default.
        $this->onConnection('nick-media')->onQueue('nick-media');
    }

    public function handle(): void
    {
        $remaining = $this->notBefore - now()->timestamp;
        if ($remaining > 0) {
            // A sync driver ignores delay. Keep files instead of deleting early.
            if ($this->job && !$this->job instanceof SyncJob) $this->release($remaining);
            return;
        }
        Media::query()->where('model_type', (new Nick)->getMorphClass())->where('model_id', $this->nickId)
            ->where('collection_name', 'image-refresh-retired')->whereIn('id', $this->mediaIds)
            ->each(fn (Media $media) => $media->delete());
    }
}