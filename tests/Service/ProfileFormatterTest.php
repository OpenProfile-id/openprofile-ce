<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\ProfileFormatter;
use App\Tests\Fixtures\PhotoFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProfileFormatterTest extends TestCase
{

    public function testSelectedOrganizationReferencesAppearInFormatsWithDatedCareerRelationships(): void
    {
        $formatter = new ProfileFormatter();
        $profile = $this->companyProfile();
        $json = json_decode($formatter->json($profile), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($profile['organizationProfile'], $json['organizationProfile']);
        self::assertSame($profile['extensions']['career']['experience'][0]['organizationProfile'], $json['extensions']['career']['experience'][0]['organizationProfile']);
        $worksFor = $formatter->jsonLdArray($profile)['worksFor'];
        self::assertSame(['@type' => 'Organization', 'name' => 'Example Studio', '@id' => 'https://profiles.example/example#identity', 'identifier' => 'org_example', 'url' => 'https://profiles.example/example'], $worksFor[0]);
        self::assertSame(['@type' => 'EmployeeRole', 'worksFor' => ['@type' => 'Organization', 'name' => 'Previous Studio', '@id' => 'https://profiles.example/previous-studio#identity', 'identifier' => 'org_previous', 'url' => 'https://profiles.example/previous-studio'], 'roleName' => 'Director', 'startDate' => '2012', 'endDate' => '2022-06'], $worksFor[1]);
        $markdown = $formatter->markdown($profile);
        self::assertStringContainsString('[Example Studio](https://profiles.example/example)', $markdown);
        self::assertStringContainsString('**Director** · [Previous Studio](https://profiles.example/previous-studio) · 2012 – 2022\\-06', $markdown);
        $vcard = str_replace("\r\n ", '', $formatter->vCard($profile));
        self::assertStringContainsString("ORG:Example Studio\r\n", $vcard);
        self::assertStringContainsString("URL;TYPE=work:https://profiles.example/example\r\n", $vcard);
        $card = $formatter->jsContactArray($profile);
        self::assertSame(['company' => ['name' => 'Example Studio']], $card['organizations']);
        self::assertSame(['uri' => 'https://profiles.example/example', 'label' => 'Example Studio', 'contexts' => ['work' => true]], $card['links']['company']);
        self::assertStringNotContainsString('RELATED', $vcard);
    }

    public function testPrivateMainCompanyDoesNotSuppressAnIndependentlyPublicCareerCompany(): void
    {
        $formatter = new ProfileFormatter();
        $profile = $this->companyProfile();
        $profile['organization'] = 'PRIVATE_CURRENT_EMPLOYER';
        $profile['visibility']['organization'] = false;
        $profile['extensions']['career']['experience'][] = ['organization' => 'PRIVATE_CAREER_EMPLOYER', 'organizationProfile' => $profile['organizationProfile'], 'public' => false];
        foreach (['json', 'jsonLd', 'markdown', 'vCard', 'jsContact'] as $method) {
            $output = $formatter->$method($profile);
            self::assertStringNotContainsString('PRIVATE_', $output);
            self::assertStringNotContainsString('/example', $output);
        }
        $json = json_decode($formatter->json($profile), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('organizationProfile', $json);
        self::assertCount(1, $json['extensions']['career']['experience']);
        self::assertSame('org_previous', $json['extensions']['career']['experience'][0]['organizationProfile']['profileId']);
        self::assertSame('EmployeeRole', $formatter->jsonLdArray($profile)['worksFor']['@type']);
        self::assertSame($profile['extensions']['career']['experience'][0]['organizationProfile'], $json['extensions']['career']['experience'][0]['organizationProfile']);
    }

    public function testOrganizationFormatsDropUnsafeLinksAndDraftMetadataWithoutChangingTheirInput(): void
    {
        $formatter = new ProfileFormatter();
        $baseline = $this->companyProfile();
        $invalid = [
            ['profileId' => 'per_person', 'url' => 'https://profiles.example/example'],
            ['profileId' => "org_example\n", 'url' => 'https://profiles.example/example'],
            ['profileId' => 'org_example', 'url' => 'javascript:SECRET_SCRIPT'],
            ['profileId' => 'org_example', 'url' => 'https://outside.example/SECRET_REMOTE'],
            ['profileId' => 'org_example', 'url' => 'https://profiles.example.evil.example/SECRET_REMOTE'],
            ['profileId' => 'org_example', 'url' => 'https://user@profiles.example/SECRET_REMOTE'],
            ['profileId' => 'org_example', 'url' => 'https://profiles.example/example?SECRET_QUERY'],
            ['profileId' => 'org_example', 'url' => 'https://profiles.example/example#SECRET_HASH'],
            ['profileId' => 'org_example', 'url' => "https://profiles.example/example\n"],
            ['profileId' => 'org_example', 'url' => 'https://profiles.example/example/extra'],
            'invalid', null,
        ];
        foreach ($invalid as $reference) {
            $profile = $baseline;
            $profile['organizationProfile'] = $reference;
            $profile['extensions']['career']['experience'][0]['organizationProfile'] = $reference;
            $json = json_decode($formatter->json($profile), true, flags: JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('organizationProfile', $json);
            self::assertArrayNotHasKey('organizationProfile', $json['extensions']['career']['experience'][0]);
            self::assertSame('Example Studio', $json['organization']);
            foreach (['json', 'jsonLd', 'markdown', 'vCard', 'jsContact'] as $method) self::assertStringNotContainsString('SECRET_', $formatter->$method($profile));
        }
        $baseline['organizationProfile'] += ['handle' => 'SECRET_HANDLE', 'email' => 'SECRET_EMAIL'];
        $before = $baseline;
        foreach (['json', 'jsonLd', 'markdown', 'vCard', 'jsContact'] as $method) self::assertStringNotContainsString('SECRET_', $formatter->$method($baseline));
        self::assertSame($before, $baseline);
    }

    public function testManualOrganizationsAndCompanyOnlyCareerLabelsRemainSupported(): void
    {
        $formatter = new ProfileFormatter();
        $profile = $this->companyProfile();
        unset($profile['organizationProfile']);
        $profile['extensions']['career']['experience'][0]['role'] = '';
        $profile['extensions']['career']['experience'][0]['current'] = true;
        $jsonLd = $formatter->jsonLdArray($profile);
        self::assertSame(['@type' => 'Organization', 'name' => 'Example Studio'], $jsonLd['worksFor'][0]);
        self::assertArrayNotHasKey('endDate', $jsonLd['worksFor'][1]);
        self::assertArrayNotHasKey('roleName', $jsonLd['worksFor'][1]);
        self::assertStringContainsString('**[Previous Studio](https://profiles.example/previous-studio)**', $formatter->markdown($profile));
        self::assertArrayNotHasKey('company', $formatter->jsContactArray($profile)['links']);
        unset($profile['extensions']['career']['experience'][0]['organizationProfile']);
        self::assertSame(['@type' => 'Organization', 'name' => 'Example Studio'], $formatter->jsonLdArray($profile)['worksFor']);
        self::assertStringNotContainsString('## Experience', $formatter->markdown($profile));
    }

    private function companyProfile(): array
    {
        return [
            'profileType' => 'person', 'id' => 'per_cammie', 'handle' => 'cammie', 'url' => 'https://profiles.example/cammie', 'displayName' => 'Cameron Morgan',
            'organization' => 'Example Studio', 'organizationProfile' => ['profileId' => 'org_example', 'url' => 'https://profiles.example/example'],
            'extensions' => ['career' => ['enabled' => true, 'url' => 'https://profiles.example/cammie/career', 'experience' => [
                ['id' => 'previous', 'role' => 'Director', 'organization' => 'Previous Studio', 'organizationProfile' => ['profileId' => 'org_previous', 'url' => 'https://profiles.example/previous-studio'], 'startDate' => '2012', 'endDate' => '2022-06', 'current' => false],
            ]]],
        ];
    }
    public function testOrganizationTeamIsIncludedInEverySupportedFormat(): void
    {
        $profile = $this->teamProfile();
        $formatter = new ProfileFormatter();
        $json = json_decode($formatter->json($profile), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(2, $json['extensions']['team']['items']);
        self::assertSame([
            ['@type' => 'Person', 'name' => 'Cameron Morgan', 'jobTitle' => 'Managing Director', 'identifier' => 'per_cameron', 'url' => 'https://profiles.example/cammie'],
            ['@type' => 'Person', 'name' => 'Jordan Lee', 'jobTitle' => 'Designer'],
        ], $formatter->jsonLdArray($profile)['employee']);
        $markdown = $formatter->markdown($profile);
        self::assertStringContainsString('## Team', $markdown);
        self::assertStringContainsString('[Cameron Morgan](https://profiles.example/cammie) · Managing Director', $markdown);
        self::assertStringContainsString('Jordan Lee · Designer', $markdown);
        $vcard = str_replace("\r\n ", '', $formatter->vCard($profile));
        self::assertStringContainsString('NOTE:Team\nCameron Morgan — Managing Director (https://profiles.example/cammie)\nJordan Lee — Designer', $vcard);
        self::assertStringContainsString('URL:https://profiles.example/studio/team', $vcard);
        self::assertStringNotContainsString("\r\nRELATED", $vcard);
        self::assertStringNotContainsString("\r\nMEMBER", $vcard);
        $card = $formatter->jsContactArray($profile);
        self::assertSame("Cameron Morgan — Managing Director (https://profiles.example/cammie)\nJordan Lee — Designer", $card['notes']['team']['note']);
        self::assertSame(['uri' => 'https://profiles.example/studio/team', 'label' => 'Team'], $card['links']['team']);
        self::assertArrayNotHasKey('relatedTo', $card);
    }

    public function testTeamFormattersRejectPrivateRowsAndUnsafeCachedLinks(): void
    {
        $profile = $this->teamProfile();
        $profile['extensions']['team']['items'][] = ['name' => 'PRIVATE_TEAM_MARKER', 'public' => false];
        $profile['extensions']['team']['items'][0]['url'] = 'javascript:PRIVATE_SCRIPT';
        $formatter = new ProfileFormatter();
        foreach (['json', 'jsonLd', 'markdown', 'vCard', 'jsContact'] as $method) {
            $output = $formatter->$method($profile);
            self::assertStringNotContainsString('PRIVATE_', $output);
            self::assertStringContainsString('Jordan Lee', $output);
        }
        $json = json_decode($formatter->json($profile), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('url', $json['extensions']['team']['items'][0]);
        self::assertArrayNotHasKey('profileId', $json['extensions']['team']['items'][0]);
        foreach ([['profileType' => 'person'], ['extensions' => ['team' => ['enabled' => false, 'items' => $profile['extensions']['team']['items']]]]] as $changes) {
            foreach (['json', 'jsonLd', 'markdown', 'vCard', 'jsContact'] as $method) self::assertStringNotContainsString('Jordan Lee', $formatter->$method(array_replace($profile, $changes)));
        }
    }

    public function testTeamTextAndLinksRemainSafeForEachOutputSyntax(): void
    {
        $profile = $this->teamProfile();
        $profile['extensions']['team']['items'] = [
            ['id' => 'member', 'name' => '<script>[Team](evil)</script>', 'position' => "Lead\r\nTEL:INJECTED", 'profileId' => 'per_unsafe', 'url' => 'https://outside.example/person'],
            ['id' => 'blank', 'name' => " \u{00a0}\u{feff}\t ", 'position' => 'PRIVATE_BLANK_POSITION'],
            ['id' => 'optional', 'name' => "  A\0B\r\nC ", 'position' => ''],
        ];
        $formatter = new ProfileFormatter();
        $json = json_decode($formatter->json($profile), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(2, $json['extensions']['team']['items']);
        self::assertSame('AB C', $json['extensions']['team']['items'][1]['name']);
        self::assertSame('', $json['extensions']['team']['items'][1]['position']);
        self::assertStringContainsString('\<script\>\[Team\]\(evil\)\</script\>', $formatter->markdown($profile));
        foreach (['json', 'jsonLd', 'markdown', 'vCard', 'jsContact'] as $method) {
            $output = $formatter->$method($profile);
            self::assertStringNotContainsString('PRIVATE_', $output);
            self::assertStringNotContainsString('outside.example', $output);
        }
        self::assertStringNotContainsString("\r\nTEL:INJECTED", $formatter->vCard($profile));
        foreach (explode("\r\n", $formatter->vCard($profile)) as $line) self::assertLessThanOrEqual(75, strlen($line));
    }

    private function teamProfile(): array
    {
        return [
            'profileType' => 'organization', 'id' => 'org_team', 'handle' => 'studio', 'displayName' => 'Example Studio', 'url' => 'https://profiles.example/studio',
            'extensions' => ['team' => ['enabled' => true, 'url' => 'https://profiles.example/studio/team', 'items' => [
                ['id' => 'linked', 'name' => 'Cameron Morgan', 'position' => 'Managing Director', 'profileId' => 'per_cameron', 'url' => 'https://profiles.example/cammie'],
                ['id' => 'manual', 'name' => 'Jordan Lee', 'position' => 'Designer'],
            ]]],
        ];
    }

    public function testPersonVCardContainsStructuredName(): void
    {
        $vcard = (new ProfileFormatter())->vCard([
            'profileType' => 'person',
            'id' => 'per_test',
            'displayName' => 'Cameron Morgan',
            'firstName' => 'Cameron',
            'lastName' => 'Morgan',
            'url' => 'https://openprofile.test/cammie',
        ]);

        self::assertStringContainsString("FN:Cameron Morgan\r\n", $vcard);
        self::assertStringContainsString("N:Morgan;Cameron;;;\r\n", $vcard);
        self::assertStringContainsString("KIND:individual\r\n", $vcard);
        self::assertStringNotContainsString("\r\nPHOTO:", $vcard);
    }

    #[DataProvider('publicNameComponents')]
    public function testAllFormatsUseOnlyPublishedNameComponents(string $first, string $last, string $display, ?string $structured): void
    {
        $profile = ['profileType' => 'person', 'id' => 'per_names', 'handle' => 'cammie', 'url' => 'https://profiles.example/cammie', 'firstName' => $first, 'lastName' => $last, 'displayName' => $display];
        $formatter = new ProfileFormatter();
        $vcard = $formatter->vCard($profile);
        self::assertStringContainsString('FN:'.$display."\r\n", $vcard);
        if ($structured === null) self::assertStringNotContainsString("\r\nN:", $vcard);
        else self::assertStringContainsString('N:'.$structured."\r\n", $vcard);
        $jsonld = $formatter->jsonLdArray($profile);
        self::assertSame($display, $jsonld['name']);
        self::assertSame($first !== '' ? $first : null, $jsonld['givenName'] ?? null);
        self::assertSame($last !== '' ? $last : null, $jsonld['familyName'] ?? null);
        self::assertStringStartsWith('# '.$display."\n", $formatter->markdown($profile));
        $contact = $formatter->jsContactArray($profile);
        self::assertSame($display, $contact['name']['full']);
        self::assertSame(array_values(array_filter([$first, $last], static fn (string $value): bool => $value !== '')), array_column($contact['name']['components'] ?? [], 'value'));
        if ($structured === null) self::assertArrayNotHasKey('components', $contact['name']);
    }

    public static function publicNameComponents(): iterable
    {
        yield 'only username' => ['', '', 'cammie', null];
        yield 'only first name' => ['Cameron', '', 'Cameron', ';Cameron;;;'];
        yield 'only last name' => ['', 'Morgan', 'Morgan', 'Morgan;;;;'];
        yield 'both public' => ['Cameron', 'Morgan', 'Cameron Morgan', 'Morgan;Cameron;;;'];
    }

    #[DataProvider('publishedPhotoUris')]
    public function testVCardPreservesThePublishedPhotoUriAcrossLineFolding(string $photo): void
    {
        $vcard = (new ProfileFormatter())->vCard([
            'profileType' => 'person',
            'id' => 'per_test',
            'displayName' => 'Cameron Morgan',
            'url' => 'https://openprofile.test/cammie',
            'photo' => $photo,
        ]);

        $unfolded = str_replace("\r\n ", '', $vcard);
        self::assertStringContainsString('PHOTO:'.$photo."\r\n", $unfolded);
        self::assertSame(1, substr_count($unfolded, "\r\nPHOTO:"));
        foreach (explode("\r\n", $vcard) as $line) self::assertLessThanOrEqual(75, strlen($line));
    }

    public static function publishedPhotoUris(): iterable
    {
        yield 'original media asset' => ['https://openprofile.test/media/profiles/per_test/'.str_repeat('a', 64).'.png'];
        yield 'existing embedded PNG' => ['data:image/png;base64,'.base64_encode(PhotoFixture::png())];
    }

    public function testOrganizationUsesSchemaOrgOrganization(): void
    {
        $jsonLd = (new ProfileFormatter())->jsonLdArray([
            'profileType' => 'organization',
            'id' => 'org_test',
            'displayName' => 'Example Studio',
            'legalName' => 'Example Studio GmbH',
            'url' => 'https://openprofile.test/example',
            'industry' => ['isicV4' => '62'],
            'expertise' => ['UX/UI', 'AI integrations'],
        ]);

        self::assertSame('Organization', $jsonLd['@type']);
        self::assertSame('Example Studio GmbH', $jsonLd['legalName']);
        self::assertSame('62', $jsonLd['isicV4']);
        self::assertSame(['UX/UI', 'AI integrations'], $jsonLd['knowsAbout']);
    }

    public function testJsContactUsesStructuredComponents(): void
    {
        $card = (new ProfileFormatter())->jsContactArray([
            'profileType' => 'person',
            'id' => 'per_test',
            'displayName' => 'Cameron Morgan',
            'firstName' => 'Cameron',
            'lastName' => 'Morgan',
            'url' => 'https://openprofile.test/cammie',
        ]);

        self::assertSame('individual', $card['kind']);
        self::assertSame('given', $card['name']['components'][0]['kind']);
        self::assertSame('surname', $card['name']['components'][1]['kind']);
    }

    public function testEveryContactFormatIncludesEachEmailWithItsType(): void
    {
        $profile = [
            'profileType' => 'person', 'id' => 'per_emails', 'displayName' => 'Email Example',
            'url' => 'https://openprofile.test/email-example', 'email' => 'work@example.org',
            'emails' => [
                ['id' => 'work', 'address' => 'work@example.org', 'label' => 'Work'],
                ['id' => 'home', 'address' => 'home@example.org', 'label' => 'Home'],
            ],
        ];
        $formatter = new ProfileFormatter();
        self::assertSame(['work@example.org', 'home@example.org'], $formatter->jsonLdArray($profile)['email']);
        $markdown = $formatter->markdown($profile);
        self::assertStringContainsString('Email (Work): work@example.org', $markdown);
        self::assertStringContainsString('Email (Private): home@example.org', $markdown);
        $vcard = $formatter->vCard($profile);
        self::assertSame(2, substr_count($vcard, "\r\nEMAIL"));
        self::assertStringContainsString("EMAIL;TYPE=work:work@example.org\r\n", $vcard);
        self::assertStringContainsString("EMAIL;TYPE=home:home@example.org\r\n", $vcard);
        $card = $formatter->jsContactArray($profile);
        self::assertSame([
            'work' => ['address' => 'work@example.org', 'label' => 'Work', 'contexts' => ['work' => true]],
            'home' => ['address' => 'home@example.org', 'label' => 'Private', 'contexts' => ['private' => true]],
        ], $card['emails']);
    }

    public function testLegacyPublicEmailStillWorksInEveryContactFormat(): void
    {
        $profile = ['profileType' => 'person', 'displayName' => 'Legacy Email', 'email' => 'legacy@example.org'];
        $formatter = new ProfileFormatter();
        self::assertSame('legacy@example.org', $formatter->jsonLdArray($profile)['email']);
        self::assertStringContainsString('legacy@example.org', $formatter->markdown($profile));
        self::assertStringContainsString('legacy@example.org', $formatter->vCard($profile));
        self::assertSame('legacy@example.org', $formatter->jsContactArray($profile)['emails']['email-primary']['address']);
    }

    public function testEmptyListsNeverFallBackToAStaleLegacyEmailInExports(): void
    {
        $formatter = new ProfileFormatter();
        foreach ([[], null, 'invalid'] as $emails) {
            $profile = ['profileType' => 'person', 'displayName' => 'Removed Email', 'email' => 'stale@example.org', 'emails' => $emails];
            self::assertArrayNotHasKey('email', $formatter->jsonLdArray($profile));
            self::assertArrayNotHasKey('emails', $formatter->jsContactArray($profile));
            self::assertStringNotContainsString('stale@example.org', $formatter->markdown($profile));
            self::assertStringNotContainsString('stale@example.org', $formatter->vCard($profile));
        }
    }

    public function testJsContactDoesNotLoseRowsWithDuplicateIdsOrRepeatDuplicateAddresses(): void
    {
        $profile = ['emails' => [
            ['id' => 'repeated', 'address' => 'first@example.org', 'label' => 'Work'],
            ['id' => 'repeated', 'address' => 'second@example.org', 'label' => 'Other'],
            ['id' => 'duplicate', 'address' => 'FIRST@example.org', 'label' => 'Home'],
        ]];
        $emails = (new ProfileFormatter())->jsContactArray($profile)['emails'];
        self::assertCount(2, $emails);
        self::assertSame(['first@example.org', 'second@example.org'], array_column($emails, 'address'));
    }

    public function testJsContactSerializesNumericEmailIdsAsAnObjectMap(): void
    {
        $json = (new ProfileFormatter())->jsContact(['emails' => [
            ['id' => '0', 'address' => 'first@example.org', 'label' => 'Work'],
            ['id' => '1', 'address' => 'second@example.org', 'label' => 'Other'],
        ]]);
        $card = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        self::assertIsObject($card->emails);
        self::assertSame('first@example.org', $card->emails->{'0'}->address);
        self::assertSame('second@example.org', $card->emails->{'1'}->address);
    }

    public function testPrivateEmailTypeKeepsStandardHomeSemanticsAndPhoneLabel(): void
    {
        $formatter = new ProfileFormatter();
        $profile = ['emails' => [['id' => 'private', 'address' => 'private@example.org', 'label' => 'Private']], 'phones' => [['id' => 'home', 'number' => '+49 1234', 'label' => 'Home']]];
        $vcard = $formatter->vCard($profile);
        self::assertStringContainsString('EMAIL;TYPE=home:private@example.org', $vcard);
        self::assertStringContainsString('TEL;VALUE=text;TYPE=home:+49 1234', $vcard);
        $card = $formatter->jsContactArray($profile);
        self::assertSame(['private' => true], $card['emails']['private']['contexts']);
        self::assertSame('Home', $card['phones']['home']['label']);
        $profile['emails'][0]['label'] = 'Home';
        $json = json_decode($formatter->json($profile), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Private', $json['emails'][0]['label']);
        self::assertSame('Home', $json['phones'][0]['label']);
        self::assertSame('Home', $profile['emails'][0]['label'], 'Formatting must not mutate the stored snapshot.');
    }

    public function testEveryAddressFormatPreservesRegionInItsCorrectComponent(): void
    {
        $profile = ['displayName' => 'Address Example', 'location' => ['street' => 'Example Street 1', 'postalCode' => '50667', 'city' => 'Cologne', 'region' => 'Nordrhein-Westfalen', 'country' => 'Germany']];
        $formatter = new ProfileFormatter();
        self::assertSame('Nordrhein-Westfalen', $formatter->jsonLdArray($profile)['address']['addressRegion']);
        self::assertStringContainsString("ADR:;;Example Street 1;Cologne;Nordrhein-Westfalen;50667;Germany\r\n", $formatter->vCard($profile));
        $full = "Example Street 1\n50667 Cologne\nNordrhein-Westfalen\nGermany";
        self::assertStringContainsString($full, $formatter->markdown($profile));
        $address = $formatter->jsContactArray($profile)['addresses']['address'];
        self::assertSame($full, $address['full']);
        self::assertSame([
            ['kind' => 'locality', 'value' => 'Cologne'],
            ['kind' => 'region', 'value' => 'Nordrhein-Westfalen'],
            ['kind' => 'postcode', 'value' => '50667'],
            ['kind' => 'country', 'value' => 'Germany'],
        ], $address['components']);
        self::assertFalse($address['isOrdered']);
    }

    public function testShortAndRegionOnlyAddressesDoNotGainBlankLines(): void
    {
        $formatter = new ProfileFormatter();
        foreach ([
            [['city' => 'Cologne', 'region' => 'Nordrhein-Westfalen', 'country' => 'Germany'], 'Cologne, Nordrhein-Westfalen, Germany'],
            [['region' => 'Nordrhein-Westfalen'], 'Nordrhein-Westfalen'],
            [['city' => 'Cologne', 'country' => 'Germany'], 'Cologne, Germany'],
        ] as [$location, $expected]) {
            self::assertSame($expected, $formatter->jsContactArray(['location' => $location])['addresses']['address']['full']);
            self::assertStringContainsString($expected, $formatter->markdown(['location' => $location]));
        }
    }
}
