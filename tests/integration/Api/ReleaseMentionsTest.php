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
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\DisplayName\DriverInterface;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class ReleaseMentionsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-mentions', 'fof-extension-releases');
        $this->extend((new Extend\User())->displayNameDriver('shouting', ShoutingDisplayName::class));
        $this->setting('display_name_driver', 'shouting');
        $this->setting('fof-releases.username_mappings', json_encode([['platform' => 'octocat', 'forum' => 'normal']]));

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
            ],
            'discussions' => [
                ['id' => 1, 'title' => 'Test Discussion', 'slug' => '1-test-discussion', 'created_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1, 'last_posted_at' => Carbon::now(), 'last_posted_user_id' => 1, 'last_post_number' => 1],
            ],
            'posts' => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>First post</p></t>'],
            ],
            'group_permission' => [
                ['group_id' => 3, 'permission' => 'fof-releases.publishReleaseUpdates'],
                ['group_id' => 3, 'permission' => 'postWithoutThrottle'],
            ],
        ]);
    }

    #[Test]
    public function mapped_users_are_mentioned_once_and_shown_by_display_name(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/fof/releases/webhook', [
                'authenticatedAs' => 1,
                'json' => [
                    'discussion_id' => 1,
                    'tag_name' => 'v1.0.0',
                    'changelog' => '* fix: something by @octocat',
                    'author' => 'octocat',
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $post = Post::findOrFail(json_decode($response->getBody()->getContents(), true)['post_id']);

        $this->assertSame([2], $post->mentionsUsers()->pluck('id')->all());
        $this->assertStringContainsString('>@NORMAL "#1 ROCKS</a>', $post->formatContent());
        $this->assertStringNotContainsString('@"normal"', $post->formatContent());
    }
}

class ShoutingDisplayName implements DriverInterface
{
    public function displayName(User $user): string
    {
        return strtoupper($user->username).' "#1 ROCKS';
    }
}
