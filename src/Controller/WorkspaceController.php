<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\User;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Form\Model\OrganizationData;
use App\Form\Model\PersonalProfileData;
use App\Form\OrganizationType;
use App\Form\PersonalProfileType;
use App\Repository\ProfileRepository;
use App\Service\HandlePolicy;
use App\Service\AccountRequestLimiter;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileIdGenerator;
use App\Service\ProfileResolver;
use App\Service\ProfileLimits;
use App\Service\ProfileSharing;
use App\Service\ProfileTeamDirectory;
use App\Service\ProfileQrCode;
use App\Service\WalletPassConfig;
use App\Service\WalletPassData;
use App\Service\WorkspaceBootstrapBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class WorkspaceController extends AbstractController
{
    #[Route('/app', name: 'app_workspace_home', methods: ['GET'])]
    public function home(ProfileRepository $profiles): Response
    {
        $user = $this->requireUser();
        return $profiles->findForUser($user) === []
            ? $this->redirectToRoute('app_personal_profile_new')
            : $this->redirectToRoute('app_editor');
    }

    #[Route('/editor', name: 'app_editor', methods: ['GET'])]
    public function editor(Request $request, ProfileResolver $resolver, WorkspaceBootstrapBuilder $bootstrap): Response
    {
        $query = $request->query->all();
        if (($query['section'] ?? null) === 'appearance') {
            $profile = $resolver->resolve($this->requireUser(), $request);
            return $this->redirectToRoute('app_profile_id', ['section' => 'appearance', 'profile' => $profile->getPublicId()]);
        }
        return $this->workspace('workspace/editor.html.twig', $request, $resolver, $bootstrap);
    }

    #[Route('/formats', name: 'app_formats', methods: ['GET'])]
    public function formats(Request $request, ProfileResolver $resolver, WorkspaceBootstrapBuilder $bootstrap): Response
    {
        $source = $request->query->get('source') === 'published' ? 'published' : 'draft';
        if ($request->query->get('format') === 'signature') {
            $profile = $resolver->resolve($this->requireUser(), $request);
            return $this->redirectToRoute('app_sharing', [
                'tab' => 'signature',
                'profile' => $profile->getPublicId(),
                ...($source === 'published' ? ['source' => $source] : []),
            ]);
        }
        return $this->workspace('workspace/formats.html.twig', $request, $resolver, $bootstrap, source: $source);
    }

    #[Route('/app/sharing', name: 'app_sharing', methods: ['GET'])]
    public function sharing(Request $request, ProfileResolver $resolver, WorkspaceBootstrapBuilder $bootstrap, ProfileSharing $sharing, WalletPassConfig $walletConfig, WalletPassData $walletData, ProfileQrCode $qr): Response
    {
        $user = $this->requireUser();
        $profile = $resolver->resolve($user, $request);
        $query = $request->query->all();
        $walletProviders = $walletConfig->status();
        $walletAvailable = $walletProviders['apple'] || $walletProviders['google'];
        $tabs = ['badges', 'card', 'signature'];
        if ($walletAvailable) $tabs[] = 'wallet-pass';
        $tab = in_array($query['tab'] ?? null, $tabs, true) ? $query['tab'] : 'badges';
        $walletCard = $tab === 'wallet-pass' ? $walletData->forProfile($profile) : null;
        $theme = ProfileSharing::theme(is_string($query['theme'] ?? null) ? $query['theme'] : 'light');
        $source = ($query['source'] ?? null) === 'published' ? 'published' : 'draft';
        return $this->render('workspace/sharing.html.twig', [
            'profile' => $profile, 'bootstrap' => $bootstrap->build($user, $profile, $source),
            'tab' => $tab, 'theme' => $theme, 'source' => $source,
            'isPublished' => $profile->isPublished(),
            'profileUrl' => $sharing->profileUrl($profile),
            'badge' => $sharing->badge($profile, $theme),
            'embedUrl' => $sharing->embedUrl($profile, $theme),
            'embedCode' => $sharing->embedCode($profile, $theme),
            'widgetScriptUrl' => $sharing->widgetScriptUrl(),
            'walletAvailable' => $walletAvailable, 'walletProviders' => $walletProviders,
            'walletCard' => $walletCard,
            'walletQr' => $walletCard !== null ? 'data:image/svg+xml;base64,'.base64_encode($qr->svg($profile, permanent: true)) : null,
        ]);
    }

    #[Route('/verification', name: 'app_verification', methods: ['GET'])]
    public function verification(Request $request, ProfileResolver $resolver, WorkspaceBootstrapBuilder $bootstrap): Response
    {
        return $this->workspace('workspace/verification.html.twig', $request, $resolver, $bootstrap);
    }

    #[Route('/profile-id', name: 'app_profile_id', methods: ['GET'])]
    public function profileId(Request $request, ProfileResolver $resolver, WorkspaceBootstrapBuilder $bootstrap): Response
    {
        return $this->workspace('workspace/profile-id.html.twig', $request, $resolver, $bootstrap, extra: ['identitySection' => self::identitySection($request->query->all()['section'] ?? null)]);
    }

    #[Route('/app/profile-id/sitemap', name: 'app_profile_sitemap', methods: ['POST'])]
    public function sitemapPreference(Request $request, ProfileResolver $resolver, EntityManagerInterface $em): Response
    {
        $profile = $resolver->resolve($this->requireUser(), $request);
        if (!$this->isCsrfTokenValid('sitemap_'.$profile->getPublicId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid request token. Reload the page.');
        }

        $profile->setSitemapOptIn($request->request->getString('sitemap_opt_in') === '1');
        $em->flush();
        $this->addFlash('sitemap_saved', 'Search engine preference saved.');
        return $this->redirectToRoute('app_profile_id', [
            'section' => 'manage-profile', 'profile' => $profile->getPublicId(), '_fragment' => 'search-visibility',
        ], Response::HTTP_SEE_OTHER);
    }

    #[Route('/settings', name: 'app_profile_settings', methods: ['GET'])]
    public function settings(Request $request): Response
    {
        $query = $request->query->all();
        $params = ['section' => self::identitySection($query['section'] ?? null, 'legal-notice')];
        if (is_string($query['profile'] ?? null) && $query['profile'] !== '') $params['profile'] = $query['profile'];
        return $this->redirectToRoute('app_profile_id', $params);
    }

    private static function identitySection(mixed $section, string $fallback = 'address'): string
    {
        return match ($section) {
            'address' => 'address',
            'appearance' => 'appearance',
            'portability' => 'portability',
            'profile', 'legal-notice' => 'legal-notice',
            'delete', 'manage-profile' => 'manage-profile',
            default => $fallback,
        };
    }

    #[Route('/card', name: 'app_card_preview', defaults: ['section' => 'card'], methods: ['GET'])]
    #[Route('/career', name: 'app_career_preview', defaults: ['section' => 'career'], methods: ['GET'])]
    #[Route('/wallet', name: 'app_wallet_preview', defaults: ['section' => 'wallet'], methods: ['GET'])]
    #[Route('/projects', name: 'app_projects_preview', defaults: ['section' => 'projects'], methods: ['GET'])]
    #[Route('/publications', name: 'app_publications_preview', defaults: ['section' => 'publications'], methods: ['GET'])]
    #[Route('/app/services', name: 'app_services_preview', defaults: ['section' => 'services'], methods: ['GET'], priority: 50)]
    #[Route('/app/team', name: 'app_team_preview', defaults: ['section' => 'team'], methods: ['GET'], priority: 50)]
    #[Route('/imprint', name: 'app_profile_imprint_preview', defaults: ['section' => 'imprint'], methods: ['GET'])]
    public function publishedPreview(string $section, Request $request, ProfileResolver $resolver, WorkspaceBootstrapBuilder $bootstrap, ProfileTeamDirectory $teams): Response
    {
        $user = $this->requireUser();
        $profile = $resolver->resolve($user, $request);
        if ($section === 'team' && !$profile->isOrganization()) {
            throw $this->createNotFoundException('Team pages are only available for organizations.');
        }

        // Resolve membership before redirecting and keep only the selected profile.
        if ($request->query->get('source') === 'draft') {
            $params = ['profile' => $profile->getPublicId()];
            if ($section === 'imprint') {
                return $this->redirectToRoute('app_profile_id', $params + ['section' => 'legal-notice']);
            }
            if ($section !== 'card') {
                $params += ['section' => 'extensions', 'extension' => $section];
            }
            return $this->redirectToRoute('app_editor', $params);
        }

        $state = $bootstrap->build($user, $profile, 'published');
        if ($section === 'team') {
            $state['teamPhotos'] = $teams->photoUrls($profile->getPublishedData()['extensions']['team']['items'] ?? []);
        }
        return $this->render('workspace/'.$section.'.html.twig', ['profile' => $profile, 'bootstrap' => $state]);
    }

    #[Route('/profile-new', name: 'app_personal_profile_new', methods: ['GET', 'POST'])]
    public function newPersonalProfile(
        Request $request,
        EntityManagerInterface $em,
        ProfileRepository $profiles,
        ProfileIdGenerator $ids,
        ProfileDraftFactory $drafts,
        HandlePolicy $handles,
        AccountRequestLimiter $limiter,
        ProfileLimits $limits,
    ): Response {
        $user = $this->requireUser();
        foreach ($profiles->findForUser($user) as $existing) {
            if ($existing->getType() === ProfileType::Person) {
                return $this->redirectToRoute('app_editor');
            }
        }

        $data = new PersonalProfileData();
        $form = $this->createForm(PersonalProfileType::class, $data);
        $form->handleRequest($request);
        if ($form->isSubmitted()) {
            if (($error = $handles->error($data->handle)) !== null) $form->get('handle')->addError(new FormError($error));
            if (!$profiles->isHandleAvailable($data->handle)) $form->get('handle')->addError(new FormError('This OpenProfile address is already in use.'));
        }
        if ($form->isSubmitted() && $form->isValid()) {
            $limiter->profileCreation($request, $user);
            $limits->assertCanCreate($user);
            $handle = $handles->normalize($data->handle);
            $name = trim($data->firstName.' '.$data->lastName);
            $profile = new Profile($ids->generate(ProfileType::Person), ProfileType::Person, $handle);
            $draft = $drafts->create(ProfileType::Person, $handle, $name);
            // These are already separate form fields. Re-splitting a surname-
            // only entry would incorrectly turn it into a first name.
            $draft['firstName'] = trim($data->firstName);
            $draft['lastName'] = trim($data->lastName);
            $profile->setDraftData($draft);
            $membership = new ProfileMembership($user, $profile, MembershipRole::Owner);
            $em->persist($profile);
            $em->persist($membership);
            $em->flush();
            return $this->redirectToRoute('app_editor');
        }

        return $this->render('workspace/profile-new.html.twig', ['form' => $form]);
    }

    #[Route('/organization-new', name: 'app_organization_new', methods: ['GET', 'POST'])]
    public function newOrganization(
        Request $request,
        EntityManagerInterface $em,
        ProfileRepository $profiles,
        ProfileIdGenerator $ids,
        ProfileDraftFactory $drafts,
        HandlePolicy $handles,
        AccountRequestLimiter $limiter,
        ProfileLimits $limits,
    ): Response {
        $user = $this->requireUser();
        $data = new OrganizationData();
        $form = $this->createForm(OrganizationType::class, $data);
        $form->handleRequest($request);
        if ($form->isSubmitted()) {
            if (($error = $handles->error($data->handle)) !== null) $form->get('handle')->addError(new FormError($error));
            if (!$profiles->isHandleAvailable($data->handle)) $form->get('handle')->addError(new FormError('This OpenProfile address is already in use.'));
        }
        if ($form->isSubmitted() && $form->isValid()) {
            $limiter->profileCreation($request, $user);
            $limits->assertCanCreate($user);
            $profile = new Profile($ids->generate(ProfileType::Organization), ProfileType::Organization, $handles->normalize($data->handle));
            $profile->setDraftData($drafts->create(ProfileType::Organization, $profile->getHandle(), $data->name));
            $membership = new ProfileMembership($user, $profile, MembershipRole::Owner);
            $em->persist($profile);
            $em->persist($membership);
            $em->flush();
            return $this->redirectToRoute('app_editor', ['profile' => $profile->getPublicId()]);
        }
        return $this->render('workspace/organization-new.html.twig', ['form' => $form]);
    }

    private function workspace(string $template, Request $request, ProfileResolver $resolver, WorkspaceBootstrapBuilder $bootstrap, array $extra = [], string $source = 'draft'): Response
    {
        $user = $this->requireUser();
        $profile = $resolver->resolve($user, $request);
        return $this->render($template, [
            'profile' => $profile,
            'bootstrap' => $bootstrap->build($user, $profile, $source),
            ...$extra,
        ]);
    }

    private function requireUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) throw $this->createAccessDeniedException();
        return $user;
    }
}
