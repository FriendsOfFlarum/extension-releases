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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ServerRequestInterface;

class ReceiveWebhookTest extends TestCase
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
                ['id' => 1, 'title' => 'Test Discussion', 'slug' => '1-test-discussion', 'created_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 1, 'last_posted_at' => Carbon::now(), 'last_posted_user_id' => 2, 'last_post_number' => 1],
            ],
            'posts' => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>First post content</p></t>'],
            ],
            'group_permission' => [
                ['group_id' => 3, 'permission' => 'fof-releases.publishReleaseUpdates'],
                ['group_id' => 3, 'permission' => 'postWithoutThrottle'],
            ],
        ]);
    }

    /**
     * Extract error message from JSON:API or simple error response.
     */
    private function getErrorMessage(array $body): string
    {
        if (isset($body['errors'][0]['detail'])) {
            return $body['errors'][0]['detail'];
        }
        if (isset($body['error'])) {
            return $body['error'];
        }
        return json_encode($body);
    }

    #[Test]
    public function webhook_endpoint_exists(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/fof/releases/webhook', [
                'json' => [],
            ])
        );

        $this->assertNotEquals(404, $response->getStatusCode());
    }

    #[Test]
    public function webhook_returns_422_when_missing_required_fields(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/fof/releases/webhook', [
                'authenticatedAs' => 2,
                'json' => [
                    // Missing discussion_id, tag_name
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());

        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertStringContainsString('Missing required fields', $this->getErrorMessage($body));
    }

    #[Test]
    public function webhook_returns_error_when_not_authenticated(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/fof/releases/webhook', [
                'json' => [
                    'discussion_id' => 1,
                    'changelog' => 'Test changelog',
                    'tag_name' => 'v1.0.0',
                ],
            ])
        );

        // Guest gets 400 (CSRF) or 403 (permission denied)
        $this->assertContains($response->getStatusCode(), [400, 403]);
    }

    #[Test]
    public function webhook_returns_404_when_discussion_not_found(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/fof/releases/webhook', [
                'authenticatedAs' => 2,
                'json' => [
                    'discussion_id' => 999,
                    'changelog' => 'Test changelog',
                    'tag_name' => 'v1.0.0',
                ],
            ])
        );

        $this->assertEquals(404, $response->getStatusCode());
    }

    #[Test]
    public function webhook_creates_post_with_valid_data(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/fof/releases/webhook', [
                'authenticatedAs' => 2,
                'json' => [
                    'discussion_id' => 1,
                    'changelog' => 'Test changelog content',
                    'tag_name' => 'v1.0.0',
                    'release_url' => 'https://github.com/test/repo/releases/tag/v1.0.0',
                    'author' => 'testuser',
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertTrue($body['success']);
        $this->assertArrayHasKey('post_id', $body);
        $this->assertArrayHasKey('post_number', $body);

        $this->assertNotNull(\Flarum\Post\Post::find($body['post_id']));
    }

    #[Test]
    public function webhook_records_the_api_source_for_an_access_token(): void
    {
        $this->database()->table('access_tokens')->insert([
            'token' => 'release-bot-token',
            'user_id' => 2,
            'type' => 'developer',
            'created_at' => Carbon::now(),
            'last_activity_at' => Carbon::now(),
        ]);

        $post = $this->sendRelease(
            $this->releaseRequest()->withHeader('Authorization', 'Token release-bot-token')
        );

        $this->assertSame('api', $post->created_via);
        $this->assertNull($post->created_via_name);
    }

    #[Test]
    public function webhook_records_no_source_for_a_forum_session(): void
    {
        $post = $this->sendRelease($this->releaseRequest(['authenticatedAs' => 2]));

        $this->assertNull($post->created_via);
        $this->assertNull($post->created_via_name);
    }

    #[Test]
    public function webhook_records_the_api_source_for_an_api_key(): void
    {
        $this->database()->table('api_keys')->insert([
            'key' => 'release-bot-key',
            'user_id' => 2,
            'created_at' => Carbon::now(),
        ]);

        $post = $this->sendRelease(
            $this->releaseRequest()->withHeader('Authorization', 'Token release-bot-key')
        );

        $this->assertSame('api', $post->created_via);
    }

    private function releaseRequest(array $options = []): ServerRequestInterface
    {
        return $this->request('POST', '/api/fof/releases/webhook', $options + [
            'json' => [
                'discussion_id' => 1,
                'changelog' => 'Test changelog content',
                'tag_name' => 'v1.0.0',
            ],
        ]);
    }

    private function sendRelease(ServerRequestInterface $request): Post
    {
        $response = $this->send($request);

        $this->assertEquals(201, $response->getStatusCode());

        $body = json_decode($response->getBody()->getContents(), true);

        return Post::findOrFail($body['post_id']);
    }

    #[Test]
    #[TestWith(['tag_name', 2])]
    #[TestWith(['tag_name', ['v1.0.0']])]
    #[TestWith(['release_url', 1])]
    #[TestWith(['changelog', ['notes']])]
    #[TestWith(['author', true])]
    #[TestWith(['flarum_version', 2.1])]
    #[TestWith(['discussion_id', 'one'])]
    public function webhook_rejects_fields_of_the_wrong_type(string $field, mixed $value): void
    {
        $response = $this->send(
            $this->request('POST', '/api/fof/releases/webhook', [
                'authenticatedAs' => 2,
                'json' => array_merge(['discussion_id' => 1, 'tag_name' => 'v1.0.0'], [$field => $value]),
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());
    }

    #[Test]
    public function webhook_returns_403_when_user_lacks_publish_permission(): void
    {
        $this->database()->table('group_permission')
            ->where('permission', 'fof-releases.publishReleaseUpdates')
            ->delete();

        $response = $this->send(
            $this->request('POST', '/api/fof/releases/webhook', [
                'authenticatedAs' => 2,
                'json' => [
                    'discussion_id' => 1,
                    'changelog' => 'Test changelog',
                    'tag_name' => 'v1.0.0',
                ],
            ])
        );

        $this->assertEquals(403, $response->getStatusCode());
    }

    #[Test]
    public function webhook_post_contains_expected_content(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/fof/releases/webhook', [
                'authenticatedAs' => 2,
                'json' => [
                    'discussion_id' => 1,
                    'changelog' => "- Fixed bug #123\n- Added new feature",
                    'tag_name' => 'v2.5.0',
                    'release_url' => 'https://github.com/fof/example/releases/tag/v2.5.0',
                    'author' => 'johndoe',
                    'flarum_version' => '^2.1',
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $body = json_decode($response->getBody()->getContents(), true);
        $post = \Flarum\Post\Post::find($body['post_id']);

        $this->assertStringContainsString('v2.5.0', $post->content);
        $this->assertStringContainsString('**Requires Flarum:** 2.1 or later', $post->content);
        $this->assertStringContainsString('Fixed bug #123', $post->content);
        $this->assertStringContainsString('Added new feature', $post->content);
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(["\n"])]
    #[TestWith([null])]
    public function a_release_without_notes_is_posted(?string $changelog): void
    {
        $response = $this->publish(['changelog' => $changelog]);

        $this->assertEquals(201, $response->getStatusCode());

        $content = \Flarum\Post\Post::query()->latest('id')->first()->content;
        $this->assertStringContainsString('v1.0.0', $content);
        $this->assertStringNotContainsString('----', $content);
    }

    #[Test]
    public function publishing_the_same_release_again_returns_the_existing_post(): void
    {
        $first = $this->publish();
        $second = $this->publish();

        $this->assertEquals(201, $first->getStatusCode());
        $this->assertEquals(200, $second->getStatusCode());
        $this->assertEquals((string) $first->getBody(), (string) $second->getBody());
        $this->assertEquals(2, \Flarum\Post\Post::query()->count());
    }

    #[Test]
    public function the_same_version_of_another_package_is_posted(): void
    {
        $this->publish();
        $response = $this->publish(['release_url' => 'https://github.com/fof/other/releases/tag/v1.0.0']);

        $this->assertEquals(201, $response->getStatusCode());
    }

    #[Test]
    public function a_release_quoted_in_another_ones_notes_is_posted(): void
    {
        $url = 'https://github.com/fof/other/releases/tag/v1.0.0';
        $this->publish(['changelog' => "Goes with:\n**Release URL:** $url\n"]);

        $this->assertEquals(201, $this->publish(['release_url' => $url])->getStatusCode());
    }

    #[Test]
    public function a_release_without_a_url_does_not_match_one_with_a_url(): void
    {
        $this->publish();

        $this->assertEquals(201, $this->publish(['release_url' => null])->getStatusCode());
        $this->assertEquals(200, $this->publish(['release_url' => null])->getStatusCode());
    }

    #[Test]
    public function a_release_whose_post_was_hidden_is_posted_again(): void
    {
        $this->publish();
        \Flarum\Post\Post::query()->latest('id')->first()->hide()->save();

        $this->assertEquals(201, $this->publish()->getStatusCode());
    }

    private function publish(array $body = []): \Psr\Http\Message\ResponseInterface
    {
        return $this->send($this->request('POST', '/api/fof/releases/webhook', [
            'authenticatedAs' => 2,
            'json' => $body + [
                'discussion_id' => 1,
                'changelog' => 'Notes',
                'tag_name' => 'v1.0.0',
                'release_url' => 'https://github.com/fof/example/releases/tag/v1.0.0',
            ],
        ]));
    }
}
