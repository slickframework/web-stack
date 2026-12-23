<?php

/**
 * This file is part of php-scaffold
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Slick\WebStack\Infrastructure\Http;

use Slick\WebStack\Domain\Security\AuthorizationCheckerInterface;
use Slick\WebStack\Domain\Security\Exception\UserNotFoundException;
use Slick\WebStack\Domain\Security\SecurityAuthenticatorInterface;
use Slick\WebStack\Domain\Security\UserInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slick\Http\Message\Response;

/**
 * SecurityMiddleware
 *
 * @package Slick\WebStack\Infrastructure\Http
 */
final readonly class SecurityMiddleware implements MiddlewareInterface
{

    /**
     * Creates a SecurityMiddleware
     *
     * @template T of UserInterface
     *
     * @param SecurityAuthenticatorInterface $security
     * @param AuthorizationCheckerInterface<T> $authorizationChecker
     */
    public function __construct(
        private SecurityAuthenticatorInterface $security,
        private AuthorizationCheckerInterface  $authorizationChecker
    ) {
    }

    /**
     * @inheritDoc
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $this->security->process($request);

        // The client must know that its credentials were refused, whatever the ACL says.
        if ($response instanceof ResponseInterface && $response->getStatusCode() >= 400) {
            return $response;
        }

        if (!$this->authorizationChecker->isGrantedAcl($request)) {
            return $this->deny($request);
        }

        return $response ?? $handler->handle($request);
    }

    /**
     * Response for a request that the ACL does not grant: 403 for an authenticated user, otherwise
     * the entry point's response, or 401 when there is none.
     *
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     */
    private function deny(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->isAuthenticated()) {
            return new Response(403, 'Access denied.');
        }

        $response = $this->authorizationChecker->processEntryPoint($request);
        if ($response === null || $this->redirectsToItself($request, $response)) {
            return new Response(401, 'Unauthorized');
        }

        return $response;
    }

    private function isAuthenticated(): bool
    {
        try {
            $this->authorizationChecker->authenticatedUser();
            return true;
        } catch (UserNotFoundException) {
            return false;
        }
    }

    /**
     * An entry point that redirects to a login page under the ACL would redirect forever.
     */
    private function redirectsToItself(ServerRequestInterface $request, ResponseInterface $response): bool
    {
        return $response->hasHeader('Location')
            && $response->getHeaderLine('Location') === $request->getUri()->getPath();
    }
}
