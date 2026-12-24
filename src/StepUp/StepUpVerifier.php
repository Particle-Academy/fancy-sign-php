<?php

declare(strict_types=1);

namespace FancySign\StepUp;

/**
 * The optional step-up factor at accept (`settings.step_up = passkey`). The
 * host verifies a passkey assertion whose challenge binds the as-sent hash,
 * typically with fancy-passkeys, and returns evidence to record. This package
 * takes no WebAuthn dependency; with no verifier bound, `passkey` is refused
 * when an envelope is created.
 */
interface StepUpVerifier
{
    /**
     * The evidence goes on the hash chain, so it is plain JSON data: strings
     * (UTF-8), integers of any size and booleans. A float, text or a key that
     * is not UTF-8, a key starting with a NUL byte, or nesting past
     * HostData::MAX_DEPTH is refused with `invalid_request` before the accept
     * code is spent and before any event is written; the same code still works.
     *
     * @param  array<string, mixed>  $assertion  what the signer's browser produced
     * @return array<string, string|int|bool>|null evidence (no floats) on success, null on failure
     */
    public function verify(string $envelopeId, string $signerId, string $asSentSha256, array $assertion): ?array;
}
