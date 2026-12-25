<?php

declare(strict_types=1);

namespace FancySign\Support;

use FancyHashChain\CanonicalJson as SharedCanonicalJson;

/**
 * The byte-exact legacy signing form, delegated to the shared primitive.
 * Default bytes stay unchanged, including large legacy integers:
 *
 * - object keys sorted by byte order, recursively; list order kept
 * - no whitespace; `/` and non-ASCII unescaped; U+2028/2029 unescaped
 *   (JSON.stringify does not escape them either)
 * - floats refused: PHP and JavaScript do not print them the same way
 * - an empty PHP array is a list `[]`; an empty object must be a stdClass
 */
final class CanonicalJson
{
    public const FLAGS = SharedCanonicalJson::FLAGS;

    public static function encode(mixed $value): string
    {
        return SharedCanonicalJson::encode($value);
    }
}
