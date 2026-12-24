<?php

declare(strict_types=1);

use FancySign\Chain\EventChain;
use FancySign\Laravel\DatabaseRepository;
use FancySign\Tests\Support\TestApp;
use FancySign\Verify\Verifier;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use ParticleAcademy\Conformance\Conformance;

/*
 * Event chains that the RELEASED fancy-sign v0.7.1 stored on SQLite must keep
 * verifying, to the same head hash and row count. They are the fixture set's
 * `sign/stored-chain`, read through its loader like every other sign suite.
 *
 * ConformanceTest and DriftTest compare this package with rows it exported
 * itself. These rows it did not: they are what is already in a host's database.
 *
 * RED HERE MEANS STORED SIGNING EVIDENCE STOPPED VERIFYING. Fix the code. The
 * fixture files are never regenerated, and the numbers below never edited.
 *
 * SQLite only. Nothing here shows how MySQL or PostgreSQL hand the text back.
 */

const FSC_STORED = 'sign/stored-chain';

/** Row count and head hash of each stored chain, typed here so that a re-captured fixture cannot move them. */
const FSC_STORED_CHAINS = [
    '0001-pdf-two-signers' => [33, 'dee80d7224cdb1ad2fa4de75b2374440168967549d3a8006dee11608dad4a02b'],
    '0002-data-mode' => [19, '67d8071bfdcbbf03f164bc89b96f9565a61625c0446a0e29494ee9e243d98526'],
    '0003-integer-above-2-53' => [19, '4ce0b09f18ec30ed9cd0c3af8d895b67bc41f4e1ce9748a9b95d39733147f95b'],
];

/** @return array<string, mixed> one case */
function fscStored(string $id): array
{
    return array_column(Conformance::cases(FSC_STORED), null, 'id')[$id];
}

/** The bytes of one stored file, checked against its sha256 by the loader. */
function fscStoredFile(string $id, string $member): string
{
    return Conformance::fixtureBytes(FSC_STORED, fscStored($id)['input'][$member]);
}

/** @return list<array<string, mixed>> the raw rows; `data` is the stored text */
function fscStoredRows(string $id): array
{
    $rows = json_decode(fscStoredFile($id, 'events'), true, 8, JSON_THROW_ON_ERROR);
    foreach ($rows as $row) {
        expect($row['data'])->toBeString();
    }

    return $rows;
}

/** @return array{ok: bool, reason: ?string, checks: array<string, ?bool>} the sealed evidence, over these rows */
function fscStoredEvidence(string $id, array $rows): array
{
    $input = fscStored($id)['input'];
    $json = fn (string $member) => json_decode(fscStoredFile($id, $member), true, 64, JSON_THROW_ON_ERROR);
    $verifier = new Verifier($input['public_keys']);

    return $input['mode'] === 'pdf'
        ? $verifier->verify(fscStoredFile($id, 'document'), $json('completion'), $rows)
        : $verifier->verifyData(fscStoredFile($id, 'document'), $json('completion'), $rows, $json('signatures'), null, $json('final'));
}

/** @return list<array<string, mixed>> each row's `data`, parsed */
function fscStoredData(array $rows): array
{
    return array_map(fn (array $r) => json_decode($r['data'], true, 64, JSON_THROW_ON_ERROR), $rows);
}

afterEach(function (): void {
    Facade::clearResolvedInstances();
    Container::setInstance(null);
});

it('holds the stored chains this test knows, and no other', function (): void {
    expect(array_column(Conformance::cases(FSC_STORED), 'id'))->toBe(array_keys(FSC_STORED_CHAINS));
});

it('verifies a chain v0.7.1 stored, to the same head hash and row count', function (string $id): void {
    [$count, $head] = FSC_STORED_CHAINS[$id];
    $rows = fscStoredRows($id);

    expect($rows)->toHaveCount($count)
        ->and(end($rows)['hash'])->toBe($head)
        ->and(EventChain::verify($rows))->toBe(['ok' => true, 'checked' => $count, 'head' => $head])
        ->and(fscStored($id)['expected']['chain'])->toBe(['ok' => true, 'checked' => $count, 'head' => $head]);
})->with(array_keys(FSC_STORED_CHAINS));

it('verifies the completion v0.7.1 sealed over that chain', function (string $id): void {
    $evidence = fscStoredEvidence($id, fscStoredRows($id));

    expect($evidence)->toBe(fscStored($id)['expected']['evidence'])
        ->and($evidence['ok'])->toBeTrue()
        ->and($evidence['checks'])->not->toContain(null)->not->toContain(false);
})->with(array_keys(FSC_STORED_CHAINS));

