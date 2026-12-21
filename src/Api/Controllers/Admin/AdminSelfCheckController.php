<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** GET /hooey/admin/residences/self-check (admin only). */
class AdminSelfCheckController implements RequestHandlerInterface
{
    use RequiresAdmin;

    public function __construct(protected AdminSettingsController $settings)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->assertAdmin($request);

        return new JsonResponse(['data' => $this->settings->selfCheck()]);
    }
}
