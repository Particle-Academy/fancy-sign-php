<?php

declare(strict_types=1);

use FancySign\Support\CanonicalJson;
use ParticleAcademy\Conformance\Conformance;

/** Supplemental fixture source is pinned separately in CI; the original suite pin stays checked. */
function fscSharedRoot(): string
{
    $root = getenv('FANCY_CONFORMANCE_ROOT');
    if ($root === false || $root === '' || ! is_dir($root)) {
        throw new RuntimeException('The pinned supplemental conformance checkout is required.');
    }

    return $root;
}

it('keeps the signing facade identical to independent canonical byte vectors', function (array $case): void {
    $value = json_decode($case['input']['json'], false, 512, JSON_THROW_ON_ERROR);
    $bytes = CanonicalJson::encode($value);
    expect($bytes)->toBe($case['expected']['canonical'])
        ->and(hash('sha256', $bytes))->toBe($case['expected']['sha256']);
})->with(fn () => array_map(fn ($case) => [$case], Conformance::cases('hash-chain/canonical', fscSharedRoot())));

it('preserves normalized stored input digests through the signing facade', function (array $case): void {
    $input = $case['input'];
    $file = fn (string $key) => Conformance::fixtureBytes('sign/stored-inputs', $input[$key], fscSharedRoot());
    $value = json_decode($file('preimage'), false, 64, JSON_THROW_ON_ERROR);
    $canonical = CanonicalJson::encode($value);
    expect($canonical)->toBe($file('canonical'))
        ->and(hash('sha256', $canonical))->toBe($case['expected']['sha256']);
})->with(fn () => array_map(fn ($case) => [$case], Conformance::cases('sign/stored-inputs', fscSharedRoot())));
