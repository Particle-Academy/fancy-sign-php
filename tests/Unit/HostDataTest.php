<?php

declare(strict_types=1);

use FancySign\Chain\EventChain;
use FancySign\Laravel\DatabaseRepository;
use FancySign\Repository\InMemoryRepository;
use FancySign\Repository\Repository;
use FancySign\SignError;
use FancySign\Signing;
use FancySign\StepUp\StepUpVerifier;
use FancySign\Support\HostData;
use FancySign\Tests\Support\FakeMailer;
use FancySign\Tests\Support\FrozenClock;
use FancySign\Tests\Support\TestApp;
use FancySign\Verify\Verifier;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;

/*
 * Data the HOST supplies (step-up evidence, actors, titles, names, labels,
 * reasons, config) reaches the chain or a sealed record. What cannot be hashed
 * is refused with a SignError BEFORE a code is spent, an event appended or a
 * status saved: the store is byte for byte what it was.
 */

afterEach(function (): void {
    Facade::clearResolvedInstances();
    Container::setInstance(null);
});

/** A host's step-up whose answer a test can change between two attempts. */
final class FhdStepUp implements StepUpVerifier
{
    /** @param array<array-key, mixed> $evidence */
    public function __construct(public array $evidence) {}

    public function verify(string $envelopeId, string $signerId, string $asSentSha256, array $assertion): ?array
    {
        return $this->evidence;
    }
}

function fhdHarness(array $evidence, ?Repository $repo = null): array
{
    $keys = fsKeys();
    $stepUp = new FhdStepUp($evidence);
    $mailer = new FakeMailer();
    $repo ??= new InMemoryRepository();
    $signing = new Signing(repo: $repo, mailer: $mailer, sealSecretKey: $keys['secret'], appKey: str_repeat('k', 32),
        linkUrl: fn (string $token): string => 'https://app.example.test/sign/'.$token, clock: new FrozenClock(), stepUp: $stepUp);

    return ['signing' => $signing, 'mailer' => $mailer, 'repo' => $repo, 'keys' => $keys, 'stepUp' => $stepUp];
}

/**
 * Alice, one call away from signing under step-up.
 *
 * @return array{0: string, 1: Closure(): array<string, mixed>} the envelope id, and the sign call (the same accept code every time)
 */
function fhdReady(array $h, string $mode): array
{
    if ($mode === 'data') {
        $id = fdmSent($h, ['settings' => ['mode' => 'data', 'step_up' => 'passkey']])['id'];
        $token = fdmInvite($h, $id, 'alice');
        $session = fdmOpen($h, $token, 'alice');
    } else {
        $id = fsSent($h, ['step_up' => 'passkey'])['id'];
        [$token, $session] = fsViewing($h);
    }
    $fields = array_fill_keys(array_column($h['signing']->signerView($token, $session)['fields'], 'id'), true);
    $h['signing']->requestCode($token, 'accept', fsCtx(), $session);
    $input = ['fields' => $fields, 'mark' => fsMark(), 'adoption' => $h['signing']->config()->adoptionText(),
        'code' => $h['mailer']->code('alice@example.com', 'accept'), 'passkey' => ['id' => 'x']] + ($mode === 'data' ? ['data_sha256' => FDM_QUOTE_SHA] : []);

    return [$id, fn (): array => $h['signing']->sign($token, $session, $input, fsCtx())];
}

/** The refusal `$fn` makes. Anything that is not a SignError is the defect, and fails the test as itself. */
function fhdRefusal(callable $fn): SignError
{
    try {
        $fn();
    } catch (SignError $e) {
        // The message goes on the wire, so it must itself be JSON.
        expect(json_encode($e->envelope('r1')))->toBeString();

        return $e;
    }
    throw new RuntimeException('expected a SignError, nothing was thrown');
}

function fhdNested(int $levels): array
{
    $v = ['leaf' => 1];
    for ($i = 1; $i < $levels; $i++) {
        $v = ['in' => $v];
    }

    return $v;
}

// ---------------------------------------------------------------- step-up evidence

dataset('bad evidence', [
    'a float' => [fn () => ['score' => 0.5], 'float'],
    'an integral float' => [fn () => ['score' => 1.0], 'float'],
    'a float inside a list inside an object' => [fn () => ['a' => (object) ['b' => [1, 2.5]]], 'a.b.1 is a float'],
    'a key starting with NUL' => [fn () => ["\0secret" => 'x'], 'NUL'],
    'a nested key starting with NUL' => [fn () => ['a' => ["\0*\0b" => 'x']], 'NUL'],
    'a value that is not UTF-8' => [fn () => ['device' => "caf\xE9"], 'UTF-8'],
    'a key that is not UTF-8' => [fn () => ["caf\xE9" => 'x'], 'UTF-8'],
    'nested deeper than an export can be read back' => [fn () => fhdNested(HostData::MAX_DEPTH + 1), 'nested'],
    'an object that is not JSON' => [fn () => ['e' => new class { public string $x = "\xFF"; }], 'JSON'],
    'an object holding a float' => [fn () => ['e' => new class { public float $x = 0.5; }], 'float'],
    'a resource' => [fn () => ['f' => fopen('php://memory', 'r')], 'cannot be recorded'],
]);

