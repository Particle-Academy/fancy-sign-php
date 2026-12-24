<?php

declare(strict_types=1);

use FancySign\Chain\EventChain;
use FancySign\Events\EnvelopeEventRecorded;
use FancySign\Laravel\DatabaseRepository;
use FancySign\Listener\SignListener;
use FancySign\Repository\AtomicRepository;
use FancySign\Repository\InMemoryRepository;
use FancySign\Repository\Repository;
use FancySign\SignError;
use FancySign\Signing;
use FancySign\Tests\Support\TestApp;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;

/** Native mode is opt-in and refuses any database outside our disposable cluster. */
function f388Boot(): void
{
    $database = getenv('SIGN388_PG_DATABASE');
    if ($database === false || $database === '') {
        TestApp::boot();

        return;
    }
    $port = (int) getenv('SIGN388_PG_PORT');
    $directory = str_replace('\\', '/', (string) getenv('SIGN388_PG_ROOT'));
    if ($port < 10000 || preg_match('/^sign388_[a-f0-9]+$/D', $database) !== 1
        || ! str_starts_with($directory, 'E:/_scratch/sign-atomic-388-evidence/cluster-')) {
        throw new RuntimeException('Refusing a database outside the owned disposable test cluster.');
    }
    $config = ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => $port, 'database' => $database,
        'username' => 'sign388', 'password' => (string) getenv('SIGN388_PG_PASSWORD'), 'charset' => 'utf8',
        'prefix' => '', 'search_path' => 'public', 'sslmode' => 'disable'];
    $pdo = new PDO("pgsql:host=127.0.0.1;port={$port};dbname={$database}", 'sign388', $config['password']);
    $identity = $pdo->query("select current_database() as database, current_setting('data_directory') as directory")->fetch(PDO::FETCH_ASSOC);
    if ($identity['database'] !== $database || str_replace('\\', '/', $identity['directory']) !== $directory) {
        throw new RuntimeException('Refusing an unexpected PostgreSQL identity.');
    }
    // This database was created by native.py for this attempt, never a shared database.
    $pdo->exec('DROP SCHEMA public CASCADE; CREATE SCHEMA public');
    TestApp::boot(['database.default' => 'sign388', 'database.connections.sign388' => $config]);
}

function f388Rows(): string
{
    return serialize(array_map(fn (string $table) => DB::table('fancy_sign_'.$table)->get()->all(),
        ['envelopes', 'events', 'links', 'otps', 'sessions', 'hits', 'org_settings', 'blobs']));
}

afterEach(function (): void {
    if (Container::getInstance()->bound('db')) {
        DB::disconnect();
    }
    Facade::clearResolvedInstances();
    Container::setInstance(null);
});

it('refuses bounded sender values before any database row or mail changes', function (string $operation, string $bad) {
    f388Boot();
    $s = app(Signing::class);
    $h = ['signing' => $s, 'mailer' => TestApp::$mailer];
    $id = $s->create(fdmInput(), 'user:1')['id'];
    if (in_array($operation, ['invite', 'remind'], true)) {
        $s->send($id, 'user:1');
    }
    if ($operation === 'attachFinal') {
        $s->send($id, 'user:1');
        fdmSignAs($h, $id, 'alice');
    }
    $before = f388Rows();
    $mailed = count(TestApp::$mailer->sent);
    $call = match ($operation) {
        'create' => fn () => $s->create(fdmInput(), $bad),
        'update' => fn () => $s->update($id, ['title' => 'Changed'], $bad),
        'send' => fn () => $s->send($id, $bad),
        'void' => fn () => $s->void($id, 'Test', $bad),
        'invite' => fn () => $s->invite($id, 'alice', $bad),
        'remind' => fn () => $s->remind($id, $bad),
        'attachFinal' => fn () => $s->attachFinal($id, str_repeat('a', 64), 10, $bad),
        'settings' => fn () => $s->setOrgSettings('org:1', [], $bad),
    };
    try {
        $call();
        test()->fail('Expected invalid_request before any write.');
    } catch (SignError $e) {
        expect($e->errorCode)->toBe('invalid_request');
    }
    expect(f388Rows())->toBe($before)->and(TestApp::$mailer->sent)->toHaveCount($mailed);
})->with(['create', 'update', 'send', 'void', 'invite', 'remind', 'attachFinal', 'settings'])
    ->with(['192 ASCII characters' => [str_repeat('a', 192)], '192 multibyte characters' => [str_repeat('界', 192)], 'NUL' => ["user\0name"]]);

