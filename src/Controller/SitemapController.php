<?php

declare(strict_types=1);

namespace App\Controller;

use App\Enum\ProfileType;
use App\Repository\ProfileRepository;
use App\Repository\SiteSettingsRepository;
use App\Service\PublicOutputCache;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SitemapController extends AbstractController
{
    // At most eight URLs per profile.
    private const PROFILES_PER_FILE = 5000;
    private const EXTENSIONS = ['career', 'projects', 'publications', 'services', 'wallet', 'team'];

    #[Route('/robots.txt', name: 'public_robots', methods: ['GET'])]
    public function robots(string $baseUrl): Response
    {
        $rules = file_get_contents(dirname(__DIR__, 2).'/resources/robots.txt');
        return new Response(rtrim($rules)."\n\nSitemap: ".rtrim($baseUrl, '/')."/sitemap.xml\n", headers: [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }

    #[Route('/sitemap.xml', name: 'public_sitemap', methods: ['GET'])]
    #[Route('/sitemap-{page}.xml', name: 'public_sitemap_page', requirements: ['page' => '[1-9][0-9]{0,5}'], methods: ['GET'])]
    public function sitemap(
        ProfileRepository $profiles,
        SiteSettingsRepository $settings,
        PublicOutputCache $cache,
        string $baseUrl,
        ?int $page = null,
    ): Response
    {
        $base = rtrim($baseUrl, '/');
        $revision = $settings->sitemapRevision();
        $build = fn () => $this->xml($profiles, $base, $page);
        $body = $revision === null ? $build() : $cache->remember('sitemap', [
            $revision, $page, $this->generateUrl('public_sitemap'), self::EXTENSIONS,
        ], $build);

        return new Response($body, headers: [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function xml(ProfileRepository $profiles, string $base, ?int $page): string
    {
        $pages = max(1, (int) ceil($profiles->countSitemapProfiles() / self::PROFILES_PER_FILE));
        if ($page !== null && ($page > $pages || $pages === 1)) throw $this->createNotFoundException();
        $index = $pages > 1 && $page === null;

        $xml = new \XMLWriter();
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->setIndent(true);
        $xml->startElementNS(null, $index ? 'sitemapindex' : 'urlset', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        if ($index) {
            for ($i = 1; $i <= $pages; ++$i) {
                $xml->startElement('sitemap');
                $xml->writeElement('loc', $base.$this->generateUrl('public_sitemap_page', ['page' => $i]));
                $xml->endElement();
            }
        } else {
            $page ??= 1;
            foreach ($profiles->sitemapProfiles(($page - 1) * self::PROFILES_PER_FILE, self::PROFILES_PER_FILE) as $profile) {
                $url = $base.'/'.rawurlencode($profile['handle']);
                $snapshot = $profile['publishedData'];
                $modified = $profile['publishedAt'];
                $this->url($xml, $url, $modified);
                foreach (self::EXTENSIONS as $key) {
                    if ($key === 'team' && $profile['type'] !== ProfileType::Organization) continue;
                    if (!empty($snapshot['extensions'][$key]['enabled'])) $this->url($xml, $url.'/'.$key, $modified);
                }
                if (!empty($snapshot['legalNotice']['text'])) $this->url($xml, $url.'/imprint', $modified);
            }
        }
        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    private function url(\XMLWriter $xml, string $url, ?\DateTimeImmutable $modified = null): void
    {
        $xml->startElement('url');
        $xml->writeElement('loc', $url);
        if ($modified !== null) $xml->writeElement('lastmod', $modified->format(DATE_ATOM));
        $xml->endElement();
    }
}
