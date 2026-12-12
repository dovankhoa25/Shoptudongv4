<?php

// Loopback-only integration fixture. Game credentials remain in its encrypted temp DB.
require __DIR__.'/account-auto-fixture-support.php';
$root = accountAutoFixtureRoot();
require dirname(__DIR__, 2).'/vendor/autoload.php';
$storage = $root.'/storage';
foreach (['framework/cache/data', 'framework/sessions', 'framework/views', 'logs', 'app/private', 'app/public'] as $dir)
    if (!is_dir($storage.'/'.$dir)) mkdir($storage.'/'.$dir, 0700, true);
if (!is_file(getenv('DB_DATABASE'))) touch(getenv('DB_DATABASE'));
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->useStoragePath($storage);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
accountAutoFixtureConfig($root);
$mode = $argv[1] ?? 'setup';
if ($mode === 'verify') {
    echo json_encode(accountAutoFixtureReport(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}
if (!in_array($mode, ['setup', 'live-setup'], true)) throw new RuntimeException('Use setup, live-setup, or verify.');
if (Illuminate\Support\Facades\Schema::hasTable('account_auto_jobs'))
    throw new RuntimeException('Fixture already initialized; choose a new temp directory.');
$live = $mode === 'live-setup';
if ($live) {
    $json = getenv('ACCOUNT_AUTO_LIVE_ACCOUNTS_JSON');
    $entries = $json ? json_decode($json, true, 64, JSON_THROW_ON_ERROR) : [[
        'username' => getenv('ACCOUNT_AUTO_LIVE_USER'), 'password' => getenv('ACCOUNT_AUTO_LIVE_PASS'),
        'profile' => getenv('ACCOUNT_AUTO_LIVE_PROFILE') ?: 'newborn',
        'futureChest' => getenv('ACCOUNT_AUTO_LIVE_FUTURE_CHEST') === '1']];
    $host = trim(getenv('ACCOUNT_AUTO_LIVE_HOST') ?: '');
    $port = filter_var(getenv('ACCOUNT_AUTO_LIVE_PORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    $serverIndex = filter_var(getenv('ACCOUNT_AUTO_LIVE_SERVERINDEX'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
    if (!is_array($entries) || !array_is_list($entries) || !$entries || count($entries) > 50 || !$host || !$port || !$serverIndex)
        throw new RuntimeException('live-setup requires accounts JSON (or LIVE_USER/PASS), LIVE_HOST/PORT/SERVERINDEX.');
    foreach ($entries as $entry) {
        if (!is_array($entry) || !is_string($entry['username'] ?? null) || trim($entry['username']) === ''
            || !is_string($entry['password'] ?? null) || $entry['password'] === ''
            || !in_array($entry['profile'] ?? 'newborn', App\Services\AccountAutoService::TYPES, true))
            throw new RuntimeException('Invalid live fixture entry; credentials are intentionally omitted from this error.');
    }
} else {
    $entries = [['username' => 'private-loopback-fixture', 'password' => 'fixture-only-not-a-game-password', 'profile' => 'newborn']];
    $host = 'fixture.invalid'; $port = 14445; $serverIndex = 2;
}
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$owner = App\Models\User::factory()->create();
Spatie\Permission\Models\Permission::findOrCreate('nicks.create', 'web');
Spatie\Permission\Models\Role::findOrCreate('ctv', 'web');
$owner->assignRole('ctv')->givePermissionTo('nicks.create');
$server = App\Models\Server::create(['name' => $serverIndex.' sao', 'status' => true]);
$loginId = (int) Illuminate\Support\Facades\DB::table('server_game_login')->max('id') + 1;
Illuminate\Support\Facades\DB::table('server_game_login')->insert(['id' => $loginId, 'name' => 'Fixture game server', 'ip' => $host, 'port' => (string) $port]);
$game = App\Models\GameType::create(['name' => 'Account auto fixture']);
$categories = []; $jobs = [];
$service = app(App\Services\AccountAutoService::class);
foreach ($entries as $entry) {
    $profile = $entry['profile'] ?? 'newborn';
    if (!isset($categories[$profile])) {
        $category = App\Models\Category::create(['game_type_id' => $game->id, 'name' => 'Native capture fixture '.$profile, 'template' => 'default',
            'status' => 'active', 'is_public' => true, 'auto_capture_type' => $profile, 'auto_server_game_id' => $loginId,
            'auto_server_id' => $server->id, 'auto_server_index' => $serverIndex]);
        $owner->categories()->attach($category->id, ['can_post' => true]);
        $categories[$profile] = $category;
    }
    $job = $service->create($owner, ['request_id' => (string) Illuminate\Support\Str::uuid(),
        'account_name' => $entry['username'], 'account_password' => $entry['password'], 'category_id' => $categories[$profile]->id,
        'price' => $entry['price'] ?? 100000, 'description' => '', 'future_chest' => (bool) ($entry['futureChest'] ?? false)]);
    $jobs[] = ['id' => $job->id, 'categoryId' => $job->category_id, 'captureType' => $profile];
}
// This signing literal is public test data, never a deployment secret.
$meta = ['mode' => $mode, 'jobs' => $jobs, 'toolId' => 'nro-trading-v3',
    'secret' => 'account-auto-loopback-test-only-key-not-for-production',
    'preview' => rtrim(config('app.url'), '/').'/fixture', 'report' => rtrim(config('app.url'), '/').'/fixture.json'];
if (!$live) {
    $worker = '00000000-0000-4000-8000-000000000777'; $lease = (string) Illuminate\Support\Str::uuid();
    $endpoint = Illuminate\Support\Facades\DB::table('server_game_login')->where('id', $loginId)->first();
    $job->update(['status' => 'processing', 'worker_instance' => $worker, 'claim_key' => $worker,
        'capture_key' => $service->captureKey($job, $endpoint), 'lease_token' => $lease, 'phase' => 'capture',
        'lease_until' => now()->addMinutes(30), 'attempts' => 1]);
    $meta += ['id' => $job->id, 'leaseToken' => $lease, 'workerInstance' => $worker,
        'categoryId' => $job->category_id, 'captureType' => 'newborn'];
}
file_put_contents($root.'/fixture.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);