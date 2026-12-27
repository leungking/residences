<?php

namespace Hooey\Residences\Api\Controllers;

use Flarum\Http\RequestUtil;
use Hooey\Residences\RoleService;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** /my-roles: my additional identities + apply. Certified residents only. */
class RolesController implements RequestHandlerInterface
{
    public function __construct(protected RoleService $roles)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        if ($actor->isGuest()) {
            return new JsonResponse(['errors' => [['detail' => '请先登录。']]], 401);
        }

        if ($request->getMethod() === 'POST') {
            $body = $request->getParsedBody() ?: [];
            try {
                $this->roles->apply(
                    $actor,
                    (string) ($body['role'] ?? ''),
                    isset($body['note']) ? mb_substr(trim((string) $body['note']), 0, 500) : null
                );
            } catch (\DomainException $e) {
                return new JsonResponse(['errors' => [['detail' => $e->getMessage()]]], 422);
            }
        }

        return new JsonResponse(['data' => [
            'is_certified_resident' => $this->roles->isCertifiedResident($actor),
            'roles' => $this->roles->myStatus($actor),
            'guest_access' => $this->roles->guestAccess($actor),
            'hoa_member' => $this->roles->hoaMemberStatus($actor),
            'elections' => $this->roles->openElections($actor),
            'election_config' => $this->roles->electionConfig(),
        ]]);
    }
}
