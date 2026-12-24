<?php

declare(strict_types=1);

namespace FancySign\Support;

use FancySign\SignError;

/** New writes only: the VARCHAR/CHAR limits shared by the shipped stores. */
final class StorageBounds
{
    public const ACTOR = 191;

    public const ORGANISATION = 64;

    /** `order` is the repository field for the SQL column `signing_order`. */
    private const COLUMNS = [
        'envelopes' => ['id' => 26, 'org_id' => self::ORGANISATION, 'status' => 16, 'created_by' => self::ACTOR, 'created_at' => 32],
        'events' => ['envelope_id' => 26, 'at' => 32, 'type' => 32, 'actor' => self::ACTOR, 'source' => 8, 'ip' => 45, 'prev_hash' => 64, 'hash' => 64],
        'links' => ['token_hash' => 64, 'envelope_id' => 26, 'signer_id' => 64],
        'otps' => ['key' => 191, 'hash' => 64],
        'sessions' => ['hash' => 64, 'envelope_id' => 26, 'signer_id' => 64],
        'hits' => ['key' => 191],
        'org_settings' => ['org_id' => self::ORGANISATION, 'per_page' => 16, 'final_page' => 8, 'order' => 12, 'updated_by' => self::ACTOR, 'updated_at' => 32],
        'blobs' => ['key' => 191],
    ];

    public static function text(string $value, int $maximum, string $what): string
    {
        HostData::text($value, $what);
        if (str_contains($value, "\0") || mb_strlen($value, 'UTF-8') > $maximum) {
            throw new SignError('invalid_request', "{$what} is at most {$maximum} UTF-8 characters and contains no NUL.");
        }

        return $value;
    }

    /** @param array<string, mixed> $row */
    public static function row(string $table, array $row): void
    {
        foreach (self::COLUMNS[$table] as $column => $maximum) {
            if (isset($row[$column])) {
                self::text($row[$column], $maximum, "The {$table}.{$column} value");
            }
        }
    }
}
