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
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use FoF\Releases\Repository\ReleaseRepository;
use PHPUnit\Framework\Attributes\Test;

class PinLatestReleaseTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags', 'flarum-approval', 'flarum-markdown', 'flarum-mentions', 'fof-pinned-posts', 'fof-extension-releases');

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
            ],
            'discussions' => [
                ['id' => 1, 'title' => 'Test Discussion', 'slug' => '1-test-discussion', 'created_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 2, 'last_posted_at' => Carbon::now(), 'last_posted_user_id' => 1, 'last_post_number' => 2],
            ],
            'posts' => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>First post</p></t>'],
                ['id' => 2, 'discussion_id' => 1, 'number' => 2, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>A useful reply</p></t>'],
            ],
            'group_permission' => [
                ['group_id' => 3, 'permission' => 'fof-releases.publishReleaseUpdates'],
                ['group_id' => 3, 'permission' => 'discussion.pinPosts'],
                ['group_id' => 3, 'permission' => 'postWithoutThrottle'],
            ],
        ]);
    }

    #[Test]
    public function the_pin_moves_to_each_newer_release(): void
    {
        $this->publish('1.0.0');
        $this->assertPinned(['1.0.0']);

        $this->publish('1.1.0');
        $this->assertPinned(['1.1.0']);
        $this->assertSame(2, Post::query()->whereNotNull('pinned_at')->sole()->pinned_by_user_id);
    }

    #[Test]
    public function a_backport_or_pre_release_does_not_take_the_pin(): void
    {
        $this->publish('2.1.0');
        $this->publish('1.9.2');
        $this->publish('3.0.0-beta.1');

        $this->assertPinned(['2.1.0']);
    }

    #[Test]
    public function a_pre_release_is_pinned_until_there_is_a_stable_release(): void
    {
        $this->publish('2.0.0-beta.1');
        $this->assertPinned(['2.0.0-beta.1']);

        $this->publish('1.0.0');
        $this->assertPinned(['1.0.0']);
    }

    #[Test]
    public function releases_posted_before_pinning_was_set_up_are_taken_into_account(): void
    {
        $this->publish('2.1.0');
        Post::query()->update(['pinned_at' => null, 'pinned_by_user_id' => null]);

        $this->publish('1.9.2');

        $this->assertPinned(['2.1.0']);
    }

    #[Test]
    public function pins_made_by_others_are_kept(): void
    {
        $this->publish('1.0.0');
        Post::query()->whereIn('number', [2, 3])->update(['pinned_at' => Carbon::now(), 'pinned_by_user_id' => 1]);

        $this->publish('1.1.0');

        $this->assertSame([2, 3, 4], $this->pinnedNumbers());
    }

    #[Test]
    public function the_old_pin_makes_room_under_the_limit(): void
    {
        $this->setting('fof-pinned-posts.max_per_discussion', 1);

        $this->publish('1.0.0');
        $this->publish('1.1.0');

        $this->assertPinned(['1.1.0']);
    }

    #[Test]
    public function the_release_is_posted_when_the_pin_limit_is_reached(): void
    {
        $this->setting('fof-pinned-posts.max_per_discussion', 1);
        $this->app();
        Post::query()->where('id', 2)->update(['pinned_at' => Carbon::now(), 'pinned_by_user_id' => 1]);

        $this->assertSame(201, $this->publish('1.0.0'));
        $this->assertSame([2], $this->pinnedNumbers());
    }

    #[Test]
    public function nothing_is_pinned_without_the_permission(): void
    {
        $this->database()->table('group_permission')->where('permission', 'discussion.pinPosts')->delete();

        $this->assertSame(201, $this->publish('1.0.0'));
        $this->assertSame([], $this->pinnedNumbers());
    }

    #[Test]
    public function publishing_again_pins_a_release_that_could_not_be_pinned(): void
    {
        $this->publish('1.0.0');
        Post::query()->update(['pinned_at' => null, 'pinned_by_user_id' => null]);

        $this->assertSame(200, $this->publish('1.0.0'));
        $this->assertPinned(['1.0.0']);
    }

    #[Test]
    public function reading_past_releases_does_not_query_per_post(): void
    {
        $this->publish('1.0.0');

        $releases = $this->app()->getContainer()->make(ReleaseRepository::class);
        $post = Post::query()->where('number', 3)->sole();
        $this->assertStringContainsString('USERMENTION', $post->parsed_content ?? '');

        $queries = 0;
        $this->database()->beforeExecuting(function () use (&$queries) {
            $queries++;
        });

        $this->assertSame('1.0.0', $releases->tagNameOf($post));
        $this->assertSame(0, $queries);
    }

    private function publish(string $tag): int
    {
        return $this->send($this->request('POST', '/api/fof/releases/webhook', [
            'authenticatedAs' => 2,
            'json' => [
                'discussion_id' => 1,
                'changelog' => 'Notes',
                'author' => 'admin',
                'tag_name' => $tag,
                'release_url' => "https://github.com/fof/example/releases/tag/$tag",
            ],
        ]))->getStatusCode();
    }

    private function pinnedNumbers(): array
    {
        return Post::query()->whereNotNull('pinned_at')->orderBy('number')->pluck('number')->all();
    }

    private function assertPinned(array $tags): void
    {
        $pinned = Post::query()->whereNotNull('pinned_at')->orderBy('number')->get()
            ->map(fn (Post $post) => preg_match('/New Release: (\S+)/', $post->content, $m) ? $m[1] : $post->content)
            ->all();

        $this->assertSame($tags, $pinned);
    }
}
