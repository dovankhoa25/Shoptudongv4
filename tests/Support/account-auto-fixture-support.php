<?php

// This file is only loaded by the explicit loopback fixture entry points.
function accountAutoFixtureRoot(): string
{
    $root = getenv('ACCOUNT_AUTO_FIXTURE_ROOT');
    $normal = static fn ($path) => strtolower(str_replace('\\', '/', $path));
    $resolved = $root ? realpath($root) : false;
    $cache = getenv('APP_CONFIG_CACHE');
    if (!$resolved || getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite'
        || getenv('DB_DATABASE') !== $root.DIRECTORY_SEPARATOR.'fixture.sqlite'
        || !str_starts_with($normal($resolved), rtrim($normal(realpath(sys_get_temp_dir())), '/').'/')
        || !$cache || $normal(realpath(dirname($cache)) ?: '') !== $normal($resolved) || is_file($cache)) {
        throw new RuntimeException('Fixture requires a private temp root, explicit SQLite DB, and an unused APP_CONFIG_CACHE inside that root.');
    }
    // Providers register the rate limiter while booting; isolate its store before
    // bootstrap rather than replacing config only after it was resolved.
    foreach (['CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'sync', 'BROADCAST_CONNECTION' => 'null', 'SESSION_DRIVER' => 'file'] as $name => $value) {
        putenv($name.'='.$value); $_ENV[$name] = $_SERVER[$name] = $value;
    }
    return $root;
}

function accountAutoFixtureConfig(string $root): void
{
    $url = rtrim(getenv('APP_URL') ?: 'http://127.0.0.1', '/');
    if (!in_array(parse_url($url, PHP_URL_HOST), ['127.0.0.1', 'localhost', '::1'], true))
        throw new RuntimeException('Fixture APP_URL must use loopback.');
    // A public fixture-only key. Never export or use the deployment HMAC secret.
    config(['trading_v3.enabled' => true, 'trading_v3.tool_id' => 'nro-trading-v3',
        'trading_v3.hmac_secret' => 'account-auto-loopback-test-only-key-not-for-production',
        'app.url' => $url, 'media-library.disk_name' => 'public', 'filesystems.default' => 'local',
        'filesystems.disks.nick-staging' => ['driver' => 'local', 'root' => $root.'/storage/app/private/nick-staging', 'throw' => true],
        'filesystems.disks.public' => ['driver' => 'local', 'root' => $root.'/storage/app/public', 'url' => $url.'/fixture-media', 'visibility' => 'public', 'throw' => true],
        'cache.default' => 'file', 'cache.stores.file.path' => $root.'/storage/framework/cache/data',
        'queue.default' => 'sync', 'broadcasting.default' => 'null']);
    if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== getenv('DB_DATABASE'))
        throw new RuntimeException('Unsafe fixture database configuration.');
}

function accountAutoFixtureReport(): array
{
    $nicks = App\Models\Nick::withoutUserOwnedScope()->with('media')->orderBy('id')->get();
    return ['jobs' => App\Models\AccountAutoJob::orderBy('id')->get(['id', 'status', 'phase', 'capture_type', 'nick_id', 'error_code', 'progress_message']),
        'nickCount' => $nicks->count(), 'mediaCount' => Spatie\MediaLibrary\MediaCollections\Models\Media::count(),
        'cards' => $nicks->map(fn ($nick) => ['id' => $nick->id, 'categoryId' => $nick->category_id, 'price' => $nick->price,
            'cover' => $nick->image, 'images' => $nick->getMedia('images')->sortBy('order_column')->values()->map(fn ($image) => [
                'id' => $image->id, 'name' => $image->file_name, 'url' => $image->getUrl(), 'bytes' => $image->size,
                'sha256' => hash_file('sha256', $image->getPath()), 'order' => $image->order_column])])];
}
