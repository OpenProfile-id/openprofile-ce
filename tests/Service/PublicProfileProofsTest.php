<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\ProfileFormatter;
use App\Service\PublicProfileProofs;
use PHPUnit\Framework\TestCase;

final class PublicProfileProofsTest extends TestCase
{
    public function testOnlyScopedCurrentEvidenceIsExportedAndProviderDetailsStayPrivate(): void
    {
        $profile = $this->profile();
        $proof = $this->proof();
        $profile['proofs'] = [
            $proof + ['access_token' => 'SECRET_TOKEN', 'details' => ['email' => 'SECRET_EMAIL']],
            array_replace($proof, ['kind' => 'linkedin', 'subject' => 'SECRET_SUB', 'url' => 'https://linkedin.com/in/SECRET_PROFILE', 'label' => 'Identity verified']),
            array_replace($proof, ['kind' => 'work_email', 'subject' => 'retired-company.example', 'url' => 'https://retired.example/SECRET_MAIL']),
            array_replace($proof, ['kind' => 'affiliation', 'subject' => 'SECRET_AFFILIATION']),
            array_replace($proof, ['kind' => 'world_id', 'subject' => 'SECRET_WORLD']),
        ];
        $before = $profile;
        $read = PublicProfileProofs::read($profile);
        self::assertCount(2, $read);
        self::assertSame('LinkedIn', $read[1]['label']);
        self::assertSame('LinkedIn account', $read[1]['subject']);
        self::assertArrayNotHasKey('url', $read[1]);
        self::assertArrayNotHasKey('access_token', $read[0]);
        $formatter = new ProfileFormatter();
        foreach (['json', 'jsonLd', 'markdown', 'vCard', 'jsContact'] as $method) {
            $output = $formatter->$method($profile);
            self::assertStringContainsString('GitHub', $output, $method);
            self::assertStringNotContainsString('SECRET_', $output, $method);
            self::assertStringNotContainsString('Identity verified', $output, $method);
        }
        self::assertSame($before, $profile);
        self::assertSame('op:VerificationEvidence', $formatter->jsonLdArray($profile)['op:proofs'][0]['@type']);
        self::assertStringContainsString('expires ', $formatter->jsContactArray($profile)['notes']['proofs']['note']);
    }

    public function testExpiryPrivateStatusAndUnsafeUrlsDoNotSurvivePresentation(): void
    {
        $proof = $this->proof();
        $rows = [
            array_replace($proof, ['public' => false]),
            array_replace($proof, ['status' => 'revoked']),
            array_replace($proof, ['expiresAt' => '2000-01-01T00:00:00+00:00']),
            array_replace($proof, ['verifiedAt' => '2100-01-01T00:00:00+00:00']),
            array_replace($proof, ['expiresAt' => 'not a date']),
            array_replace($proof, ['url' => 'javascript:SECRET_JS']),
        ];
        $read = PublicProfileProofs::read(['proofs' => $rows]);
        self::assertCount(1, $read);
        self::assertArrayNotHasKey('url', $read[0]);
        self::assertSame([], PublicProfileProofs::read(['proofs' => 'invalid']));
    }

    public function testRetiredProofTypesAndTheirCounterpartyMetadataCannotBePresented(): void
    {
        $profile = $this->profile();
        $proof = $this->proof();
        $profile['proofs'] = [
            array_replace($proof, ['kind' => 'work_email', 'subject' => 'retired-company.example']),
            array_replace($proof, ['kind' => 'affiliation', 'subject' => 'RETIRED_AFFILIATION']),
            array_replace($proof, ['kind' => 'domain', 'subject' => 'RETIRED_DOMAIN.example']),
        ];
        self::assertSame([], PublicProfileProofs::read($profile));
        self::assertSame([], PublicProfileProofs::jsonLd($profile));
        self::assertSame('', PublicProfileProofs::summary($profile));
        $formatter = new ProfileFormatter();
        foreach (['json', 'jsonLd', 'markdown', 'vCard', 'jsContact'] as $method) {
            $output = $formatter->$method($profile);
            self::assertStringNotContainsString('retired-company.example', $output, $method);
            self::assertStringNotContainsString('RETIRED_AFFILIATION', $output, $method);
            self::assertStringNotContainsString('RETIRED_DOMAIN', $output, $method);
        }
        $reference = ['profileId' => 'org_retired', 'handle' => 'retired', 'name' => 'RETIRED_COUNTERPARTY', 'url' => 'https://profiles.example/retired'];
        $row = PublicProfileProofs::read(['proofs' => [$proof + ['organization' => $reference, 'person' => $reference]]])[0];
        self::assertArrayNotHasKey('organization', $row);
        self::assertArrayNotHasKey('person', $row);
    }

