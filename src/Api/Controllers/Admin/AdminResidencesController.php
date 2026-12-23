<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Hooey\Residences\Audit;
use Hooey\Residences\InviteCode;
use Hooey\Residences\InviteRedemption;
use Hooey\Residences\Residence;
use Hooey\Residences\ResidenceCorrection;
use Hooey\Residences\ResidenceMembership;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Admin residence management: list (with search + certified users),
 * create, update, delete. All routes are admin-only.
 */
class AdminResidencesController implements RequestHandlerInterface
{
    use RequiresAdmin;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->assertAdmin($request);

        $method = strtoupper($request->getMethod());
        $id = Arr::get($request->getAttribute('routeParameters'), 'id');

        if ($method === 'GET' && $id === null) {
            return $this->index($request);
        }

        if ($method === 'POST' && $id === null) {
            return $this->store($request, (int) $actor->id);
        }

        if ($method === 'PATCH' && $id !== null) {
            return $this->update($request, (int) $id, (int) $actor->id);
        }

        if ($method === 'DELETE' && $id !== null) {
            return $this->destroy((int) $id, (int) $actor->id);
        }

        return new JsonResponse(['errors' => [['detail' => 'Unsupported method.']]], 405);
    }

    private function index(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $q = trim((string) ($query['q'] ?? ''));
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($query['per_page'] ?? 50)));

        $builder = Residence::query();

        if ($q !== '') {
            $like = '%'.$this->likeEscape($q).'%';
            $builder->where(function ($w) use ($like) {
                $w->where('community', 'like', $like)
                    ->orWhere('building', 'like', $like)
                    ->orWhere('unit', 'like', $like)
                    ->orWhere('room_no', 'like', $like);
            });
        }

        $total = (clone $builder)->count();

        $rows = $builder->orderBy('community')
            ->orderByRaw('CAST(building AS UNSIGNED)')
            ->orderByRaw("FIELD(unit, '一单元','二单元','三单元','四单元','五单元','六单元','七单元','八单元','九单元','十单元')")
            ->orderByRaw('CAST(room_no AS UNSIGNED)')
            ->offset(($page - 1) * $perPage)->limit($perPage)->get();

        $ids = $rows->pluck('id')->all();
        $certified = [];

        if (! empty($ids)) {
            $members = ResidenceMembership::query()->active()
                ->join('users', 'users.id', '=', 'hooey_residence_memberships.user_id')
                ->whereIn('hooey_residence_memberships.residence_id', $ids)
                ->select('hooey_residence_memberships.residence_id', 'users.id as user_id', 'users.username',
                    'hooey_residence_memberships.role', 'hooey_residence_memberships.status')
                ->get();

            foreach ($members as $m) {
                $certified[$m->residence_id][] = [
                    'id' => (int) $m->user_id, 'username' => $m->username,
                    'role' => $m->role, 'status' => $m->status,
                ];
            }
        }

        $data = [];

        foreach ($rows as $r) {
            $data[] = $this->serialize($r, $certified[$r->id] ?? []);
        }

        return new JsonResponse([
            'data' => $data,
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage],
        ]);
    }

    private function store(ServerRequestInterface $request, int $actorId): ResponseInterface
    {
        $input = $this->body($request);
        $error = $this->validate($input);

        if ($error !== null) {
            return new JsonResponse(['errors' => [['detail' => $error]]], 422);
        }

        if ($this->duplicateExists($input)) {
            return new JsonResponse(['errors' => [['detail' => '该房屋已存在（小区+楼栋+单元+房号重复）。']]], 422);
        }

        $residence = Residence::create($this->fields($input));
        Audit::log($actorId, 'residence_create', null, (int) $residence->id);

        return new JsonResponse(['data' => $this->serialize($residence, [])], 201);
    }

    private function update(ServerRequestInterface $request, int $id, int $actorId): ResponseInterface
    {
        $residence = Residence::find($id);

        if (! $residence) {
            return new JsonResponse(['errors' => [['detail' => '房屋不存在。']]], 404);
        }

        $input = $this->body($request);
        $merged = array_merge($residence->toArray(), $input);
        $error = $this->validate($merged);

        if ($error !== null) {
            return new JsonResponse(['errors' => [['detail' => $error]]], 422);
        }

        if ($this->duplicateExists($merged, $id)) {
            return new JsonResponse(['errors' => [['detail' => '该房屋已存在（小区+楼栋+单元+房号重复）。']]], 422);
        }

        $residence->fill($this->fields($input));
        $residence->save();
        Audit::log($actorId, 'residence_update', null, (int) $residence->id);

        return new JsonResponse(['data' => $this->serialize($residence, $this->certifiedUsers($id))]);
    }

    private function destroy(int $id, int $actorId): ResponseInterface
    {
        $residence = Residence::find($id);

        if (! $residence) {
            return new JsonResponse(['errors' => [['detail' => '房屋不存在。']]], 404);
        }

        // History is never deleted with a house: memberships,
        // redemptions, bound invites and corrections all block
        // deletion so the audit trail stays intact.
        if (ResidenceMembership::where('residence_id', $id)->exists()
            || InviteRedemption::where('residence_id', $id)->exists()
            || InviteCode::where('assigned_residence_id', $id)->exists()
            || ResidenceCorrection::where('requested_residence_id', $id)
                ->orWhere('current_residence_id', $id)->exists()) {
            return new JsonResponse(['errors' => [['detail' => '该房屋已有认证/邀请/纠错记录，不能删除（记录需保留备查）。']]], 422);
        }

        $label = $residence->label();
        $residence->delete();
        Audit::log($actorId, 'residence_delete', null, $id, null, ['label' => $label]);

        return new JsonResponse(['data' => ['deleted' => true]]);
    }

    private function fields(array $input): array
    {
        $allowed = [
            'community', 'building', 'unit', 'room_no', 'layout_name',
            'forecast_area', 'inner_area', 'shared_area',
            'unit_price', 'sale_total_price', 'remark',
        ];

        $out = [];

        foreach ($allowed as $key) {
            if (array_key_exists($key, $input)) {
                $out[$key] = $input[$key] === '' ? null : $input[$key];
            }
        }

        return $out;
    }

    private function validate(array $input): ?string
    {
        foreach (['community', 'building', 'unit', 'room_no'] as $key) {
            if (trim((string) ($input[$key] ?? '')) === '') {
                return '小区、楼栋、单元、房号均为必填。';
            }
        }

        foreach (['community' => 100, 'building' => 50, 'unit' => 50, 'room_no' => 50,
                  'layout_name' => 50, 'remark' => 500] as $key => $max) {
            if (isset($input[$key]) && mb_strlen((string) $input[$key]) > $max) {
                return $key.' 不能超过 '.$max.' 字。';
            }
        }

        foreach (['forecast_area', 'inner_area', 'shared_area', 'unit_price', 'sale_total_price'] as $key) {
            if (isset($input[$key]) && $input[$key] !== '' && $input[$key] !== null
                && (! is_numeric($input[$key]) || (float) $input[$key] < 0)) {
                return '面积与价格须为非负数字。';
            }
        }

        return null;
    }

    private function duplicateExists(array $input, ?int $excludeId = null): bool
    {
        $query = Residence::where('community', $input['community'])
            ->where('building', $input['building'])
            ->where('unit', $input['unit'])
            ->where('room_no', $input['room_no']);

        if ($excludeId !== null) {
            $query->where('id', '!=', $excludeId);
        }

        return $query->exists();
    }

    private function certifiedUsers(int $residenceId): array
    {
        $members = ResidenceMembership::query()->active()
            ->join('users', 'users.id', '=', 'hooey_residence_memberships.user_id')
            ->where('hooey_residence_memberships.residence_id', $residenceId)
            ->select('users.id as user_id', 'users.username',
                'hooey_residence_memberships.role', 'hooey_residence_memberships.status')
            ->get();

        $out = [];

        foreach ($members as $m) {
            $out[] = [
                'id' => (int) $m->user_id, 'username' => $m->username,
                'role' => $m->role, 'status' => $m->status,
            ];
        }

        return $out;
    }

    private function serialize(Residence $r, array $certified): array
    {
        return [
            'id' => $r->id,
            'community' => $r->community,
            'building' => $r->building,
            'unit' => $r->unit,
            'room_no' => $r->room_no,
            'layout_name' => $r->layout_name,
            'forecast_area' => $r->forecast_area,
            'inner_area' => $r->inner_area,
            'shared_area' => $r->shared_area,
            'unit_price' => $r->unit_price,
            'sale_total_price' => $r->sale_total_price,
            'remark' => $r->remark,
            'certified_users' => $certified,
        ];
    }
}
