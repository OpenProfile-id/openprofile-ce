<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\HandlePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HandlePolicyTest extends TestCase
{
    public function testTheConfigurationIsTheOnlySourceOfReservedNames(): void
    {
        $configured = json_decode(file_get_contents(dirname(__DIR__, 2).'/config/reserved_handles.json'), true, flags: JSON_THROW_ON_ERROR);
        $policy = new HandlePolicy();
        self::assertSame($configured, $policy->reservedNames());
        foreach (['openprofile', 'team', 'contact', 'official', 'mcp'] as $name) {
            self::assertContains($name, $configured);
        }
        foreach ($configured as $name) {
            self::assertFalse($policy->isValid($name), $name);
            self::assertFalse($policy->isValid('  '.strtoupper($name).'  '), $name);
            if (strlen($name) >= 3) {
                self::assertSame('This username is reserved for OpenProfile.', $policy->error($name));
            }
        }
    }

    public function testCustomConfigurationNormalizesAndMatchesWholeNames(): void
    {
        $file = $this->configuration('[" Custom-name ", "CUSTOM-NAME", "cv"]');
        try {
            $policy = new HandlePolicy($file);
            self::assertSame(['custom-name', 'cv'], $policy->reservedNames());
            self::assertFalse($policy->isValid('CUSTOM-NAME'));
            self::assertTrue($policy->isValid('custom-name-extra'));
            self::assertTrue($policy->isValid('another-custom-name'));
            self::assertTrue($policy->isValid('openprofile'), 'There is no second hardcoded fallback list.');

            file_put_contents($file, '["new-reservation"]');
            $reloaded = new HandlePolicy($file);
            self::assertTrue($reloaded->isValid('custom-name'));
            self::assertFalse($reloaded->isValid('new-reservation'));
        } finally {
            unlink($file);
        }
    }

    public function testAnExistingReservedHandleMayStayButCannotBeAdopted(): void
    {
        $policy = new HandlePolicy();
        self::assertTrue($policy->isValid(' TEAM ', 'team'));
        self::assertNull($policy->error('team', 'TEAM'));
        self::assertFalse($policy->isValid('team'));
        self::assertFalse($policy->isValid('team', 'another-profile'));
        self::assertSame('This username is reserved for OpenProfile.', $policy->error('official', 'team'));
        self::assertTrue($policy->isValid('team-profile', 'team'));
        self::assertFalse($policy->isValid('cv', 'cv'), 'The unchanged-name exception never bypasses syntax rules.');
        self::assertFalse($policy->isValid('-invalid', '-invalid'));
    }

    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfigurationNeverBecomesAnEmptyBlocklist(string $json): void
    {
        $file = $this->configuration($json);
        try {
            $this->expectException(\RuntimeException::class);
            new HandlePolicy($file);
        } finally {
            unlink($file);
        }
    }

    public static function invalidConfigurations(): iterable
    {
        yield 'malformed JSON' => ['["admin",]'];
        yield 'empty list' => ['[]'];
        yield 'object instead of list' => ['{"0":"admin"}'];
        yield 'scalar instead of list' => ['"admin"'];
        yield 'null instead of list' => ['null'];
        yield 'non-string value' => ['["admin",42]'];
        yield 'nested list' => ['[["admin"]]'];
        yield 'empty name' => ['[" "]'];
        yield 'invalid characters' => ['["admin/team"]'];
        yield 'leading hyphen' => ['["-admin"]'];
        yield 'trailing hyphen' => ['["admin-"]'];
        yield 'long name' => [json_encode([str_repeat('a', 31)], JSON_THROW_ON_ERROR)];
    }

    public function testMissingConfigurationCannotDisableReservations(): void
    {
        $file = $this->configuration('["admin"]');
        unlink($file);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The reserved username configuration could not be read.');
        new HandlePolicy($file);
    }

    private function configuration(string $contents): string
    {
        $file = tempnam(sys_get_temp_dir(), 'openprofile-handle-policy-');
        if ($file === false) throw new \RuntimeException('Could not create test configuration.');
        file_put_contents($file, $contents);
        return $file;
    }

    #[DataProvider('validHandles')]
    public function testValidHandle(string $handle): void
    {
        self::assertTrue((new HandlePolicy())->isValid($handle));
    }

    /** @return iterable<string, array{string}> */
    public static function validHandles(): iterable
    {
        yield 'simple' => ['cammie'];
        yield 'hyphenated' => ['open-profile'];
        yield 'numeric' => ['profile42'];
        yield 'normalized uppercase' => ['Cammie'];
    }

    #[DataProvider('invalidHandles')]
    public function testInvalidHandle(string $handle): void
    {
        self::assertFalse((new HandlePolicy())->isValid($handle));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidHandles(): iterable
    {
        yield 'reserved' => ['api'];
        yield 'reserved profile creation route' => ['profile-new'];
        yield 'too short' => ['ab'];
        yield 'leading hyphen' => ['-cammie'];
        yield 'underscore' => ['open_profile'];
    }
}
