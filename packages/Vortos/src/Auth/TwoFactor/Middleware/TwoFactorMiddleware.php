<?php

declare(strict_types=1);

namespace Vortos\Auth\TwoFactor\Middleware;

use Vortos\Http\Attribute\AsMiddleware;
use Vortos\Http\Contract\MiddlewareInterface;
use Vortos\Http\JsonResponse;
use Vortos\Http\MiddlewareOrder;
use Vortos\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Vortos\Auth\Identity\CurrentUserProvider;
use Vortos\Auth\TwoFactor\Contract\TwoFactorVerifierInterface;

/**
 * Enforces #[Requires2FA]: on a controller class, for all its actions; on a method, for that action only.
 *
 * Runs at TWO_FACTOR (order 650) — after auth (700), before user rate limit (625).
 * Zero reflection — reads compile-time map.
 *
 * Returns 403 with challenge URL when 2FA not verified.
 */
#[AsMiddleware(order: MiddlewareOrder::TWO_FACTOR)]
final class TwoFactorMiddleware implements MiddlewareInterface
{
    /**
     * @param list<string> $protectedControllers Pre-built by TwoFactorCompilerPass: "Class" for a
     *                                          class-level attribute, "Class::method" for a method.
     */
    public function __construct(
        private CurrentUserProvider       $currentUser,
        private ?TwoFactorVerifierInterface $verifier,
        private array                     $protectedControllers,
    ) {}

    public function handle(Request $request, \Closure $next): Response
    {
        if (!$this->isProtected($request->attributes->get('_controller'))) {
            return $next($request);
        }

        if ($this->verifier === null) {
            return new JsonResponse(
                [
                    'error'   => '2FA Unavailable',
                    'message' => 'Two-factor verification service is not configured.',
                ],
                Response::HTTP_SERVICE_UNAVAILABLE,
            );
        }

        $identity = $this->currentUser->get();

        if (!$identity->isAuthenticated()) {
            return $next($request); // AuthMiddleware handles 401
        }

        if (!$this->verifier->isVerified($identity, $request)) {
            return new JsonResponse(
                [
                    'error'         => 'Two-Factor Authentication Required',
                    'message'       => 'This action requires 2FA verification.',
                    'challenge_url' => $this->verifier->getChallengeUrl($identity),
                ],
                Response::HTTP_FORBIDDEN,
            );
        }

        return $next($request);
    }

    private function isProtected(mixed $controller): bool
    {
        [$class, $method] = $this->controllerAction($controller);

        return $class !== null
            && (in_array($class, $this->protectedControllers, true)
                || in_array($class . '::' . $method, $this->protectedControllers, true));
    }

    /** @return array{0: ?string, 1: string} the controller's class and the method the route calls */
    private function controllerAction(mixed $controller): array
    {
        if (is_string($controller)) {
            $parts = explode('::', $controller, 2);

            return [$parts[0], $parts[1] ?? '__invoke'];
        }
        if (is_array($controller)) {
            return [is_object($controller[0]) ? get_class($controller[0]) : (string) $controller[0], (string) ($controller[1] ?? '__invoke')];
        }
        if (is_object($controller)) {
            return [get_class($controller), '__invoke'];
        }

        return [null, '__invoke'];
    }
}
