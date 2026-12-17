<?php

/*
 * This file is part of fof/extension-releases.
 *
 * Copyright (c) 2026 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\Releases\Pin;

class ReleaseVersion
{
    protected function __construct(
        protected string $version,
        protected bool $stable
    ) {
    }

    public static function parse(string $tagName): ?self
    {
        if (!preg_match('/^v?(\d+(?:\.\d+)*)([-.]?[a-z][\w.-]*)?(?:\+.*)?$/i', trim($tagName), $matches)) {
            return null;
        }

        // version_compare() knows alpha, beta and rc in lower case only.
        $suffix = strtolower($matches[2] ?? '');

        return new self($matches[1].$suffix, $suffix === '');
    }

    /**
     * Any stable version is newer than any pre-release.
     */
    public function isNewerThan(self $other): bool
    {
        if ($this->stable !== $other->stable) {
            return $this->stable;
        }

        return version_compare($this->version, $other->version, '>');
    }
}
