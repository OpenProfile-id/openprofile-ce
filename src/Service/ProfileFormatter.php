<?php

declare(strict_types=1);

namespace App\Service;

final class ProfileFormatter
{
    /** @param array<string, mixed> $profile */
    public function json(array $profile): string
    {
        $profile = $this->safeOrganizationReferences($profile);
        $proofs = PublicProfileProofs::read($profile);
        unset($profile['proofs']);
        if ($proofs !== []) $profile['proofs'] = $proofs;
        if (is_array($profile['emails'] ?? null)) {
            foreach ($profile['emails'] as &$email) {
                if (is_array($email) && ($email['label'] ?? null) === 'Home') $email['label'] = 'Private';
            }
            unset($email);
        }
        if (isset($profile['extensions']['team'])) {
            $team = $this->teamEntries($profile);
            if ($team === []) unset($profile['extensions']['team']);
            else $profile['extensions']['team'] = ['enabled' => true, 'url' => ($profile['url'] ?? '').'/team', 'items' => $team];
        }
        return json_encode($profile, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    /** @param array<string, mixed> $profile @return array<string, mixed> */
    public function jsonLdArray(array $profile): array
    {
        $profile = $this->safeOrganizationReferences($profile);
        $organization = ($profile['profileType'] ?? 'person') === 'organization';
        $data = [
            '@context' => 'https://schema.org',
            '@type' => $organization ? 'Organization' : 'Person',
            '@id' => ($profile['url'] ?? '').'#identity',
            'url' => $profile['url'] ?? null,
            'name' => $profile['displayName'] ?? null,
            'identifier' => $profile['id'] ?? null,
        ];

        if ($organization) {
            $data['legalName'] = $profile['legalName'] ?? null;
            $data['slogan'] = $profile['tagline'] ?? null;
            $data['description'] = $profile['bio'] ?? null;
            if (isset($profile['industry']['isicV4'])) $data['isicV4'] = (string) $profile['industry']['isicV4'];
            if (!empty($profile['expertise'])) $data['knowsAbout'] = array_values((array) $profile['expertise']);
        } else {
            $data['givenName'] = $profile['firstName'] ?? null;
            $data['familyName'] = $profile['lastName'] ?? null;
            $data['alternateName'] = $profile['nickname'] ?? null;
            $data['jobTitle'] = $profile['jobTitle'] ?? null;
            if (!empty($profile['organization'])) {
                $data['worksFor'] = $this->organizationSchema($profile['organization'], $profile['organizationProfile'] ?? null);
            }
            $data['description'] = $profile['bio'] ?? null;
        }

        $team = $this->teamEntries($profile);
        if ($team !== []) {
            $data['employee'] = array_map(static fn (array $entry): array => array_filter([
                '@type' => 'Person', 'name' => $entry['name'], 'jobTitle' => $entry['position'],
                'identifier' => $entry['profileId'] ?? null, 'url' => $entry['url'] ?? null,
            ], static fn (mixed $value): bool => $value !== null && $value !== ''), $team);
        }

        $emails = $this->publicEmails($profile);
        if ($emails !== []) $data['email'] = count($emails) === 1 ? $emails[0]['address'] : array_column($emails, 'address');
        if (!empty($profile['photo'])) $data['image'] = $profile['photo'];
        if (!empty($profile['phones'])) $data['telephone'] = array_values(array_filter(array_map(fn (array $phone): ?string => $phone['number'] ?? null, $profile['phones'])));
        if (!empty($profile['links'])) $data['sameAs'] = array_values(array_filter(array_map(fn (array $link): ?string => $link['url'] ?? null, $profile['links'])));
        if (!empty($profile['location'])) {
            $location = $profile['location'];
            $data['address'] = array_filter([
                '@type' => 'PostalAddress',
                'streetAddress' => $location['street'] ?? null,
                'postalCode' => $location['postalCode'] ?? null,
                'addressLocality' => $location['city'] ?? null,
                'addressRegion' => $location['region'] ?? null,
                'addressCountry' => $location['country'] ?? null,
            ], static fn (mixed $value): bool => $value !== null && $value !== '');
        }

        $extensions = $profile['extensions'] ?? [];
        if (!$organization && !empty($extensions['career']['enabled'])) {
            $career = $extensions['career'];
            $employers = [];
            foreach ($career['experience'] ?? [] as $entry) {
                if (empty($entry['organization']) || empty($entry['organizationProfile'])) continue;
                $employers[] = array_filter([
                    '@type' => 'EmployeeRole',
                    'worksFor' => $this->organizationSchema($entry['organization'], $entry['organizationProfile']),
                    'roleName' => $entry['role'] ?? '',
                    'startDate' => $entry['startDate'] ?? '',
                    'endDate' => empty($entry['current']) ? ($entry['endDate'] ?? '') : '',
                ], static fn (mixed $value): bool => $value !== '');
            }
            if ($employers !== []) {
                if (isset($data['worksFor'])) array_unshift($employers, $data['worksFor']);
                $data['worksFor'] = count($employers) === 1 ? $employers[0] : $employers;
            }
            if (!empty($career['experience'])) {
                $data['hasOccupation'] = array_values(array_map(static fn (array $entry): array => array_filter([
                    '@type' => 'Occupation',
                    'name' => $entry['role'] ?? $entry['organization'] ?? null,
                    'occupationLocation' => isset($entry['location']) ? ['@type' => 'Place', 'name' => $entry['location']] : null,
                    'description' => $entry['description'] ?? null,
                ]), $career['experience']));
            }
            if (!empty($career['education'])) {
                $data['alumniOf'] = array_values(array_filter(array_map(static fn (array $entry): ?array => !empty($entry['institution']) ? ['@type' => 'EducationalOrganization', 'name' => $entry['institution']] : null, $career['education'])));
            }
            if (!empty($career['skills'])) $data['knowsAbout'] = array_values(array_filter(array_map(fn (array $entry): ?string => $entry['name'] ?? null, $career['skills'])));
            if (!empty($career['certifications'])) {
                $data['hasCredential'] = array_values(array_filter(array_map(static function (array $entry): ?array {
                    if (empty($entry['name'])) return null;
                    return array_filter([
                        '@type' => 'EducationalOccupationalCredential',
                        'name' => $entry['name'],
                        'recognizedBy' => !empty($entry['issuer']) ? ['@type' => 'Organization', 'name' => $entry['issuer']] : null,
                        'url' => $entry['url'] ?? null,
                    ], static fn (mixed $value): bool => $value !== null && $value !== '');
                }, $career['certifications'])));
            }
            if (!empty($career['awards'])) $data['award'] = array_values(array_filter(array_map(fn (array $entry): ?string => $entry['name'] ?? null, $career['awards'])));
        }

        $interests = ProfileInterests::publicEntries($profile);
        if ($interests !== []) {
            $data['@context'] = ['https://schema.org', ['op' => 'https://openprofile.id/ns/']];
            $data['op:interests'] = array_column($interests, 'name');
        }
        $proofs = PublicProfileProofs::jsonLd($profile);
        if ($proofs !== []) {
            $data['@context'] = ['https://schema.org', ['op' => 'https://openprofile.id/ns/']];
            $data['op:proofs'] = $proofs;
        }
        $services = $profile['extensions']['services'] ?? [];
        if (!empty($services['enabled'])) {
            $offers = [];
            foreach ($services['items'] ?? [] as $entry) {
                $service = array_filter(['@type'=>'Service','name'=>$entry['name'],'description'=>$entry['description'] ?? null,'op:duration'=>$entry['duration'] ?? null,'url'=>$entry['url'] ?? null,'provider'=>['@id'=>($profile['url'] ?? '').'#identity']], static fn($v)=>$v !== null && $v !== '');
                $offer = ['@type'=>'Offer','op:priceType'=>$entry['priceType'],'itemOffered'=>$service];
                $type = $entry['priceType'] ?? '';
                if (isset($entry['price'], $entry['currency'])) {
                    $offer['priceCurrency'] = $entry['currency'];
                    if ($type === 'Fixed price') $offer['price'] = $entry['price'];
                    else $offer['priceSpecification'] = array_filter(['@type'=>'PriceSpecification','minPrice'=>$entry['price'],'maxPrice'=>$entry['maxPrice'] ?? null,'priceCurrency'=>$entry['currency']], static fn($v)=>$v !== null);
                    if (!empty($entry['priceUnit'])) { $offer['priceSpecification'] ??= ['@type'=>'UnitPriceSpecification','price'=>$entry['price'],'priceCurrency'=>$entry['currency']]; $offer['priceSpecification']['unitText'] = $entry['priceUnit']; }
                } elseif ($type === 'Free') $offer['price'] = '0';
                $offers[] = $offer;
            }
            if ($offers !== []) { $data['@context'] = ['https://schema.org', ['op' => 'https://openprofile.id/ns/']]; $data['makesOffer'] = $offers; }
        }
        return array_filter($data, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }

    /** @param array<string, mixed> $profile */
    public function jsonLd(array $profile): string
    {
        return json_encode($this->jsonLdArray($profile), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    /** @param array<string, mixed> $profile */
    public function markdown(array $profile): string
    {
        $profile = $this->safeOrganizationReferences($profile);
        $lines = ['# '.($profile['displayName'] ?? $profile['handle'] ?? 'OpenProfile'), ''];
        if (!empty($profile['nickname'])) $lines[] = 'Also known as: '.$profile['nickname'];
        if (($profile['profileType'] ?? 'person') === 'organization') {
            foreach (['tagline', 'legalName'] as $key) if (!empty($profile[$key])) $lines[] = $profile[$key];
            if (!empty($profile['industry']['name'])) $lines[] = 'Industry: '.$profile['industry']['name'];
        } else {
            if (!empty($profile['jobTitle'])) $lines[] = $profile['jobTitle'];
            if (!empty($profile['organization'])) $lines[] = isset($profile['organizationProfile']) ? $this->organizationMarkdown($profile['organization'], $profile['organizationProfile']) : $profile['organization'];
        }
        if (!empty($profile['location'])) $lines[] = $this->addressText($profile['location']);
        if (!empty($profile['bio'])) $lines[] = "\n".$profile['bio'];
        foreach ($this->publicEmails($profile) as $email) $lines[] = sprintf("\nEmail (%s): %s", $email['label'], $email['address']);
        foreach ((array) ($profile['phones'] ?? []) as $phone) {
            if (!empty($phone['number'])) $lines[] = sprintf('Phone (%s): %s', $phone['label'] ?? 'Other', $phone['number']);
        }
        if (!empty($profile['links'])) {
            $lines[] = '';
            foreach ($profile['links'] as $link) if (!empty($link['url'])) $lines[] = sprintf('- [%s](%s)', $link['label'] ?? 'Link', $link['url']);
        }
        if (!empty($profile['extensions']['career']['enabled'])) $lines[] = "\nCareer: ".($profile['extensions']['career']['url'] ?? ($profile['url'].'/career'));
        $experience = ($profile['profileType'] ?? 'person') === 'person' && ($profile['extensions']['career']['enabled'] ?? false) === true ? ($profile['extensions']['career']['experience'] ?? []) : [];
        if (array_filter($experience, static fn (array $entry): bool => isset($entry['organizationProfile'])) !== []) {
            $lines[] = "\n## Experience\n";
            foreach ($experience as $entry) {
                $company = $this->organizationMarkdown($entry['organization'] ?? '', $entry['organizationProfile'] ?? null);
                $role = $this->markdownText($entry['role'] ?? '');
                $period = implode(' – ', array_filter([$entry['startDate'] ?? '', !empty($entry['current']) ? 'Present' : ($entry['endDate'] ?? '')]));
                $lines[] = '- **'.($role !== '' ? $role : $company).'**'.($role !== '' && $company !== '' ? ' · '.$company : '').($period !== '' ? ' · '.$this->markdownText($period) : '').(!empty($entry['location']) ? ' · '.$this->markdownText($entry['location']) : '');
                if (!empty($entry['description'])) $lines[] = '  '.$this->markdownText($entry['description']);
            }
        }
        if (!empty($profile['extensions']['services']['enabled'])) {
            $lines[] = ''; $lines[] = '## Services'; $lines[] = '';
            foreach ($profile['extensions']['services']['items'] ?? [] as $entry) {
                $price = match ($entry['priceType'] ?? '') {
                    'Free', 'On request' => $entry['priceType'],
                    'Fixed price', 'Starting at', 'Price range' => (($entry['priceType'] === 'Starting at') ? 'From ' : '').($entry['price'] ?? '').(($entry['priceType'] === 'Price range') ? '–'.($entry['maxPrice'] ?? '') : '').' '.($entry['currency'] ?? '').(!empty($entry['priceUnit']) ? ' / '.$entry['priceUnit'] : ''),
                    default => '',
                };
                $lines[] = '- **'.$this->markdownText($entry['name']).'**'.($price !== '' ? ' · '.$this->markdownText($price) : '').(!empty($entry['duration']) ? ' · '.$this->markdownText($entry['duration']) : '');
                if (!empty($entry['description'])) $lines[] = '  '.$this->markdownText($entry['description']);
                if (!empty($entry['url'])) $lines[] = '  '.$entry['url'];
            }
            $lines[] = '';
        }
        foreach (['wallet' => 'Wallet', 'projects' => 'Projects', 'publications' => 'Publications', 'services' => 'Services'] as $key => $label) {
            if (!empty($profile['extensions'][$key]['enabled'])) $lines[] = $label.': '.($profile['extensions'][$key]['url'] ?? ($profile['url'].'/'.$key));
        }
        $lines[] = '';
        $interests = ProfileInterests::publicEntries($profile);
        if ($interests !== []) {
            $lines[] = '## Interests';
            $lines[] = '';
            foreach ($interests as $entry) $lines[] = '- '.$this->markdownText($entry['name']);
            $lines[] = '';
        }
        $team = $this->teamEntries($profile);
        if ($team !== []) {
            $lines[] = '## Team';
            $lines[] = '';
            foreach ($team as $entry) {
                $name = $this->markdownText($entry['name']);
                $lines[] = '- '.(isset($entry['url']) ? '['.$name.']('.$entry['url'].')' : $name).($entry['position'] !== '' ? ' · '.$this->markdownText($entry['position']) : '');
            }
            $lines[] = '';
        }
        $proofs = PublicProfileProofs::summary($profile);
        if ($proofs !== '') {
            $lines[] = "## Confirmed connections\n";
            $lines[] = $this->markdownText($proofs);
            $lines[] = '';
        }
        $lines[] = 'Profile: '.($profile['url'] ?? '');
        $lines[] = 'Profile ID: '.($profile['id'] ?? '');
        return implode("\n", $lines)."\n";
    }

    /** @param array<string, mixed> $profile */
    public function vCard(array $profile): string
    {
        $profile = $this->safeOrganizationReferences($profile);
        $organization = ($profile['profileType'] ?? 'person') === 'organization';
        $lines = [
            'BEGIN:VCARD',
            'VERSION:4.0',
            'UID:'.$this->vc((string) ($profile['id'] ?? '')),
            'FN:'.$this->vc((string) ($profile['displayName'] ?? $profile['handle'] ?? '')),
            'KIND:'.($organization ? 'org' : 'individual'),
        ];
        if ($organization) {
            $lines[] = 'ORG:'.$this->vc((string) ($profile['legalName'] ?? $profile['displayName'] ?? ''));
        } else {
            if (($profile['firstName'] ?? '') !== '' || ($profile['lastName'] ?? '') !== '') {
                $lines[] = 'N:'.$this->vc((string) ($profile['lastName'] ?? '')).';'.$this->vc((string) ($profile['firstName'] ?? '')).';;;';
            }
            if (!empty($profile['nickname'])) $lines[] = 'NICKNAME:'.$this->vc($profile['nickname']);
            if (!empty($profile['jobTitle'])) $lines[] = 'TITLE:'.$this->vc($profile['jobTitle']);
            if (!empty($profile['organization'])) $lines[] = 'ORG:'.$this->vc($profile['organization']);
        }
        if (!empty($profile['url'])) $lines[] = 'URL:'.$this->vc($profile['url']);
        if (!$organization && !empty($profile['organizationProfile'])) $lines[] = 'URL;TYPE=work:'.$this->vc($profile['organizationProfile']['url']);
        if (!empty($profile['location'])) {
            $location = $profile['location'];
            $lines[] = 'ADR:;;'.$this->vc((string) ($location['street'] ?? '')).';'.$this->vc((string) ($location['city'] ?? '')).';'.$this->vc((string) ($location['region'] ?? '')).';'.$this->vc((string) ($location['postalCode'] ?? '')).';'.$this->vc((string) ($location['country'] ?? ''));
        }
        $team = $this->teamSummary($profile);
        $interests = implode(', ', array_column(ProfileInterests::publicEntries($profile), 'name'));
        $proofs = PublicProfileProofs::summary($profile);
        $note = implode("\n\n", array_filter([$profile['bio'] ?? '', $interests !== '' ? "Interests\n".$interests : '', $team !== '' ? "Team\n".$team : '', $proofs !== '' ? "Confirmed connections\n".$proofs : ''], static fn (string $value): bool => $value !== ''));
        if ($note !== '') $lines[] = 'NOTE:'.$this->vc($note);
        if ($team !== '') $lines[] = 'URL:'.$this->vc(($profile['url'] ?? '').'/team');
        foreach ($this->publicEmails($profile) as $email) {
            $type = match ($email['label']) { 'Work' => 'work', 'Private' => 'home', default => null };
            $lines[] = 'EMAIL'.($type ? ';TYPE='.$type : '').':'.$this->vc($email['address']);
        }
        foreach ((array) ($profile['phones'] ?? []) as $phone) {
            if (empty($phone['number'])) continue;
            $type = match ($phone['label'] ?? '') { 'Mobile' => 'cell', 'Work' => 'work', 'Home' => 'home', default => null };
            $lines[] = 'TEL;VALUE=text'.($type ? ';TYPE='.$type : '').':'.$this->vc($phone['number']);
        }
        // PHOTO is a URI value from the sanitized public snapshot. Preserve its
        // separators (including inline images), then apply normal line folding.
        if (!empty($profile['photo'])) $lines[] = 'PHOTO:'.$profile['photo'];
        foreach ((array) ($profile['links'] ?? []) as $link) if (!empty($link['url']) && $link['url'] !== ($profile['url'] ?? null)) $lines[] = 'URL:'.$this->vc($link['url']);
        foreach (['career', 'wallet', 'projects', 'publications', 'services'] as $extension) {
            if (!empty($profile['extensions'][$extension]['enabled'])) $lines[] = 'URL:'.$this->vc($profile['extensions'][$extension]['url'] ?? (($profile['url'] ?? '').'/'.$extension));
        }
        $lines[] = 'END:VCARD';
        return implode("\r\n", array_map($this->fold(...), $lines))."\r\n";
    }

    /** @param array<string, mixed> $profile @return array<string, mixed> */
    public function jsContactArray(array $profile): array
    {
        $profile = $this->safeOrganizationReferences($profile);
        $organization = ($profile['profileType'] ?? 'person') === 'organization';
        $card = [
            '@type' => 'Card',
            'version' => '2.0',
            'uid' => $profile['id'] ?? null,
            'kind' => $organization ? 'org' : 'individual',
            'name' => ['full' => $profile['displayName'] ?? ''],
        ];
        if (!$organization) {
            $components = [];
            if (($profile['firstName'] ?? '') !== '') $components[] = ['kind' => 'given', 'value' => $profile['firstName']];
            if (($profile['lastName'] ?? '') !== '') $components[] = ['kind' => 'surname', 'value' => $profile['lastName']];
            if ($components !== []) $card['name'] += ['components' => $components, 'isOrdered' => false];
            if (!empty($profile['nickname'])) $card['nicknames'] = ['nickname' => ['name' => $profile['nickname']]];
            if (!empty($profile['organization'])) $card['organizations'] = ['company' => ['name' => $profile['organization']]];
            if (!empty($profile['jobTitle'])) $card['titles'] = ['role' => ['name' => $profile['jobTitle']]];
        }
        if (!empty($profile['bio'])) $card['notes'] = ['bio' => ['note' => $profile['bio']]];
        $interests = implode(', ', array_column(ProfileInterests::publicEntries($profile), 'name'));
        if ($interests !== '') $card['notes']['interests'] = ['note' => $interests];
        $team = $this->teamSummary($profile);
        if ($team !== '') $card['notes']['team'] = ['note' => $team];
        $proofs = PublicProfileProofs::summary($profile);
        if ($proofs !== '') $card['notes']['proofs'] = ['note' => "Confirmed connections\n".$proofs];
        foreach ($this->publicEmails($profile) as $email) {
            $entry = ['address' => $email['address'], 'label' => $email['label']];
            $context = match ($email['label']) { 'Work' => 'work', 'Private' => 'private', default => null };
            if ($context !== null) $entry['contexts'] = [$context => true];
            $card['emails'][$email['id']] = $entry;
        }
        if (!empty($profile['phones'])) {
            $phones = [];
            foreach ($profile['phones'] as $index => $phone) if (!empty($phone['number'])) $phones[$phone['id'] ?? 'phone-'.($index + 1)] = ['number' => $phone['number'], 'label' => $phone['label'] ?? 'Other'];
            if ($phones !== []) $card['phones'] = $phones;
        }
        if (!empty($profile['location'])) {
            $location = $profile['location'];
            $address = ['full' => $this->addressText($location)];
            $components = [];
            foreach (['city' => 'locality', 'region' => 'region', 'postalCode' => 'postcode', 'country' => 'country'] as $key => $kind) {
                if (!empty($location[$key])) $components[] = ['kind' => $kind, 'value' => $location[$key]];
            }
            if ($components !== []) $address += ['components' => $components, 'isOrdered' => false];
            $card['addresses'] = ['address' => $address];
        }
        $links = ['profile' => ['uri' => $profile['url'] ?? '', 'label' => 'OpenProfile']];
        foreach ((array) ($profile['links'] ?? []) as $index => $link) if (!empty($link['url'])) $links[$link['id'] ?? 'link-'.($index + 1)] = ['uri' => $link['url'], 'label' => $link['label'] ?? 'Link'];
        foreach (['career' => 'Career', 'wallet' => 'Wallet', 'projects' => 'Projects', 'publications' => 'Publications', 'services' => 'Services'] as $key => $label) {
            if (!empty($profile['extensions'][$key]['enabled'])) $links[$key] = ['uri' => $profile['extensions'][$key]['url'] ?? (($profile['url'] ?? '').'/'.$key), 'label' => $label];
        }
        if ($team !== '') $links['team'] = ['uri' => ($profile['url'] ?? '').'/team', 'label' => 'Team'];
        if (!$organization && !empty($profile['organizationProfile'])) $links['company'] = ['uri' => $profile['organizationProfile']['url'], 'label' => $profile['organization'], 'contexts' => ['work' => true]];
        $card['links'] = $links;
        if (!empty($profile['photo'])) $card['media'] = ['photo' => ['kind' => 'photo', 'uri' => $profile['photo']]];
        return array_filter($card, static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /** @param array<string, mixed> $profile */
    public function jsContact(array $profile): string
    {
        $card = $this->jsContactArray($profile);
        // Numeric-looking IDs are valid map keys. PHP otherwise serializes a
        // contiguous 0,1,... key sequence as a JSON list instead of an ID map.
        if (isset($card['emails'])) $card['emails'] = (object) $card['emails'];
        return json_encode($card, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    /** Public-only references; no draft lookup or live republishing is performed. */
    private function safeOrganizationReferences(array $profile): array
    {
        $profile = ProfileInterests::cleanPayload($profile);
        $person = ($profile['profileType'] ?? 'person') === 'person';
        $reference = $profile['organizationProfile'] ?? null;
        unset($profile['organizationProfile']);
        if ($person && is_array($profile['visibility'] ?? null) && array_key_exists('organization', $profile['visibility']) && $profile['visibility']['organization'] !== true) unset($profile['organization']);
        if ($person && is_string($profile['organization'] ?? null) && trim($profile['organization']) !== '') {
            $reference = $this->organizationReference($reference, $profile);
            if ($reference !== null) $profile['organizationProfile'] = $reference;
        }
        if (is_array($profile['extensions']['career']['experience'] ?? null)) {
            $rows = [];
            foreach ($profile['extensions']['career']['experience'] as $entry) {
                if (!is_array($entry) || (array_key_exists('public', $entry) && $entry['public'] !== true)) continue;
                $reference = $entry['organizationProfile'] ?? null;
                unset($entry['organizationProfile']);
                if ($person && ($profile['extensions']['career']['enabled'] ?? false) === true && is_string($entry['organization'] ?? null) && trim($entry['organization']) !== '') {
                    $reference = $this->organizationReference($reference, $profile);
                    if ($reference !== null) $entry['organizationProfile'] = $reference;
                }
                $rows[] = $entry;
            }
            $profile['extensions']['career']['experience'] = $rows;
        }
        return $profile;
    }

    /** @return array{profileId:string,url:string}|null */
    private function organizationReference(mixed $value, array $profile): ?array
    {
        if (!is_array($value) || !is_string($value['profileId'] ?? null) || !preg_match('/^org_[A-Za-z0-9_-]{1,60}$/D', $value['profileId']) || !is_string($value['url'] ?? null)) return null;
        $profileUrl = is_string($profile['url'] ?? null) ? $profile['url'] : '';
        $base = substr($profileUrl, 0, (int) strrpos($profileUrl, '/'));
        $parts = parse_url($base);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true) || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return null;
        $url = $value['url'];
        if (!str_starts_with($url, $base.'/') || !preg_match('/^[a-z0-9][a-z0-9-]{1,28}[a-z0-9]$/D', substr($url, strlen($base) + 1))) return null;
        return ['profileId' => $value['profileId'], 'url' => $url];
    }

    private function organizationSchema(string $name, ?array $reference): array
    {
        return ['@type' => 'Organization', 'name' => $name] + ($reference !== null ? ['@id' => $reference['url'].'#identity', 'identifier' => $reference['profileId'], 'url' => $reference['url']] : []);
    }

    private function organizationMarkdown(string $name, ?array $reference): string
    {
        $name = $this->markdownText($name);
        return $reference !== null ? '['.$name.']('.$reference['url'].')' : $name;
    }

    /**
     * Public snapshots created before multiple addresses used only `email`.
     * A present list always wins, so a deleted list cannot revive that alias.
     *
     * @param array<string, mixed> $profile
     * @return list<array{id:string,address:string,label:string}>
     */
    private function publicEmails(array $profile): array
    {
        $rows = array_key_exists('emails', $profile)
            ? (is_array($profile['emails']) ? $profile['emails'] : [])
            : [['id' => 'email-primary', 'address' => $profile['email'] ?? '', 'label' => 'Work']];
        $out = [];
        $addresses = [];
        $ids = [];
        foreach (array_slice(array_values($rows), 0, 5) as $index => $row) {
            if (!is_array($row) || (array_key_exists('public', $row) && $row['public'] !== true)) continue;
            $address = is_string($row['address'] ?? null) ? mb_strtolower(trim($row['address'])) : '';
            if (!filter_var($address, FILTER_VALIDATE_EMAIL) || isset($addresses[$address])) continue;
            $addresses[$address] = true;
            $id = is_string($row['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $row['id']) ? $row['id'] : 'email-'.($index + 1);
            $suffix = 1;
            while (isset($ids[$id])) $id = 'email-'.($index + 1).'-'.++$suffix;
            $ids[$id] = true;
            $label = is_string($row['label'] ?? null) ? $row['label'] : 'Work';
            if ($label === 'Home') $label = 'Private';
            $out[] = ['id' => $id, 'address' => $address, 'label' => in_array($label, ['Work', 'Private', 'Other'], true) ? $label : 'Other'];
        }
        return $out;
    }

    /** @param array<string, mixed> $profile @return list<array<string, string>> */
    private function teamEntries(array $profile): array
    {
        if (($profile['profileType'] ?? 'person') !== 'organization' || ($profile['extensions']['team']['enabled'] ?? false) !== true) return [];
        $rows = $profile['extensions']['team']['items'] ?? [];
        if (!is_array($rows)) return [];
        $profileUrl = is_string($profile['url'] ?? null) ? $profile['url'] : '';
        $base = substr($profileUrl, 0, (int) strrpos($profileUrl, '/'));
        $baseParts = parse_url($base);
        $validBase = is_array($baseParts) && in_array($baseParts['scheme'] ?? '', ['https', 'http'], true) && isset($baseParts['host']) && !isset($baseParts['user']) && !isset($baseParts['pass']);
        $entries = $seen = [];
        $text = static function (mixed $value): string {
            if (!is_string($value)) return '';
            $value = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', $value) ?? '';
            $value = mb_substr(preg_replace('/[\r\n]+/u', ' ', $value) ?? '', 0, 160);
            $space = '\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';
            return preg_replace('/^['.$space.']+|['.$space.']+$/u', '', $value) ?? '';
        };
        foreach (array_slice(array_values($rows), 0, 50) as $index => $row) {
            if (!is_array($row) || (array_key_exists('public', $row) && $row['public'] !== true)) continue;
            $name = $text($row['name'] ?? null);
            if ($name === '') continue;
            $id = is_string($row['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $row['id']) && !in_array($row['id'], ['__proto__', 'constructor', 'prototype'], true) ? $row['id'] : 'team-'.($index + 1);
            while (isset($seen[$id])) $id .= '_';
            $seen[$id] = true;
            $entry = ['id' => $id, 'name' => $name, 'position' => $text($row['position'] ?? null)];
            $id = is_string($row['profileId'] ?? null) && preg_match('/^per_[A-Za-z0-9_-]{1,60}$/D', $row['profileId']) ? $row['profileId'] : '';
            $url = is_string($row['url'] ?? null) ? $row['url'] : '';
            if ($id !== '' && $validBase && str_starts_with($url, $base.'/') && preg_match('/^[a-z0-9][a-z0-9-]{1,28}[a-z0-9]$/D', substr($url, strlen($base) + 1))) {
                $entry += ['profileId' => $id, 'url' => $url];
            }
            $entries[] = $entry;
        }
        return $entries;
    }

    /** @param array<string, mixed> $profile */
    private function teamSummary(array $profile): string
    {
        return implode("\n", array_map(static fn (array $entry): string => $entry['name'].($entry['position'] !== '' ? ' — '.$entry['position'] : '').(isset($entry['url']) ? ' ('.$entry['url'].')' : ''), $this->teamEntries($profile)));
    }

    private function markdownText(string $value): string
    {
        return preg_replace('/([\\\\`*_{}\[\]<>#+.!|()~\-])/', '\\\\$1', $value) ?? '';
    }

    /** @param array<string, mixed> $location */
    private function addressText(array $location): string
    {
        if (empty($location['street']) && empty($location['postalCode'])) {
            return implode(', ', array_filter([$location['city'] ?? null, $location['region'] ?? null, $location['country'] ?? null]));
        }
        $parts = [];
        if (!empty($location['street'])) $parts[] = $location['street'];
        $city = trim(implode(' ', array_filter([$location['postalCode'] ?? null, $location['city'] ?? null])));
        if ($city !== '') $parts[] = $city;
        if (!empty($location['region'])) $parts[] = $location['region'];
        if (!empty($location['country'])) $parts[] = $location['country'];
        return implode("\n", $parts);
    }

    private function vc(string $value): string
    {
        return str_replace(["\\", "\r\n", "\r", "\n", ';', ','], ['\\\\', '\\n', '\\n', '\\n', '\\;', '\\,'], trim($value));
    }

    private function fold(string $line): string
    {
        if (strlen($line) <= 75) return $line;

        $parts = [];
        $first = true;
        while ($line !== '') {
            $limit = $first ? 75 : 74; // continuation lines start with one space
            $chunk = mb_strcut($line, 0, $limit, 'UTF-8');
            if ($chunk === '') break;
            $parts[] = ($first ? '' : ' ').$chunk;
            $line = substr($line, strlen($chunk));
            $first = false;
        }

        return implode("\r\n", $parts);
    }
}
