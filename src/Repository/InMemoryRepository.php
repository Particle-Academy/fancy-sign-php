<?php

declare(strict_types=1);

namespace FancySign\Repository;

use FancySign\Support\StorageBounds;

/** A Repository in PHP arrays: for tests and short scripts, never for production. */
final class InMemoryRepository implements AtomicRepository
{
    /** @var array<string, array<string, mixed>> */
    private array $envelopes = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $events = [];

    /** @var array<string, array{envelope_id: string, signer_id: string}> */
    private array $links = [];

    /** @var array<string, array{hash: string, expires_at: int, attempts: int}> */
    private array $otps = [];

    /** @var array<string, array{envelope_id: string, signer_id: string, expires_at: int}> */
    private array $sessions = [];

    /** @var array<string, array{count: int, ends: int}> */
    private array $hits = [];

    /** @var array<string, string> */
    private array $blobs = [];

    /** @var array<string, array{org_id: string, per_page: string, final_page: string, order?: string, updated_by: ?string, updated_at: ?string}> */
    private array $orgs = [];

    public function orgSettings(string $orgId): ?array
    {
        return $this->orgs[$orgId] ?? null;
    }

    public function saveOrgSettings(array $settings): void
    {
        StorageBounds::row('org_settings', $settings);
        $this->orgs[$settings['org_id']] = $settings;
    }

    public function saveEnvelope(array $envelope): void
    {
        StorageBounds::row('envelopes', $envelope);
        $this->envelopes[$envelope['id']] = $envelope;
    }

    public function envelope(string $id): ?array
    {
        return $this->envelopes[$id] ?? null;
    }

    public function envelopes(?string $orgId = null): array
    {
        return array_values(array_filter($this->envelopes, fn (array $e) => $orgId === null || $e['org_id'] === $orgId));
    }

    public function appendEvent(string $envelopeId, callable $build): array
    {
        // The callback may save the envelope or a blob. Match SQL's rollback
        // if building, validating or storing the paired event fails.
        return $this->transaction(function () use ($envelopeId, $build): array {
            $list = $this->events[$envelopeId] ?? [];
            $event = $build($list === [] ? null : $list[count($list) - 1]);
            StorageBounds::row('events', $event);
            $this->events[$envelopeId][] = $event;

            return $event;
        });
    }

    public function transaction(callable $operation): mixed
    {
        $before = get_object_vars($this);
        try {
            return $operation();
        } catch (\Throwable $error) {
            foreach ($before as $property => $value) {
                $this->{$property} = $value;
            }
            throw $error;
        }

    }

    public function events(string $envelopeId): array
    {
        return $this->events[$envelopeId] ?? [];
    }

    public function putLink(string $tokenHash, string $envelopeId, string $signerId): void
    {
        StorageBounds::row('links', ['token_hash' => $tokenHash, 'envelope_id' => $envelopeId, 'signer_id' => $signerId]);
        $this->links[$tokenHash] = ['envelope_id' => $envelopeId, 'signer_id' => $signerId];
    }

    public function link(string $tokenHash): ?array
    {
        return $this->links[$tokenHash] ?? null;
    }

    public function deleteLinks(string $envelopeId, string $signerId): void
    {
        $this->links = array_filter($this->links, fn (array $l) => ! ($l['envelope_id'] === $envelopeId && $l['signer_id'] === $signerId));
    }

    public function putOtp(string $key, array $otp): void
    {
        StorageBounds::row('otps', ['key' => $key] + $otp);
        $this->otps[$key] = $otp;
    }

    public function pullOtp(string $key): ?array
    {
        $otp = $this->otps[$key] ?? null;
        unset($this->otps[$key]);

        return $otp;
    }

    public function putSession(string $hash, array $session): void
    {
        StorageBounds::row('sessions', ['hash' => $hash] + $session);
        $this->sessions[$hash] = $session;
    }

    public function session(string $hash): ?array
    {
        return $this->sessions[$hash] ?? null;
    }

    public function hit(string $key, int $windowSeconds, int $now): int
    {
        StorageBounds::row('hits', ['key' => $key]);
        $h = $this->hits[$key] ?? null;
        if ($h === null || $h['ends'] <= $now) {
            $h = ['count' => 0, 'ends' => $now + $windowSeconds];
        }
        $h['count']++;
        $this->hits[$key] = $h;

        return $h['count'];
    }

    public function putBlob(string $key, string $bytes): void
    {
        StorageBounds::row('blobs', ['key' => $key]);
        $this->blobs[$key] = $bytes;
    }

    public function blob(string $key): ?string
    {
        return $this->blobs[$key] ?? null;
    }
}
