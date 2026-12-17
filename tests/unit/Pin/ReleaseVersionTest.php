<?php

namespace FoF\Releases\Tests\Unit\Pin;

use Flarum\Testing\unit\TestCase;
use FoF\Releases\Pin\ReleaseVersion;
use PHPUnit\Framework\Attributes\DataProvider;

class ReleaseVersionTest extends TestCase
{
    #[DataProvider('newerVersions')]
    public function test_newer_version_wins_both_ways_round(string $newer, string $older): void
    {
        $newer = ReleaseVersion::parse($newer);
        $older = ReleaseVersion::parse($older);

        $this->assertTrue($newer->isNewerThan($older));
        $this->assertFalse($older->isNewerThan($newer));
    }

    public static function newerVersions(): array
    {
        return [
            'patch'                          => ['2.1.10', '2.1.9'],
            'major over backport'            => ['2.0.1', '1.9.1'],
            'v prefix on one'                => ['v1.0.1', '1.0.0'],
            'v prefix on the other'          => ['1.0.1', 'v1.0.0'],
            'stable over later pre-release'  => ['1.9.1', '2.0.0-beta.1'],
            'stable over its rc'             => ['2.0.0', '2.0.0-rc.4'],
            'rc over beta'                   => ['2.0.0-rc.1', '2.0.0-beta.11'],
            'whatever the case'              => ['2.0.0-Beta.1', '2.0.0-alpha.5'],
            'beta number, not alphabetical'  => ['2.0.0-beta.11', '2.0.0-beta.7'],
        ];
    }

    public function test_other_tags_are_not_versions(): void
    {
        $this->assertNull(ReleaseVersion::parse('nightly'));
        $this->assertNull(ReleaseVersion::parse(''));
    }
}
