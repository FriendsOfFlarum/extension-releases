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
use Flarum\Http\RequestUtil;
use FoF\Releases\Repository\ReleaseRepository;
use Illuminate\Contracts\Container\Container;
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

        // Left to the controller, which refuses them before doing any work.
        if (! RequestUtil::getActor($request)->can('fof-releases.publishReleaseUpdates')) {
            return null;
        }

        // Resolved here rather than injected: this throttler is itself one of them.
        $postTimeout = $this->container->make('flarum.api.throttlers')['postTimeout'] ?? null;

        if (! $postTimeout) {
            return null;
        }

        // A variable, as throttlers registered by class take their arguments by reference.
        $asPostCreation = $request->withAttribute('routeName', 'posts.create');
        $throttle = $postTimeout($asPostCreation);

        if ($throttle === true && $this->isRepeat($request)) {
            return null;
        }

        return $throttle;
    }

    /**
     * Whether the release was already posted, so the request creates no new post.
     */
    protected function isRepeat(ServerRequestInterface $request): bool
    {
        try {
            $release = ReleasePayload::fromBody($request->getParsedBody());
        } catch (ValidationException) {
            return false;
        }

        return $this->releases->existingReleasePost(
            RequestUtil::getActor($request),
            $release->discussionId,
            $release->tagName,
            $release->releaseUrl
        ) !== null;
    }
}
