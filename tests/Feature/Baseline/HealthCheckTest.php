<?php

namespace Tests\Feature\Baseline;

use Illuminate\Routing\Route as RoutingRoute;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\RouteInventory;
use Tests\TestCase;

/**
 * Task 4: GET /up, which the Docker health checks call, is a plain-text answer that loads
 * nothing from another origin (NFR-10; the framework page loaded cdn.jsdelivr.net and
 * fonts.bunny.net) and starts no session.
 */
final class HealthCheckTest extends TestCase
{
    #[Group('req-nfr10')]
    public function test_nfr10_up_is_plain_text_ok_with_no_external_resources(): void
    {
        config(['app.debug' => false]);

        $response = $this->get('/up');

        $response->assertOk();
        $response->assertContent('OK');
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertStringNotContainsString('http', (string) $response->getContent());

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $this->assertTrue($response->headers->has('Content-Security-Policy'));
    }

    #[Group('req-nfr10')]
    public function test_nfr10_up_starts_no_session_and_needs_no_sign_in(): void
    {
        $response = $this->get('/up')->assertOk();

        $this->assertSame([], $response->headers->getCookies(), 'No session or XSRF cookie per probe.');

        $route = RouteInventory::routes()->first(fn (RoutingRoute $route) => $route->uri() === 'up');

        $this->assertNotNull($route);
        $this->assertSame('health', $route->getName());
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertSame([], RouteInventory::declaredMiddleware($route), 'Outside the web group, like the framework health route.');
        $this->assertFalse(RouteInventory::authenticated()->contains($route));
    }
}
