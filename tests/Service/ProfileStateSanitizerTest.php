<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Profile;
use App\Enum\ProfileType;
use App\Service\HandlePolicy;
use App\Service\ProfilePhotoStorage;
use App\Service\ProfileStateSanitizer;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ProfileStateSanitizerTest extends TestCase
{
    #[DataProvider('profileTypes')]
    public function testEmojiAreAllowedInTheBioOfBothProfileTypes(ProfileType $type): void
    {
        $profile = new Profile('profile_emoji', $type, 'emoji-demo');
        $sanitizer = $this->sanitizer();
        $bio = 'Hello 👩🏾‍💻 from Köln 🇩🇪 ❤️';
        $draft = $sanitizer->sanitizeDraft($profile, [
            'firstName' => 'Zoë 𠮷', 'organizationName' => 'Acme 42™',
            'street' => 'Straße #123 * © ® ↗', 'bio' => $bio, 'visibility' => ['bio' => true],
        ]);
        self::assertSame($bio, $draft['bio']);
        self::assertSame($bio, $sanitizer->publishFromDraft($profile, $draft)['bio']);
    }

    #[DataProvider('disallowedEmojiFields')]
    public function testOnlyTheTopLevelBioIsExemptFromEmojiValidation(array $input): void
    {
        $profile = new Profile('profile_emoji', ProfileType::Person, 'emoji-demo');
        $this->expectException(\Symfony\Component\HttpKernel\Exception\BadRequestHttpException::class);
        $this->expectExceptionMessage('Emojis are only allowed in the bio.');
        $this->sanitizer()->sanitizeDraft($profile, $input);
    }

    public static function disallowedEmojiFields(): iterable
    {
        yield 'name' => [['firstName' => 'Ana 😄']];
        yield 'flag' => [['city' => 'Köln 🇩🇪']];
        yield 'keycap' => [['street' => 'Main 1️⃣']];
        yield 'text symbol with emoji selector' => [['jobTitle' => 'Engineer ©️']];
        yield 'private link' => [['links' => [['label' => 'Home 🏠', 'public' => false]]]];
        yield 'disabled service' => [['extensions' => ['services' => [
            'enabled' => false, 'items' => [['name' => 'Design', 'description' => 'Logo 👩🏻‍🎨']],
        ]]]];
        yield 'legal notice' => [['legalNotice' => ['enabled' => true, 'text' => 'Office 📬']]];
        yield 'nested bio' => [['links' => [['bio' => '👋']]]];
    }

    public function testPublishingLegacyDataChecksPublicFieldsAgain(): void
    {
        $profile = new Profile('profile_emoji', ProfileType::Person, 'emoji-demo');
        $this->expectException(\Symfony\Component\HttpKernel\Exception\BadRequestHttpException::class);
        $this->expectExceptionMessage('Emojis are only allowed in the bio.');
        $this->sanitizer()->publishFromDraft($profile, ['firstName' => 'Ana 😄']);
    }

    #[DataProvider('profileTypes')]
    public function testThemeIsStoredInSnapshotsButExcludedFromPublicData(ProfileType $type): void
    {
        $profile = new Profile('profile_theme_test', $type, 'theme-demo');
        $sanitizer = $this->sanitizer();
        $draft = $sanitizer->sanitizeDraft($profile, ['handle' => 'theme-demo', 'firstName' => 'Nora', 'organizationName' => 'Demo', 'theme' => '1337', '_profileTheme' => 'dark']);
        self::assertSame('1337', $draft['theme']);
        self::assertArrayNotHasKey('_profileTheme', $draft);
        $profile->setDraftData($draft);
        self::assertSame('original', $profile->getPublishedTheme());
        $profile->setPublishedData($sanitizer->publishFromDraft($profile, $draft));
        self::assertSame('1337', $profile->getPublishedTheme());
        self::assertArrayNotHasKey('_profileTheme', $profile->getPublicPayload());
        self::assertArrayNotHasKey('theme', $profile->getPublicPayload());
        $profile->setDraftData($sanitizer->sanitizeDraft($profile, [...$draft, 'theme' => 'paper']));
        self::assertSame('1337', $profile->getPublishedTheme());
        self::assertSame('paper', $sanitizer->sanitizeDraft($profile, ['handle' => 'theme-demo'])['theme']);
        foreach ([['dark'], 1337, '<script>', 'unknown'] as $invalid) {
            self::assertSame('original', $sanitizer->sanitizeDraft($profile, [...$draft, 'theme' => $invalid])['theme']);
        }
        self::assertSame('1337', $sanitizer->sanitizeDraft($profile, [...$draft, 'theme' => 'matrix'])['theme']);
        $profile->setPublishedData($sanitizer->publishFromDraft($profile, [...$draft, 'theme' => 'original']));
        self::assertSame('original', $profile->getPublishedTheme());
    }

    #[DataProvider('profileTypes')]
    public function testNewReservationDoesNotPreventEditingTheExistingProfile(ProfileType $type): void
    {
        $profile = new Profile('profile_reserved_existing', $type, 'team');
        $sanitizer = $this->sanitizer();
        $input = ['handle' => ' TEAM ', 'firstName' => 'Updated', 'organizationName' => 'Updated organization'];
        $draft = $sanitizer->sanitizeDraft($profile, $input);
        self::assertSame('team', $draft['handle']);
        self::assertSame('team', $sanitizer->publishFromDraft($profile, $draft)['handle']);
        self::assertSame('team', $profile->getHandle());
    }

    public function testRequestFieldsCannotClaimAnExceptionForAReservedRename(): void
    {
        $profile = new Profile('profile_reserved_rename', ProfileType::Person, 'cammie');
        $this->expectException(\Symfony\Component\HttpKernel\Exception\BadRequestHttpException::class);
        $this->expectExceptionMessage('This username is reserved for OpenProfile.');
        $this->sanitizer()->sanitizeDraft($profile, ['handle' => 'team', 'currentHandle' => 'team', 'originalHandle' => 'team']);
    }

    public function testBrowserCannotRestoreRetiredVerificationClaims(): void
    {
        $profile = new Profile('per_test_untrusted_badge', ProfileType::Person, 'cammie');
        $sanitizer = $this->sanitizer();
        $input = [
            'firstName' => 'Cameron',
            'lastName' => 'Morgan',
            'verification' => ['worldId' => ['provider' => 'world-id', 'level' => 'proof-of-human']],
            'worldId' => ['verified' => true, 'nullifier' => 'private-identifier'],
            'world_id' => ['proof' => 'client-proof'],
            'verified' => true,
            'verifiedHuman' => true,
        ];
        $draft = $sanitizer->sanitizeDraft($profile, $input);
        $published = $sanitizer->publishFromDraft($profile, $input);
        foreach (['verification', 'worldId', 'world_id', 'verified', 'verifiedHuman'] as $field) {
            self::assertArrayNotHasKey($field, $draft);
            self::assertArrayNotHasKey($field, $published);
        }
    }

    public function testServerRebuildsIdentityAndDropsUnsafeFields(): void
    {
        $profile = new Profile('per_test_123', ProfileType::Person, 'cammie');
        $sanitizer = $this->sanitizer();

        $published = $sanitizer->sanitizePublished($profile, [
            'id' => 'attacker-controlled',
            'handle' => 'other',
            'url' => 'https://evil.example',
            'firstName' => 'Cameron',
            'lastName' => 'Morgan',
            'email' => 'alex@example.org',
            'links' => [
                ['id' => 'ok', 'label' => 'Website', 'url' => 'https://example.org'],
                ['id' => 'bad', 'label' => 'Bad', 'url' => 'javascript:alert(1)'],
            ],
            'password' => 'never publish me',
        ]);

        self::assertSame('per_test_123', $published['id']);
        self::assertSame('cammie', $published['handle']);
        self::assertSame('https://profiles.example/cammie', $published['url']);
        self::assertSame('Cameron Morgan', $published['displayName']);
        self::assertCount(1, $published['links']);
        self::assertArrayNotHasKey('password', $published);
    }
    public function testPublishedSnapshotIsProjectedFromDraftVisibility(): void
    {
        $profile = new Profile('per_test_visibility', ProfileType::Person, 'cammie');
        $sanitizer = $this->sanitizer();

        $published = $sanitizer->publishFromDraft($profile, [
            'firstName' => 'Cameron',
            'lastName' => 'Morgan',
            'handle' => 'cammie',
            'email' => 'private@example.org',
            'jobTitle' => 'Product Designer',
            'city' => 'Cologne',
            'country' => 'Germany',
            'phones' => [
                ['id' => 'private-phone', 'label' => 'Mobile', 'number' => '+49 111', 'public' => false],
                ['id' => 'public-phone', 'label' => 'Work', 'number' => '+49 222', 'public' => true],
            ],
            'links' => [
                ['id' => 'private-link', 'label' => 'Private', 'url' => 'https://private.example', 'public' => false],
                ['id' => 'public-link', 'label' => 'Website', 'url' => 'https://example.org', 'public' => true],
            ],
            'visibility' => [
                'email' => false,
                'jobTitle' => true,
                'location' => true,
            ],
            'extensions' => [
                'wallet' => ['enabled' => false],
                'career' => ['enabled' => false],
                'projects' => ['enabled' => false],
                'publications' => ['enabled' => false],
            ],
        ]);

        self::assertSame('Cameron Morgan', $published['displayName']);
        self::assertSame('Product Designer', $published['jobTitle']);
        self::assertSame(['city' => 'Cologne', 'country' => 'Germany'], $published['location']);
        self::assertArrayNotHasKey('email', $published);
        self::assertSame('public-phone', $published['phones'][0]['id']);
        self::assertCount(1, $published['phones']);
        self::assertSame('public-link', $published['links'][0]['id']);
        self::assertCount(1, $published['links']);
    }

    #[DataProvider('profileTypes')]
    public function testServicesAreProjectedFromExplicitVisibilityAndFormatted(ProfileType $type): void
    {
        $profile = new Profile('profile_services_test', $type, 'service-demo');
        $sanitizer = $this->sanitizer();
        $draft = $sanitizer->sanitizeDraft($profile, ['handle'=>'service-demo', 'firstName'=>'Nora', 'organizationName'=>'Demo Studio', 'extensions'=>['services'=>['enabled'=>true,'items'=>[
            ['id'=>'public-service','name'=>'Logo design','description'=>'Brand identity','duration'=>'3–4 weeks','priceType'=>'Price range','price'=>'1400','maxPrice'=>'2000','currency'=>'usd','public'=>true,'url'=>'https://example.org/book'],
            ['id'=>'private-service','name'=>'SECRET SERVICE','public'=>false],
            ['id'=>'bad-visibility','name'=>'SECRET VISIBILITY','public'=>'true'],
            ['id'=>'invalid-price','name'=>'Consulting','priceType'=>'Price range','price'=>'100','maxPrice'=>'1','currency'=>'EUR','url'=>'javascript:alert(1)','public'=>true],
        ]]]]);
        $public = $sanitizer->publishFromDraft($profile,$draft);
        $services = $public['extensions']['services'];
        self::assertSame('https://profiles.example/service-demo/services',$services['url']);
        self::assertSame(['Logo design','Consulting'],array_column($services['items'],'name'));
        self::assertSame('USD',$services['items'][0]['currency']);
        self::assertSame('Not specified',$services['items'][1]['priceType']);
        self::assertArrayNotHasKey('price',$services['items'][1]);
        self::assertArrayNotHasKey('url',$services['items'][1]);
        self::assertArrayNotHasKey('public',$services['items'][0]);
        $formatter = new \App\Service\ProfileFormatter();
        $offer = $formatter->jsonLdArray($public)['makesOffer'][0];
        self::assertSame('Service',$offer['itemOffered']['@type']);
        self::assertSame('3–4 weeks',$offer['itemOffered']['op:duration']);
        self::assertSame('1400',$offer['priceSpecification']['minPrice']);
        self::assertSame('2000',$offer['priceSpecification']['maxPrice']);
        self::assertStringContainsString('## Services',$formatter->markdown($public));
        self::assertStringNotContainsString('SECRET',$formatter->json($public));
        self::assertCount(2,\App\Mcp\ProfileTools::project('get_services',$public,'https://profiles.example')['services']);
        $draft['extensions']['services']['enabled'] = false;
        self::assertArrayNotHasKey('services',$sanitizer->publishFromDraft($profile,$draft)['extensions'] ?? []);
    }

    private function sanitizer(): ProfileStateSanitizer
    {
        return new ProfileStateSanitizer(new HandlePolicy(), 'https://profiles.example', new ProfilePhotoStorage(sys_get_temp_dir().'/openprofile-unused-photo-tests', 'https://profiles.example'));
    }

    #[DataProvider('publicNameCases')]
    public function testPublicNameUsesOnlyExplicitlyVisibleNonemptyComponents(array $visibility, string $firstName, string $lastName, string $expectedFirst, string $expectedLast, string $expectedDisplay): void
    {
        $profile = new Profile('per_name_visibility', ProfileType::Person, 'cammie');
        $input = ['firstName' => $firstName, 'lastName' => $lastName, 'displayName' => 'STALE_PRIVATE_NAME', 'visibility' => $visibility];
        $sanitizer = $this->sanitizer();
        $draft = $sanitizer->sanitizeDraft($profile, $input);
        foreach ([$input, $draft] as $source) {
            $published = $sanitizer->publishFromDraft($profile, $source);
            self::assertSame($expectedFirst, $published['firstName']);
            self::assertSame($expectedLast, $published['lastName']);
            self::assertSame($expectedDisplay, $published['displayName']);
            self::assertStringNotContainsString('STALE_PRIVATE_NAME', json_encode($published, JSON_THROW_ON_ERROR));
        }
        self::assertSame($expectedDisplay, $draft['displayName']);
    }

    public static function publicNameCases(): iterable
    {
        yield 'legacy visibility' => [[], 'Cameron', 'Morgan', 'Cameron', 'Morgan', 'Cameron Morgan'];
        yield 'both public' => [['firstName' => true, 'lastName' => true], ' Cameron ', ' Morgan ', 'Cameron', 'Morgan', 'Cameron Morgan'];
        yield 'only first name' => [['firstName' => true, 'lastName' => false], 'Cameron', 'PRIVATE_LAST', 'Cameron', '', 'Cameron'];
        yield 'only last name' => [['firstName' => false, 'lastName' => true], 'PRIVATE_FIRST', 'Morgan', '', 'Morgan', 'Morgan'];
        yield 'both private' => [['firstName' => false, 'lastName' => false], 'PRIVATE_FIRST', 'PRIVATE_LAST', '', '', 'cammie'];
        yield 'blank public components' => [['firstName' => true, 'lastName' => true], '  ', "\t", '', '', 'cammie'];
        yield 'blank public first and private last' => [['firstName' => true, 'lastName' => false], '', 'PRIVATE_LAST', '', '', 'cammie'];
        yield 'truthy values cannot publish names' => [['firstName' => 'true', 'lastName' => 1], 'PRIVATE_FIRST', 'PRIVATE_LAST', '', '', 'cammie'];
        yield 'explicit null cannot publish names' => [['firstName' => null, 'lastName' => []], 'PRIVATE_FIRST', 'PRIVATE_LAST', '', '', 'cammie'];
        yield 'missing second switch preserves legacy public last' => [['firstName' => false], 'PRIVATE_FIRST', 'Morgan', '', 'Morgan', 'Morgan'];
        yield 'nonempty zero text is a name' => [['firstName' => true, 'lastName' => false], '0', 'PRIVATE_LAST', '0', '', '0'];
    }

    public function testExplicitEmptyNamePartsNeverResurrectAnOldDisplayName(): void
    {
        $profile = new Profile('per_empty_name', ProfileType::Person, 'cammie');
        $sanitizer = $this->sanitizer();
        foreach ([['firstName' => '', 'lastName' => ''], ['firstName' => ''], ['lastName' => ''], ['firstName' => null, 'lastName' => null]] as $parts) {
            $input = $parts + ['displayName' => 'PRIVATE_CANARY_Name'];
            $published = $sanitizer->sanitizePublished($profile, $input);
            self::assertSame('cammie', $published['displayName']);
            self::assertSame('', $published['firstName']);
            self::assertSame('', $published['lastName']);
            $draft = $sanitizer->sanitizeDraft($profile, $input);
            self::assertSame('', $draft['firstName']);
            self::assertSame('', $draft['lastName']);
        }
    }

    public function testLegacyFormattedNameMigratesOnlyWhenStructuredFieldsAreAbsent(): void
    {
        $profile = new Profile('per_legacy_name', ProfileType::Person, 'cammie');
        $sanitizer = $this->sanitizer();
        $draft = $sanitizer->sanitizeDraft($profile, ['displayName' => 'Cameron Michael Morgan']);
        self::assertSame('Cameron Michael', $draft['firstName']);
        self::assertSame('Morgan', $draft['lastName']);
        self::assertTrue($draft['visibility']['firstName']);
        self::assertTrue($draft['visibility']['lastName']);
        self::assertSame('Cameron Michael Morgan', $sanitizer->publishFromDraft($profile, $draft)['displayName']);
        self::assertSame('cammie', $sanitizer->publishFromDraft($profile, ['displayName' => 'PRIVATE_CANARY_Name', 'visibility' => ['firstName' => false, 'lastName' => false]])['displayName']);
    }

    public function testLegacyDraftEmailMigratesWithoutChangingItsVisibility(): void
    {
        $profile = new Profile('per_email_legacy', ProfileType::Person, 'legacy-email');
        $sanitizer = $this->sanitizer();
        foreach ([false, true, 'true', 1] as $visibility) {
            $input = ['firstName' => 'Legacy', 'email' => 'Existing@Example.org', 'visibility' => ['email' => $visibility]];
            $draft = $sanitizer->sanitizeDraft($profile, $input);
            self::assertSame([['id' => 'email-primary', 'address' => 'Existing@Example.org', 'label' => 'Work', 'public' => $visibility === true]], $draft['emails']);
            self::assertSame($visibility === true, $draft['visibility']['email']);
            $published = $sanitizer->publishFromDraft($profile, $input);
            self::assertSame($visibility === true ? 'existing@example.org' : null, $published['email'] ?? null);
        }
    }

    #[DataProvider('profileTypes')]
    public function testOnlyPublicUniqueValidEmailsArePublished(ProfileType $type): void
    {
        $profile = new Profile('profile_email_rows', $type, 'email-rows');
        $published = $this->sanitizer()->publishFromDraft($profile, [
            'firstName' => 'Email', 'organizationName' => 'Email Organization',
            'email' => 'stale-private@example.org', 'visibility' => ['email' => true],
            'emails' => [
                ['id' => 'private', 'address' => 'private@example.org', 'label' => 'Home', 'public' => false],
                ['id' => 'work', 'address' => ' First@Example.org ', 'label' => 'Work', 'public' => true],
                ['id' => 'duplicate', 'address' => 'FIRST@example.org', 'label' => 'Other', 'public' => true],
                ['id' => 'home', 'address' => 'second@example.org', 'label' => 'Home', 'public' => true],
                ['id' => 'invalid', 'address' => 'not-an-email', 'public' => true],
            ],
        ]);
        self::assertSame('first@example.org', $published['email']);
        self::assertSame([
            ['id' => 'work', 'address' => 'first@example.org', 'label' => 'Work'],
            ['id' => 'home', 'address' => 'second@example.org', 'label' => 'Private'],
        ], $published['emails']);
        self::assertStringNotContainsString('private@example.org', json_encode($published, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('authoritativeEmptyEmails')]
    public function testAnExplicitEmailListNeverRevivesTheLegacyAlias(mixed $emails): void
    {
        $profile = new Profile('per_email_empty', ProfileType::Person, 'empty-email');
        $input = ['firstName' => 'Empty', 'email' => 'stale@example.org', 'visibility' => ['email' => true], 'emails' => $emails];
        $sanitizer = $this->sanitizer();
        foreach ([$sanitizer->publishFromDraft($profile, $input), $sanitizer->sanitizePublished($profile, $input)] as $published) {
            self::assertArrayNotHasKey('email', $published);
            self::assertArrayNotHasKey('emails', $published);
        }
        $draft = $sanitizer->sanitizeDraft($profile, $input);
        self::assertNotSame('stale@example.org', $draft['email']);
    }

    public function testDraftEmailsUseStrictFlagsUniqueIdsAndAFirstFiveRowLimit(): void
    {
        $profile = new Profile('per_email_limits', ProfileType::Person, 'email-limits');
        $rows = [];
        foreach ([false, 'true', 1, true, true, true] as $index => $public) {
            $rows[] = ['id' => 'same-id', 'address' => 'email'.$index.'@example.org', 'label' => 'Unknown', 'public' => $public];
        }
        $sanitizer = $this->sanitizer();
        $draft = $sanitizer->sanitizeDraft($profile, ['firstName' => 'Limited', 'emails' => $rows]);
        self::assertCount(5, $draft['emails']);
        self::assertCount(5, array_unique(array_column($draft['emails'], 'id')));
        self::assertSame([false, false, false, true, true], array_column($draft['emails'], 'public'));
        self::assertSame(array_fill(0, 5, 'Other'), array_column($draft['emails'], 'label'));
        self::assertSame('email0@example.org', $draft['email']);
        self::assertFalse($draft['visibility']['email']);
        $published = $sanitizer->publishFromDraft($profile, $draft);
        self::assertSame(['email3@example.org', 'email4@example.org'], array_column($published['emails'], 'address'));
        self::assertSame('email3@example.org', $published['email']);
    }

    public static function profileTypes(): iterable
    {
        yield 'person' => [ProfileType::Person];
        yield 'organization' => [ProfileType::Organization];
    }

    public static function authoritativeEmptyEmails(): iterable
    {
        yield 'removed all' => [[]];
        yield 'malformed null' => [null];
        yield 'malformed scalar' => ['stale@example.org'];
        yield 'invalid row' => [[['address' => 'invalid', 'public' => true]]];
        yield 'private row' => [[['address' => 'private@example.org', 'public' => false]]];
        yield 'truthy string visibility' => [[['address' => 'private@example.org', 'public' => 'true']]];
    }

    public function testLegacyHomeEmailLabelsNormalizeToPrivateWithoutChangingPhonesOrVisibility(): void
    {
        $profile = new Profile('per_email_labels', ProfileType::Person, 'email-labels');
        $input = ['firstName' => 'Labels', 'emails' => [
            ['id' => 'legacy', 'address' => 'legacy@example.org', 'label' => 'Home', 'public' => false],
            ['id' => 'current', 'address' => 'current@example.org', 'label' => 'Private', 'public' => true],
        ], 'phones' => [['id' => 'home', 'label' => 'Home', 'number' => '+49 1234', 'public' => true]]];
        $sanitizer = $this->sanitizer();
        $draft = $sanitizer->sanitizeDraft($profile, $input);
        self::assertSame(['Private', 'Private'], array_column($draft['emails'], 'label'));
        self::assertSame([false, true], array_column($draft['emails'], 'public'));
        $published = $sanitizer->publishFromDraft($profile, $draft);
        self::assertSame([['id' => 'current', 'address' => 'current@example.org', 'label' => 'Private']], $published['emails']);
        self::assertSame('Home', $published['phones'][0]['label']);
    }

    #[DataProvider('profileTypes')]
    public function testRegionVisibilityIsIndependentAndStrict(ProfileType $type): void
    {
        $profile = new Profile('profile_region', $type, 'region-visibility');
        $sanitizer = $this->sanitizer();
        foreach ([null, false, 1, 'true', true] as $visibility) {
            $input = [
                'firstName' => 'Region', 'organizationName' => 'Region Organization',
                'city' => 'Cologne', 'region' => 'Nordrhein-Westfalen', 'country' => 'Germany',
                'visibility' => ['location' => true, 'region' => $visibility],
            ];
            $draft = $sanitizer->sanitizeDraft($profile, $input);
            self::assertSame($visibility === true, $draft['visibility']['region']);
            $published = $sanitizer->publishFromDraft($profile, $input);
            self::assertSame('Cologne', $published['location']['city']);
            self::assertSame($visibility === true ? 'Nordrhein-Westfalen' : null, $published['location']['region'] ?? null);
        }
        $input['visibility'] = ['location' => false, 'region' => true];
        self::assertSame(['region' => 'Nordrhein-Westfalen'], $sanitizer->publishFromDraft($profile, $input)['location']);
    }

    public function testRegionIsBoundedAndDefaultsToPrivateForOldDrafts(): void
    {
        $profile = new Profile('per_region_limits', ProfileType::Person, 'region-limits');
        $sanitizer = $this->sanitizer();
        $draft = $sanitizer->sanitizeDraft($profile, ['firstName' => 'Old']);
        self::assertSame('', $draft['region']);
        self::assertFalse($draft['visibility']['region']);
        $long = str_repeat('Ä', 130);
        $draft = $sanitizer->sanitizeDraft($profile, ['firstName' => 'Region', 'region' => $long, 'visibility' => ['region' => true]]);
        self::assertSame(str_repeat('Ä', 120), $draft['region']);
        self::assertSame(str_repeat('Ä', 120), $sanitizer->sanitizePublished($profile, ['firstName' => 'Region', 'location' => ['region' => $long]])['location']['region']);
        $invalid = $sanitizer->sanitizeDraft($profile, ['firstName' => 'Invalid', 'region' => ['unexpected'], 'visibility' => ['region' => true]]);
        self::assertSame('', $invalid['region']);
        self::assertArrayNotHasKey('location', $sanitizer->publishFromDraft($profile, $invalid));
    }
}
