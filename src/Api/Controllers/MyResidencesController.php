<?php

namespace Hooey\Residences\Api\Controllers;

use Flarum\Http\RequestUtil;
use Flarum\User\Exception\PermissionDeniedException;
use Carbon\Carbon;
use Hooey\Residences\ActiveUser;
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
            ->get()
            // Natural order: building -> unit (Chinese numerals) -> room.
            ->sortBy(function ($membership) {
                $r = $membership->residence;
                if (! $r) {
                    return '999999999999';
                }
                $units = ['一' => 1, '二' => 2, '三' => 3, '四' => 4, '五' => 5,
                    '六' => 6, '七' => 7, '八' => 8, '九' => 9, '十' => 10];
                $unitNo = $units[mb_substr((string) $r->unit, 0, 1)] ?? 99;

                return sprintf('%04d%02d%06d', (int) $r->building, $unitNo, (int) $r->room_no);
            })->values();

        $data = [];
        $actorActive = ActiveUser::isActive($actor);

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

            $membershipActive = $membership->status === 'active'
                && ($membership->expires_at === null
                    || $membership->expires_at->gt(Carbon::now()));
            $priceVisible = $actorActive && $membershipActive;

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
                // Own certified house only (actor-scoped above): sale
                // price so /my-houses can show the total amount and
                // /mortgage can prefill it. Never another user's house,
                // and never once the membership is revoked/expired or
                // the account itself is unconfirmed/suspended.
                'unit_price' => $priceVisible ? $r->unit_price : null,
                'sale_total_price' => $priceVisible ? $r->sale_total_price : null,
                // Imported house status (e.g. 可认证) and when this
                // membership was certified; own house only, as above.
                'remark' => $r->remark,
                'certified_at' => $membership->approved_at
                    ? $membership->approved_at->toDateTimeString()
                    : ($membership->created_at ? $membership->created_at->toDateTimeString() : null),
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
