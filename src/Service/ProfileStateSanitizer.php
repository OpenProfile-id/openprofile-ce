<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use App\Enum\ProfileType;
use App\Enum\ProfileTheme;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class ProfileStateSanitizer
{
    private const MAX_JSON_BYTES = 2_500_000;
    private const MAX_LINKS = 10;
    private const PHONE_LABELS = ['Mobile', 'Work', 'Home', 'Other'];
    private const EMAIL_LABELS = ['Work', 'Private', 'Other'];
    private const PUBLICATION_TYPES = ['Article', 'Book', 'Paper', 'Report', 'Newsletter', 'Podcast', 'Other'];

    public function __construct(
        private readonly HandlePolicy $handles,
        private readonly string $baseUrl,
        private readonly ProfilePhotoStorage $photos,
        private readonly ?ProfileTeamDirectory $teams = null,
        private readonly ?ProfileOrganizationDirectory $organizations = null,
    ) {}

    /** @param array<string, mixed> $draft @return array<string, mixed> */
    public function sanitizeDraft(Profile $profile, array $draft): array
    {
        $this->assertSize($draft, 'The profile draft is too large.');
        // Verification evidence is owned by dedicated server records. It can
        // never be saved or published through editable profile JSON.
        unset($draft['proofs'], $draft['_profileTheme']);
        // Preserve the saved theme when the workspace omits this field.
        $draft['theme'] = ProfileTheme::resolve(array_key_exists('theme', $draft) ? $draft['theme'] : ($profile->getDraftData()['theme'] ?? null))->value;
        $draft['profileType'] = $profile->getType()->value;
        $handle = $this->handles->normalize((string) ($draft['handle'] ?? $profile->getHandle()));
        // Adding a reservation must not lock an existing profile out of
        // ordinary edits. Only its persisted current handle is exempt.
        if (!$this->handles->isValid($handle, $profile->getHandle())) {
            throw new BadRequestHttpException($this->handles->error($handle, $profile->getHandle()) ?? 'Invalid profile address.');
        }
        $draft['handle'] = $handle;
        $draft['emails'] = $this->draftEmails($draft);
        $draft['links'] = self::linkRows($draft['links'] ?? null);
        // Derive the single email fields from the list, including when it is empty.
        $draft['email'] = $draft['emails'][0]['address'] ?? '';
        $draft['visibility'] = is_array($draft['visibility'] ?? null) ? $draft['visibility'] : [];
        $draft['visibility']['email'] = $draft['emails'][0]['public'] ?? false;
        if ($profile->isPerson()) {
            [$draft['firstName'], $draft['lastName']] = $this->personNameParts($draft);
            foreach (['firstName', 'lastName'] as $key) {
                // Names were always public before these switches existed.
                // Explicit values must still be a strict boolean consent.
                $draft['visibility'][$key] = !array_key_exists($key, $draft['visibility']) || $draft['visibility'][$key] === true;
            }
            $displayName = trim(implode(' ', [
                $draft['visibility']['firstName'] ? $draft['firstName'] : '',
                $draft['visibility']['lastName'] ? $draft['lastName'] : '',
            ]));
            $draft['displayName'] = $displayName !== '' ? $displayName : $handle;
        }
        $draft['region'] = is_string($draft['region'] ?? null) ? $this->text($draft['region'], 120) : '';
        $draft['visibility']['region'] = ($draft['visibility']['region'] ?? false) === true;
        $draft['extensions'] = is_array($draft['extensions'] ?? null) ? $draft['extensions'] : [];
        $services = is_array($draft['extensions']['services'] ?? null) ? $draft['extensions']['services'] : [];
        $draft['extensions']['services'] = ['enabled' => ($services['enabled'] ?? false) === true, 'items' => $this->services($services['items'] ?? null, true)];
        if ($profile->isPerson()) $draft['extensions']['interests'] = ProfileInterests::normalizeDraft($draft['extensions']['interests'] ?? null);
        else unset($draft['extensions']['interests']);
        if ($profile->isOrganization()) {
            $team = is_array($draft['extensions']['team'] ?? null) ? $draft['extensions']['team'] : [];
            $draft['extensions']['team'] = [
                'enabled' => ($team['enabled'] ?? false) === true,
                'items' => $this->teamRows($team['items'] ?? null),
            ];
        } else {
            unset($draft['extensions']['team']);
        }
        $draft = $this->organizationReferences($profile, $draft);
        if (array_key_exists('photo', $draft)) {
            $photo = $this->photo($profile, $draft['photo']);
            if ($photo === null && $draft['photo'] !== null && $draft['photo'] !== '') {
                throw new BadRequestHttpException('Choose an image uploaded to this profile.');
            }
            $draft['photo'] = $photo ?? '';
        }

        // Strip secrets and client-supplied verification claims from all drafts and imports.
        foreach (['password', 'plainPassword', 'apiToken', 'secret', 'session', 'verification', 'worldId', 'world_id', 'verified', 'verifiedHuman'] as $forbidden) {
            unset($draft[$forbidden]);
        }

        // Validate the stored values after rebuilding derived fields such as displayName.
        ProfileEmojiPolicy::assertAllowed($draft);
        return $draft;
    }


    /**
     * Build the public snapshot from the private draft on the server.
     *
     * The browser may request publish/unpublish, but it never decides which
     * fields become public. Visibility flags and per-row public switches are
     * re-applied here before the regular public-data sanitizer runs.
     *
     * @param array<string, mixed> $draft
     * @return array<string, mixed>
     */
    public function publishFromDraft(Profile $profile, array $draft): array
    {
        $visibility = is_array($draft['visibility'] ?? null) ? $draft['visibility'] : [];
        $isPublic = static fn (string $key): bool => ($visibility[$key] ?? false) === true;
        $input = [];

        if ($profile->isOrganization()) {
            $input['name'] = $draft['organizationName'] ?? $draft['displayName'] ?? '';
            foreach (['legalName', 'tagline', 'bio'] as $key) {
                if ($isPublic($key)) $input[$key] = $draft[$key] ?? '';
            }
            if ($isPublic('industry')) {
                $industry = $this->draftIndustry($draft);
                if ($industry !== null) $input['industry'] = $industry;
            }
            $input['expertise'] = $this->publicNamedDraftItems($draft['expertise'] ?? null);
        } else {
            [$firstName, $lastName] = $this->personNameParts($draft);
            $input['firstName'] = !array_key_exists('firstName', $visibility) || $isPublic('firstName') ? $firstName : '';
            $input['lastName'] = !array_key_exists('lastName', $visibility) || $isPublic('lastName') ? $lastName : '';
            // Keep the explicit empty components. A private name must never be
            // reconstructed from a stale or client-supplied displayName.
            foreach (['nickname', 'jobTitle', 'organization', 'bio'] as $key) {
                if ($isPublic($key)) $input[$key] = $draft[$key] ?? '';
            }
            if ($isPublic('organization')) $input['organizationProfile'] = $draft['organizationProfile'] ?? null;
        }

        $location = [];
        if ($isPublic('street')) $location['street'] = $draft['street'] ?? '';
        if ($isPublic('postalCode')) $location['postalCode'] = $draft['postalCode'] ?? '';
        if ($isPublic('region')) $location['region'] = $draft['region'] ?? '';
        if ($isPublic('location')) {
            $location['city'] = $draft['city'] ?? '';
            $location['country'] = $draft['country'] ?? '';
        }
        if ($location !== []) $input['location'] = $location;
        if ($isPublic('photo')) $input['photo'] = $draft['photo'] ?? null;

        $input['emails'] = $this->publicDraftRows($this->draftEmails($draft));
        $input['phones'] = $this->publicDraftRows($draft['phones'] ?? null);
        $input['links'] = $this->publicDraftRows(self::linkRows($draft['links'] ?? null));

        $extensions = is_array($draft['extensions'] ?? null) ? $draft['extensions'] : [];
        $walletEnabled = !empty($extensions['wallet']['enabled']);
        if ($walletEnabled) {
            $input['wallets'] = array_values(array_filter(array_map(
                static function (mixed $wallet): ?array {
                    if (!is_array($wallet) || ($wallet['public'] ?? false) !== true) return null;
                    $provider = (string) ($wallet['provider'] ?? '');
                    $value = $wallet['value'] ?? '';
                    return $provider === 'bitcoin'
                        ? ['id' => $wallet['id'] ?? null, 'provider' => $provider, 'address' => $value]
                        : ['id' => $wallet['id'] ?? null, 'provider' => $provider, 'url' => $value];
                },
                is_array($draft['wallets'] ?? null) ? $draft['wallets'] : []
            )));
        }

        if (is_array($draft['pgp'] ?? null) && ($draft['pgp']['public'] ?? false) === true) {
            $input['pgp'] = $draft['pgp'];
        }

        $input['extensions'] = [];
        if ($profile->isPerson()) {
            $interests = ProfileInterests::fromDraft($extensions['interests'] ?? null);
            if ($interests !== null) $input['extensions']['interests'] = $interests;
        }
        if ($walletEnabled) $input['extensions']['wallet'] = ['enabled' => true];
        if ($profile->isPerson() && !empty($extensions['career']['enabled'])) {
            $career = is_array($extensions['career']) ? $extensions['career'] : [];
            $experience = is_array($career['experience'] ?? null) && array_is_list($career['experience']) ? array_slice($career['experience'], 0, 20) : [];
            $input['extensions']['career'] = [
                'enabled' => true,
                'experience' => $this->publicDraftRows($experience),
                'education' => $this->publicDraftRows($career['education'] ?? null),
                'skills' => $this->publicDraftRows($career['skills'] ?? null),
                'certifications' => $this->publicDraftRows($career['certifications'] ?? null),
                'awards' => $this->publicDraftRows($career['awards'] ?? null),
            ];
        }
        foreach (['projects', 'publications'] as $extension) {
            if (!empty($extensions[$extension]['enabled'])) {
                $items = is_array($extensions[$extension]['items'] ?? null) ? $extensions[$extension]['items'] : [];
                $input['extensions'][$extension] = ['enabled' => true, 'items' => $this->publicDraftRows($items)];
            }
        }
        if (($extensions['services']['enabled'] ?? false) === true) {
            $input['extensions']['services'] = ['enabled' => true, 'items' => $this->publicDraftRows(array_slice(is_array($extensions['services']['items'] ?? null) && array_is_list($extensions['services']['items']) ? $extensions['services']['items'] : [], 0, 30))];
        }
        if ($profile->isOrganization() && ($extensions['team']['enabled'] ?? false) === true) {
            $teamItems = $extensions['team']['items'] ?? [];
            $teamItems = is_array($teamItems) && array_is_list($teamItems) ? array_slice($teamItems, 0, 50) : [];
            $input['extensions']['team'] = [
                'enabled' => true,
                // Preserve original positions for generated row IDs. Missing
                // or malformed visibility in a draft never means public.
                'items' => array_map(static fn (mixed $entry): mixed => is_array($entry)
                    ? array_replace($entry, ['public' => ($entry['public'] ?? false) === true]) : null, $teamItems),
            ];
        }

        if (!empty($draft['legalNotice']['enabled'])) {
            $input['legalNotice'] = ['text' => $draft['legalNotice']['text'] ?? ''];
        }

        $published = $this->sanitizePublished($profile, $input)
            ?? throw new BadRequestHttpException('The published profile could not be created.');
        $theme = ProfileTheme::resolve($draft['theme'] ?? null);
        if ($theme !== ProfileTheme::Original) $published['_profileTheme'] = $theme->value;
        return $published;
    }

    /** @param array<string, mixed>|null $input @return array<string, mixed>|null */
    public function sanitizePublished(Profile $profile, ?array $input): ?array
    {
        if ($input === null) return null;
        $input = $this->organizationReferences($profile, $input);

        $isOrganization = $profile->getType() === ProfileType::Organization;
        $base = rtrim($this->baseUrl, '/');
        $url = $base.'/'.rawurlencode($profile->getHandle());

        if ($isOrganization) {
            $name = $this->text($input['name'] ?? $input['displayName'] ?? '', 200);
            if ($name === '') throw new BadRequestHttpException('A published organization needs a name.');
            $published = [
                'schemaVersion' => '0.8',
                'profileType' => 'organization',
                'id' => $profile->getPublicId(),
                'handle' => $profile->getHandle(),
                'url' => $url,
                'displayName' => $name,
                'name' => $name,
            ];
            $this->putText($published, 'legalName', $input, 200);
            $this->putText($published, 'tagline', $input, 200);
            $industry = $this->industry($input['industry'] ?? null);
            if ($industry !== null) $published['industry'] = $industry;
            $expertise = $this->stringList($input['expertise'] ?? null, 10, 80);
            if ($expertise !== []) $published['expertise'] = $expertise;
        } else {
            [$firstName, $lastName] = $this->personNameParts($input);
            $displayName = trim($firstName.' '.$lastName);
            if ($displayName === '') $displayName = $profile->getHandle();
            $published = [
                'schemaVersion' => '0.8',
                'profileType' => 'person',
                'id' => $profile->getPublicId(),
                'handle' => $profile->getHandle(),
                'url' => $url,
                'displayName' => $displayName,
                'firstName' => $firstName,
                'lastName' => $lastName,
            ];
            $this->putText($published, 'nickname', $input, 100);
            $this->putText($published, 'jobTitle', $input, 160);
            $this->putText($published, 'organization', $input, 200);
            $reference = $this->publicOrganizationReference($input['organizationProfile']);
            if (isset($published['organization']) && $reference !== null) $published['organizationProfile'] = $reference;
        }

        $bio = $this->multiline($input['bio'] ?? '', 5_000);
        if ($bio !== '') $published['bio'] = $bio;
        $emails = $this->emails($input);
        if ($emails !== []) {
            $published['emails'] = $emails;
            $published['email'] = $emails[0]['address'];
        }
        $location = $this->location($input['location'] ?? null);
        if ($location !== []) $published['location'] = $location;
        $photo = $this->photo($profile, $input['photo'] ?? null);
        if ($photo !== null) $published['photo'] = $photo;
        $phones = $this->phones($input['phones'] ?? null);
        if ($phones !== []) $published['phones'] = $phones;
        $links = $this->links($input['links'] ?? null);
        if ($links !== []) $published['links'] = $links;
        $wallets = $this->wallets($input['wallets'] ?? null);
        if ($wallets !== []) $published['wallets'] = $wallets;
        $pgp = $this->pgp($input['pgp'] ?? null);
        if ($pgp !== null) $published['pgp'] = $pgp;
        $extensions = $this->extensions($profile, $input['extensions'] ?? null, $url);
        if ($extensions !== []) $published['extensions'] = $extensions;
        $legalNotice = $this->legalNotice($input['legalNotice'] ?? null, $url);
        if ($legalNotice !== null) $published['legalNotice'] = $legalNotice;
        $published['updatedAt'] = (new \DateTimeImmutable())->format(DATE_ATOM);

        $this->assertSize($published, 'The published profile is too large.');
        ProfileEmojiPolicy::assertAllowed($published);
        return $published;
    }

    /** @param array<string, mixed> $input @return array{string, string} */
    private function personNameParts(array $input): array
    {
        if (!array_key_exists('firstName', $input) && !array_key_exists('lastName', $input)) {
            // Explicit name parts, including blank values, take precedence over a formatted name.
            $legacy = is_string($input['displayName'] ?? null) ? $this->text($input['displayName'], 200) : '';
            $parts = preg_split('/\s+/u', $legacy, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $input['lastName'] = count($parts) > 1 ? array_pop($parts) : '';
            $input['firstName'] = implode(' ', $parts);
        }

        return array_map(fn (string $key): string => is_string($input[$key] ?? null)
            ? trim(preg_replace('/\s+/u', ' ', $this->text($input[$key], 100)) ?? '')
            : '', ['firstName', 'lastName']);
    }

    /** @param array<string, mixed> $target @param array<string, mixed> $source */
    private function putText(array &$target, string $key, array $source, int $max): void
    {
        $value = $this->text($source[$key] ?? '', $max);
        if ($value !== '') $target[$key] = $value;
    }

    private function text(mixed $value, int $max): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value) ?? '';
        $value = trim(preg_replace('/[\r\n]+/u', ' ', $value) ?? '');
        return mb_substr($value, 0, $max);
    }

    private function multiline(mixed $value, int $max): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value) ?? '';
        $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
        return mb_substr($value, 0, $max);
    }

    private function safeId(mixed $value, string $fallback): string
    {
        $id = (string) $value;
        return preg_match('/^[A-Za-z0-9_-]{1,100}$/', $id) ? $id : $fallback;
    }

    private function email(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $email = mb_strtolower($this->text($value, 254));
        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /** @param array<string, mixed> $draft @return list<array{id:string,address:string,label:string,public:bool}> */
    private function draftEmails(array $draft): array
    {
        $visibility = is_array($draft['visibility'] ?? null) ? $draft['visibility'] : [];
        $rows = array_key_exists('emails', $draft)
            ? (is_array($draft['emails']) ? $draft['emails'] : [])
            : [['id' => 'email-primary', 'address' => $draft['email'] ?? '', 'label' => 'Work', 'public' => ($visibility['email'] ?? false) === true]];
        $out = [];
        $seen = [];
        foreach (array_slice(array_values($rows), 0, 5) as $index => $row) {
            if (!is_array($row)) continue;
            $label = $this->emailLabel($row['label'] ?? null);
            $out[] = [
                'id' => $this->emailId($row['id'] ?? null, $index, $seen),
                'address' => is_string($row['address'] ?? null) ? $this->text($row['address'], 254) : '',
                'label' => $label,
                'public' => ($row['public'] ?? false) === true,
            ];
        }
        return $out;
    }

    /** @param array<string, mixed> $input @return list<array{id:string,address:string,label:string}> */
    private function emails(array $input): array
    {
        $rows = array_key_exists('emails', $input)
            ? (is_array($input['emails']) ? $input['emails'] : [])
            : [['id' => 'email-primary', 'address' => $input['email'] ?? '', 'label' => 'Work']];
        $out = [];
        $addresses = [];
        $ids = [];
        foreach (array_slice(array_values($rows), 0, 5) as $index => $row) {
            if (!is_array($row) || (array_key_exists('public', $row) && $row['public'] !== true)) continue;
            $address = $this->email($row['address'] ?? null);
            if ($address === null || isset($addresses[$address])) continue;
            $addresses[$address] = true;
            $label = $this->emailLabel($row['label'] ?? null);
            $out[] = [
                'id' => $this->emailId($row['id'] ?? null, $index, $ids),
                'address' => $address,
                'label' => $label,
            ];
        }
        return $out;
    }

    private function emailLabel(mixed $value): string
    {
        $label = is_string($value) ? $value : 'Work';
        if ($label === 'Home') $label = 'Private';
        return in_array($label, self::EMAIL_LABELS, true) ? $label : 'Other';
    }

    /** @param array<string, bool> $seen */
    private function emailId(mixed $value, int $index, array &$seen): string
    {
        $fallback = 'email-'.($index + 1);
        $id = is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $value) ? $value : $fallback;
        $suffix = 1;
        while (isset($seen[$id])) $id = $fallback.'-'.++$suffix;
        $seen[$id] = true;
        return $id;
    }

    private function url(mixed $value): ?string
    {
        $url = $this->text($value, 2_000);
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) return null;
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['https', 'http'], true)) return null;
        if (isset($parts['user']) || isset($parts['pass'])) return null;
        return $url;
    }

    private function photo(Profile $profile, mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 900_000) return null;
        if ($this->photos->ownsUrl($profile, $value)) return $value;
        return preg_match('#^data:image/(?:jpeg|png|webp);base64,[A-Za-z0-9+/=]+$#', $value) ? $value : null;
    }

    /** @return array<string, string> */
    private function location(mixed $value): array
    {
        if (!is_array($value)) return [];
        $out = [];
        foreach (['street' => 200, 'postalCode' => 24, 'city' => 120, 'region' => 120, 'country' => 120] as $key => $max) {
            $text = is_string($value[$key] ?? null) ? $this->text($value[$key], $max) : '';
            if ($text !== '') $out[$key] = $text;
        }
        return $out;
    }

    /** @return list<array{id:string,label:string,number:string}> */
    private function phones(mixed $value): array
    {
        if (!is_array($value)) return [];
        $out = [];
        foreach (array_slice($value, 0, 5) as $index => $phone) {
            if (!is_array($phone)) continue;
            $number = $this->text($phone['number'] ?? '', 80);
            if ($number === '' || !preg_match('/^[+\d\s().\/#*;,xXeEtTnN-]+$/', $number) || !preg_match('/\d/', $number)) continue;
            $label = $this->text($phone['label'] ?? 'Other', 20);
            if (!in_array($label, self::PHONE_LABELS, true)) $label = 'Other';
            $out[] = ['id' => $this->safeId($phone['id'] ?? null, 'phone-'.($index + 1)), 'label' => $label, 'number' => $number];
        }
        return $out;
    }

    /** Count private and public links together before filtering by visibility.
     * @return list<mixed>
     */
    public static function linkRows(mixed $value): array
    {
        return is_array($value) ? array_values(array_slice($value, 0, self::MAX_LINKS)) : [];
    }

    /** @return list<array{id:string,label:string,url:string}> */
    private function links(mixed $value): array
    {
        $out = [];
        foreach (self::linkRows($value) as $index => $link) {
            if (!is_array($link)) continue;
            $url = $this->url($link['url'] ?? null);
            $label = $this->text($link['label'] ?? '', 50);
            if ($url === null || $label === '') continue;
            $out[] = ['id' => $this->safeId($link['id'] ?? null, 'link-'.($index + 1)), 'label' => $label, 'url' => $url];
        }
        return $out;
    }

    /** @return list<string> */
    private function stringList(mixed $value, int $limit, int $max): array
    {
        if (!is_array($value)) return [];
        $out = [];
        foreach (array_slice($value, 0, $limit) as $item) {
            $text = $this->text(is_array($item) ? ($item['name'] ?? '') : $item, $max);
            if ($text !== '') $out[] = $text;
        }
        return array_values(array_unique($out));
    }

    /** @return array<string, string>|null */
    private function industry(mixed $value): ?array
    {
        if (!is_array($value)) return null;
        $name = $this->text($value['name'] ?? '', 120);
        if ($name === '') return null;
        $out = ['name' => $name, 'classification' => 'ISIC', 'revision' => '5'];
        foreach (['id' => 80, 'code' => 16, 'isicV4' => 16] as $key => $max) {
            $text = $this->text($value[$key] ?? '', $max);
            if ($text !== '') $out[$key] = $text;
        }
        return $out;
    }

    /** @return list<array<string, string>> */
    private function wallets(mixed $value): array
    {
        if (!is_array($value)) return [];
        $out = [];
        foreach (array_slice($value, 0, 8) as $index => $wallet) {
            if (!is_array($wallet)) continue;
            $provider = $this->text($wallet['provider'] ?? '', 20);
            if ($provider === 'bitcoin') {
                $address = $this->text($wallet['address'] ?? '', 120);
                if (!preg_match('/^(?:[13][1-9A-HJ-NP-Za-km-z]{25,34}|bc1[ac-hj-np-z02-9]{11,87})$/i', $address)) continue;
                $out[] = ['id' => $this->safeId($wallet['id'] ?? null, 'wallet-'.($index + 1)), 'provider' => 'bitcoin', 'label' => 'Bitcoin (BTC)', 'address' => $address, 'currency' => 'BTC', 'network' => 'bitcoin-mainnet'];
                continue;
            }
            if (!in_array($provider, ['paypal', 'revolut'], true)) continue;
            $url = $this->url($wallet['url'] ?? null);
            if ($url === null) continue;
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if ($provider === 'paypal' && !in_array($host, ['paypal.me', 'www.paypal.me', 'paypal.com', 'www.paypal.com'], true)) continue;
            if ($provider === 'revolut' && $host !== 'revolut.me') continue;
            $out[] = ['id' => $this->safeId($wallet['id'] ?? null, 'wallet-'.($index + 1)), 'provider' => $provider, 'label' => $provider === 'paypal' ? 'PayPal' : 'Revolut', 'url' => $url];
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function pgp(mixed $value): ?array
    {
        if (!is_array($value)) return null;
        $armored = $this->multiline($value['armored'] ?? $value['key'] ?? '', 131_072);
        $fingerprint = strtoupper(preg_replace('/\s+/', '', (string) ($value['fingerprint'] ?? '')) ?? '');
        if (!str_starts_with($armored, '-----BEGIN PGP PUBLIC KEY BLOCK-----') || !str_contains($armored, '-----END PGP PUBLIC KEY BLOCK-----')) return null;
        if (!preg_match('/^(?:[A-F0-9]{40}|[A-F0-9]{64})$/', $fingerprint)) return null;
        return array_filter([
            'armored' => rtrim($armored)."\n",
            'fingerprint' => $fingerprint,
            'version' => is_numeric($value['version'] ?? null) ? (int) $value['version'] : null,
            'algorithm' => $this->text($value['algorithm'] ?? '', 80) ?: null,
            'createdAt' => $this->text($value['createdAt'] ?? '', 40) ?: null,
            'userIds' => $this->stringList($value['userIds'] ?? null, 32, 2_048),
        ], static fn (mixed $entry): bool => $entry !== null && $entry !== '' && $entry !== []);
    }

    /** @return array<string, mixed> */
    private function extensions(Profile $profile, mixed $value, string $url): array
    {
        if (!is_array($value)) return [];
        $out = [];
        $interests = ProfileInterests::publicEntries(['extensions' => $value], $profile->isPerson());
        if ($interests !== []) $out['interests'] = ['enabled' => true, 'items' => $interests];
        if (!empty($value['wallet']['enabled'])) $out['wallet'] = ['enabled' => true, 'url' => $url.'/wallet'];
        if ($profile->isPerson() && !empty($value['career']['enabled'])) {
            $career = is_array($value['career']) ? $value['career'] : [];
            $out['career'] = [
                'enabled' => true,
                'url' => $url.'/career',
                'experience' => $this->experience($career['experience'] ?? null),
                'education' => $this->education($career['education'] ?? null),
                'skills' => $this->namedItems($career['skills'] ?? null, 30, 100, 'skill'),
                'certifications' => $this->certifications($career['certifications'] ?? null),
                'awards' => $this->awards($career['awards'] ?? null),
            ];
        }
        if (!empty($value['projects']['enabled'])) $out['projects'] = ['enabled' => true, 'url' => $url.'/projects', 'items' => $this->projects($value['projects']['items'] ?? null)];
        if (!empty($value['publications']['enabled'])) $out['publications'] = ['enabled' => true, 'url' => $url.'/publications', 'items' => $this->publications($value['publications']['items'] ?? null)];
        if (($value['services']['enabled'] ?? false) === true) {
            $items = $this->services($value['services']['items'] ?? null);
            if ($items !== []) $out['services'] = ['enabled' => true, 'url' => $url.'/services', 'items' => $items];
        }
        if ($profile->isOrganization() && ($value['team']['enabled'] ?? false) === true) {
            $items = [];
            foreach ($this->teamRows($value['team']['items'] ?? null, true) as $entry) {
                if ($entry['name'] === '' || !$entry['public']) continue;
                $item = ['id' => $entry['id'], 'name' => $entry['name'], 'position' => $entry['position']];
                if ($entry['profileId'] !== '') {
                    $item['profileId'] = $entry['profileId'];
                    $item['url'] = $entry['profileUrl'];
                }
                $items[] = $item;
            }
            if ($items !== []) $out['team'] = ['enabled' => true, 'url' => $url.'/team', 'items' => $items];
        }
        return $out;
    }

    /** @return list<array{id:string,name:string,position:string,public:bool,profileId:string,profileHandle:string,profileUrl:string}> */
    private function teamRows(mixed $value, bool $published = false): array
    {
        if (!is_array($value) || !array_is_list($value)) return [];
        $rows = [];
        $seen = [];
        foreach (array_slice(array_values($value), 0, 50) as $index => $entry) {
            if (!is_array($entry)) continue;
            $id = is_string($entry['id'] ?? null) ? $this->safeId($entry['id'], 'team-'.($index + 1)) : 'team-'.($index + 1);
            if (in_array($id, ['__proto__', 'constructor', 'prototype'], true)) $id = 'team-'.($index + 1);
            while (isset($seen[$id])) $id .= '_';
            $seen[$id] = true;
            $profileId = is_string($entry['profileId'] ?? null) && preg_match('/^per_[A-Za-z0-9_-]{1,60}$/', $entry['profileId']) ? $entry['profileId'] : '';
            $rows[] = [
                'id' => $id,
                'name' => $this->teamText($entry['name'] ?? null, $published),
                'position' => $this->teamText($entry['position'] ?? null, $published),
                'public' => array_key_exists('public', $entry) ? $entry['public'] === true : $published,
                'profileId' => $profileId,
                'profileHandle' => '',
                'profileUrl' => '',
            ];
        }
        // One lookup for at most 50 references. Submitted handles and URLs are
        // never accepted; only currently published personal profiles can link.
        $ids = array_values(array_filter(array_unique(array_column($rows, 'profileId'))));
        $targets = $this->teams?->resolve($ids) ?? [];
        foreach ($rows as &$row) {
            $target = $targets[$row['profileId']] ?? null;
            $row['profileId'] = $target['profileId'] ?? '';
            $row['profileHandle'] = $target['handle'] ?? '';
            $row['profileUrl'] = $target['url'] ?? '';
        }
        unset($row);
        return $rows;
    }

    private function teamText(mixed $value, bool $published): string
    {
        if (!is_string($value)) return '';
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
        $value = preg_replace('/[\r\n]+/u', ' ', $value) ?? '';
        $value = mb_substr($value, 0, 160);
        if (!$published) return $value;
        // Match JavaScript trim() after the draft's code-point length cap.
        $space = '\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';
        return preg_replace('/^['.$space.']+|['.$space.']+$/u', '', $value) ?? '';
    }

    /** @return list<array<string, mixed>> */
    private function experience(mixed $value): array
    {
        return $this->mapEntries($value, 20, function (array $entry, int $index): ?array {
            $role = $this->text($entry['role'] ?? '', 160);
            $organization = $this->text($entry['organization'] ?? '', 200);
            if ($role === '' && $organization === '') return null;
            return array_filter([
                'id' => $this->safeId($entry['id'] ?? null, 'experience-'.($index + 1)),
                'role' => $role,
                'organization' => $organization,
                'organizationProfile' => $organization !== '' ? $this->publicOrganizationReference($entry['organizationProfile'] ?? null) : null,
                'location' => $this->text($entry['location'] ?? '', 160),
                'startDate' => $this->dateValue($entry['startDate'] ?? ''),
                'endDate' => !empty($entry['current']) ? '' : $this->dateValue($entry['endDate'] ?? ''),
                'current' => !empty($entry['current']),
                'description' => $this->multiline($entry['description'] ?? '', 3_000),
            ], $this->notEmpty(...));
        });
    }

    /**
     * Resolve the profile Company and up to 20 Career employers in one lookup.
     * Submitted URLs, handles and additional properties are never trusted.
     * A missing reference leaves the manually entered company name intact.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    private function organizationReferences(Profile $profile, array $document): array
    {
        $person = $profile->isPerson();
        $career = is_array($document['extensions']['career'] ?? null) ? $document['extensions']['career'] : [];
        $experience = $career['experience'] ?? null;
        $rows = is_array($experience) && array_is_list($experience) ? array_slice($experience, 0, 20) : [];
        $idFor = static function (mixed $reference): string {
            if (!is_array($reference) || !is_string($reference['profileId'] ?? null)) return '';
            return preg_match('/^org_[A-Za-z0-9_-]{1,60}$/D', $reference['profileId']) ? $reference['profileId'] : '';
        };
        $hasCompany = fn (mixed $value): bool => is_string($value) && $this->text($value, 200) !== '';
        $ids = [];
        if ($person && $hasCompany($document['organization'] ?? null)) $ids[] = $idFor($document['organizationProfile'] ?? null);
        if ($person) {
            foreach ($rows as $entry) {
                if (is_array($entry) && $hasCompany($entry['organization'] ?? null)) $ids[] = $idFor($entry['organizationProfile'] ?? null);
            }
        }
        $targets = $this->organizations?->resolve(array_values(array_filter(array_unique($ids)))) ?? [];
        $resolve = static function (mixed $reference) use ($targets, $idFor): ?array {
            $target = $targets[$idFor($reference)] ?? null;
            return $target === null ? null : ['profileId' => $target['profileId'], 'handle' => $target['handle'], 'url' => $target['url']];
        };
        if ($person) {
            $document['organizationProfile'] = $hasCompany($document['organization'] ?? null) ? $resolve($document['organizationProfile'] ?? null) : null;
        } else {
            unset($document['organizationProfile']);
        }
        foreach ($rows as &$entry) {
            if (!is_array($entry)) continue;
            if ($person) {
                $entry['organizationProfile'] = $hasCompany($entry['organization'] ?? null) ? $resolve($entry['organizationProfile'] ?? null) : null;
            } else {
                unset($entry['organizationProfile']);
            }
        }
        unset($entry);
        if (array_key_exists('experience', $career)) $document['extensions']['career']['experience'] = $rows;
        return $document;
    }

    /** @return array{profileId:string,url:string}|null */
    private function publicOrganizationReference(?array $reference): ?array
    {
        return $reference === null ? null : ['profileId' => $reference['profileId'], 'url' => $reference['url']];
    }

    /** @return list<array<string, mixed>> */
    private function education(mixed $value): array
    {
        return $this->mapEntries($value, 12, function (array $entry, int $index): ?array {
            $degree = $this->text($entry['degree'] ?? '', 180);
            $institution = $this->text($entry['institution'] ?? '', 200);
            if ($degree === '' && $institution === '') return null;
            return array_filter([
                'id' => $this->safeId($entry['id'] ?? null, 'education-'.($index + 1)),
                'degree' => $degree,
                'field' => $this->text($entry['field'] ?? '', 180),
                'institution' => $institution,
                'location' => $this->text($entry['location'] ?? '', 160),
                'startDate' => $this->dateValue($entry['startDate'] ?? ''),
                'endDate' => $this->dateValue($entry['endDate'] ?? ''),
                'description' => $this->multiline($entry['description'] ?? '', 3_000),
            ], $this->notEmpty(...));
        });
    }

    /** @return list<array<string, mixed>> */
    private function certifications(mixed $value): array
    {
        return $this->mapEntries($value, 20, function (array $entry, int $index): ?array {
            $name = $this->text($entry['name'] ?? '', 200);
            if ($name === '') return null;
            return array_filter([
                'id' => $this->safeId($entry['id'] ?? null, 'certification-'.($index + 1)),
                'name' => $name,
                'issuer' => $this->text($entry['issuer'] ?? '', 200),
                'date' => $this->dateValue($entry['date'] ?? ''),
                'url' => $this->url($entry['url'] ?? null),
            ], $this->notEmpty(...));
        });
    }

    /** @return list<array<string, mixed>> */
    private function awards(mixed $value): array
    {
        return $this->mapEntries($value, 20, function (array $entry, int $index): ?array {
            $name = $this->text($entry['name'] ?? '', 200);
            if ($name === '') return null;
            return array_filter([
                'id' => $this->safeId($entry['id'] ?? null, 'award-'.($index + 1)),
                'name' => $name,
                'issuer' => $this->text($entry['issuer'] ?? '', 200),
                'date' => $this->dateValue($entry['date'] ?? ''),
                'description' => $this->multiline($entry['description'] ?? '', 2_000),
            ], $this->notEmpty(...));
        });
    }

    /** @return list<array<string, mixed>> */
    private function services(mixed $value, bool $draft = false): array
    {
        $seen = [];
        return $this->mapEntries(is_array($value) && array_is_list($value) ? $value : [], 30, function (array $entry, int $index) use ($draft, &$seen): ?array {
            foreach (['id','name','description','duration','priceType','price','maxPrice','currency','priceUnit','url'] as $key) if (!is_string($entry[$key] ?? null)) $entry[$key] = '';
            $name = $this->text($entry['name'] ?? '', 200);
            if (!$draft && ($name === '' || (array_key_exists('public', $entry) && $entry['public'] !== true))) return null;
            $id = $this->safeId($entry['id'] ?? null, 'service-'.($index + 1));
            if (in_array($id, ['__proto__','constructor','prototype'], true)) $id = 'service-'.($index + 1);
            $suffix = 0; while (isset($seen[$id])) $id = substr($id, 0, 90).'_'.(count($seen) + 1).'_'.(++$suffix);
            $seen[$id] = true;
            $type = $this->text($entry['priceType'] ?? '', 30);
            if (!in_array($type, ['Fixed price', 'Starting at', 'Price range', 'On request', 'Free', 'Not specified'], true)) $type = 'Not specified';
            $amount = function (mixed $v): string { $s = $this->text($v, 30); return preg_match('/^\d{1,12}(?:\.\d{1,4})?$/D', $s) ? $s : ''; };
            $price = $draft ? $this->text($entry['price'], 30) : $amount($entry['price']); $max = $draft ? $this->text($entry['maxPrice'], 30) : $amount($entry['maxPrice']);
            $currency = strtoupper($this->text($entry['currency'] ?? '', 3));
            if (!$draft && !preg_match('/^[A-Z]{3}$/D', $currency)) $currency = '';
            if (!$draft && in_array($type, ['Fixed price', 'Starting at', 'Price range'], true) && ($price === '' || $currency === '' || ($type === 'Price range' && ($max === '' || (float)$max < (float)$price)))) $type = 'Not specified';
            $priced = in_array($type, ['Fixed price', 'Starting at', 'Price range'], true);
            $row = ['id'=>$id, 'name'=>$name, 'description'=>$this->multiline($entry['description'] ?? '', 3000), 'duration'=>$this->text($entry['duration'] ?? '', 100), 'priceType'=>$type, 'price'=>$draft || $priced ? $price : '', 'maxPrice'=>$draft || $type === 'Price range' ? $max : '', 'currency'=>$draft || $priced ? $currency : '', 'priceUnit'=>$this->text($entry['priceUnit'] ?? '', 100), 'url'=>$draft ? $this->text($entry['url'] ?? '', 2000) : $this->url($entry['url'] ?? null)];
            if ($draft) return $row + ['public'=>($entry['public'] ?? false) === true];
            return array_filter($row, $this->notEmpty(...));
        });
    }

    /** @return list<array<string, mixed>> */
    private function projects(mixed $value): array
    {
        return $this->mapEntries($value, 30, function (array $entry, int $index): ?array {
            $title = $this->text($entry['title'] ?? '', 200);
            if ($title === '') return null;
            return array_filter([
                'id' => $this->safeId($entry['id'] ?? null, 'project-'.($index + 1)),
                'title' => $title,
                'role' => $this->text($entry['role'] ?? '', 160),
                'organization' => $this->text($entry['organization'] ?? '', 200),
                'startDate' => $this->dateValue($entry['startDate'] ?? ''),
                'endDate' => !empty($entry['current']) ? '' : $this->dateValue($entry['endDate'] ?? ''),
                'current' => !empty($entry['current']),
                'url' => $this->url($entry['url'] ?? null),
                'description' => $this->multiline($entry['description'] ?? '', 3_000),
            ], $this->notEmpty(...));
        });
    }

    /** @return list<array<string, mixed>> */
    private function publications(mixed $value): array
    {
        return $this->mapEntries($value, 30, function (array $entry, int $index): ?array {
            $title = $this->text($entry['title'] ?? '', 240);
            if ($title === '') return null;
            $type = $this->text($entry['type'] ?? 'Article', 40);
            if (!in_array($type, self::PUBLICATION_TYPES, true)) $type = 'Article';
            return array_filter([
                'id' => $this->safeId($entry['id'] ?? null, 'publication-'.($index + 1)),
                'title' => $title,
                'type' => $type,
                'publisher' => $this->text($entry['publisher'] ?? '', 200),
                'date' => $this->dateValue($entry['date'] ?? ''),
                'url' => $this->url($entry['url'] ?? null),
                'description' => $this->multiline($entry['description'] ?? '', 3_000),
            ], $this->notEmpty(...));
        });
    }

    /** @return list<array{id:string,name:string}> */
    private function namedItems(mixed $value, int $limit, int $max, string $prefix): array
    {
        if (!is_array($value)) return [];
        $out = [];
        foreach (array_slice($value, 0, $limit) as $index => $entry) {
            $name = $this->text(is_array($entry) ? ($entry['name'] ?? '') : $entry, $max);
            if ($name !== '') $out[] = ['id' => $this->safeId(is_array($entry) ? ($entry['id'] ?? null) : null, $prefix.'-'.($index + 1)), 'name' => $name];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function mapEntries(mixed $value, int $limit, callable $mapper): array
    {
        if (!is_array($value)) return [];
        $out = [];
        foreach (array_slice($value, 0, $limit) as $index => $entry) {
            if (!is_array($entry)) continue;
            $mapped = $mapper($entry, $index);
            if (is_array($mapped)) $out[] = $mapped;
        }
        return $out;
    }

    private function dateValue(mixed $value): string
    {
        $value = $this->text($value, 7);
        return preg_match('/^\d{4}(?:-(?:0[1-9]|1[0-2]))?$/', $value) ? $value : '';
    }


    /** @return list<array<string, mixed>> */
    private function publicDraftRows(mixed $value): array
    {
        if (!is_array($value)) return [];
        return array_values(array_filter($value, static fn (mixed $entry): bool => is_array($entry) && ($entry['public'] ?? false) === true));
    }

    /** @return list<string> */
    private function publicNamedDraftItems(mixed $value): array
    {
        if (!is_array($value)) return [];
        $out = [];
        foreach ($value as $entry) {
            if (!is_array($entry) || ($entry['public'] ?? false) !== true) continue;
            $name = $this->text($entry['name'] ?? '', 80);
            if ($name !== '') $out[] = $name;
        }
        return array_values(array_unique($out));
    }

    /** @param array<string, mixed> $draft @return array<string, string>|null */
    private function draftIndustry(array $draft): ?array
    {
        if (is_array($draft['industry'] ?? null)) return $draft['industry'];

        $catalog = [
            'advertising-market-research' => ['Advertising & Market Research', '73'],
            'architecture-engineering' => ['Architecture & Engineering', '71'],
            'arts-performing-arts' => ['Arts & Performing Arts', '90'],
            'banking-financial-services' => ['Banking & Financial Services', '64'],
            'business-management-consulting' => ['Business & Management Consulting', '70'],
            'data-hosting-information-services' => ['Data, Hosting & Information Services', '63'],
            'education' => ['Education', '85'],
            'employment-hr' => ['Employment & HR Services', '78'],
            'food-beverage-services' => ['Food & Beverage Services', '56'],
            'healthcare' => ['Healthcare', '86'],
            'hospitality-accommodation' => ['Hospitality & Accommodation', '55'],
            'insurance-pensions' => ['Insurance & Pensions', '65'],
            'legal-accounting' => ['Legal & Accounting', '69'],
            'logistics-warehousing' => ['Logistics & Warehousing', '52'],
            'media-production' => ['Media Production', '59'],
            'public-administration' => ['Government & Public Administration', '84'],
            'publishing' => ['Publishing', '58'],
            'real-estate' => ['Real Estate', '68'],
            'research-development' => ['Research & Development', '72'],
            'retail' => ['Retail', '47'],
            'security-investigation' => ['Security & Investigation', '80'],
            'software-it' => ['Software & IT', '62'],
            'sports-recreation' => ['Sports & Recreation', '93'],
            'telecommunications' => ['Telecommunications', '61'],
            'travel-tourism-services' => ['Travel & Tourism Services', '79'],
            'veterinary' => ['Veterinary Services', '75'],
        ];

        $id = $this->text($draft['industryId'] ?? '', 80);
        if ($id === 'other') {
            $name = $this->text($draft['industryOther'] ?? $draft['industry'] ?? '', 120);
            return $name === '' ? null : ['id' => 'other', 'name' => $name, 'classification' => 'ISIC', 'revision' => '5'];
        }
        if (isset($catalog[$id])) {
            [$name, $code] = $catalog[$id];
            return ['id' => $id, 'name' => $name, 'classification' => 'ISIC', 'revision' => '5', 'code' => $code, 'isicV4' => $code];
        }

        $name = $this->text($draft['industry'] ?? '', 120);
        return $name === '' ? null : ['name' => $name, 'classification' => 'ISIC', 'revision' => '5'];
    }

    /** @return array{text:string,url:string}|null */
    private function legalNotice(mixed $value, string $url): ?array
    {
        if (!is_array($value)) return null;
        $text = $this->multiline($value['text'] ?? '', 10_000);
        return $text === '' ? null : ['text' => $text, 'url' => $url.'/imprint'];
    }

    private function notEmpty(mixed $value): bool
    {
        return $value !== null && $value !== '' && $value !== [] && $value !== false;
    }

    /** @param array<string, mixed> $value */
    private function assertSize(array $value, string $message): void
    {
        $encoded = json_encode($value, JSON_THROW_ON_ERROR);
        if (strlen($encoded) > self::MAX_JSON_BYTES) throw new BadRequestHttpException($message);
    }
}
