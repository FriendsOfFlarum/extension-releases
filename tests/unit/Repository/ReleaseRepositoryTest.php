<?php

/*
 * This file is part of fof/extension-releases.
 *
 * Copyright (c) 2026 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\Releases\Tests\Unit\Repository;

use Flarum\Testing\unit\TestCase;
use FoF\Releases\Repository\ReleaseRepository;
use Illuminate\Database\Eloquent\Collection;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

class ReleaseRepositoryTest extends TestCase
{
    /**
     * Build a UserRepository mock whose query() returns a builder stub that
     * yields an empty collection for any whereIn()->get() call.
     */
    private function mockUsersEmpty(): \Flarum\User\UserRepository
    {
        return $this->mockUsersReturning([]);
    }

    /**
     * Build a UserRepository mock whose query() returns a builder stub that
     * yields the given users for any whereIn()->get() call.
     *
     * @param object[] $userObjects
     */
    private function mockUsersReturning(array $userObjects): \Flarum\User\UserRepository
    {
        // whereIn() is proxied via __call on the Eloquent Builder, which PHPUnit can't mock.
        $queryBuilder = Mockery::mock(\Illuminate\Database\Eloquent\Builder::class);
        $queryBuilder->shouldReceive('whereIn')->andReturnSelf();
        $queryBuilder->shouldReceive('get')->andReturn(new Collection($userObjects));

        $users = $this->createMock(\Flarum\User\UserRepository::class);
        $users->method('query')->willReturn($queryBuilder);

        return $users;
    }

    public function test_format_release_content_includes_all_fields(): void
    {
        $settings = $this->createMock(\Flarum\Settings\SettingsRepositoryInterface::class);
        $settings->method('get')->willReturn(null);

        $repository = new ReleaseRepository(
            $this->createMock(\Flarum\Extension\ExtensionManager::class),
            $settings,
            $this->mockUsersEmpty(),
            $this->createMock(\Illuminate\Contracts\Events\Dispatcher::class)
        );

        $reflection = new \ReflectionClass($repository);
        $method = $reflection->getMethod('formatReleaseContent');

        $result = $method->invoke(
            $repository,
            'Test changelog',
            'v1.0.0',
            'https://github.com/test/repo/releases/tag/v1.0.0',
            'testuser'
        );

        $this->assertStringContainsString('v1.0.0', $result);
        $this->assertStringContainsString('testuser', $result);
        $this->assertStringContainsString('https://github.com/test/repo/releases/tag/v1.0.0', $result);
        $this->assertStringContainsString('Test changelog', $result);
        $this->assertStringContainsString('----', $result);
    }

    public function test_format_release_content_handles_empty_optional_fields(): void
    {
        $settings = $this->createMock(\Flarum\Settings\SettingsRepositoryInterface::class);
        $settings->method('get')->willReturn(null);

        $repository = new ReleaseRepository(
            $this->createMock(\Flarum\Extension\ExtensionManager::class),
            $settings,
            $this->mockUsersEmpty(),
            $this->createMock(\Illuminate\Contracts\Events\Dispatcher::class)
        );

        $reflection = new \ReflectionClass($repository);
        $method = $reflection->getMethod('formatReleaseContent');

        $result = $method->invoke(
            $repository,
            'Changelog only',
            'v2.0.0',
            '',
            ''
        );

        $this->assertStringContainsString('v2.0.0', $result);
        $this->assertStringContainsString('Changelog only', $result);
        $this->assertStringNotContainsString('**Released by:**', $result);
        $this->assertStringNotContainsString('**Release URL:**', $result);
    }

    public function test_format_release_content_states_the_required_flarum_version(): void
    {
        $result = $this->formatWithFlarumVersion('^2.1');

        $this->assertStringContainsString("**Requires Flarum:** 2.1 or later\n**Released by:** testuser\n", $result);
    }

    public function test_format_release_content_leaves_out_a_requirement_without_minimum(): void
    {
        $this->assertStringNotContainsString('Requires Flarum', $this->formatWithFlarumVersion('*'));
        $this->assertStringNotContainsString('Requires Flarum', $this->formatWithFlarumVersion(''));
    }

    private function formatWithFlarumVersion(string $flarumVersion): string
    {
        $settings = $this->createStub(\Flarum\Settings\SettingsRepositoryInterface::class);
        $settings->method('get')->willReturn(null);

        $repository = new ReleaseRepository(
            $this->createStub(\Flarum\Extension\ExtensionManager::class),
            $settings,
            $this->mockUsersEmpty(),
            $this->createStub(\Illuminate\Contracts\Events\Dispatcher::class)
        );

        return (new \ReflectionMethod($repository, 'formatReleaseContent'))->invoke(
            $repository,
            'Changelog',
            'v1.0.0',
            'https://github.com/test/repo/releases/tag/v1.0.0',
            'testuser',
            $flarumVersion
        );
    }

    public function test_username_mapping_replaces_in_author_and_content(): void
    {
        $settings = $this->createMock(\Flarum\Settings\SettingsRepositoryInterface::class);
        $settings->method('get')
            ->with('fof-releases.username_mappings')
            ->willReturn(json_encode([['platform' => 'imorland', 'forum' => 'ianm']]));

        $user = (object) [
            'id' => 1,
            'username' => 'ianm',
            'display_name' => 'IanM',
        ];

        $repository = new ReleaseRepository(
            $this->createMock(\Flarum\Extension\ExtensionManager::class),
            $settings,
            $this->mockUsersReturning([$user]),
            $this->createMock(\Illuminate\Contracts\Events\Dispatcher::class)
        );

        $reflection = new \ReflectionClass($repository);
        $method = $reflection->getMethod('formatReleaseContent');

        $result = $method->invoke(
            $repository,
            'Thanks to imorland for the fix. Also @imorland contributed.',
            'v1.0.0',
            'https://example.com',
            'imorland'
        );

        $this->assertStringContainsString('**Released by:** @"ianm"#1', $result);
        $this->assertStringContainsString('Thanks to @"ianm"#1 for the fix', $result);
        $this->assertStringContainsString('Also @"ianm"#1 contributed.', $result);
    }

    #[DataProvider('contentWithUsernames')]
    public function test_usernames_are_replaced_only_where_they_name_the_user(string $content, string $expected): void
    {
        $settings = $this->createMock(\Flarum\Settings\SettingsRepositoryInterface::class);
        $settings->method('get')->willReturn(json_encode([['platform' => 'imorland', 'forum' => 'ianm']]));

        $repository = new ReleaseRepository(
            $this->createMock(\Flarum\Extension\ExtensionManager::class),
            $settings,
            $this->mockUsersReturning([(object) ['id' => 1, 'username' => 'ianm', 'display_name' => 'IanM']]),
            $this->createMock(\Illuminate\Contracts\Events\Dispatcher::class)
        );

        $method = new \ReflectionMethod($repository, 'replacePlatformUsernamesInContent');

        $this->assertSame($expected, $method->invoke($repository, $content));
    }

    #[DataProvider('displayNames')]
    public function test_mentions_carry_the_username_whatever_the_display_name(string $displayName): void
    {
        $settings = $this->createMock(\Flarum\Settings\SettingsRepositoryInterface::class);
        $settings->method('get')->willReturn(json_encode([['platform' => 'imorland', 'forum' => 'ianm']]));

        $repository = new ReleaseRepository(
            $this->createMock(\Flarum\Extension\ExtensionManager::class),
            $settings,
            $this->mockUsersReturning([(object) ['id' => 1, 'username' => 'ianm', 'display_name' => $displayName]]),
            $this->createMock(\Illuminate\Contracts\Events\Dispatcher::class)
        );

        $result = (new \ReflectionMethod($repository, 'formatReleaseContent'))
            ->invoke($repository, 'Fixed by imorland.', 'v1.0.0', 'https://example.com', 'imorland');

        $this->assertStringContainsString('**Released by:** @"ianm"#1', $result);
        $this->assertStringContainsString('Fixed by @"ianm"#1.', $result);
    }

    public static function displayNames(): array
    {
        return [
            'quotes'             => ['Ian "Dev" M'],
            'mention terminator' => ['Ian"#2 and @"Admin"#g1'],
            'line breaks'        => ["Ian\r\n\u{2028}M"],
            'control character'  => ["Ian\"\x0B#2"],
            'backtick'           => ['Ian` and @"Admin"#2'],
            'replacement syntax' => ['$0 \\1 ${1}'],
        ];
    }

    #[DataProvider('contentWithSeveralMappings')]
    public function test_inserted_mentions_are_not_replaced_again(string $content, string $expected): void
    {
        $settings = $this->createMock(\Flarum\Settings\SettingsRepositoryInterface::class);
        $settings->method('get')->willReturn(json_encode([
            ['platform' => 'DavideIadeluca', 'forum' => 'dave'],
            ['platform' => 'imorland', 'forum' => 'ianm'],
            ['platform' => 'ianm', 'forum' => 'ianm'],
            ['platform' => 'dave', 'forum' => 'ianm'],
        ]));

        $repository = new ReleaseRepository(
            $this->createMock(\Flarum\Extension\ExtensionManager::class),
            $settings,
            $this->mockUsersReturning([
                (object) ['id' => 1, 'username' => 'ianm', 'display_name' => 'x DavideIadeluca'],
                (object) ['id' => 5, 'username' => 'dave', 'display_name' => 'Dave imorland'],
            ]),
            $this->createMock(\Illuminate\Contracts\Events\Dispatcher::class)
        );

        $method = new \ReflectionMethod($repository, 'replacePlatformUsernamesInContent');

        $this->assertSame($expected, $method->invoke($repository, $content));
    }

    public function test_text_the_pattern_matches_but_no_mapping_names_is_kept(): void
    {
        $settings = $this->createMock(\Flarum\Settings\SettingsRepositoryInterface::class);
        $settings->method('get')->willReturn(json_encode([['platform' => 'sam', 'forum' => 'ianm']]));

        $repository = new ReleaseRepository(
            $this->createMock(\Flarum\Extension\ExtensionManager::class),
            $settings,
            $this->mockUsersReturning([(object) ['id' => 1, 'username' => 'ianm']]),
            $this->createMock(\Illuminate\Contracts\Events\Dispatcher::class)
        );

        $method = new \ReflectionMethod($repository, 'replacePlatformUsernamesInContent');

        // PCRE's caseless matching takes "ſ" (long s) for "s"; mb_strtolower() does not.
        $this->assertSame('by ſam and @"ianm"#1', $method->invoke($repository, 'by ſam and sam'));
    }

    public static function contentWithSeveralMappings(): array
    {
        return [
            'two handles, one user'    => ['by @imorland and IanM', 'by @"ianm"#1 and @"ianm"#1'],
            'forum name is a handle'   => ['by DavideIadeluca', 'by @"dave"#5'],
            'each name replaced once'  => ['imorland, davideiadeluca, dave', '@"ianm"#1, @"dave"#5, @"ianm"#1'],
        ];
    }

    public static function contentWithUsernames(): array
    {
        return [
            'mention'              => ['by @imorland in #1', 'by @"ianm"#1 in #1'],
            'bare'                 => ['thanks imorland.', 'thanks @"ianm"#1.'],
            'repository reference' => ['port of imorland/gravatar#12', 'port of imorland/gravatar#12'],
            'mentioned repository' => ['see @imorland/gravatar', 'see @imorland/gravatar'],
            'dotted repository'    => ['see imorland/.github#3', 'see imorland/.github#3'],
            'email address'        => ['<imorland@example.com>', '<imorland@example.com>'],
            'domain'               => ['imorland.github.io', 'imorland.github.io'],
            'compare url'          => ['https://github.com/o/r/compare/2.x...imorland:fix by imorland', 'https://github.com/o/r/compare/2.x...imorland:fix by @"ianm"#1'],
            'url'                  => ['https://github.com/imorland/gravatar', 'https://github.com/imorland/gravatar'],
            'profile url'          => ['https://github.com/imorland', 'https://github.com/imorland'],
            'longer names'         => ['@imorland-bot and not-imorland', '@imorland-bot and not-imorland'],
        ];
    }
}