it('refuses bad step-up evidence before the code is spent, and the same code still signs', function (string $mode, Closure $bad, string $why) {
    $h = fhdHarness($bad());
    [$id, $sign] = fhdReady($h, $mode);
    $before = serialize($h['repo']);

    $e = fhdRefusal($sign);
    expect($e->errorCode)->toBe('invalid_request')
        ->and($e->getMessage())->toContain('step-up evidence')->toContain($why)
        ->and(serialize($h['repo']))->toBe($before);

    $h['stepUp']->evidence = ['credential_id' => 'cred-1', 'sign_count' => 7];
    expect($sign()['signer']['status'])->toBe('signed')
        ->and($h['signing']->envelope($id)['status'])->toBe('completed')
        ->and(EventChain::verify($h['signing']->events($id))['ok'])->toBeTrue();
})->with(['pdf', 'data'])->with('bad evidence');

it('refuses evidence that contains itself, instead of exhausting memory', function () {
    $loop = ['a' => 1];
    $loop['self'] = &$loop;
    $h = fhdHarness($loop);
    [, $sign] = fhdReady($h, 'data');
    $before = count($h['repo']->events($h['signing']->listEnvelopes()[0]['id']));

    expect(fhdRefusal($sign)->getMessage())->toContain('nested')
        ->and($h['repo']->events($h['signing']->listEnvelopes()[0]['id']))->toHaveCount($before);
});

it('still records every kind of evidence it could hash, unchanged', function (string $mode) {
    $evidence = ['sign_count' => 9007199254740993, 'max' => PHP_INT_MAX, 'uv' => true, 'none' => null, 'empty' => [], 'object' => new stdClass(),
        '10' => 'ten', '9' => 'nine', "in\0side" => "NUL \0 in text", 'text' => "\u{6570}\u{2028}", 'list' => [1, 'a', ['b' => 2]]];
    $h = fhdHarness($evidence);
    [$id, $sign] = fhdReady($h, $mode);
    $sign();
    $signed = array_column($h['signing']->events($id), null, 'type')['signer.signed'];

    expect($signed['data']['step_up'])->toEqual($evidence)
        ->and($signed['data']['step_up']['sign_count'])->toBe(9007199254740993)
        ->and(array_keys($signed['data']['step_up']))->toBe(array_keys($evidence));
})->with(['pdf', 'data']);

it('reads evidence at the depth limit back from an export, and through the public verifier', function () {
    $h = fhdHarness(fhdNested(HostData::MAX_DEPTH));
    [$id, $sign] = fhdReady($h, 'data');
    $sign();
    $rows = EventChain::rowsFromJson((string) json_encode($h['signing']->events($id)));

    expect($rows)->not->toBeNull()
        ->and((new Verifier([$h['keys']['key_id'] => $h['keys']['public']]))->verifyData(fdmQuote(), $h['signing']->envelope($id)['completion'], $rows)['ok'])->toBeTrue();
});

it('records an object in evidence as the JSON it is, so the database store reads back what was hashed', function () {
    TestApp::boot();
    $h = fhdHarness(['at' => new DateTimeImmutable('2026-11-13T10:00:00Z')], new DatabaseRepository(DB::connection()));
    [$id, $sign] = fhdReady($h, 'pdf');
    $sign();

    expect(EventChain::verify($h['signing']->events($id)))->toMatchArray(['ok' => true]);
});

it('refuses bad evidence on the database store with nothing written', function (string $mode) {
    TestApp::boot();
    $h = fhdHarness(['score' => 0.5], new DatabaseRepository(DB::connection()));
    [, $sign] = fhdReady($h, $mode);
    $rows = fn (): string => serialize(array_map(fn (string $t) => DB::table("fancy_sign_{$t}")->get()->all(), ['envelopes', 'events', 'links', 'otps', 'sessions', 'hits', 'blobs']));
    $before = $rows();

    expect(fhdRefusal($sign)->errorCode)->toBe('invalid_request')->and($rows())->toBe($before);
    $h['stepUp']->evidence = ['sign_count' => 9007199254740993];
    expect($sign()['signer']['status'])->toBe('signed');
})->with(['pdf', 'data']);

// ---------------------------------------------------------------- the sender's actor

