<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** Edit a bounded subset of the draft and its visibility, using the normal profile publication sanitizer. */
final class AdminProfileEditor
{
    public const CONTACTS = ['emails' => 'address', 'phones' => 'number', 'links' => 'url'];
    public const CONTACT_LABELS = ['emails' => 'Email addresses', 'phones' => 'Phone numbers', 'links' => 'Websites & social links'];

    public function __construct(private readonly ProfileStateSanitizer $sanitizer) {}

    /** @return array<string,array{label:string,max:int}> */
    public function fields(Profile $profile): array
    {
        $labels = $profile->isOrganization()
            ? ['organizationName' => ['Organization name', 200], 'legalName' => ['Legal name', 200], 'tagline' => ['Tagline', 200]]
            : ['firstName' => ['First name', 100], 'lastName' => ['Last name', 100], 'nickname' => ['Nickname', 100], 'jobTitle' => ['Job title', 160], 'organization' => ['Organization', 200]];
        $labels += ['street' => ['Street', 200], 'postalCode' => ['Postal code', 24], 'city' => ['City', 120], 'region' => ['Region', 120], 'country' => ['Country', 120], 'bio' => ['Biography', 5000]];
        $out = [];
        foreach ($labels as $key => [$label,$max]) $out[$key] = ['label' => $label, 'max' => $max];
        return $out;
    }

    public function revision(Profile $profile): string
    {
        return hash('sha256', serialize([$profile->getDraftData(), $profile->getPublishedData(), $profile->getHandle(), $profile->getPublishedAt()?->format(DATE_ATOM), $profile->getUpdatedAt()->format(DATE_ATOM), $profile->getDeletedAt()?->format(DATE_ATOM)]));
    }

    /** Visibility keys match publishFromDraft. The organization name is always public;
     * city and country share the existing location switch. */
    public function visibility(Profile $profile): array
    {
        $keys = $profile->isOrganization()
            ? ['legalName', 'tagline', 'industry']
            : ['firstName', 'lastName', 'nickname', 'jobTitle', 'organization'];
        $keys = array_merge($keys, ['photo', 'street', 'postalCode', 'region', 'location', 'bio']);
        $stored = $profile->getDraftData()['visibility'] ?? [];
        if (!is_array($stored)) $stored = [];
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = array_key_exists($key, $stored) ? $stored[$key] === true : in_array($key, ['firstName', 'lastName'], true);
        }
        return $out;
    }

    /** Publish the whole saved draft using the same server-side projection as the user editor. */
    public function publish(Profile $profile): void
    {
        if ($profile->isDeleted()) throw new BadRequestHttpException('Deleted profiles cannot be published.');
        $draft = $this->sanitizer->sanitizeDraft($profile, $profile->getDraftData());
        $published = $this->sanitizer->publishFromDraft($profile, $draft);
        $profile->setDraftData($draft);
        $profile->setPublishedData($published);
    }

    /** Display single-email data as a row without making it public. */
    public function contacts(Profile $profile): array
    {
        $draft = $profile->getDraftData();
        $out = [];
        foreach (self::CONTACTS as $key => $valueKey) {
            $rows = $draft[$key] ?? [];
            if ($key === 'emails' && !array_key_exists('emails', $draft) && is_string($draft['email'] ?? null)) {
                $rows = [['id' => 'email-primary', 'label' => 'Work', 'address' => $draft['email'], 'public' => ($draft['visibility']['email'] ?? false) === true]];
            }
            $out[$key] = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
        }
        return $out;
    }

    /** @return list<string> names of changed fields, not their values */
    public function edit(Profile $profile, array $fields, array $contacts, array $visibility = [], array $contactVisibility = []): array
    {
        if ($profile->isDeleted()) throw new BadRequestHttpException('Deleted profiles cannot be edited.');
        $draft = $profile->getDraftData();
        $changes = [];
        foreach ($this->fields($profile) as $key => $definition) {
            if (!array_key_exists($key, $fields)) continue;
            $value = $this->text($fields[$key], $definition['max'], $key === 'bio');
            if ($value !== ($draft[$key] ?? '')) {
                $draft[$key] = $value;
                $changes[] = $key;
                if ($key === 'organization') $draft['organizationProfile'] = null;
                if ($key === 'organizationName') $draft['displayName'] = $value !== '' ? $value : $profile->getHandle();
            }
        }
        foreach ($this->visibility($profile) as $key => $current) {
            if (!array_key_exists($key, $visibility)) continue;
            $next = $this->publicFlag($visibility[$key]);
            if ($next !== $current) {
                if (!is_array($draft['visibility'] ?? null)) $draft['visibility'] = [];
                $draft['visibility'][$key] = $next;
                $changes[] = 'visibility.'.$key;
            }
        }
        foreach ($this->contacts($profile) as $key => $rows) {
            $values = is_array($contacts[$key] ?? null) ? $contacts[$key] : [];
            $flags = is_array($contactVisibility[$key] ?? null) ? $contactVisibility[$key] : [];
            $valueKey = self::CONTACTS[$key];
            $changed = false;
            // Edit existing rows only. Never accept new rows or client-supplied IDs.
            foreach ($rows as $i => &$row) {
                if (array_key_exists($i, $flags)) {
                    $next = $this->publicFlag($flags[$i]);
                    if ($next !== (($row['public'] ?? false) === true)) {
                        $row['public'] = $next;
                        $changed = true;
                        $changes[] = 'visibility.'.$key;
                    }
                }
                if (!array_key_exists($i, $values)) continue;
                $value = $this->text($values[$i], $key === 'links' ? 2000 : ($key === 'emails' ? 254 : 80), false);
                if ($value === ($row[$valueKey] ?? '')) continue;
                if ($value !== '' && $key === 'phones' && (!preg_match('/^[+\d\s().\/#*;,xXeEtTnN-]+$/', $value) || !preg_match('/\d/', $value))) throw new BadRequestHttpException('Enter a valid contact phone number or leave it blank.');
                if ($value !== '' && $key === 'emails' && !filter_var($value, FILTER_VALIDATE_EMAIL)) throw new BadRequestHttpException('Enter a valid contact email address or leave it blank.');
                if ($value !== '' && $key === 'links') {
                    $url = parse_url($value);
                    if (!filter_var($value, FILTER_VALIDATE_URL) || !is_array($url) || !in_array(strtolower($url['scheme'] ?? ''), ['http','https'], true) || empty($url['host']) || isset($url['user']) || isset($url['pass'])) throw new BadRequestHttpException('Enter an HTTP or HTTPS contact URL without credentials.');
                }
                $row[$valueKey] = $value; $changed = true;
            }
            unset($row);
            if ($changed) { $draft[$key] = $rows; $changes[] = $key; }
        }
        if ($changes === []) return [];
        // The edit itself never renames or publishes a profile.
        $draft['handle'] = $profile->getHandle();
        $profile->setDraftData($this->sanitizer->sanitizeDraft($profile, $draft));
        return array_values(array_unique($changes));
    }

    private function publicFlag(mixed $value): bool
    {
        return match ($value) {
            'public' => true,
            'private' => false,
            default => throw new BadRequestHttpException('Invalid visibility selection.'),
        };
    }

    private function text(mixed $value, int $max, bool $multiline): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max) throw new BadRequestHttpException('A field is invalid or too long.');
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
        if (!$multiline) $value = preg_replace('/[\r\n\t]+/u', ' ', $value) ?? '';
        return trim($value);
    }
}
