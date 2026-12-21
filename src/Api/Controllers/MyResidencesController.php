<?php

namespace Hooey\Residences\Api\Controllers;

use Flarum\Http\RequestUtil;
use Flarum\User\Exception\PermissionDeniedException;
use Hooey\Residences\InviteRedemption;
use Hooey\Residences\ResidenceMembership;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class MyResidencesController implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);

        if ($actor->isGuest()) {
            throw new PermissionDeniedException();
        }

        $memberships = ResidenceMembership::where('user_id', $actor->id)
            ->with('residence')
            ->orderBy('id')
            ->get();

        $data = [];

        foreach ($memberships as $membership) {
            $r = $membership->residence;
            if (! $r) {
                continue;
            }

            $sourceType = null;
            $redemption = InviteRedemption::where('user_id', $actor->id)
                ->where('residence_id', $r->id)
                ->orderBy('id', 'desc')->first();
            if ($redemption && $redemption->code) {
                $sourceType = $redemption->code->type;
            }

            $data[] = [
                'id' => (int) $r->id,
                'community' => $r->community,
                'building' => $r->building,
                'unit' => $r->unit,
                'room_no' => $r->room_no,
                'layout_name' => $r->layout_name,
                'forecast_area' => $r->forecast_area,
                'inner_area' => $r->inner_area,
                'shared_area' => $r->shared_area,
                'source_type' => $sourceType,
                'role' => $membership->role,
                'status' => $membership->status,
                'expires_at' => $membership->expires_at
                    ? $membership->expires_at->toDateTimeString() : null,
            ];
        }

        return new JsonResponse(['data' => $data]);
    }
}
