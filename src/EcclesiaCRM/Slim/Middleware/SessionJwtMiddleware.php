<?php

declare(strict_types=1);

namespace EcclesiaCRM\Slim\Middleware;

use JimTools\JwtAuth\Exceptions\AuthorizationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class SessionJwtMiddleware implements MiddlewareInterface
{
    public function __construct(private ?string $jwt)
    {
    }

    public static function getClientToken(): string
    {
        if (empty($_SESSION['ApiSessionToken'])) {
            $_SESSION['ApiSessionToken'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['ApiSessionToken'];
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $authorization = $request->getHeaderLine('Authorization');
        if (preg_match('/\ABearer\s+(.+)\z/i', $authorization, $matches)
            && isset($_SESSION['ApiSessionToken'])
            && is_string($_SESSION['ApiSessionToken'])
            && hash_equals($_SESSION['ApiSessionToken'], $matches[1])) {
            if ($this->jwt === null || $this->jwt === '') {
                throw AuthorizationException::noTokenFound();
            }
            $request = $request->withHeader('Authorization', 'Bearer ' . $this->jwt);
        }

        return $handler->handle($request);
    }
}
