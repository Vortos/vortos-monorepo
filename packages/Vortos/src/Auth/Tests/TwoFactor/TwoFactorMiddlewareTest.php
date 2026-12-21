<?php
declare(strict_types=1);

namespace Vortos\Auth\Tests\TwoFactor;

use PHPUnit\Framework\TestCase;
use Vortos\Http\Request;
use Vortos\Http\Response;
use Vortos\Auth\Identity\CurrentUserProvider;
use Vortos\Auth\Identity\UserIdentity;
use Vortos\Auth\Identity\AnonymousIdentity;
use Vortos\Auth\TwoFactor\Contract\TwoFactorVerifierInterface;
use Vortos\Auth\TwoFactor\Middleware\TwoFactorMiddleware;
use Vortos\Cache\Adapter\ArrayAdapter;

final class TwoFactorMiddlewareTest extends TestCase
{
    private function makeProvider(bool $authenticated = true): CurrentUserProvider
    {
        $adapter = new ArrayAdapter();
        $identity = $authenticated ? new UserIdentity('user-1', []) : new AnonymousIdentity();
        $adapter->set('auth:identity', $identity);
        return new CurrentUserProvider($adapter);
    }

    private function makeRequest(string $controller): Request
    {
        $request = Request::create('/test');
        $request->attributes->set('_controller', $controller);
        return $request;
    }

    private function next(): \Closure
    {
        return fn(Request $r) => new Response('ok', 200);
    }

    public function test_returns_503_when_no_verifier_and_route_is_protected(): void
    {
        $middleware = new TwoFactorMiddleware($this->makeProvider(), null, ['App\TestCtrl']);
        $response = $middleware->handle($this->makeRequest('App\TestCtrl'), $this->next());
        $this->assertSame(503, $response->getStatusCode());
    }

    public function test_passes_through_when_no_verifier_and_route_is_not_protected(): void
    {
        $middleware = new TwoFactorMiddleware($this->makeProvider(), null, ['App\OtherCtrl']);
        $response = $middleware->handle($this->makeRequest('App\TestCtrl'), $this->next());
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_allows_when_controller_not_protected(): void
    {
        $verifier = $this->createMock(TwoFactorVerifierInterface::class);
        $verifier->expects($this->never())->method('isVerified');

        $middleware = new TwoFactorMiddleware($this->makeProvider(), $verifier, []);
        $response = $middleware->handle($this->makeRequest('App\TestCtrl'), $this->next());
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_allows_when_2fa_verified(): void
    {
        $verifier = $this->createMock(TwoFactorVerifierInterface::class);
        $verifier->method('isVerified')->willReturn(true);

        $middleware = new TwoFactorMiddleware($this->makeProvider(), $verifier, ['App\TestCtrl']);
        $response = $middleware->handle($this->makeRequest('App\TestCtrl'), $this->next());
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_denies_with_403_when_2fa_not_verified(): void
    {
        $verifier = $this->createMock(TwoFactorVerifierInterface::class);
        $verifier->method('isVerified')->willReturn(false);
        $verifier->method('getChallengeUrl')->willReturn('/auth/2fa/challenge');

        $middleware = new TwoFactorMiddleware($this->makeProvider(), $verifier, ['App\TestCtrl']);
        $response = $middleware->handle($this->makeRequest('App\TestCtrl'), $this->next());
        $this->assertSame(403, $response->getStatusCode());
    }

    public function test_response_contains_challenge_url(): void
    {
        $verifier = $this->createMock(TwoFactorVerifierInterface::class);
        $verifier->method('isVerified')->willReturn(false);
        $verifier->method('getChallengeUrl')->willReturn('/auth/2fa/challenge');

        $middleware = new TwoFactorMiddleware($this->makeProvider(), $verifier, ['App\TestCtrl']);
        $response = $middleware->handle($this->makeRequest('App\TestCtrl'), $this->next());
        $body = json_decode($response->getContent(), true);
        $this->assertSame('/auth/2fa/challenge', $body['challenge_url']);
    }

    public function test_passes_through_for_anonymous_users(): void
    {
        $verifier = $this->createMock(TwoFactorVerifierInterface::class);
        $verifier->expects($this->never())->method('isVerified');

        $middleware = new TwoFactorMiddleware($this->makeProvider(false), $verifier, ['App\TestCtrl']);
        $response = $middleware->handle($this->makeRequest('App\TestCtrl'), $this->next());
        // AuthMiddleware handles 401 — 2FA just lets it through
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_a_method_level_requirement_guards_that_action_and_not_its_siblings(): void
    {
        $verifier = $this->createMock(TwoFactorVerifierInterface::class);
        $verifier->method('isVerified')->willReturn(false);
        $verifier->method('getChallengeUrl')->willReturn('/auth/2fa/challenge');

        $middleware = new TwoFactorMiddleware($this->makeProvider(), $verifier, ['App\Accounts::delete']);

        $this->assertSame(403, $middleware->handle($this->makeRequest('App\Accounts::delete'), $this->next())->getStatusCode());
        $this->assertSame(200, $middleware->handle($this->makeRequest('App\Accounts::find'), $this->next())->getStatusCode());
        $this->assertSame(200, $middleware->handle($this->makeRequest('App\Accounts'), $this->next())->getStatusCode());
    }

    public function test_an_invokable_controller_guarded_on_its_invoke_method_is_guarded(): void
    {
        $verifier = $this->createMock(TwoFactorVerifierInterface::class);
        $verifier->method('isVerified')->willReturn(false);
        $verifier->method('getChallengeUrl')->willReturn('/auth/2fa/challenge');

        $middleware = new TwoFactorMiddleware($this->makeProvider(), $verifier, ['App\Delete::__invoke']);

        $this->assertSame(403, $middleware->handle($this->makeRequest('App\Delete'), $this->next())->getStatusCode());
        $this->assertSame(403, $middleware->handle($this->makeRequest('App\Delete::__invoke'), $this->next())->getStatusCode());
    }

    public function test_a_class_level_requirement_guards_every_action(): void
    {
        $verifier = $this->createMock(TwoFactorVerifierInterface::class);
        $verifier->method('isVerified')->willReturn(false);
        $verifier->method('getChallengeUrl')->willReturn('/auth/2fa/challenge');

        $middleware = new TwoFactorMiddleware($this->makeProvider(), $verifier, ['App\Accounts']);

        $this->assertSame(403, $middleware->handle($this->makeRequest('App\Accounts::find'), $this->next())->getStatusCode());
    }
}
