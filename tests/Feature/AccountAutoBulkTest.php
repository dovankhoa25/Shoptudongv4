<?php

namespace Tests\Feature;

use App\Models\{AccountAutoJob, Category, GameType, Server, User};
use App\Services\{AccountAutoService, NickPasswordCodes};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

class AccountAutoBulkTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as private refreshIsolatedDatabase;
    }

    private User $seller;
    private int $login;
    private string $web = '/admin/games/accounts/auto';

    public function refreshDatabase(): void
    {
        // Refuse the operator's connection before RefreshDatabase can run any migration.
        if (config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || DB::connection()->getDriverName() !== 'sqlite') {
            throw new \LogicException('AccountAutoBulkTest requires an isolated SQLite :memory: connection.');
        }
        $this->refreshIsolatedDatabase();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        foreach (['nicks.create', 'nicks.manage', 'nicks.auto.bulk', 'nicks.password-codes'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        Role::findOrCreate('ctv', 'web');
        $this->seller = User::factory()->create(['username' => 'bulk-creator-fixture']);
        $this->seller->assignRole('ctv')->givePermissionTo(['nicks.create', 'nicks.auto.bulk']);
        $server = Server::create(['name' => 'Bulk fixture server', 'status' => true]);
        $this->login = (int) DB::table('server_game_login')->max('id') + 1;
        DB::table('server_game_login')->insert([
            'id' => $this->login, 'name' => 'SV fixture', 'ip' => 'fixture.invalid',
            'port' => '14445', 'server_id' => $server->id,
        ]);
        $game = GameType::create(['name' => 'Bulk account fixture']);
        foreach ([1 => 'Mid fixture', 2 => 'Newborn fixture'] as $id => $name) {
            Category::forceCreate(['id' => $id, 'game_type_id' => $game->id, 'name' => $name,
                'template' => 'default', 'status' => 'active', 'is_public' => true]);
            $this->seller->categories()->attach($id, ['can_post' => true]);
        }
        $this->actingAs($this->seller);
    }

    private function row(string $account = 'fixture-account', string $password = ' exact fixture password ',
        int $category = 2, ?int $price = 1000, ?string $description = null): string
    {
        $columns = [$account, $password, $this->login, $category];
        if ($price !== null || $description !== null) $columns[] = $price ?? '';
        if ($description !== null) $columns[] = $description;
        return implode('|', $columns);
    }

    private function bulk(string $text, array $options = []): array
    {
        return [...['request_id' => (string) Str::uuid(), 'format' => 'full', 'text' => $text], ...$options];
    }

    private function preview(array $data)
    {
        return $this->postJson($this->web.'/bulk/preview', $data);
    }

    private function create(array $data)
    {
        return $this->postJson($this->web.'/bulk', $data);
    }

    private function enableCodes(): void
    {
        Role::findByName('ctv', 'web')->givePermissionTo('nicks.password-codes');
        $this->seller->unsetRelation('roles');
        foreach (['null', 'null1', 'null5'] as $code) {
            NickPasswordCodes::save($this->seller, $code, ' secret fixture '.$code.' ');
        }
    }

    public function test_bulk_requires_its_own_permission_in_addition_to_posting_permission(): void
    {
        $payload = $this->bulk($this->row());
        $this->getJson($this->web.'/config')->assertOk()->assertJsonPath('data.can_bulk_create', true);
        $this->seller->revokePermissionTo('nicks.auto.bulk');
        $this->getJson($this->web.'/config')->assertOk()->assertJsonPath('data.can_bulk_create', false);
        $this->preview($payload)->assertForbidden();
        $this->create($payload)->assertForbidden();
        $this->seller->givePermissionTo('nicks.auto.bulk')->revokePermissionTo('nicks.create');
        $this->preview($payload)->assertForbidden();
        $this->create($payload)->assertForbidden();
        $this->assertDatabaseCount('account_auto_jobs', 0);
        $this->assertDatabaseCount('account_auto_batches', 0);
    }

    public function test_full_format_supports_common_price_per_line_price_optional_description_and_pipe_text(): void
    {
        $text = "\xEF\xBB\xBF".$this->row('no-description', price: null)."\r\n\r\n"
            .$this->row('own-price', price: 2300)."\r\n"
            .implode('|', ['description-only', ' unique fixture ', $this->login, 2, 'acc sơ sinh'])."\r\n"
            .$this->row('pipe-description', price: null, description: 'A | B | C');
        $payload = $this->bulk($text, ['default_price' => 7000]);
        $result = $this->preview($payload)->assertOk()->assertJsonPath('data.count', 4)
            ->assertDontSee('unique fixture')->assertDontSee('exact fixture password')->json('data.rows');
        $this->assertSame([1, 3, 4, 5], array_column($result, 'line'));
        $this->assertSame([7000, 2300, 7000, 7000], array_column($result, 'price'));
        $this->assertSame(['', '', 'acc sơ sinh', 'A | B | C'], array_column($result, 'description'));
        $this->assertDatabaseCount('account_auto_jobs', 0);
        $this->assertDatabaseCount('account_auto_batches', 0);
        $this->create($payload)->assertCreated()->assertJsonPath('data.count', 4)
            ->assertDontSee('exact fixture password')->assertDontSee('unique fixture');
        $jobs = AccountAutoJob::orderBy('id')->get();
        $this->assertSame(' exact fixture password ', $jobs[0]->account_password);
        $this->assertSame(' unique fixture ', $jobs[2]->account_password);
        $this->assertSame([7000, 2300, 7000, 7000], $jobs->pluck('price')->all());
        $this->assertSame('', $jobs[0]->description);
        $this->assertSame('A | B | C', $jobs[3]->description);
        foreach ($jobs as $job) {
            $this->assertSame($this->seller->id, $job->user_id);
            $this->assertSame('queued', $job->status);
            $this->assertNotSame($job->account_password, $job->getRawOriginal('account_password'));
        }
        $receipt = (array) DB::table('account_auto_batches')->first();
        $receiptJson = json_encode($receipt);
        $this->assertStringNotContainsString('exact fixture password', $receiptJson);
        $this->assertStringNotContainsString('unique fixture', $receiptJson);
        $this->assertCount(4, json_decode($receipt['job_ids'], true));
    }

    public function test_selected_formats_use_the_requested_column_order_and_shared_defaults(): void
    {
        $cases = [
            ['account_server_password_price', ['a', $this->login, ' pass a ', 1111], 1111],
            ['account_server_password', ['b', $this->login, ' pass b '], 9000],
            ['account_password_server_price', ['c', ' pass c ', $this->login, 3333], 3333],
            ['account_password_server', ['d', ' pass d ', $this->login], 9000],
            ['account_server_password_price', ['e', $this->login, ' pass e '], 9000],
            ['account_password_server_price', ['f', ' pass f ', $this->login, ''], 9000],
        ];
        foreach ($cases as [$format, $columns, $price]) {
            $payload = $this->bulk(implode('|', $columns), [
                'format' => $format, 'default_category_id' => 2, 'default_price' => 9000,
            ]);
            $this->preview($payload)->assertOk()->assertJsonPath('data.rows.0.price', $price)
                ->assertJsonPath('data.rows.0.category_id', 2)->assertJsonPath('data.rows.0.description', '');
            $id = $this->create($payload)->assertCreated()->json('data.jobs.0.id');
            $this->assertSame(' pass '.$columns[0].' ', AccountAutoJob::findOrFail($id)->account_password);
        }
        $this->assertDatabaseCount('account_auto_jobs', 6);
        $this->assertDatabaseCount('account_auto_batches', 6);
    }

    public function test_password_at_the_end_of_the_last_row_is_not_trimmed_by_http_middleware(): void
    {
        $payload = $this->bulk('last-row|'.$this->login.'|  leading and trailing  ', [
            'format' => 'account_server_password', 'default_category_id' => 2, 'default_price' => 1000,
        ]);
        $id = $this->create($payload)->assertCreated()->json('data.jobs.0.id');
        $this->assertSame('  leading and trailing  ', AccountAutoJob::findOrFail($id)->account_password);
        $this->assertNotSame('  leading and trailing  ', DB::table('account_auto_jobs')->where('id', $id)->value('account_password'));
    }

    public function test_presets_do_not_guess_column_order_or_accept_surplus_columns(): void
    {
        foreach ([
            ['account_server_password', 'bad|'.$this->login.'|password|1000'],
            ['account_password_server', 'bad|password|'.$this->login.'|1000'],
            ['account_server_password_price', 'bad|'.$this->login.'|password|1000|surplus'],
            ['account_password_server_price', 'bad|password|'.$this->login.'|1000|surplus'],
        ] as [$format, $text]) {
            $this->create($this->bulk($text, ['format' => $format, 'default_category_id' => 2,
                'default_price' => 1000]))->assertUnprocessable()->assertJsonValidationErrors('rows.1.format');
        }
        $this->create($this->bulk('bad|secret|'.$this->login, [
            'format' => 'account_server_password', 'default_category_id' => 2, 'default_price' => 1000,
        ]))->assertUnprocessable()->assertJsonValidationErrors('rows.1.server_game_id');
        $this->preview($this->bulk($this->row(), ['format' => 'auto-detect']))->assertUnprocessable()
            ->assertJsonValidationErrors('format');
        $this->assertDatabaseCount('account_auto_jobs', 0);
    }

    public function test_missing_category_and_price_are_reported_on_the_correct_physical_line(): void
    {
        $text = "\n".$this->row('valid')."\n\nbad|password|".$this->login;
        $this->create($this->bulk($text, ['format' => 'account_password_server']))
            ->assertUnprocessable();
        $this->create($this->bulk("\n\nbad|password|".$this->login, ['format' => 'account_password_server']))
            ->assertUnprocessable()->assertJsonValidationErrors(['rows.3.category_id', 'rows.3.price']);
        $this->create($this->bulk("\n".$this->row('valid')."\n".$this->row('bad', price: 0)))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.3.price');
        $this->assertDatabaseCount('account_auto_jobs', 0);
        $this->assertDatabaseCount('account_auto_batches', 0);
    }

    public function test_one_invalid_row_rolls_back_every_job_and_the_batch_receipt(): void
    {
        $payload = $this->bulk($this->row('valid')."\n".$this->row('forbidden-category', category: 10));
        $this->preview($payload)->assertUnprocessable()->assertJsonValidationErrors('rows.2.category_id');
        $this->create($payload)->assertUnprocessable()->assertJsonValidationErrors('rows.2.category_id');
        $this->assertDatabaseCount('account_auto_jobs', 0);
        $this->assertDatabaseCount('account_auto_batches', 0);
    }

    public function test_duplicates_within_batch_and_existing_jobs_are_not_partially_queued(): void
    {
        $this->create($this->bulk($this->row('Dupe')."\n".$this->row('dupe')))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.2.account_name');
        $this->assertDatabaseCount('account_auto_jobs', 0);
        $this->create($this->bulk($this->row('already-queued')))->assertCreated();
        $payload = $this->bulk($this->row('would-be-new')."\n".$this->row('already-queued'));
        $this->preview($payload)->assertUnprocessable()->assertJsonValidationErrors('rows.2.account_name');
        $this->create($payload)->assertUnprocessable()->assertJsonValidationErrors('rows.2.account_name');
        $this->assertDatabaseCount('account_auto_jobs', 1);
        $this->assertDatabaseCount('account_auto_batches', 1);
        $this->assertDatabaseMissing('account_auto_jobs', ['account_name' => 'would-be-new']);
    }

    public function test_retry_of_the_same_batch_is_durable_and_full_payload_changes_conflict(): void
    {
        $payload = $this->bulk($this->row('first')."\n".$this->row('second'));
        $jobs = $this->create($payload)->assertCreated()->json('data.jobs');
        $this->create($payload)->assertCreated()->assertJsonPath('data.jobs', $jobs);
        foreach ([
            $this->row('first'),
            $payload['text']."\n".$this->row('third'),
            $this->row('first', price: 2000)."\n".$this->row('second'),
            $this->row('second')."\n".$this->row('first'),
        ] as $changed) {
            $this->create([...$payload, 'text' => $changed])->assertConflict();
        }
        $this->assertDatabaseCount('account_auto_jobs', 2);
        $this->assertDatabaseCount('account_auto_batches', 1);
    }

    public function test_password_aliases_resolve_only_the_posters_role_scoped_secrets(): void
    {
        $this->enableCodes();
        $payload = $this->bulk(implode("\n", [
            $this->row('code-zero', 'null', 1),
            $this->row('code-one', 'null1', 1),
            $this->row('code-five', 'null5', 1),
        ]));
        $this->preview($payload)->assertOk()->assertJsonPath('data.count', 3)
            ->assertJsonPath('data.rows.0.password_code', 'null')
            ->assertJsonPath('data.rows.1.password_code', 'null1')
            ->assertJsonPath('data.rows.2.password_code', 'null5')->assertDontSee('secret fixture');
        $this->create($payload)->assertCreated()->assertDontSee('secret fixture');
        foreach (AccountAutoJob::orderBy('id')->get() as $index => $job) {
            $code = ['null', 'null1', 'null5'][$index];
            $this->assertSame($code, $job->password_code);
            $this->assertSame(' secret fixture '.$code.' ', $job->account_password);
        }
        // Retry must return the original receipt even if the CTV changes the configured secret afterward.
        NickPasswordCodes::save($this->seller, 'null1', ' changed fixture secret ');
        $this->create($payload)->assertCreated()->assertJsonPath('data.count', 3);
        $this->assertDatabaseCount('account_auto_jobs', 3);
        $other = User::factory()->create();
        $other->assignRole('ctv')->givePermissionTo(['nicks.create', 'nicks.auto.bulk']);
        $other->categories()->attach(1, ['can_post' => true]);
        $this->actingAs($other)->create($this->bulk($this->row('other-owner-code', 'null1', 1)))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.1.account_password')->assertDontSee('secret fixture');
        $this->assertDatabaseCount('account_auto_jobs', 3);
    }

    public function test_alias_role_missing_or_wrong_category_never_creates_a_job(): void
    {
        $this->seller->givePermissionTo('nicks.password-codes');
        $this->create($this->bulk($this->row('direct-permission-only', 'null1', 1)))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.1.account_password');
        $this->enableCodes();
        $this->create($this->bulk($this->row('newborn-code', 'null1', 2)))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.1.category_id');
        $this->create($this->bulk($this->row('unset-code', 'null2', 1)))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.1.account_password');
        $this->assertDatabaseCount('account_auto_jobs', 0);
        $this->assertDatabaseCount('account_auto_batches', 0);
    }

    public function test_common_future_checkbox_applies_only_to_mid_accounts(): void
    {
        $payload = $this->bulk($this->row('mid', category: 1)."\n".$this->row('newborn', category: 2), ['future_chest' => true]);
        $this->create($payload)->assertCreated();
        $jobs = AccountAutoJob::orderBy('id')->get();
        $this->assertSame('mid', $jobs[0]->capture_type);
        $this->assertTrue($jobs[0]->future_chest);
        $this->assertSame('newborn', $jobs[1]->capture_type);
        $this->assertFalse($jobs[1]->future_chest);
    }

    public function test_batch_limit_counts_nonblank_accounts_and_rejects_excess_before_writes(): void
    {
        $rows = array_map(fn ($i) => $this->row('row-'.$i), range(1, 201));
        $this->create($this->bulk(implode("\n\n", $rows)))->assertUnprocessable()->assertJsonValidationErrors('text');
        $this->assertDatabaseCount('account_auto_jobs', 0);
        $this->assertDatabaseCount('account_auto_batches', 0);
        $this->preview($this->bulk(" \n\t\n"))->assertUnprocessable()->assertJsonValidationErrors('text');
    }

    public function test_invalid_login_server_and_numeric_looking_invalid_price_are_not_guessed(): void
    {
        DB::table('server_game_login')->where('id', $this->login)->update(['port' => '0']);
        $this->create($this->bulk($this->row('bad-server')))->assertUnprocessable()
            ->assertJsonValidationErrors('rows.1.server_game_id');
        DB::table('server_game_login')->where('id', $this->login)->update(['port' => '14445']);
        foreach (['1.000', '-100', '0'] as $price) {
            $text = implode('|', ['bad-price', 'private numeric fixture', $this->login, 2, $price]);
            $this->preview($this->bulk($text, ['default_price' => 9000]))->assertUnprocessable()
                ->assertJsonValidationErrors('rows.1.price')->assertDontSee('private numeric fixture');
        }
        $this->assertDatabaseCount('account_auto_jobs', 0);
    }

    public function test_validation_without_json_accept_stays_json_and_does_not_flash_the_list(): void
    {
        $text = 'secret-account|sensitive-fixture-password|'.$this->login.'|2|0';
        $response = $this->post($this->web.'/bulk', $this->bulk($text));
        $response->assertUnprocessable()->assertHeader('Content-Type', 'application/json')
            ->assertJsonValidationErrors('rows.1.price')->assertDontSee('sensitive-fixture-password')
            ->assertSessionMissing('_old_input.text');
        $this->assertDatabaseCount('account_auto_jobs', 0);
    }

    public function test_monitoring_shows_creator_but_preserves_ownership_and_private_fields(): void
    {
        $ownId = $this->create($this->bulk($this->row('own-visible')))->assertCreated()->json('data.jobs.0.id');
        $other = User::factory()->create(['username' => 'other-bulk-fixture']);
        $other->assignRole('ctv')->givePermissionTo(['nicks.create', 'nicks.auto.bulk']);
        $other->categories()->attach(2, ['can_post' => true]);
        $this->actingAs($other);
        $otherId = $this->create($this->bulk($this->row('other-private')))->assertCreated()->json('data.jobs.0.id');
        $this->actingAs($this->seller);
        $response = $this->getJson($this->web)->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $ownId)
            ->assertJsonPath('data.data.0.created_by.id', $this->seller->id)
            ->assertJsonPath('data.data.0.created_by.username', 'bulk-creator-fixture')
            ->assertDontSee('other-private')->assertDontSee('exact fixture password');
        $this->assertArrayNotHasKey('account_password', $response->json('data.data.0'));
        $this->assertArrayNotHasKey('email', $response->json('data.data.0.created_by'));
        $admin = User::factory()->create();
        Role::findOrCreate('admin', 'web');
        $admin->assignRole('admin')->givePermissionTo('nicks.create');
        $jobs = $this->actingAs($admin)->getJson($this->web)->assertOk()->assertJsonPath('data.total', 2)
            ->assertDontSee('exact fixture password')->json('data.data');
        $this->assertSame([$otherId, $ownId], array_column($jobs, 'id'));
        $this->assertSame(['other-bulk-fixture', 'bulk-creator-fixture'], array_column(array_column($jobs, 'created_by'), 'username'));
    }
}
