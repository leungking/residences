<?php

namespace Hooey\Residences\Api\Controllers;

use Carbon\Carbon;
use Flarum\Http\RequestUtil;
use Flarum\User\Exception\PermissionDeniedException;
use Hooey\Residences\Audit;
use Hooey\Residences\GroupResolver;
use Hooey\Residences\InviteCode;
use Hooey\Residences\Residence;
use Hooey\Residences\ResidenceMembership;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Owner-generated resident codes (2026-12-28 design).
 *
 * A certified owner (active membership, role=owner) generates
 * resident codes for their own house from /my-houses. Each code is
 * bound to that house, single-use, valid 30 days. Resident-code
 * members are 住户 (family): full community participation but NO
 * committee voting right (enforced in RoleService::vote and the
 * election poll policy).
 *
 * Per-house cap (default 6 accounts including owners): active
 * members + still-usable resident codes for the house must stay
 * below the cap to generate another. Admins adjust the cap in the
 * backend settings (max_members_per_house).
 */
class MyInviteCodesController implements RequestHandlerInterface
{
    public const CODE_VALID_DAYS = 30;

    public function __construct(protected GroupResolver $groups)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        if ($actor->isGuest()) {
            throw new PermissionDeniedException();
        }

        $method = strtoupper($request->getMethod());
        if ($method === 'GET') {
            return new JsonResponse(['data' => $this->payload((int) $actor->id)]);
        }
        if ($method === 'POST') {
            $params = $request->getAttribute('routeParameters');
            $id = (int) Arr::get($params, 'id');
            if ($id > 0) {
                return $this->revoke((int) $actor->id, $id);
            }

            return $this->generate($request, (int) $actor->id);
        }

        return $this->error('Unsupported method.', 405);
    }

    /** Owner houses with quota, plus codes this owner generated. */
    private function payload(int $userId): array
    {
        $cap = $this->groups->maxMembersPerHouse();
        $houses = [];
        foreach ($this->ownerMemberships($userId) as $membership) {
            $r = $membership->residence;
            if (! $r) {
                continue;
            }
            $members = ResidenceMembership::activeCountForHouse((int) $r->id);
            $pending = $this->pendingResidentUses((int) $r->id);
            $houses[] = [
                'residence_id' => (int) $r->id,
                'label' => $r->building.$r->unit.$r->room_no,
                'member_count' => $members,
                'pending_codes' => $pending,
                'cap' => $cap,
                'remaining' => $cap > 0 ? max(0, $cap - $members - $pending) : null,
            ];
        }

        $codes = InviteCode::where('created_by', $userId)
            ->where('type', 'resident')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(function (InviteCode $code) {
                $house = $code->assigned_residence_id
                    ? Residence::find($code->assigned_residence_id) : null;

                return [
                    'id' => (int) $code->id,
                    'code_hint' => $code->maskedCode(),
                    'status' => $code->status(),
                    'house_label' => $house ? $house->building.$house->unit.$house->room_no : null,
                    'expires_at' => $code->expires_at ? $code->expires_at->toDateTimeString() : null,
                    'created_at' => $code->created_at ? $code->created_at->toDateTimeString() : null,
                ];
            })->all();

        return [
            'houses' => $houses,
            'codes' => $codes,
            'cap' => $cap,
            'valid_days' => self::CODE_VALID_DAYS,
        ];
    }

    private function generate(ServerRequestInterface $request, int $userId): ResponseInterface
    {
        $body = $request->getParsedBody() ?: [];
        $residenceId = (int) ($body['residence_id'] ?? 0);
        $membership = $this->ownerMemberships($userId)
            ->first(fn ($m) => (int) $m->residence_id === $residenceId);
        if (! $membership) {
            return $this->error('只有该房屋的认证业主可以生成住户邀请链接。', 403);
        }

        $cap = $this->groups->maxMembersPerHouse();

        try {
            [$code, $plaintext] = DB::transaction(function () use ($userId, $residenceId, $cap) {
                // Serialize per house so two owners cannot both pass
                // the quota check at the same time.
                Residence::where('id', $residenceId)->lockForUpdate()->first();
                if ($cap > 0) {
                    $used = ResidenceMembership::activeCountForHouse($residenceId)
                        + $this->pendingResidentUses($residenceId);
                    if ($used >= $cap) {
                        throw new \DomainException(
                            '每户最多 '.$cap.' 个账号（含业主和已生成的住户邀请链接），已达上限。'
                        );
                    }
                }

                return InviteCode::generate([
                    'type' => 'resident',
                    'max_uses' => 1,
                    'expires_at' => Carbon::now()->addDays(self::CODE_VALID_DAYS),
                    'assigned_residence_id' => $residenceId,
                    'created_by' => $userId,
                    'batch_label' => '业主生成',
                    'access_days' => null,
                ]);
            });
        } catch (\DomainException $e) {
            return $this->error($e->getMessage());
        }

        Audit::log($userId, 'owner_invite_generate', $userId, $residenceId,
            (int) $code->id, ['type' => 'resident']);

        $data = $this->payload($userId);
        // Plaintext shown exactly once, here.
        $data['generated'] = [
            'id' => (int) $code->id,
            'code' => $plaintext,
            'expires_at' => $code->expires_at->toDateTimeString(),
        ];

        return new JsonResponse(['data' => $data], 201);
    }

    private function revoke(int $userId, int $id): ResponseInterface
    {
        $code = InviteCode::where('id', $id)
            ->where('created_by', $userId)
            ->where('type', 'resident')
            ->first();
        if (! $code) {
            return $this->error('邀请链接不存在。', 404);
        }
        if ($code->revoked_at === null && ! $code->isExhausted()) {
            $code->revoked_at = Carbon::now();
            $code->save();
            Audit::log($userId, 'owner_invite_revoke', $userId,
                $code->assigned_residence_id ? (int) $code->assigned_residence_id : null,
                (int) $code->id, ['type' => 'resident']);
        }

        return new JsonResponse(['data' => $this->payload($userId)]);
    }

    private function ownerMemberships(int $userId)
    {
        return ResidenceMembership::where('user_id', $userId)
            ->where('role', 'owner')
            ->where('status', 'active')
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now());
            })
            ->with('residence')
            ->orderBy('id')
            ->get();
    }

    /** Remaining uses on still-usable resident codes for a house. */
    private function pendingResidentUses(int $residenceId): int
    {
        return (int) DB::table('hooey_invite_codes')
            ->where('type', 'resident')
            ->where('assigned_residence_id', $residenceId)
            ->whereNull('revoked_at')
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now());
            })
            ->whereColumn('used_count', '<', 'max_uses')
            ->sum(DB::raw('max_uses - used_count'));
    }

    private function error(string $message, int $status = 422): JsonResponse
    {
        return new JsonResponse([
            'errors' => [['status' => (string) $status, 'detail' => $message]],
        ], $status);
    }
}