it('refuses an invalid organisation id before creating its envelope or data blob', function (string $org) {
    f388Boot();
    $before = f388Rows();
    fsExpectError(fn () => app(Signing::class)->create(fdmInput(), 'user:1', $org), 'invalid_request');
    expect(f388Rows())->toBe($before);
})->with([
    '65 characters' => [str_repeat('o', 65)],
    'NUL' => ["org\0id"],
    'invalid UTF-8' => ["org\xff"],
]);

it('accepts exact character boundaries including multibyte text', function () {
    f388Boot();
    $s = app(Signing::class);
    $actor = str_repeat('界', 191);
    $org = str_repeat('o', 64);
    $id = $s->create(fdmInput(), $actor, $org)['id'];
    $s->send($id, $actor);
    $s->void($id, 'Done', $actor);
    $s->setOrgSettings($org, [], $actor);
    expect($s->envelope($id)['status'])->toBe('voided')
        ->and(array_column($s->events($id), 'actor'))->each->toBe($actor)
        ->and(EventChain::verify($s->events($id))['ok'])->toBeTrue();
});

it('rolls the status back if the matching event insert fails', function (string $operation) {
    f388Boot();
    $s = app(Signing::class);
    $id = $operation === 'create' ? null : $s->create(fdmInput(), 'user:1')['id'];
    $before = f388Rows();
    $type = match ($operation) {
        'create' => 'envelope.created', 'send' => 'envelope.sent', 'void' => 'envelope.voided',
    };
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($type): void {
        if (str_starts_with(strtolower($query), 'insert into "fancy_sign_events"') && in_array($type, $bindings, true)) {
            throw new RuntimeException('Planted event insert failure.');
        }
    });
    $call = match ($operation) {
        'create' => fn () => $s->create(fdmInput(), 'user:1'),
        'send' => fn () => $s->send($id, 'user:1'),
        'void' => fn () => $s->void($id, 'Test', 'user:1'),
    };
    expect($call)->toThrow(RuntimeException::class, 'Planted event insert failure.')
        ->and(f388Rows())->toBe($before);
})->with(['create', 'send', 'void']);

it('does not append a status event when its envelope write fails', function () {
    f388Boot();
    $s = app(Signing::class);
    $h = ['signing' => $s, 'mailer' => TestApp::$mailer];
    $id = fdmSent($h)['id'];
    $token = fdmInvite($h, $id, 'alice');
    $session = fdmOpen($h, $token, 'alice');
    $before = f388Rows();
    DB::connection()->beforeExecuting(function (string $query): void {
        if (str_starts_with(strtolower($query), 'update "fancy_sign_envelopes"')) {
            throw new RuntimeException('Planted envelope write failure.');
        }
    });
    expect(fn () => $s->decline($token, $session, 'No', fsCtx()))->toThrow(RuntimeException::class, 'Planted envelope write failure.')
        ->and(f388Rows())->toBe($before);
});

it('has no unrelated candidate or shared store in its database repository', function () {
    f388Boot();
    expect(app(Repository::class))->toBeInstanceOf(DatabaseRepository::class);
});

dataset('bounded storage columns', [
    ['envelopes', 'id', 26], ['envelopes', 'org_id', 64], ['envelopes', 'status', 16],
    ['envelopes', 'created_by', 191], ['envelopes', 'created_at', 32],
    ['events', 'envelope_id', 26], ['events', 'at', 32], ['events', 'type', 32],
    ['events', 'actor', 191], ['events', 'source', 8], ['events', 'ip', 45],
    ['events', 'prev_hash', 64], ['events', 'hash', 64],
    ['links', 'token_hash', 64], ['links', 'envelope_id', 26], ['links', 'signer_id', 64],
    ['otps', 'key', 191], ['otps', 'hash', 64],
    ['sessions', 'hash', 64], ['sessions', 'envelope_id', 26], ['sessions', 'signer_id', 64],
    ['hits', 'key', 191], ['org_settings', 'org_id', 64], ['org_settings', 'per_page', 16],
    ['org_settings', 'updated_by', 191], ['org_settings', 'updated_at', 32],
    ['org_settings', 'final_page', 8], ['org_settings', 'order', 12], ['blobs', 'key', 191],
]);

