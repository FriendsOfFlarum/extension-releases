<?php

/*
 * This file is part of fof/extension-releases.
 *
 * Copyright (c) 2026 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\Releases\Tests\Integration\Api;

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;

class ThrottleWebhookTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-extension-releases');

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
            ],
            'discussions' => [
                ['id' => 1, 'title' => 'Test Discussion', 'slug' => '1-test-discussion', 'created_at' => Carbon::now()->subDay(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1, 'last_posted_at' => Carbon::now()->subDay(), 'last_posted_user_id' => 1, 'last_post_number' => 1],
                ['id' => 2, 'title' => 'Other Discussion', 'slug' => '2-other-discussion', 'created_at' => Carbon::now()->subDay(), 'user_id' => 1, 'first_post_id' => 2, 'comment_count' => 1, 'last_posted_at' => Carbon::now()->subDay(), 'last_posted_user_id' => 1, 'last_post_number' => 1],
            ],
            'posts' => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'created_at' => Carbon::now()->subDay(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>First post content</p></t>'],
                ['id' => 2, 'discussion_id' => 2, 'number' => 1, 'created_at' => Carbon::now()->subDay(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Other first post</p></t>'],
            ],
            'group_permission' => [
                ['group_id' => 3, 'permission' => 'fof-releases.publishReleaseUpdates'],
            ],
            'access_tokens' => [
                ['token' => 'release-bot-token', 'user_id' => 2, 'type' => 'developer', 'created_at' => Carbon::now(), 'last_activity_at' => Carbon::now()],
            ],
            'api_keys' => [
                ['key' => 'release-bot-key', 'user_id' => 2, 'created_at' => Carbon::now()],
            ],
        ]);
    }

    #[Test]
    public function a_second_release_straight_after_the_first_is_throttled(): void
    {
        $this->assertEquals(201, $this->send($this->release('v1.0.0', 'Token release-bot-token'))->getStatusCode());
        $this->assertEquals(429, $this->send($this->release('v1.0.1', 'Token release-bot-token'))->getStatusCode());
    }

    #[Test]
    public function a_recent_post_elsewhere_also_throttles_the_webhook(): void
    {
        $this->database()->table('posts')->insert([
            'id' => 3, 'discussion_id' => 2, 'number' => 2, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Just posted</p></t>',
        ]);

        $this->assertEquals(429, $this->send($this->release('v1.0.0', 'Token release-bot-token'))->getStatusCode());
    }

    #[Test]
    public function sending_the_same_release_again_returns_the_post_instead_of_throttling(): void
    {
        $first = $this->send($this->release('v1.0.0', 'Token release-bot-token'));
        $again = $this->send($this->release('v1.0.0', 'Token release-bot-token'));

        $this->assertEquals(201, $first->getStatusCode());
        $this->assertEquals(200, $again->getStatusCode());
        $this->assertSame(
            json_decode($first->getBody()->getContents(), true)['post_id'],
            json_decode($again->getBody()->getContents(), true)['post_id']
        );
    }

    #[Test]
    public function a_forum_without_the_post_timeout_does_not_throttle_the_webhook(): void
    {
        $this->extend((new Extend\ThrottleApi())->remove('postTimeout'));

        $this->assertEquals(201, $this->send($this->release('v1.0.0', 'Token release-bot-token'))->getStatusCode());
        $this->assertEquals(201, $this->send($this->release('v1.0.1', 'Token release-bot-token'))->getStatusCode());
    }

    #[Test]
    public function users_who_may_not_publish_are_refused_rather_than_throttled(): void
    {
        $this->database()->table('group_permission')->where('permission', 'fof-releases.publishReleaseUpdates')->delete();
        $this->database()->table('posts')->insert([
            'id' => 3, 'discussion_id' => 2, 'number' => 2, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Just posted</p></t>',
        ]);

        $this->assertEquals(403, $this->send($this->release('v1.0.0', 'Token release-bot-token'))->getStatusCode());
    }

    #[Test]
    public function the_forum_s_own_post_timeout_throttler_is_used(): void
    {
        $this->extend((new Extend\ThrottleApi())->set('postTimeout', AlwaysThrottle::class));

        $this->assertEquals(429, $this->send($this->release('v1.0.0', 'Token release-bot-token'))->getStatusCode());
    }

    #[Test]
    public function users_who_may_post_without_throttle_are_not_throttled(): void
    {
        $this->database()->table('group_permission')->insert(['group_id' => 3, 'permission' => 'postWithoutThrottle']);

        $this->assertEquals(201, $this->send($this->release('v1.0.0', 'Token release-bot-token'))->getStatusCode());
        $this->assertEquals(201, $this->send($this->release('v1.0.1', 'Token release-bot-token'))->getStatusCode());
    }

    #[Test]
    public function api_keys_are_not_throttled(): void
    {
        $this->assertEquals(201, $this->send($this->release('v1.0.0', 'Token release-bot-key'))->getStatusCode());
        $this->assertEquals(201, $this->send($this->release('v1.0.1', 'Token release-bot-key'))->getStatusCode());
    }

    private function release(string $tagName, string $authorization): ServerRequestInterface
    {
        return $this->request('POST', '/api/fof/releases/webhook', [
            'json' => [
                'discussion_id' => 1,
                'changelog' => 'Test changelog content',
                'tag_name' => $tagName,
            ],
        ])->withHeader('Authorization', $authorization);
    }
}

class AlwaysThrottle
{
    public function __invoke(ServerRequestInterface $request): ?bool
    {
        return $request->getAttribute('routeName') === 'posts.create' ? true : null;
    }
}
