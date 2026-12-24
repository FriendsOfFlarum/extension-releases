<?php

namespace FoF\Releases\Repository;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Extension\ExtensionManager;
use Flarum\Http\RequestUtil;
use Flarum\Post\CommentPost;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Flarum\User\UserRepository;
use FoF\Releases\CoreRequirement;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Collection;
use Psr\Http\Message\ServerRequestInterface;
use s9e\TextFormatter\Unparser;

class ReleaseRepository
{
    protected const HEADING = '## 🚀 New Release: ';
    protected const NOTES_SEPARATOR = "\n----\n";

    /** @var array<string, string>|null */
    protected ?array $mappingsCache = null;

    /** @var array<string, string> forum username => mention string */
    protected array $mentionCache = [];

    public function __construct(
        protected ExtensionManager $extensions,
        protected SettingsRepositoryInterface $settings,
        protected UserRepository $users,
        protected Dispatcher $events
    ) {
    }

    /**
     * Create a release post directly (bypassing the API) so that flarum/approval's
     * UnapproveNewContent listener never runs—it only listens to the Saving event
     * dispatched by the JSON:API PostResource, not by direct model saves.
     *
     * A release the user already posted is returned as is, so a webhook can be re-run.
     * Check wasRecentlyCreated to tell the two apart.
     */
    public function createReleasePost(User $user, int $discussionId, ?string $changelog, string $tagName, ?string $releaseUrl, ?string $author, ?string $flarumVersion, ServerRequestInterface $request): CommentPost
    {
        $discussion = Discussion::query()
            ->whereVisibleTo($user)
            ->findOrFail($discussionId);

        $user->assertCan('reply', $discussion);

        if ($existing = $this->findReleasePost($user, $discussion, $tagName, $releaseUrl ?? '')) {
            return $existing;
        }

        $content = $this->formatReleaseContent($changelog, $tagName, $releaseUrl ?? '', $author ?? '', $flarumVersion ?? '');
        $ipAddress = $request->getAttribute('ipAddress') ?? '127.0.0.1';

        $post = new CommentPost();
        $post->discussion_id = $discussion->id;
        $post->user_id = $user->id;
        $post->ip_address = $ipAddress;
        $post->created_at = Carbon::now();
        $post->setContentAttribute($content, $user);
        $this->recordSource($post, $request);

        if ($this->extensions->isEnabled('flarum-approval')) {
            $post->is_approved = true;
        }

        $post->save();

        // Dispatch Posted so flarum/mentions syncs post_mentions_user (mentions metadata).
        // Direct save bypasses the API, so events are never released automatically.
        foreach ($post->releaseEvents() as $event) {
            if (property_exists($event, 'actor') && ! $event->actor) {
                $event->actor = $user;
            }
            $this->events->dispatch($event);
        }

        return $post;
    }

    /**
     * Record how the post reached the forum, as core's PostResource does for the posts it creates.
     */
    protected function recordSource(CommentPost $post, ServerRequestInterface $request): void
    {
        if ($source = RequestUtil::getPostSource($request)) {
            $post->created_via = $source->key;
            $post->created_via_name = $source->storedName();
        }
    }

    /**
     * The user's visible release posts in the discussion, leaving out the first post.
     *
     * @return Collection<int, CommentPost>
     */
    public function releasePosts(User $user, Discussion $discussion): Collection
    {
        return CommentPost::query()
            ->whereVisibleTo($user)
            ->where('discussion_id', $discussion->id)
            ->where('user_id', $user->id)
            ->where('type', CommentPost::$type)
            ->whereNull('hidden_at')
            ->where('content', 'like', '%New Release: %')
            ->orderBy('number')
            ->get()
            // is_approved exists only with flarum/approval.
            ->filter(fn (CommentPost $post) => $post->id !== $discussion->first_post_id
                && $post->getAttribute('is_approved') !== false
                && $this->tagNameOf($post) !== null)
            ->values();
    }

    public function tagNameOf(CommentPost $post): ?string
    {
        return preg_match('/\A'.preg_quote(self::HEADING, '/').'(.+)$/mu', $this->metadataOf($post), $matches)
            ? trim($matches[1])
            : null;
    }

    protected function releaseUrlOf(CommentPost $post): string
    {
        return preg_match('/^\*\*Release URL:\*\* (.+)$/mu', $this->metadataOf($post), $matches)
            ? trim($matches[1])
            : '';
    }

    /**
     * The post's source above its release notes, which can quote anything.
     */
    protected function metadataOf(CommentPost $post): string
    {
        // Not $post->content: flarum/mentions would query the mentioned users for every post.
        return explode(self::NOTES_SEPARATOR, Unparser::unparse((string) $post->parsed_content), 2)[0];
    }

    /**
     * The release post the user already made for this release, if the discussion is visible to them.
     */
    public function existingReleasePost(User $user, int $discussionId, string $tagName, ?string $releaseUrl): ?CommentPost
    {
        $discussion = Discussion::query()->whereVisibleTo($user)->find($discussionId);

        return $discussion ? $this->findReleasePost($user, $discussion, $tagName, $releaseUrl ?? '') : null;
    }

    protected function findReleasePost(User $user, Discussion $discussion, string $tagName, string $releaseUrl): ?CommentPost
    {
        // The URL too, as two packages can share a discussion and a version number.
        return $this->releasePosts($user, $discussion)->first(
            fn (CommentPost $post) => $this->tagNameOf($post) === trim($tagName)
                && $this->releaseUrlOf($post) === trim($releaseUrl)
        );
    }

