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

use Flarum\Post\PostCreationThrottler;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The webhook creates a post, so it is throttled as core throttles creating one.
 */
class WebhookThrottler
{
    public function __construct(
        protected PostCreationThrottler $posts
    ) {
    }

    public function __invoke(ServerRequestInterface $request): ?bool
    {
        if ($request->getAttribute('routeName') !== 'releases.webhook') {
            return null;
        }

        return ($this->posts)($request->withAttribute('routeName', 'posts.create'));
    }
}
