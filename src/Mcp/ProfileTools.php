<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Repository\ProfileRepository;
use App\Service\ProfileFormatter;
use App\Service\ProfileSharing;
use App\Service\PublicProfilePayload;

/** All tool calls use the same publication and proof projection as the public JSON export. */
final class ProfileTools
{
    public const CATALOG = [
        'get_profile' => ['Get profile', 'Read the complete published public profile. Includes identity, contact details, public extensions and valid proofs when available.'],
        'get_contact' => ['Get contact', 'Read published contact details, name, job title, organization, photo, location and links.'],
        'get_expertise' => ['Get expertise', 'Read published expertise, industry, Career skills and personal interests when available.'],
        'get_experience' => ['Get experience', 'Read the published Career, including work history, education, skills, certifications and awards.'],
        'get_projects' => ['Get projects', 'Read published projects and publications when available.'],
        'get_services' => ['Get services', 'Read published services and price information when available.'],
        'get_team' => ['Get team', 'Read the published team of an organization. Returns an empty list if no public team is available.'],
        'get_verifications' => ['Get verifications', 'Read currently valid public verification evidence. Account control is not proof of legal identity.'],
        'get_profile_formats' => ['Get profile formats', 'Read the current profile URL and permanent data URLs for JSON, JSON-LD, Markdown, vCard, JSContact and QR code.'],
    ];

    public function __construct(private readonly ProfileRepository $profiles, private readonly PublicProfilePayload $payloads,
        private readonly ProfileFormatter $formatter, private readonly ProfileSharing $sharing, private readonly string $baseUrl) {}

    /** @return list<array<string,mixed>> */
    public static function definitions(): array
    {
        $definitions = [];
        foreach (self::CATALOG as $name => [$title, $description]) {
            $definitions[] = [
                'name'=>$name, 'title'=>$title, 'description'=>$description.' Supply one known username, permanent ID or URL on this OpenProfile instance. No search or private data.',
                'inputSchema'=>['type'=>'object','properties'=>['reference'=>['type'=>'string','minLength'=>1,'maxLength'=>512,'description'=>'Known username, permanent profile ID or URL on this instance.']], 'required'=>['reference'], 'additionalProperties'=>false],
                'outputSchema'=>['type'=>'object','additionalProperties'=>true],
                'annotations'=>['readOnlyHint'=>true,'destructiveHint'=>false,'idempotentHint'=>true,'openWorldHint'=>true],
            ];
        }
        return $definitions;
    }

    /** @return array<string,mixed>|null Null is deliberately identical for missing/deleted/unpublished. */
    public function read(string $name, string $reference): ?array
    {
        $identifier = ProfileReference::parse($reference, $this->baseUrl);
        if ($identifier === null) throw new \InvalidArgumentException('Use one valid username, profile ID or profile URL on this OpenProfile instance.');
        $profile = $identifier['kind'] === 'id'
            ? $this->profiles->findPublishedByPublicId($identifier['value'])
            : $this->profiles->findPublishedByCurrentOrPreviousHandle($identifier['value']);
        if ($profile === null || !$profile->isPublished()) return null;
        $payload = $this->payloads->forProfile($profile);
        if ($payload === null) return null;
        // Apply the same reference and proof filters as the public JSON export.
        $data = json_decode($this->formatter->json($payload), true, 64, JSON_THROW_ON_ERROR);
        // Do not inject a multi-megabyte inline photo into model context.
        // The anonymous photo endpoint is independently publication-gated.
        if (is_string($data['photo'] ?? null) && str_starts_with($data['photo'], 'data:')) {
            if ($this->sharing->publishedPhoto($profile) !== null) {
                $data['photo'] = rtrim($this->baseUrl, '/').'/id/'.rawurlencode($profile->getPublicId()).'/embed/photo';
            } else unset($data['photo']);
        }
        return self::project($name, $data, $this->baseUrl);
    }

    /** Operates on a formatted publication only. @return array<string,mixed> */
    public static function project(string $name, array $data, string $baseUrl): array
    {
        $identity = array_intersect_key($data, array_flip(['id','handle','url','profileType','displayName','updatedAt']));
        $extension = static fn(string $key): array => ($data['extensions'][$key]['enabled'] ?? false) === true ? $data['extensions'][$key] : [];
        $base = rtrim($baseUrl, '/').'/id/'.rawurlencode((string) $data['id']);
        $formats = ['json'=>$base.'.json','jsonld'=>$base.'.jsonld','markdown'=>$base.'.md','vcard'=>$base.'.vcf','jscontact'=>$base.'.jscontact.json','qr'=>$base.'.qr'];
        if (!empty($data['pgp']['armored']) || !empty($data['pgp']['key'])) $formats['pgp'] = $data['url'].'.asc';
        return match ($name) {
            'get_profile' => $data,
            'get_contact' => $identity + array_intersect_key($data, array_flip(['firstName','lastName','name','nickname','legalName','jobTitle','organization','organizationProfile','tagline','photo','location','emails','email','phones','links'])),
            'get_expertise' => $identity + array_intersect_key($data, array_flip(['expertise','industry','jobTitle','organization','tagline'])) + ['skills'=>$extension('career')['skills'] ?? [],'interests'=>$extension('interests')['items'] ?? []],
            'get_experience' => $identity + ['experience'=>$extension('career')['experience'] ?? [],'education'=>$extension('career')['education'] ?? [],'skills'=>$extension('career')['skills'] ?? [],'certifications'=>$extension('career')['certifications'] ?? [],'awards'=>$extension('career')['awards'] ?? []],
            'get_projects' => $identity + ['projects'=>$extension('projects')['items'] ?? [],'publications'=>$extension('publications')['items'] ?? []],
            'get_services' => $identity + ['services'=>$extension('services')['items'] ?? []],
            'get_team' => $identity + ['team'=>($data['profileType'] ?? '') === 'organization' ? ($extension('team')['items'] ?? []) : []],
            'get_verifications' => $identity + ['proofs'=>$data['proofs'] ?? []],
            'get_profile_formats' => $identity + ['formats'=>$formats],
            default => throw new \LogicException('Unknown profile tool.'),
        };
    }
}