/** Exercise each public store write, not just a length helper in isolation. */
function f388Write(Repository $repo, string $table, string $column, string $bad): void
{
    $row = match ($table) {
        'envelopes' => ['id' => 'E1', 'org_id' => null, 'status' => 'draft', 'created_by' => 'user:1', 'created_at' => '2026-12-24T12:00:00Z'],
        'events' => ['envelope_id' => 'E1', 'seq' => 1, 'at' => '2026-12-24T12:00:00Z', 'type' => 'envelope.created', 'actor' => 'user:1',
            'source' => 'server', 'ip' => null, 'user_agent' => null, 'data' => [], 'prev_hash' => str_repeat('0', 64), 'hash' => str_repeat('a', 64)],
        'links' => ['token_hash' => str_repeat('a', 64), 'envelope_id' => 'E1', 'signer_id' => 'alice'],
        'otps' => ['key' => 'otp:1', 'hash' => str_repeat('a', 64), 'expires_at' => 1000, 'attempts' => 0],
        'sessions' => ['hash' => str_repeat('a', 64), 'envelope_id' => 'E1', 'signer_id' => 'alice', 'expires_at' => 1000],
        'hits' => ['key' => 'hit:1'],
        'org_settings' => ['org_id' => 'org:1', 'per_page' => 'none', 'final_page' => 'always', 'order' => 'parallel', 'updated_by' => 'user:1', 'updated_at' => '2026-12-24T12:00:00Z'],
        'blobs' => ['key' => 'blob:1'],
    };
    $row[$column] = $bad;
    match ($table) {
        'envelopes' => $repo->saveEnvelope($row),
        'events' => $repo->appendEvent('E1', fn () => $row),
        'links' => $repo->putLink($row['token_hash'], $row['envelope_id'], $row['signer_id']),
        'otps' => $repo->putOtp($row['key'], array_diff_key($row, ['key' => true])),
        'sessions' => $repo->putSession($row['hash'], array_diff_key($row, ['hash' => true])),
        'hits' => $repo->hit($row['key'], 60, 1000),
        'org_settings' => $repo->saveOrgSettings($row),
        'blobs' => $repo->putBlob($row['key'], 'test'),
    };
}

it('refuses every bounded storage column before a database write', function (string $table, string $column, int $max) {
    f388Boot();
    $before = f388Rows();
    fsExpectError(fn () => f388Write(app(Repository::class), $table, $column, str_repeat('界', $max + 1)), 'invalid_request');
    expect(f388Rows())->toBe($before);
})->with('bounded storage columns');

it('refuses overlong values in every bounded memory-store column', function (string $table, string $column, int $max) {
    $repo = new InMemoryRepository;
    $before = serialize($repo);
    fsExpectError(fn () => f388Write($repo, $table, $column, str_repeat('界', $max + 1)), 'invalid_request');
    expect(serialize($repo))->toBe($before);
})->with('bounded storage columns');

it('rolls back writes made inside a failed memory append callback', function () {
    $repo = new InMemoryRepository;
    $repo->saveEnvelope(['id' => 'E1', 'org_id' => null, 'status' => 'draft', 'created_by' => 'user:1', 'created_at' => '2026-12-24T12:00:00Z']);
    $before = serialize($repo);
    expect(fn () => $repo->appendEvent('E1', function () use ($repo): never {
        $env = $repo->envelope('E1');
        $env['status'] = 'voided';
        $repo->saveEnvelope($env);
        throw new RuntimeException('Planted append failure.');
    }))->toThrow(RuntimeException::class, 'Planted append failure.')
        ->and(serialize($repo))->toBe($before);
});

