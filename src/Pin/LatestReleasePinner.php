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

use Flarum\Api\Client;
use Flarum\Discussion\Discussion;
use Flarum\Extension\ExtensionManager;
use Flarum\Post\CommentPost;
use Flarum\User\User;
use FoF\Releases\Repository\ReleaseRepository;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

class LatestReleasePinner
{
    public function __construct(
        protected ExtensionManager $extensions,
        protected ReleaseRepository $releases,
        protected Client $api,
        protected LoggerInterface $logger
    ) {
    }

    /**
     * Keep the user's highest release pinned in the discussion, and none of their older ones.
     *
     * Only pins the user made are removed: a moderator's pin on an old release stays.
     */
    public function sync(User $user, Discussion $discussion, ServerRequestInterface $request): void
    {
        if (!$this->extensions->isEnabled('fof-pinned-posts') || !$user->can('pinPosts', $discussion)) {
            return;
        }

        // The release is already posted, and failing here would have the caller report that it wasn't.
        try {
            $posts = $this->releases->releasePosts($user, $discussion);
            $latest = $this->latest($posts);

            if (!$latest) {
                return;
            }

            // Unpinned first, to make room under the discussion's pin limit.
            foreach ($posts as $post) {
                if ($post->id !== $latest->id && $post->pinned_at !== null && $post->pinned_by_user_id === $user->id) {
                    $this->setPinned($post, false, $request);
                }
            }

            if ($latest->pinned_at === null) {
                $this->setPinned($latest, true, $request);
            }
        } catch (Throwable $e) {
            $this->logger->error("[fof/extension-releases] Could not pin the latest release in discussion {$discussion->id}: {$e->getMessage()}", ['exception' => $e]);
        }
    }

    /**
     * @param iterable<CommentPost> $posts
     */
    protected function latest(iterable $posts): ?CommentPost
    {
        $latest = null;
        $latestVersion = null;

        foreach ($posts as $post) {
            $version = ReleaseVersion::parse((string) $this->releases->tagNameOf($post));

            if ($version && (!$latestVersion || $version->isNewerThan($latestVersion))) {
                $latest = $post;
                $latestVersion = $version;
            }
        }

        return $latest;
    }

    protected function setPinned(CommentPost $post, bool $pinned, ServerRequestInterface $request): void
    {
        $response = $this->api
            ->withParentRequest($request)
            ->withBody([
                'data' => [
                    'type' => 'posts',
                    'id' => (string) $post->id,
                    'attributes' => ['isPinned' => $pinned],
                ],
            ])
            ->patch("/posts/{$post->id}");

        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException("updating post {$post->id} returned {$response->getStatusCode()}: {$response->getBody()}");
        }
    }
}
