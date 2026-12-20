<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Permanent compatibility links; canonical page routes never contain .html. */
final class LegacyPageController
{
    private const WORKSPACE_PAGES = 'editor|formats|verification|profile-id|settings|account|organization-new|profile-new|card|career|wallet|projects|publications|imprint';

    private const ROUTES = [
        'index' => 'app_home',
        'register' => 'app_register',
        'editor' => 'app_editor',
        'formats' => 'app_formats',
        'verification' => 'app_verification',
        'profile-id' => 'app_profile_id',
        'settings' => 'app_profile_settings',
        'account' => 'app_account',
        'organization-new' => 'app_organization_new',
        'profile-new' => 'app_personal_profile_new',
        'card' => 'app_card_preview',
        'career' => 'app_career_preview',
        'wallet' => 'app_wallet_preview',
        'projects' => 'app_projects_preview',
        'publications' => 'app_publications_preview',
        'imprint' => 'app_profile_imprint_preview',
    ];

    #[Route('/index.html', name: 'app_home_legacy', defaults: ['page' => 'index'], methods: ['GET'])]
    #[Route('/register.html', name: 'app_register_legacy', defaults: ['page' => 'register'], methods: ['GET', 'POST'])]
    #[Route('/{page}.html', name: 'app_workspace_legacy', requirements: ['page' => self::WORKSPACE_PAGES], methods: ['GET'])]
    #[Route('/{page}.html', name: 'app_workspace_form_legacy', requirements: ['page' => 'account|organization-new|profile-new'], methods: ['POST'])]
    public function page(string $page, Request $request, UrlGeneratorInterface $urls): RedirectResponse
    {
        return $this->redirect($request, $urls->generate(self::ROUTES[$page]));
    }

    private function redirect(Request $request, string $location): RedirectResponse
    {
        // Keep the raw query, including repeated keys and organization/source
        // selectors. Query keys cannot override the fixed route destination.
        $query = (string) $request->server->get('QUERY_STRING', '');
        if ($query !== '') $location .= '?'.$query;

        // Preserve form methods and bodies for validation at the canonical endpoint.
        return new RedirectResponse($location, $request->isMethodSafe()
            ? Response::HTTP_MOVED_PERMANENTLY
            : Response::HTTP_PERMANENTLY_REDIRECT);
    }
}
