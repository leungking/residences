<?php

namespace Hooey\Residences\Api\Controllers;

use Flarum\Http\RequestUtil;
use Flarum\User\Exception\PermissionDeniedException;
use Hooey\Residences\ActiveUser;
use Hooey\Residences\HouseDisputeService;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 房号异议 for logged-in users:
 *   GET  /hooey/my-house-members   own houses + same-house certified
 *                                  accounts (nickname/role/count) +
 *                                  own disputes; outsiders/guests
 *                                  never see another house's members
 *   POST /hooey/house-disputes     report a same-house account
 *                                  {residence_id, reported_user_id, reason}
 */
class HouseDisputesController implements RequestHandlerInterface
{
    public function __construct(protected HouseDisputeService $service)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);

        if ($actor->isGuest() || ! ActiveUser::isActive($actor)) {
            throw new PermissionDeniedException();
        }

        if (strtoupper($request->getMethod()) === 'POST') {
            $input = $this->body($request);
            try {
                $dispute = $this->service->submit(
                    $actor,
                    (int) ($input['residence_id'] ?? 0),
                    (int) ($input['reported_user_id'] ?? 0),
                    (string) ($input['reason'] ?? '')
                );
            } catch (\DomainException $e) {
                return $this->error($e->getMessage());
            }

            return new JsonResponse(['data' => $dispute->toApiArray()], 201);
        }

        return new JsonResponse(['data' => $this->service->myHouseMembers($actor)]);
    }

    private function body(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed)) {
            return $parsed;
        }
        $raw = (string) $request->getBody();
        $decoded = $raw !== '' ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private function error(string $detail, int $status = 422): JsonResponse
    {
        return new JsonResponse(['errors' => [['detail' => $detail]]], $status);
    }
}
