<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\OrcidIdentifier;
use App\Service\VerificationProviderConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrcidIdentifierTest extends TestCase
{
    #[DataProvider('identifiers')]
    public function testCanonicalIdentifierAndChecksum(mixed $value, bool $valid): void
    {
        self::assertSame($valid, OrcidIdentifier::isValid($value));
        self::assertSame($valid ? 'https://orcid.org/'.$value : null, OrcidIdentifier::url($value));
    }

    public static function identifiers(): array
    {
        return [
            'official numeric example' => ['0000-0002-1825-0097', true],
            'official zero checksum' => ['0000-0001-5109-3700', true],
            'official X checksum' => ['0000-0002-1694-233X', true],
            'wrong checksum' => ['0000-0002-1825-0098', false],
            'changed middle digit' => ['0000-0002-1826-0097', false],
            'lowercase x' => ['0000-0002-1694-233x', false],
            'bare digits' => ['0000000218250097', false],
            'full URL' => ['https://orcid.org/0000-0002-1825-0097', false],
            'trailing newline' => ["0000-0002-1825-0097\n", false],
            'leading whitespace' => [' 0000-0002-1825-0097', false],
            'non-ascii digits' => ['００００-0002-1825-0097', false],
            'array' => [['0000-0002-1825-0097'], false],
            'null' => [null, false],
        ];
    }

    public function testProviderRequiresBothCredentialsAndExactHttpsOrigin(): void
    {
        $empty = new VerificationProviderConfig('https://profiles.example');
        self::assertFalse($empty->available('orcid'));
        self::assertSame('https://profiles.example/verification/oauth/orcid/callback', $empty->callbackUrl('orcid'));
        self::assertFalse((new VerificationProviderConfig('https://profiles.example', orcidClientId: 'client'))->available('orcid'));
        self::assertFalse((new VerificationProviderConfig('https://profiles.example', orcidClientSecret: 'secret'))->available('orcid'));
        foreach (['http://profiles.example', 'https://profiles.example/nested', 'https://user@profiles.example', 'https://profiles.example?config=1'] as $origin) {
            self::assertFalse((new VerificationProviderConfig($origin, orcidClientId: 'client', orcidClientSecret: 'secret'))->available('orcid'));
        }
        $configured = new VerificationProviderConfig('https://profiles.example/', orcidClientId: 'client', orcidClientSecret: 'PRIVATE_ORCID_SECRET');
        self::assertTrue($configured->available('orcid'));
        self::assertSame('https://profiles.example/verification/oauth/orcid/callback', $configured->callbackUrl('orcid'));
        self::assertSame(['available' => true, 'reason' => ''], $configured->status()['orcid']);
        self::assertStringNotContainsString('PRIVATE_ORCID_SECRET', json_encode($configured->status()));
    }
}
