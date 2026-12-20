<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Profile;
use App\Enum\ProfileType;
use App\Service\HandlePolicy;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileFormatter;
use App\Service\ProfileInterests;
use App\Service\ProfilePhotoStorage;
use App\Service\ProfileStateSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProfileInterestsTest extends TestCase
{
    public function testPersonalDefaultsAndOlderDraftsStartDisabledWithoutChangingOtherExtensions(): void
    {
        $factory = new ProfileDraftFactory();
        $person = new Profile('per_interests', ProfileType::Person, 'interests-person');
        $fresh = $factory->create(ProfileType::Person, $person->getHandle());
        self::assertSame(['enabled' => false, 'items' => []], $fresh['extensions']['interests']);
        $old = ['extensions' => ['wallet' => ['enabled' => true], 'projects' => ['enabled' => false, 'items' => []]]];
        $saved = $this->sanitizer()->sanitizeDraft($person, $old);
        self::assertSame(['enabled' => false, 'items' => []], $saved['extensions']['interests']);
        self::assertSame($old['extensions']['wallet'], $saved['extensions']['wallet']);
        self::assertSame($old['extensions']['projects'], $saved['extensions']['projects']);
        self::assertArrayNotHasKey('interests', $factory->create(ProfileType::Organization, 'interests-company')['extensions']);
    }

    public function testDisablingPreservesPrivateDraftTopicsButPublishOnlyIncludesExplicitPublicRows(): void
    {
        $person = new Profile('per_interests', ProfileType::Person, 'interests-person');
        $draft = ['extensions' => ['interests' => ['enabled' => false, 'items' => [
            ['id' => 'hiking', 'name' => 'Hiking', 'public' => true],
            ['id' => 'private', 'name' => 'PRIVATE_TOPIC', 'public' => false],
            ['id' => 'missing', 'name' => 'MISSING_CONSENT'],
        ]]]];
        $sanitizer = $this->sanitizer();
        $saved = $sanitizer->sanitizeDraft($person, $draft);
        self::assertCount(3, $saved['extensions']['interests']['items']);
        self::assertSame('PRIVATE_TOPIC', $saved['extensions']['interests']['items'][1]['name']);
        self::assertFalse($saved['extensions']['interests']['items'][2]['public']);
        self::assertArrayNotHasKey('extensions', $sanitizer->publishFromDraft($person, $saved));
        $saved['extensions']['interests']['enabled'] = true;
        $published = $sanitizer->publishFromDraft($person, $saved);
        self::assertSame(['enabled' => true, 'items' => [['id' => 'hiking', 'name' => 'Hiking']]], $published['extensions']['interests']);
        self::assertArrayNotHasKey('url', $published['extensions']['interests']);
        self::assertCount(3, $saved['extensions']['interests']['items'], 'Publishing does not erase private draft rows.');
        $draft['extensions']['interests']['enabled'] = true;
        self::assertSame($published['extensions']['interests'], $sanitizer->publishFromDraft($person, $draft)['extensions']['interests'], 'The publish boundary itself reapplies explicit visibility even without a prior draft normalization.');
    }

    #[DataProvider('nonPublicValues')]
    public function testNonBooleanConsentNeverEnablesOrPublishesAnInterest(mixed $value): void
    {
        $person = new Profile('per_interests', ProfileType::Person, 'interests-person');
        $extension = ['enabled' => true, 'items' => [['id' => 'unsafe', 'name' => 'PRIVATE_TOPIC', 'public' => $value]]];
        $draft = ['extensions' => ['interests' => $extension]];
        self::assertNull(ProfileInterests::fromDraft($extension));
        self::assertSame([], ProfileInterests::publicEntries($draft));
        self::assertArrayNotHasKey('extensions', $this->sanitizer()->publishFromDraft($person, $draft));
        $extension = ['enabled' => $value, 'items' => [['id' => 'unsafe', 'name' => 'PRIVATE_TOPIC', 'public' => true]]];
        self::assertNull(ProfileInterests::fromDraft($extension));
        self::assertSame([], ProfileInterests::publicEntries(['extensions' => ['interests' => $extension]]));
    }

    public static function nonPublicValues(): iterable
    {
        foreach ([false, null, 0, 1, 'true', 'false', [], ['yes']] as $value) yield get_debug_type($value).':'.json_encode($value) => [$value];
    }

    public function testUnicodeLimitsAndMalformedRowsPreserveStableBoundedIdsAcrossSaveCycles(): void
    {
        $longId = str_repeat('a', 100);
        $items = [
            ['id' => $longId, 'name' => "  Hiking\n\t&\u{FEFF}photography\0  ", 'public' => true, 'url' => 'https://untrusted.example'],
            ['id' => $longId, 'name' => str_repeat('🧗', 81), 'public' => true],
            ['id' => '__proto__', 'name' => ['not' => 'text'], 'public' => true],
            ['id' => 'constructor', 'name' => 'Reading', 'public' => true],
            'SCALAR_TOPIC',
            ['list', 'row'],
            ['id' => 'safe', 'name' => '   ', 'public' => true],
        ];
        for ($i = 7; $i < 13; ++$i) $items[] = ['id' => 'topic-'.$i, 'name' => 'Topic '.$i, 'public' => true];
        $draft = ProfileInterests::normalizeDraft(['enabled' => true, 'items' => $items]);
        self::assertCount(8, $draft['items'], 'Only the first ten source positions are considered, skipping malformed row shapes.');
        self::assertSame('Hiking & photography', $draft['items'][0]['name']);
        self::assertSame(str_repeat('🧗', 80), $draft['items'][1]['name']);
        self::assertSame(substr($longId, 0, 98).'_2', $draft['items'][1]['id']);
        self::assertSame('interest-3', $draft['items'][2]['id']);
        self::assertSame('', $draft['items'][2]['name']);
        self::assertSame('interest-4', $draft['items'][3]['id']);
        self::assertSame($draft, ProfileInterests::normalizeDraft($draft));
        self::assertArrayNotHasKey('url', $draft['items'][0]);
        self::assertSame(['enabled' => false, 'items' => []], ProfileInterests::normalizeDraft('not an extension'));
        self::assertSame([], ProfileInterests::normalizeDraft(['items' => ['named' => ['name' => 'not a list']]])['items']);
    }

    public function testPublicReaderDropsHiddenDisabledAndOrganizationDataWithoutMutatingTheInput(): void
    {
        $payload = $this->publicProfile();
        $payload['extensions']['interests']['items'][] = ['id' => 'private', 'name' => 'PRIVATE_TOPIC', 'public' => false];
        $payload['extensions']['interests']['items'][] = ['id' => 'public', 'name' => 'Writing', 'public' => true, 'extra' => 'PRIVATE_METADATA'];
        $original = $payload;
        $clean = ProfileInterests::cleanPayload($payload);
        self::assertSame($original, $payload);
        self::assertSame([['id' => 'hiking', 'name' => 'Hiking'], ['id' => 'photo', 'name' => 'Film photography'], ['id' => 'public', 'name' => 'Writing']], $clean['extensions']['interests']['items']);
        self::assertStringNotContainsString('PRIVATE_', json_encode($clean, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('extensions', ProfileInterests::cleanPayload($payload, false), 'The actual organization entity wins over a forged personal payload.');
        $payload['profileType'] = 'organization';
        self::assertArrayNotHasKey('extensions', ProfileInterests::cleanPayload($payload));
        $person = new Profile('per_interests', ProfileType::Person, 'interests-person');
        self::assertSame($clean['extensions']['interests'], $this->sanitizer()->sanitizePublished($person, $original)['extensions']['interests']);
        $organization = new Profile('org_interests', ProfileType::Organization, 'interests-company');
        self::assertArrayNotHasKey('interests', $this->sanitizer()->sanitizeDraft($organization, $original)['extensions']);
        self::assertArrayNotHasKey('extensions', $this->sanitizer()->publishFromDraft($organization, $original));
        self::assertArrayNotHasKey('extensions', $this->sanitizer()->sanitizePublished($organization, $original));
    }

    public function testAllFormatsCarryOnlyPublicInterestsAsHobbiesWithoutChangingExpertise(): void
    {
        $formatter = new ProfileFormatter();
        $payload = $this->publicProfile();
        $payload['extensions']['interests']['items'][] = ['id' => 'secret', 'name' => 'PRIVATE_TOPIC', 'public' => false];
        $payload['extensions']['interests']['url'] = 'https://PRIVATE_URL.example';
        $json = json_decode($formatter->json($payload), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($this->publicProfile()['extensions']['interests'], $json['extensions']['interests']);
        $jsonLd = $formatter->jsonLdArray($payload);
        self::assertSame(['Hiking', 'Film photography'], $jsonLd['op:interests']);
        self::assertSame(['https://schema.org', ['op' => 'https://openprofile.id/ns/']], $jsonLd['@context']);
        self::assertArrayNotHasKey('knowsAbout', $jsonLd);
        self::assertStringContainsString("## Interests\n\n- Hiking\n- Film photography", $formatter->markdown($payload));
        self::assertStringContainsString('NOTE:Interests\\nHiking\\, Film photography', str_replace("\r\n ", '', $formatter->vCard($payload)));
        self::assertSame(['note' => 'Hiking, Film photography'], $formatter->jsContactArray($payload)['notes']['interests']);
        self::assertArrayNotHasKey('interests', $formatter->jsContactArray($payload)['links']);
        foreach (['json', 'jsonLd', 'markdown', 'vCard', 'jsContact'] as $method) self::assertStringNotContainsString('PRIVATE_', $formatter->$method($payload), $method);
        $payload['extensions']['career'] = ['enabled' => true, 'skills' => [['id' => 'php', 'name' => 'PHP']]];
        self::assertSame(['PHP'], $formatter->jsonLdArray($payload)['knowsAbout']);
        self::assertSame(['Hiking', 'Film photography'], $formatter->jsonLdArray($payload)['op:interests']);
    }

    public function testDisabledOrInvalidInterestsDoNotSurviveAnyPublicFormat(): void
    {
        $formatter = new ProfileFormatter();
        foreach ([
            ['enabled' => false, 'items' => [['name' => 'PRIVATE_TOPIC']]],
            ['enabled' => true, 'items' => ['private' => ['name' => 'PRIVATE_TOPIC']]],
            ['enabled' => true, 'items' => ['PRIVATE_TOPIC']],
            ['enabled' => true, 'items' => [['name' => 'PRIVATE_TOPIC', 'public' => 'true']]],
            ['enabled' => true, 'items' => [['name' => ['PRIVATE_TOPIC']]]],
            'PRIVATE_TOPIC',
        ] as $value) {
            $payload = $this->publicProfile();
            $payload['extensions']['interests'] = $value;
            foreach (['json', 'jsonLd', 'markdown', 'vCard', 'jsContact'] as $method) self::assertStringNotContainsString('PRIVATE_', $formatter->$method($payload), $method);
            self::assertArrayNotHasKey('op:interests', $formatter->jsonLdArray($payload));
            self::assertArrayNotHasKey('extensions', json_decode($formatter->json($payload), true, flags: JSON_THROW_ON_ERROR));
        }
    }

    public function testInterestTextCannotInjectMarkdownOrVcardFields(): void
    {
        $formatter = new ProfileFormatter();
        $payload = $this->publicProfile();
        $payload['extensions']['interests']['items'] = [['name' => "[Hobby](javascript:alert(1))\nURL:https://outside.example", 'id' => 'unsafe']];
        $markdown = $formatter->markdown($payload);
        self::assertStringContainsString('\\[Hobby\\]\\(javascript:alert\\(1\\)\\)', $markdown);
        self::assertStringNotContainsString("\nURL:https://outside.example", str_replace("\r\n ", '', $formatter->vCard($payload)));
        self::assertCount(1, $formatter->jsonLdArray($payload)['op:interests']);
    }

    private function publicProfile(): array
    {
        return ['profileType' => 'person', 'id' => 'per_interests', 'handle' => 'interests-person', 'url' => 'https://profiles.example/interests-person', 'displayName' => 'Interests Person', 'extensions' => ['interests' => ['enabled' => true, 'items' => [['id' => 'hiking', 'name' => 'Hiking'], ['id' => 'photo', 'name' => 'Film photography']]]]];
    }

    private function sanitizer(): ProfileStateSanitizer
    {
        return new ProfileStateSanitizer(new HandlePolicy(), 'https://profiles.example', new ProfilePhotoStorage(sys_get_temp_dir().'/openprofile-unused-interests-tests', 'https://profiles.example'));
    }
}
