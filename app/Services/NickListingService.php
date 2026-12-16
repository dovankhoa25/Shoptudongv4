<?php

namespace App\Services;

use App\Helpers\AccountEncrypt;
use App\Models\Nick;
use Illuminate\Http\UploadedFile;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** Shared persistence for manual and tool-created listings. Callers validate and transact. */
class NickListingService
{
    public function create(array $attributes): Nick
    {
        if (!($attributes['requires_handover'] ?? false)) {
            NickPasswordCodes::rejectShared($attributes['user_id'], $attributes['account_password']);
        }
        $attributes['account_password'] = AccountEncrypt::encrypt($attributes['account_password']);

        return Nick::create($attributes);
    }

    public function attachUpload(Nick $nick, UploadedFile $image, int $position): Media
    {
        $media = $nick->addMedia($image)->toMediaCollection('images');

        return $this->position($nick, $media, $position);
    }

    public function copyImage(Nick $nick, Media $image, int $position): Media
    {
        // The source may live on the private staging disk. Use the same destination
        // collection/default disk as a manual upload; never expose the staging URL.
        $media = $image->copy($nick, 'images');
        foreach (['capture_lease_token', 'position', 'sha256'] as $property) {
            $media->forgetCustomProperty($property);
        }

        return $this->position($nick, $media, $position);
    }

    private function position(Nick $nick, Media $media, int $position): Media
    {
        $media->order_column = $position + 1;
        $media->save();
        if ($position === 0) {
            $nick->forceFill(['image' => $media->getUrl()])->save();
        }

        return $media;
    }
}
