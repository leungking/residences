<?php

namespace Hooey\Residences\Api\Controllers;

use Flarum\Http\RequestUtil;
use Hooey\Residences\RoleService;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Role-election voting inside the campaign discussion.
 * GET  ?discussion_id= | ?application_id=  one election
 * GET  ?open=1                            all voting elections
 * GET  ?all=1                             recent elections (for /elections)
 * POST {application_id|discussion_id, choice: support|oppose}
 * Certified residents only; guests/merchants get no election detail.
 */
class RoleVotesController implements RequestHandlerInterface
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
                $data = $this->roles->vote(
                    $actor,
                    ! empty($body['application_id']) ? (int) $body['application_id'] : null,
                    ! empty($body['discussion_id']) ? (int) $body['discussion_id'] : null,
                    (string) ($body['choice'] ?? '')
                );
            } catch (\DomainException $e) {
                return new JsonResponse(['errors' => [['detail' => $e->getMessage()]]], 422);
            }

            return new JsonResponse(['data' => $data]);
        }

        $params = $request->getQueryParams();
        if (! empty($params['open'])) {
            return new JsonResponse(['data' => $this->roles->openElections($actor)]);
        }
        if (! empty($params['all'])) {
            return new JsonResponse(['data' => $this->roles->recentElections($actor)]);
        }
        $data = $this->roles->electionFor(
            $actor,
            ! empty($params['application_id']) ? (int) $params['application_id'] : null,
            ! empty($params['discussion_id']) ? (int) $params['discussion_id'] : null
        );
        if ($data === null) {
            return new JsonResponse(['errors' => [['detail' => '竞选不存在或无权查看。']]], 404);
        }

        return new JsonResponse(['data' => $data]);
    }
}
