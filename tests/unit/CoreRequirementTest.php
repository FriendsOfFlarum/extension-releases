<?php

/*
 * This file is part of fof/extension-releases.
 *
 * Copyright (c) 2026 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\Releases\Tests\Unit;

use Flarum\Testing\unit\TestCase;
use FoF\Releases\CoreRequirement;
use PHPUnit\Framework\Attributes\DataProvider;

class CoreRequirementTest extends TestCase
{
    #[DataProvider('constraints')]
    public function test_the_lowest_required_version_is_shown(string $constraint, string $expected): void
    {
        $this->assertSame($expected, CoreRequirement::label($constraint));
    }

    public static function constraints(): array
    {
        return [
            'caret 2.0'               => ['^2.0', '2.0 or later'],
            'caret 2.1'               => ['^2.1', '2.1 or later'],
            'caret 1.8'               => ['^1.8', '1.8 or later'],
            'three-part zero patch'   => ['^2.1.0', '2.1 or later'],
            'caret patch'             => ['^2.0.3', '2.0.3 or later'],
            'greater or equal patch'  => ['>=2.0.3', '2.0.3 or later'],
            'tilde'                   => ['~2.1.0', '2.1 or later'],
            'range'                   => ['>=2.1 <3.0', '2.1 or later'],
            'comma range'             => ['>=2.1,<3.0', '2.1 or later'],
            'hyphen range'            => ['2.1 - 2.4', '2.1 or later'],
            'wildcard minor'          => ['2.1.*', '2.1 or later'],
            'exact'                   => ['2.1.2', '2.1.2 or later'],
            'v prefix'                => ['v2.1.0', '2.1 or later'],
            'stability flag'          => ['^2.1@beta', '2.1 or later'],
            'pre-release'             => ['^2.0.0-beta.3', '2.0.0-beta.3 or later'],
            'pre-release any case'    => ['^2.0.0-RC.1', '2.0.0-rc.1 or later'],
            'two majors'              => ['^1.8 || ^2.0', '1.8 or later on 1.x, 2.0 or later on 2.x'],
            'two majors, single pipe' => ['^1.8|^2.0', '1.8 or later on 1.x, 2.0 or later on 2.x'],
            'majors out of order'     => ['^2.1 || ^1.8.2', '1.8.2 or later on 1.x, 2.1 or later on 2.x'],
            'same major twice'        => ['^2.1 || ^2.0', '2.0 or later'],
            'padded'                  => ['  ^2.1  ', '2.1 or later'],
            'two lower bounds'        => ['^2.0 >=2.0.3', '2.0.3 or later'],
            'two lower bounds, comma' => ['>=2.0.3,^2.0', '2.0.3 or later'],
            'range across majors'     => ['>=1.8 <3.0', '1.8 or later'],
            'exclusion above minimum' => ['^2.0 !=2.0.2', '2.0 or later'],
            'short beta'              => ['^2.1.0-b5', '2.1.0-beta5 or later'],
            'short alpha'             => ['^2.1.0-a1', '2.1.0-alpha1 or later'],
            'beta without hyphen'     => ['^2.0.0beta3', '2.0.0-beta3 or later'],
            'build metadata'          => ['^2.0.3+123', '2.0.3 or later'],
            'condition after range'   => ['2.0 - 2.4, >=2.0.3', '2.0.3 or later'],
            'open-ended alternative'  => ['>=1.8 || ^2.1', '1.8 or later'],
        ];
    }

    #[DataProvider('constraintsWithoutMinimum')]
    public function test_constraints_without_a_minimum_have_no_label(string $constraint): void
    {
        $this->assertNull(CoreRequirement::label($constraint));
    }

    public static function constraintsWithoutMinimum(): array
    {
        return [
            'empty'           => [''],
            'any'             => ['*'],
            'upper bound'     => ['<3.0'],
            'branch'          => ['dev-2.x'],
            'not a version'   => ['latest'],
            'dev branch alias'=> ['2.x-dev'],
            'strictly above'  => ['>2.0'],
            'minimum excluded'=> ['^2.0 !=2.0.0'],
            'unbounded alternative' => ['<2.0 || ^2.1'],
            'any alternative' => ['^2.1 || *'],
            'feature branch'  => ['dev-feature/2.1'],
            'excluded after range' => ['2.0 - 2.4, !=2.0.0'],
            'excluded pre-release spelt differently' => ['^2.0.0-beta.3 !=2.0.0-beta3'],
        ];
    }
}
