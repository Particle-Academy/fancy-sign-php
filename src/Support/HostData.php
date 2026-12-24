<?php

declare(strict_types=1);

namespace FancySign\Support;

use FancySign\SignError;
use stdClass;

/**
 * Data the host supplies on its way to a chain event: checked while refusing
 * it still costs nothing. {@see CanonicalJson} throws raw exceptions on what
 * it cannot write, and by then a code may be spent and events appended; this
 * refuses the same values first, with a SignError that says where and why.
 *
 * It checks NEW data only. Verifying stored rows never comes through here.
 */
final class HostData
{
    /**
     * How deep step-up evidence may nest. An exported event list is read back
     * by EventChain::rowsFromJson() with json_decode depth 64, which holds 63
     * levels; the list, the row and its data are three of them.
     */
    public const MAX_DEPTH = 60;

    /**
     * `$value` as plain JSON data (null, booleans, integers, UTF-8 strings,
     * arrays and stdClass), or a SignError. Plain data comes back unchanged,
     * integers of any size included. Any other object becomes the JSON it
     * encodes to, so what is hashed is what a store reads back.
     *
     * @param  string  $what  names the data in the refusal, which the caller's client may see
     */
    public static function plain(mixed $value, string $what, int $depth = self::MAX_DEPTH): mixed
    {
        return self::walk($value, $what, '', $depth);
    }

    /** `$value` if it is UTF-8 text, or a SignError. */
    public static function text(string $value, string $what): string
    {
        return mb_check_encoding($value, 'UTF-8') ? $value : throw self::refuse($what, '', 'is not valid UTF-8 text');
    }

    private static function walk(mixed $value, string $what, string $at, int $depth): mixed
    {
        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            throw self::refuse($what, $at, 'is a float; use an integer or a string');
        }
        if (is_string($value)) {
            return mb_check_encoding($value, 'UTF-8') ? $value : throw self::refuse($what, $at, 'is not valid UTF-8 text');
        }
        if (is_object($value) && ! $value instanceof stdClass) {
            try {
                $value = json_decode(json_encode($value, CanonicalJson::FLAGS | JSON_PRESERVE_ZERO_FRACTION), false, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                throw self::refuse($what, $at, 'is an object that cannot be written as JSON');
            }

            return self::walk($value, $what, $at, $depth);
        }
        if (! is_array($value) && ! $value instanceof stdClass) {
            throw self::refuse($what, $at, 'is a '.get_debug_type($value));
        }
        if ($depth < 1) {
            // No path: it is as long as the nesting is deep.
            throw self::refuse($what, '', 'is nested too deeply');
        }
        $out = [];
        foreach (is_array($value) ? $value : get_object_vars($value) as $key => $item) {
            if (is_string($key) && ! mb_check_encoding($key, 'UTF-8')) {
                throw self::refuse($what, $at, 'has a key that is not valid UTF-8 text');
            }
            if (is_string($key) && str_starts_with($key, "\0")) {
                throw self::refuse($what, $at, 'has a key that starts with a NUL byte');
            }
            $out[$key] = self::walk($item, $what, $at === '' ? (string) $key : "{$at}.{$key}", $depth - 1);
        }

        return is_array($value) ? $out : (object) $out;
    }

    private static function refuse(string $what, string $at, string $why): SignError
    {
        return new SignError('invalid_request', "{$what} cannot be recorded: ".($at === '' ? 'it' : $at)." {$why}.");
    }
}