    public function testLinkedInNavigationRemainsSeparateFromProviderEvidenceAndRejectsUnsafeUrls(): void
    {
        $proof = array_replace($this->proof(), ['kind' => 'linkedin', 'profileLink' => 'https://www.linkedin.com/in/public-person/', 'profileLinkSource' => 'self_published']);
        $payload = $this->profile() + ['proofs' => [$proof]];
        $read = PublicProfileProofs::read($payload)[0];
        self::assertSame('LinkedIn', $read['label']);
        self::assertSame('self_published', $read['profileLinkSource']);
        self::assertSame($proof['profileLink'], $read['profileLink']);
        self::assertArrayNotHasKey('url', $read);
        self::assertArrayNotHasKey('op:url', PublicProfileProofs::jsonLd($payload)[0]);
        self::assertStringNotContainsString('linkedin.com', PublicProfileProofs::summary($payload));
        foreach ([
            ['profileLinkSource' => 'provider'], ['profileLinkSource' => null],
            ['profileLink' => 'http://www.linkedin.com/in/person'],
            ['profileLink' => 'https://linkedin.com.attacker.example/in/person'],
            ['profileLink' => 'https://www.linkedin.com@attacker.example/in/person'],
            ['profileLink' => 'https://attacker@www.linkedin.com/in/person'],
            ['profileLink' => 'https://www.linkedin.com:443/in/person'],
            ['profileLink' => 'https://www.linkedin.com/in/person?private=SECRET'],
            ['profileLink' => 'https://www.linkedin.com/in/person#private'],
            ['profileLink' => "https://www.linkedin.com/in/person\n"],
            ['profileLink' => 'https://www.linkedin.com/in/../person'],
            ['profileLink' => 'https://www.linkedin.com/in/a%2fb'],
            ['profileLink' => 'https://www.linkedin.com/company/person'],
        ] as $change) {
            $row = PublicProfileProofs::read(['proofs' => [array_replace($proof, $change)]])[0];
            self::assertArrayNotHasKey('profileLink', $row, json_encode($change));
            self::assertArrayNotHasKey('profileLinkSource', $row, json_encode($change));
        }
        foreach (['https://linkedin.com/in/person-1', 'https://www.linkedin.com/in/person-1/'] as $url) {
            self::assertSame($url, PublicProfileProofs::linkedInProfileUrl($url));
        }
    }

    public function testWebsiteChecksBelongOnlyToTheExactDisplayedPage(): void
    {
        $url = 'https://website.example.org/';
        $proof = array_replace($this->proof(), ['kind' => 'website', 'subject' => $url, 'url' => $url]);
        foreach (['https://website.example.org', $url, 'HTTPS://WEBSITE.EXAMPLE.ORG:443/'] as $link) {
            $payload = $this->profile() + ['links' => [['url' => $link]], 'proofs' => [$proof]];
            self::assertSame($proof['id'], PublicProfileProofs::websiteLinks($payload)[$link]['id']);
        }
        foreach (['http://website.example.org/', 'https://www.website.example.org/', 'https://website.example.org/about', 'https://website.example.org/?other=1', 'https://website.example.org/#section', 'https://website.example.org:8443/', 'https://name@website.example.org/', 'https://website.example.org.attacker.com/', 'https://website.example.org/../', "https://website.example.org/\n"] as $link) {
            self::assertSame([], PublicProfileProofs::websiteLinks(['links' => [['url' => $link]], 'proofs' => [$proof]]), $link);
        }
        $query = 'https://website.example.org/about?first=1&second=2';
        $pageProof = array_replace($proof, ['subject' => $query, 'url' => $query]);
        self::assertCount(1, PublicProfileProofs::websiteLinks(['links' => [['url' => $query]], 'proofs' => [$pageProof]]));
        foreach (['https://website.example.org/about/', 'https://website.example.org/About?first=1&second=2', 'https://website.example.org/about?second=2&first=1'] as $other) {
            self::assertSame([], PublicProfileProofs::websiteLinks(['links' => [['url' => $other]], 'proofs' => [$pageProof]]));
        }
    }

