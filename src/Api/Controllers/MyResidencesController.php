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

            // Certification source: the invite code type of the latest
            // redemption for this user + house, or null when the house
            // was bound by an admin (no redemption record).
            $sourceType = null;
            $redemption = InviteRedemption::where('user_id', $actor->id)
                ->where('residence_id', $r->id)
                ->orderBy('id', 'desc')->first();

            if ($redemption && $redemption->code) {
                $sourceType = $redemption->code->type;
            }

            $data[] = [
                'id' => $r->id,
                'community' => $r->community,
                'building' => $r->building,
                'unit' => $r->unit,
                'room_no' => $r->room_no,
                'layout_name' => $r->layout_name,
                'forecast_area' => $r->forecast_area,
                'inner_area' => $r->inner_area,
                'shared_area' => $r->shared_area,
                'source_type' => $sourceType,
            ];
        }

        return new JsonResponse(['data' => $data]);
    }
}
