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

use Flarum\Http\RequestUtil;
use FoF\Releases\Repository\ReleaseRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The webhook creates a post, so it is throttled as the forum throttles creating one:
 * by the `postTimeout` throttler, whichever one the forum has registered.
 */
class WebhookThrottler
{
    public function __construct(
        protected Container $container,
        protected ReleaseRepository $releases
    ) {
    }

    public function __invoke(ServerRequestInterface $request): ?bool
    {
        if ($request->getAttribute('routeName') !== 'releases.webhook') {
            return null;
        }

        // Resolved here rather than injected: this throttler is itself one of them.
        $postTimeout = $this->container->make('flarum.api.throttlers')['postTimeout'] ?? null;

        if (! $postTimeout) {
            return null;
        }

        $throttle = $postTimeout($request->withAttribute('routeName', 'posts.create'));

        if ($throttle === true && $this->isRepeat($request)) {
            return null;
        }

        return $throttle;
    }

    /**
     * Whether the request is for a release already posted, which only returns that post.
     */
    protected function isRepeat(ServerRequestInterface $request): bool
    {
        $body = (array) $request->getParsedBody();
        $discussionId = Arr::get($body, 'discussion_id');
        $tagName = Arr::get($body, 'tag_name');

        if (! is_numeric($discussionId) || ! is_string($tagName) || $tagName === '') {
            return false;
        }

        $releaseUrl = Arr::get($body, 'release_url');

        return $this->releases->existingReleasePost(
            RequestUtil::getActor($request),
            (int) $discussionId,
            $tagName,
            is_string($releaseUrl) ? $releaseUrl : null
        ) !== null;
    }
}