    public function testWebsiteMarkersCannotComeFromFlagsOrIneligibleEvidence(): void
    {
        $url = 'https://website.example.org/';
        $proof = array_replace($this->proof(), ['kind' => 'website', 'subject' => $url, 'url' => $url]);
        $payload = ['links' => [['url' => $url, 'verified' => true, 'verification' => $proof]], 'verified' => true];
        self::assertSame([], PublicProfileProofs::websiteLinks($payload));
        foreach ([['kind' => 'domain'], ['kind' => 'github'], ['kind' => 'linkedin'], ['subject' => 'https://another.example.org/'], ['url' => 'https://another.example.org/'], ['expiresAt' => '2000-01-01T00:00:00Z'], ['status' => 'revoked'], ['status' => null], ['public' => false], ['public' => null], ['public' => 1], ['public' => 'true']] as $change) {
            self::assertSame([], PublicProfileProofs::websiteLinks($payload + ['proofs' => [array_replace($proof, $change)]]), json_encode($change));
        }
        foreach ([false, null, 0, 'true'] as $visibility) {
            self::assertSame([], PublicProfileProofs::websiteLinks(['links' => [['url' => $url, 'public' => $visibility]], 'proofs' => [$proof]]));
        }
        $snapshot = $payload + ['proofs' => [$proof]];
        $before = $snapshot;
        self::assertCount(1, PublicProfileProofs::websiteLinks($snapshot));
        self::assertSame($before, $snapshot, 'Rendering does not write verification flags into stored links.');
    }

    public function testOrcidEvidenceRequiresCanonicalIdentifierAndMatchingRecordUrlInAllFormats(): void
    {
        foreach (['0000-0002-1825-0097', '0000-0002-1694-233X'] as $identifier) {
            $proof = array_replace($this->proof(), ['kind' => 'orcid', 'subject' => $identifier, 'url' => 'https://orcid.org/'.$identifier, 'access_token' => 'SECRET_TOKEN', 'details' => ['name' => 'SECRET_NAME']]);
            $payload = $this->profile() + ['proofs' => [$proof]];
            $read = PublicProfileProofs::read($payload);
            self::assertCount(1, $read);
            self::assertSame('ORCID', $read[0]['label']);
            self::assertSame($identifier, $read[0]['subject']);
            self::assertSame($proof['url'], $read[0]['url']);
            self::assertSame(['@id' => $proof['url']], PublicProfileProofs::jsonLd($payload)[0]['op:url']);
            $formatter = new ProfileFormatter();
            foreach (['json', 'jsonLd', 'markdown', 'vcard', 'jsContact'] as $method) {
                $output = $formatter->$method($payload);
                self::assertStringContainsString('ORCID', $output, $method);
                self::assertStringContainsString($identifier, str_replace(['\\-', "\r\n "], ['-', ''], $output), $method);
                self::assertStringNotContainsString('SECRET_', $output, $method);
            }
            foreach ([
                ['subject' => '0000-0002-1825-0098'], ['subject' => $identifier."\n"],
                ['subject' => 'https://orcid.org/'.$identifier], ['url' => 'https://orcid.org/0000-0001-5109-3700'],
                ['url' => 'https://orcid.org.attacker.example/'.$identifier], ['url' => $proof['url'].'?tracking=1'],
                ['url' => 'http://orcid.org/'.$identifier], ['url' => null], ['public' => false],
                ['expiresAt' => '2000-01-01T00:00:00+00:00'], ['status' => 'revoked'],
            ] as $change) {
                self::assertSame([], PublicProfileProofs::read(['proofs' => [array_replace($proof, $change)]]), json_encode($change));
            }
        }
    }

    private function profile(): array
    {
        return ['profileType' => 'person', 'id' => 'per_proof', 'handle' => 'proof-person', 'url' => 'https://profiles.example/proof-person', 'displayName' => 'proof-person'];
    }

    private function proof(): array
    {
        return ['id' => str_repeat('a', 32), 'kind' => 'github', 'label' => 'GitHub', 'subject' => 'octocat', 'url' => 'https://github.com/octocat', 'verifiedAt' => (new \DateTimeImmutable('-1 minute'))->format(DATE_ATOM), 'expiresAt' => (new \DateTimeImmutable('+1 day'))->format(DATE_ATOM)];
    }
}
