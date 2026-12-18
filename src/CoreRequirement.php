<?php

/*
 * This file is part of fof/extension-releases.
 *
 * Copyright (c) 2026 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\Releases;

/**
 * No label unless every alternative of the constraint has an inclusive minimum.
 */
class CoreRequirement
{
    protected const VERSION = '/(?<![\w.\/-])(<=?|!=|>=?|[\^~=])?\s*v?(\d+)(?:\.(\d+|[x*]))?(?:\.(\d+|[x*]))?(?:\.\d+)*(?:-?(alpha|beta|rc|a|b)(\.?\d*))?(-dev)?/i';

    public static function label(string $constraint): ?string
    {
        $minimums = [];
        $openEnded = false;

        foreach (preg_split('/\s*\|\|?\s*/', trim($constraint)) as $branch) {
            if (($minimum = self::minimumOf($branch)) === null) {
                return null;
            }

            [$version, $unbounded] = $minimum;
            $openEnded = $openEnded || $unbounded;

            $major = (int) $version;

            if (!isset($minimums[$major]) || version_compare($version, $minimums[$major], '<')) {
                $minimums[$major] = $version;
            }
        }

        ksort($minimums);

        // An alternative without an upper bound covers every later major too.
        if ($openEnded || count($minimums) === 1) {
            return self::format(reset($minimums)).' or later';
        }

        return implode(', ', array_map(
            fn (int $major, string $version) => self::format($version)." or later on {$major}.x",
            array_keys($minimums),
            $minimums
        ));
    }

    /**
     * @return array{string, bool}|null the minimum, and whether nothing caps the branch
     */
    protected static function minimumOf(string $branch): ?array
    {
        if (preg_match('/(?:^|[\s,])dev-/i', $branch)) {
            return null;
        }

        // In a hyphen range only the first version is a lower bound.
        $branch = preg_replace('/\s+-\s+[^\s,]+/', '', $branch, -1, $ranges);
        $branch = preg_replace('/\+\S*/', '', $branch);
        $capped = $ranges > 0;

        preg_match_all(self::VERSION, $branch, $matches, PREG_SET_ORDER);

        $minimum = null;
        $exclusive = false;
        $excluded = [];

        foreach ($matches as $match) {
            if (($match[7] ?? '') !== '') {
                return null;
            }

            $operator = $match[1];
            $version = self::normalise($match);

            if ($operator === '<' || $operator === '<=') {
                $capped = true;
                continue;
            }

            if ($operator === '!=') {
                $excluded[] = $version;
                continue;
            }

            if (!in_array($operator, ['>', '>='], true)) {
                $capped = true;
            }

            // Every condition in a branch must hold, so the highest lower bound wins.
            $comparison = $minimum === null ? 1 : version_compare($version, $minimum);

            if ($comparison > 0 || ($comparison === 0 && $operator === '>')) {
                $minimum = $version;
                $exclusive = $operator === '>';
            }
        }

        if ($minimum === null || $exclusive) {
            return null;
        }

        foreach ($excluded as $version) {
            if (version_compare($minimum, $version, '==')) {
                return null;
            }
        }

        return [$minimum, !$capped];
    }

    /**
     * @param array<int, string> $match
     */
    protected static function normalise(array $match): string
    {
        $version = implode('.', [
            $match[2],
            ctype_digit($match[3] ?? '') ? $match[3] : '0',
            ctype_digit($match[4] ?? '') ? $match[4] : '0',
        ]);

        if (($match[5] ?? '') === '') {
            return $version;
        }

        // version_compare() doesn't know Alpha or Beta in other cases.
        $stability = strtolower($match[5]);
        $stability = ['a' => 'alpha', 'b' => 'beta'][$stability] ?? $stability;

        return "{$version}-{$stability}{$match[6]}";
    }

    protected static function format(string $version): string
    {
        if (str_contains($version, '-')) {
            return $version;
        }

        [$major, $minor, $patch] = explode('.', $version);

        return $patch === '0' ? "{$major}.{$minor}" : $version;
    }
}