it('keeps completion status and both completion events atomic on a storage failure', function (string $mode, string $failure) {
    f388Boot();
    $s = app(Signing::class);
    $h = ['signing' => $s, 'mailer' => TestApp::$mailer];
    $id = $mode === 'data' ? fdmSent($h)['id'] : fsSent($h)['id'];
    if ($mode === 'data') {
        $token = fdmInvite($h, $id, 'alice');
        $session = fdmOpen($h, $token, 'alice');
    } else {
        [$token, $session] = fsViewing($h);
    }
    $heard = [];
    Event::listen(EnvelopeEventRecorded::class,
        function ($event) use (&$heard): void {
            $heard[] = $event->eventType;
        });
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($failure): void {
        $query = strtolower($query);
        $target = $failure === 'seal event'
            ? str_starts_with($query, 'insert into "fancy_sign_events"') && in_array('seal.applied', $bindings, true)
            : str_starts_with($query, 'update "fancy_sign_envelopes"') && in_array('completed', $bindings, true);
        if ($target) {
            throw new RuntimeException('Planted completion storage failure.');
        }
    });
    $call = $mode === 'data' ? fn () => fdmSign($h, $token, $session, 'alice') : fn () => fsSign($h, $token, $session);
    expect($call)->toThrow(RuntimeException::class, 'Planted completion storage failure.');
    $types = array_column($s->events($id), 'type');
    expect($s->envelope($id)['status'])->toBe('sent')
        ->and($s->envelope($id)['completion'])->toBeNull()
        ->and($types)->not->toContain('envelope.completed')->not->toContain('seal.applied')
        ->and($heard)->not->toContain('envelope.completed')->not->toContain('seal.applied');
})->with(['pdf', 'data'])->with(['seal event', 'completed envelope']);

it('rolls back a failed completion in the real memory store without notifying the host', function (string $mode) {
    $h = fsHarness();
    $memory = $h['repo'];
    $fail = false;
    // Fault injection delegates every operation, including transactions, to
    // the real shipped memory store. Only the final envelope write throws.
    $repo = test()->createMock(AtomicRepository::class);
    foreach (get_class_methods(AtomicRepository::class) as $method) {
        if ($method !== 'saveEnvelope') {
            $repo->method($method)->willReturnCallback(fn (...$args) => $memory->{$method}(...$args));
        }
    }
    $repo->method('saveEnvelope')->willReturnCallback(function (array $env) use ($memory, &$fail): void {
        if ($fail && $env['status'] === 'completed') {
            throw new RuntimeException('Planted memory completion failure.');
        }
        $memory->saveEnvelope($env);
    });
    $listener = new class implements SignListener
    {
        public array $types = [];

        public function recorded(EnvelopeEventRecorded $event): void
        {
            $this->types[] = $event->eventType;
        }
    };
    $s = new Signing(repo: $repo, mailer: $h['mailer'], sealSecretKey: $h['keys']['secret'], appKey: str_repeat('k', 32),
        linkUrl: fn (string $token) => 'https://app.example.test/sign/'.$token, clock: $h['clock'], listener: $listener);
    $h['signing'] = $s;
    $id = $mode === 'data' ? fdmSent($h)['id'] : fsSent($h)['id'];
    if ($mode === 'data') {
        $token = fdmInvite($h, $id, 'alice');
        $session = fdmOpen($h, $token, 'alice');
    } else {
        [$token, $session] = fsViewing($h);
    }
    $fail = true;
    $call = $mode === 'data' ? fn () => fdmSign($h, $token, $session, 'alice') : fn () => fsSign($h, $token, $session);
    expect($call)->toThrow(RuntimeException::class, 'Planted memory completion failure.')
        ->and($s->envelope($id)['status'])->toBe('sent')
        ->and($s->envelope($id)['completion'])->toBeNull()
        ->and(array_column($s->events($id), 'type'))->not->toContain('envelope.completed')->not->toContain('seal.applied')
        ->and($listener->types)->not->toContain('envelope.completed')->not->toContain('seal.applied');
})->with(['pdf', 'data']);
