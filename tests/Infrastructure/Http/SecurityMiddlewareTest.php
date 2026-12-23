<?php
/**
 * This file is part of php-scaffold
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Test\Slick\WebStack\Infrastructure\Http;

use Slick\Http\Message\Response;
use Slick\Http\Message\Uri;
use Slick\WebStack\Domain\Security\AuthorizationCheckerInterface;
use Slick\WebStack\Domain\Security\Exception\UserNotFoundException;
use Slick\WebStack\Domain\Security\SecurityAuthenticatorInterface;
use Slick\WebStack\Domain\Security\UserInterface;
use Slick\WebStack\Infrastructure\Http\SecurityMiddleware;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class SecurityMiddlewareTest extends TestCase
{

    use ProphecyTrait;

    #[Test]
    public function initializable()
    {
        $security = $this->prophesize(SecurityAuthenticatorInterface::class);
        $auth = $this->prophesize(AuthorizationCheckerInterface::class)->reveal();
        $middleware = new SecurityMiddleware($security->reveal(), $auth);
        $this->assertInstanceOf(SecurityMiddleware::class, $middleware);
        $this->assertInstanceOf(MiddlewareInterface::class, $middleware);
    }

    #[Test]
    public function processResponse(): void
    {
        $security = $this->prophesize(SecurityAuthenticatorInterface::class);
        $request = $this->prophesize(ServerRequestInterface::class)->reveal();
        $response = new Response(302, headers: ['Location' => '/']);
        $handler = $this->prophesize(RequestHandlerInterface::class)->reveal();
        $security->process($request)->willReturn($response);
        $auth = $this->prophesize(AuthorizationCheckerInterface::class);
        $auth->isGrantedAcl($request)->willReturn(true);

        $middleware = new SecurityMiddleware($security->reveal(), $auth->reveal());

        $this->assertSame($response, $middleware->process($request, $handler));

    }

    #[Test]
    public function processNoResponse(): void
    {
        $security = $this->prophesize(SecurityAuthenticatorInterface::class);
        $request = $this->prophesize(ServerRequestInterface::class)->reveal();
        $response = $this->prophesize(ResponseInterface::class)->reveal();
        $handler = $this->prophesize(RequestHandlerInterface::class);
        $handler->handle($request)->willReturn($response);
        $security->process($request)->willReturn(null);
        $auth = $this->prophesize(AuthorizationCheckerInterface::class);
        $auth->isGrantedAcl($request)->willReturn(true);

        $middleware = new SecurityMiddleware($security->reveal(), $auth->reveal());

        $this->assertSame($response, $middleware->process($request, $handler->reveal()));

    }

    #[Test]
    public function processFailAcl(): void
    {
        $security = $this->prophesize(SecurityAuthenticatorInterface::class);
        $request = $this->prophesize(ServerRequestInterface::class)->reveal();
        $response = $this->prophesize(ResponseInterface::class)->reveal();
        $handler = $this->prophesize(RequestHandlerInterface::class);
        $handler->handle($request)->willReturn($response);
        $security->process($request)->willReturn(null);
        $auth = $this->prophesize(AuthorizationCheckerInterface::class);
        $auth->isGrantedAcl($request)->willReturn(false);
        $auth->authenticatedUser()->willReturn($this->prophesize(UserInterface::class)->reveal());

        $middleware = new SecurityMiddleware($security->reveal(), $auth->reveal());

        $this->assertNotSame($response, $middleware->process($request, $handler->reveal()));
        $this->assertEquals(403, $middleware->process($request, $handler->reveal())->getStatusCode());
    }

    #[Test]
    public function invalidCredentialsAreNotHiddenByTheAcl(): void
    {
        $unauthorized = new Response(401, 'Unauthorized', ['WWW-Authenticate' => 'Bearer error="invalid_token"']);

        $this->assertSame($unauthorized, $this->processDenied(authentication: $unauthorized));
    }

    #[Test]
    public function missingCredentialsAreAnsweredByTheEntryPoint(): void
    {
        $entryPoint = new Response(302, headers: ['Location' => '/login']);

        $this->assertSame($entryPoint, $this->processDenied(entryPoint: $entryPoint));
    }

    #[Test]
    public function missingCredentialsWithoutEntryPointAreUnauthorized(): void
    {
        $this->assertEquals(401, $this->processDenied()->getStatusCode());
    }

    #[Test]
    public function anEntryPointNeverRedirectsToItself(): void
    {
        $entryPoint = new Response(302, headers: ['Location' => '/private']);

        $this->assertEquals(401, $this->processDenied(entryPoint: $entryPoint)->getStatusCode());
    }

    /**
     * Processes a request to /private, without a user, that the ACL does not grant.
     */
    private function processDenied(
        ?ResponseInterface $authentication = null,
        ?ResponseInterface $entryPoint = null
    ): ResponseInterface {
        $request = $this->prophesize(ServerRequestInterface::class);
        $request->getUri()->willReturn(new Uri('http://localhost/private'));
        $request = $request->reveal();
        $security = $this->prophesize(SecurityAuthenticatorInterface::class);
        $security->process($request)->willReturn($authentication);
        $auth = $this->prophesize(AuthorizationCheckerInterface::class);
        $auth->isGrantedAcl($request)->willReturn(false);
        $auth->authenticatedUser()->willThrow(new UserNotFoundException('User not authenticated.'));
        $auth->processEntryPoint($request)->willReturn($entryPoint);
        $handler = $this->prophesize(RequestHandlerInterface::class);
        $handler->handle($request)->shouldNotBeCalled();

        return (new SecurityMiddleware($security->reveal(), $auth->reveal()))->process($request, $handler->reveal());
    }
}
