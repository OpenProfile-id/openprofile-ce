<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Profile;
use App\Enum\ProfileType;
use App\Service\ProfileAddressRedirector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class ProfileAddressRedirectorTest extends TestCase
{
    #[DataProvider('publicRoutes')]
    public function testOldAddressesRedirectDirectlyToLatestWithSuffixAndQuery(string $routeName, string $path, array $extra, string $expected): void
    {
        $routes = new RouteCollection();
        $routes->add($routeName, new Route($path));
        $urls = new UrlGenerator($routes, new RequestContext());
        $request = Request::create('/first-name?ref=shared&handle=attacker&format=wrong');
        $request->attributes->set('_route', $routeName);
        $request->attributes->set('_route_params', ['handle' => 'first-name'] + $extra);
        $stack = new RequestStack();
        $stack->push($request);
        $profile = new Profile('per_redirect', ProfileType::Person, 'first-name');
        $profile->setHandle('second-name')->setHandle('latest-name');

        $response = (new ProfileAddressRedirector($stack, $urls))->redirect($profile, 'first-name');

        self::assertNotNull($response);
        self::assertSame(301, $response->getStatusCode());
        self::assertStringStartsWith($expected.'?ref=shared', $response->getTargetUrl());
        self::assertStringNotContainsString('attacker', $response->getTargetUrl());
        self::assertStringNotContainsString('second-name', $response->getTargetUrl());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public static function publicRoutes(): iterable
    {
        yield 'profile' => ['public_profile', '/{handle}', [], '/latest-name'];
        foreach (['career', 'wallet', 'projects', 'publications', 'services', 'imprint'] as $extension) {
            yield $extension => ['public_profile_'.$extension, '/{handle}/'.$extension, [], '/latest-name/'.$extension];
        }
        foreach (['json', 'jsonld', 'md', 'vcf'] as $format) {
            yield $format => ['public_profile_format', '/{handle}.{format}', ['format' => $format], '/latest-name.'.$format];
        }
        yield 'JSContact' => ['public_profile_jscontact', '/{handle}.jscontact.json', [], '/latest-name.jscontact.json'];
        yield 'PGP' => ['public_profile_pgp', '/{handle}.asc', [], '/latest-name.asc'];
    }

    public function testCanonicalAddressIsServedWithoutAnotherRedirect(): void
    {
        $profile = new Profile('per_redirect', ProfileType::Person, 'current-name');
        $urls = new UrlGenerator(new RouteCollection(), new RequestContext());
        $redirector = new ProfileAddressRedirector(new RequestStack(), $urls);

        self::assertNull($redirector->redirect($profile, 'current-name'));
    }
}