it('verifies the stored rows read back through the database store', function (string $id): void {
    [$count, $head] = FSC_STORED_CHAINS[$id];
    TestApp::boot();
    $rows = fscStoredRows($id);
    DB::table('fancy_sign_events')->insert($rows);
    $read = (new DatabaseRepository(DB::connection()))->events($rows[0]['envelope_id']);

    expect(EventChain::verify($read))->toBe(['ok' => true, 'checked' => $count, 'head' => $head])
        ->and(fscStoredEvidence($id, $read)['ok'])->toBeTrue();
})->with(array_keys(FSC_STORED_CHAINS));

it('names the row when one byte of it changed', function (string $id): void {
    [$count] = FSC_STORED_CHAINS[$id];
    $rows = fscStoredRows($id);
    $changed = 0;

    foreach ($rows as $i => $row) {
        $copies = ['at' => substr($row['at'], 0, -2).($row['at'][-2] === '0' ? '1' : '0').'Z'];
        // The last letter or digit in the data's text: inside a value, so the text stays JSON of the same shape.
        if (preg_match('/[A-Za-z0-9](?=[^A-Za-z0-9]*$)/', $row['data'], $m, PREG_OFFSET_CAPTURE) === 1) {
            $at = $m[0][1];
            $copies['data'] = substr_replace($row['data'], $m[0][0] === '1' ? '2' : '1', $at, 1);
        } else {
            expect($row['data'])->toBe('{}');
        }
        foreach ($copies as $column => $value) {
            expect(strlen($value))->toBe(strlen($row[$column]))
                ->and(count(array_diff_assoc(str_split($value), str_split($row[$column]))))->toBe(1);
            if ($column === 'data') {
                expect(json_validate($value))->toBeTrue();
            }
            $copy = $rows;
            $copy[$i][$column] = $value;

            expect(EventChain::verify($copy))->toBe(['ok' => false, 'checked' => $i,
                'head' => $i === 0 ? EventChain::GENESIS : $rows[$i - 1]['hash'], 'seq' => $i + 1, 'problem' => 'hash_mismatch']);
            $changed++;
        }
    }

    // The untouched rows still verify, and every row was tried.
    expect(EventChain::verify($rows)['ok'])->toBeTrue()->and($changed)->toBeGreaterThan($count);
})->with(array_keys(FSC_STORED_CHAINS));

it('still holds every value the capture was made for', function (): void {
    $pdf = fscStoredRows('0001-pdf-two-signers');
    $data = fscStoredRows('0002-data-mode');
    $byType = fn (array $rows) => array_combine(array_column($rows, 'type'), fscStoredData($rows));
    $evidence = $byType($pdf)['signer.signed']['step_up'];

    // Empty data, stored as an object.
    expect(array_column($pdf, 'data', 'type')['link.opened'])->toBe('{}')
        // Keys that look like numbers, stored in an order that is neither numeric nor byte order.
        ->and(array_slice(array_map(strval(...), array_keys($evidence)), 0, 4))->toBe(['9', '10', '2', '010'])
        // Non-Latin text and U+2028, which the store writes as an escape.
        ->and($byType($pdf)['signer.requested_changes']['text'])->toContain("\u{6570}\u{91CF}")->toContain("\u{2028}")
        ->and(array_column($pdf, 'data', 'type')['signer.requested_changes'])->toContain('\u2028')
        // A null IP on a signer's own event, and a documentation address.
        ->and(array_unique(array_column(array_filter($pdf, fn (array $r) => $r['actor'] === 'signer:bob'), 'ip')))->toBe([null])
        ->and(array_unique(array_column(array_filter($pdf, fn (array $r) => $r['actor'] === 'signer:alice'), 'ip')))->toBe(['192.0.2.10'])
        // Browser claims.
        ->and(array_column($pdf, 'source', 'type')['page.viewed'])->toBe('client')
        ->and(array_column($data, 'source', 'type')['document.rendered'])->toBe('client')
        // An integer no double can hold: v0.7.1 hashed it, so it may never be refused when verifying.
        ->and($byType(fscStoredRows('0003-integer-above-2-53'))['signer.signed']['step_up'])->toBe(['sign_count' => 9007199254740993]);
});