it('refuses an actor that is not UTF-8 from every sender operation, with nothing changed', function (string $op) {
    $h = fsHarness();
    $bad = "user:\xFF";
    $s = $h['signing'];
    $call = match ($op) {
        'create' => fn () => $s->create(fdmInput(), $bad),
        'send pdf' => (function () use ($s, $bad) {
            $id = $s->create(['title' => 'Q', 'document' => fsDocument(), 'signers' => [['id' => 'alice', 'name' => 'A', 'email' => 'alice@example.com']]], 'user:1')['id'];

            return fn () => $s->send($id, $bad);
        })(),
        'send data' => (function () use ($s, $bad) {
            $id = $s->create(fdmInput(), 'user:1')['id'];

            return fn () => $s->send($id, $bad);
        })(),
        'void' => (function () use ($h, $s, $bad) {
            $id = fsSent($h)['id'];

            return fn () => $s->void($id, 'x', $bad);
        })(),
        'remind' => (function () use ($h, $s, $bad) {
            $id = fsSent($h)['id'];

            return fn () => $s->remind($id, $bad);
        })(),
        'invite' => (function () use ($h, $s, $bad) {
            $id = fdmSent($h)['id'];

            return fn () => $s->invite($id, 'alice', $bad);
        })(),
        'attachFinal' => (function () use ($h, $s, $bad) {
            $id = fdmSent($h)['id'];
            fdmSignAs($h, $id, 'alice');

            return fn () => $s->attachFinal($id, str_repeat('a', 64), 10, $bad);
        })(),
    };
    $before = serialize($h['repo']);
    $mailed = count($h['mailer']->sent);

    $e = fhdRefusal($call);
    expect($e->errorCode)->toBe('invalid_request')
        ->and($e->getMessage())->toContain('actor')
        ->and(serialize($h['repo']))->toBe($before)
        ->and($h['mailer']->sent)->toHaveCount($mailed);
})->with(['create', 'send pdf', 'send data', 'void', 'remind', 'invite', 'attachFinal']);

// ---------------------------------------------------------------- titles, names, labels, documents

it('refuses envelope text that is not UTF-8, at create, with nothing stored', function (Closure $input, string $why) {
    $h = fsHarness();
    $before = serialize($h['repo']);

    $e = fhdRefusal(fn () => $h['signing']->create($input(), 'user:1'));
    expect($e->errorCode)->toBe('invalid_request')
        ->and($e->getMessage())->toContain($why)
        ->and(serialize($h['repo']))->toBe($before);
})->with([
    'pdf title' => [fn () => ['title' => "Q\xFF"] + fsHttpEnvelope(), 'title'],
    'data title' => [fn () => fdmInput(['title' => "Q\xFF"]), 'title'],
    'pdf signer name' => [fn () => ['signers' => [['id' => 'alice', 'name' => "Al\xFFce", 'email' => 'alice@example.com']]] + fsHttpEnvelope(), 'signers[0]'],
    'data signer name' => [fn () => fdmInput(['signers' => [['id' => 'alice', 'name' => "Al\xFFce", 'email' => 'alice@example.com']]]), 'signers[0]'],
    'data field label' => [fn () => fdmInput(['fields' => [['id' => 'alice-sig', 'signer' => 'alice', 'kind' => 'signature', 'label' => "B\xFF"]]]), 'label'],
    'pdf document text' => [fn () => ['document' => ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => "bad\xFF"]]]]]] + fsHttpEnvelope(), 'document'],
    'pdf field label' => [fn () => ['document' => ['blocks' => [['type' => 'signatureField', 'id' => 'a', 'signer' => 'alice', 'label' => "l\xFF"]]]] + fsHttpEnvelope(), 'document'],
]);

// ---------------------------------------------------------------- reasons and config

it('leaves the envelope open when a void reason is refused', function (string $reason) {
    $h = fsHarness();
    $id = fsSent($h)['id'];
    $before = serialize($h['repo']);

    expect(fhdRefusal(fn () => $h['signing']->void($id, $reason, 'user:1'))->errorCode)->toBe('invalid_request')
        ->and(serialize($h['repo']))->toBe($before)
        ->and($h['signing']->envelope($id)['status'])->toBe('sent');
})->with(['not UTF-8' => ["no\xFF"], 'too long' => [str_repeat('x', 1001)]]);

it('refuses a configured consent version that is not UTF-8 with a SignError', function () {
    $h = fsHarness(['consent' => ['version' => "v\xFF"]]);
    fsSent($h);
    $token = $h['mailer']->token('alice@example.com');
    $h['signing']->requestCode($token, 'view', fsCtx());
    $session = $h['signing']->verifyCode($token, 'view', $h['mailer']->code('alice@example.com', 'view'), fsCtx())['session'];
    $before = serialize($h['repo']);

    $e = fhdRefusal(fn () => $h['signing']->consent($token, $session, "v\xFF", fsCtx()));
    expect($e->getMessage())->toContain('consent.accepted')->toContain('version')
        ->and(serialize($h['repo']))->toBe($before);
});
