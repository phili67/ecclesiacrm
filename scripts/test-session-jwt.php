<?php

require_once __DIR__ . '/../src/vendor/autoload.php';
require_once __DIR__ . '/../src/EcclesiaCRM/Slim/Middleware/SessionJwtMiddleware.php';

use EcclesiaCRM\Slim\Middleware\SessionJwtMiddleware;
use Firebase\JWT\JWT;
use JimTools\JwtAuth\Decoder\FirebaseDecoder;
use JimTools\JwtAuth\Exceptions\AuthorizationException;
use JimTools\JwtAuth\Middleware\JwtAuthentication;
use JimTools\JwtAuth\Options;
use JimTools\JwtAuth\Rules\RequestPathRule;
use JimTools\JwtAuth\Secret;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\MiddlewareDispatcher;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

function assertSessionJwt(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function dispatchSessionJwt(?string $serverJwt, string $authorization, string $secret): int
{
    $jwtAuth = new JwtAuthentication(
        new Options(),
        new FirebaseDecoder(new Secret($secret, 'HS256')),
        [new RequestPathRule(paths: ['/api'])]
    );
    $terminal = new class implements RequestHandlerInterface {
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            return (new ResponseFactory())->createResponse(204);
        }
    };
    $stack = new MiddlewareDispatcher($terminal);
    $stack->add($jwtAuth);
    $stack->add(new SessionJwtMiddleware($serverJwt));
    $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://crm.example/api/test');
    if ($authorization !== '') {
        $request = $request->withHeader('Authorization', $authorization);
    }

    return $stack->handle($request)->getStatusCode();
}

$_SESSION = [];
$clientToken = SessionJwtMiddleware::getClientToken();
assertSessionJwt(strlen($clientToken) === 64, 'Invalid client token length');
assertSessionJwt(SessionJwtMiddleware::getClientToken() === $clientToken, 'Client token changed within the session');

$secret = 'test-secret-for-session-authentication';
$jwt = JWT::encode(['exp' => time() + 60], $secret, 'HS256');
assertSessionJwt(dispatchSessionJwt($jwt, 'Bearer ' . $clientToken, $secret) === 204, 'Session token was rejected');
assertSessionJwt(dispatchSessionJwt($jwt, 'Bearer ' . $jwt, $secret) === 204, 'Existing bearer JWT was rejected');

foreach (['', 'Bearer invalid', 'Bearer ' . str_repeat('0', 64)] as $authorization) {
    try {
        dispatchSessionJwt($jwt, $authorization, $secret);
        throw new RuntimeException('Invalid authorization was accepted');
    } catch (AuthorizationException $exception) {
    }
}

unset($_SESSION['ApiSessionToken']);
$newToken = SessionJwtMiddleware::getClientToken();
assertSessionJwt($newToken !== $clientToken, 'Client token was not rotated');
try {
    dispatchSessionJwt($jwt, 'Bearer ' . $clientToken, $secret);
    throw new RuntimeException('A token from another session was accepted');
} catch (AuthorizationException $exception) {
}

try {
    dispatchSessionJwt(null, 'Bearer ' . $newToken, $secret);
    throw new RuntimeException('A session without a JWT was accepted');
} catch (AuthorizationException $exception) {
}

$expiredJwt = JWT::encode(['exp' => time() - 60], $secret, 'HS256');
try {
    dispatchSessionJwt($expiredJwt, 'Bearer ' . $newToken, $secret);
    throw new RuntimeException('An expired JWT was accepted');
} catch (AuthorizationException $exception) {
}

echo "Session JWT tests passed.\n";
