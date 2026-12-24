<?php

/*
 * This file is part of fof/extension-releases.
 *
 * Copyright (c) 2026 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\Releases\Api;

use Flarum\Foundation\ValidationException;
use Illuminate\Support\Arr;

/**
 * The webhook's request body, read the same way wherever it is needed.
 */
class ReleasePayload
{
    public function __construct(
        public readonly int $discussionId,
        public readonly string $tagName,
        public readonly ?string $changelog = null,
        public readonly ?string $releaseUrl = null,
        public readonly ?string $author = null,
        public readonly ?string $flarumVersion = null,
    ) {
    }

    /**
     * @throws ValidationException
     */
    public static function fromBody(mixed $body): static
    {
        $body = is_array($body) ? $body : [];
        $discussionId = Arr::get($body, 'discussion_id');
        $tagName = Arr::get($body, 'tag_name');

        if (! $discussionId || ! $tagName) {
            throw new ValidationException([
                'message' => 'Missing required fields: discussion_id or tag_name.',
            ]);
        }

        if (! is_int($discussionId) && ! (is_string($discussionId) && ctype_digit($discussionId))) {
            throw new ValidationException(['discussion_id' => 'discussion_id must be an integer.']);
        }

        if (! is_string($tagName)) {
            throw new ValidationException(['tag_name' => 'tag_name must be a string.']);
        }

        $optional = [];

        foreach (['changelog', 'release_url', 'author', 'flarum_version'] as $field) {
            $value = Arr::get($body, $field);

            if ($value !== null && ! is_string($value)) {
                throw new ValidationException([$field => "$field must be a string."]);
            }

            $optional[] = $value;
        }

        return new static((int) $discussionId, $tagName, ...$optional);
    }
}