    protected function formatReleaseContent(?string $changelog, string $tagName, string $releaseUrl, string $author, string $flarumVersion = ''): string
    {
        $content = self::HEADING."{$tagName}\n\n";

        if ($requirement = CoreRequirement::label($flarumVersion)) {
            $content .= "**Requires Flarum:** {$requirement}\n";
        }

        if ($author !== '') {
            $displayAuthor = $this->resolveAuthorMention($author);
            $content .= "**Released by:** {$displayAuthor}\n";
        }

        if ($releaseUrl !== '') {
            $content .= "**Release URL:** {$releaseUrl}\n";
        }

        $notes = $this->cleanChangelog($changelog ?? '');

        if (trim($notes) !== '') {
            $content .= self::NOTES_SEPARATOR."\n";
            $content .= $this->replacePlatformUsernamesInContent($notes);
        }

        return $content;
    }

    protected function cleanChangelog(string $changelog): string
    {
        // Remove GitHub's "## What's Changed" heading
        $changelog = preg_replace('/^##\s+What\'s Changed\s*\n/im', '', $changelog);

        // Collapse runs of 3+ blank lines down to 2
        $changelog = preg_replace('/\n{3,}/', "\n\n", $changelog);

        return trim($changelog) . "\n";
    }

    /**
     * Replace platform usernames in content with forum mentions.
     * Uses Flarum's @"name"#id format so mentions resolve correctly.
     */
    protected function replacePlatformUsernamesInContent(string $content): string
    {
        $mappings = $this->getUsernameMappings();
        if (empty($mappings)) {
            return $content;
        }

        // Pre-fetch all mapped forum usernames in a single query
        $this->primeMentionCache(array_values($mappings));

        /** @var array<string, string> $mentions lowercased platform username => mention */
        $mentions = [];
        foreach ($mappings as $platform => $forum) {
            $platform = trim($platform);
            $mention = $this->mentionCache[trim($forum)] ?? null;
            if ($platform !== '' && $mention !== null) {
                $mentions[mb_strtolower($platform)] ??= $mention;
            }
        }

        if (empty($mentions)) {
            return $content;
        }

        // One pass, so the mentions it inserts are never searched again.
        $names = array_keys($mentions);
        usort($names, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        $alternation = implode('|', array_map(fn (string $name) => preg_quote($name, '/'), $names));

        // Left alone: URLs, longer names, email addresses, domains and references such as username/repo#12
        $pattern = '/https?:\/\/\S+(*SKIP)(*FAIL)|(?<![@\w\/.-])@?(' . $alternation . ')(?![\w@-]|[\/.][\w.-])/ui';

        // PCRE's caseless matching can pair characters that mb_strtolower() leaves apart (ſ and s).
        return preg_replace_callback($pattern, fn (array $match) => $mentions[mb_strtolower($match[1])] ?? $match[0], $content);
    }

    /**
     * Load mentions for a list of forum usernames in one query and populate the cache.
     *
     * @param string[] $forumUsernames
     */
    protected function primeMentionCache(array $forumUsernames): void
    {
        $forumUsernames = array_unique(array_filter(array_map('trim', $forumUsernames)));
        $uncached = array_diff($forumUsernames, array_keys($this->mentionCache));

        if (empty($uncached)) {
            return;
        }

        $users = $this->users->query()->whereIn('username', $uncached)->get();

        foreach ($users as $user) {
            // The username, not the display name: flarum/mentions shows the user's display name
            // in its place, and a username cannot contain anything that would end the mention.
            $this->mentionCache[$user->username] = '@"' . $user->username . '"#' . $user->id;
        }

        // Mark not-found usernames as null so we don't query again
        foreach ($uncached as $username) {
            if (!isset($this->mentionCache[$username])) {
                $this->mentionCache[$username] = null;
            }
        }
    }

    /**
     * Format a forum username as a Flarum user mention (@"username"#id).
     * Returns null if the user is not found.
     */
    protected function formatUserMention(string $forumUsername): ?string
    {
        if (!array_key_exists($forumUsername, $this->mentionCache)) {
            $this->primeMentionCache([$forumUsername]);
        }

        return $this->mentionCache[$forumUsername] ?? null;
    }

    /**
     * @return array<string, string> platform username => forum username
     */
    protected function getUsernameMappings(): array
    {
        if ($this->mappingsCache !== null) {
            return $this->mappingsCache;
        }

        $raw = $this->settings->get('fof-releases.username_mappings');
        if (!$raw) {
            return $this->mappingsCache = [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $this->mappingsCache = [];
        }

        $mappings = [];
        foreach ($decoded as $key => $mapping) {
            if (is_array($mapping) && isset($mapping['platform'], $mapping['forum'])) {
                $mappings[trim((string) $mapping['platform'])] = trim((string) $mapping['forum']);
            } elseif (is_string($key) && (is_string($mapping) || is_numeric($mapping))) {
                $mappings[trim($key)] = trim((string) $mapping);
            }
        }

        return $this->mappingsCache = $mappings;
    }

    /**
     * Resolve the author to a forum mention if a mapping exists.
     * Uses Flarum's @"name"#id format so mentions resolve correctly.
     */
    protected function resolveAuthorMention(string $platformUsername): string
    {
        $mappings = $this->getUsernameMappings();
        $platformLower = strtolower(trim($platformUsername));

        foreach ($mappings as $platform => $forum) {
            if (strtolower($platform) === $platformLower) {
                $mention = $this->formatUserMention(trim($forum));
                if ($mention !== null) {
                    return $mention;
                }
                return '@' . trim($forum);
            }
        }

        // No mapping found — try a direct lookup by the platform username itself.
        $mention = $this->formatUserMention($platformUsername);

        return $mention ?? $platformUsername;
    }
}
