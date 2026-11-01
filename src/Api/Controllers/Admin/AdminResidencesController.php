<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Hooey\Residences\Residence;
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
        $this->assertAdmin($request);

        $method = strtoupper($request->getMethod());
        $id = Arr::get($request->getAttribute('routeParameters'), 'id');

        if ($method === 'GET' && $id === null) {
            return $this->index($request);
        }

        if ($method === 'POST' && $id === null) {
            return $this->store($request);
        }

        if ($method === 'PATCH' && $id !== null) {
            return $this->update($request, (int) $id);
        }

        if ($method === 'DELETE' && $id !== null) {
            return $this->destroy((int) $id);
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

        $rows = $builder->orderBy('community')->orderBy('building')
            ->orderBy('unit')->orderBy('room_no')
            ->offset(($page - 1) * $perPage)->limit($perPage)->get();

        $ids = $rows->pluck('id')->all();
        $certified = [];

        if (! empty($ids)) {
            $members = ResidenceMembership::query()
                ->join('users', 'users.id', '=', 'hooey_residence_memberships.user_id')
                ->whereIn('hooey_residence_memberships.residence_id', $ids)
                ->select('hooey_residence_memberships.residence_id', 'users.id as user_id', 'users.username')
                ->get();

            foreach ($members as $m) {
                $certified[$m->residence_id][] = ['id' => (int) $m->user_id, 'username' => $m->username];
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

    private function store(ServerRequestInterface $request): ResponseInterface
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

        return new JsonResponse(['data' => $this->serialize($residence, [])], 201);
    }

    private function update(ServerRequestInterface $request, int $id): ResponseInterface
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

        return new JsonResponse(['data' => $this->serialize($residence, $this->certifiedUsers($id))]);
    }

    private function destroy(int $id): ResponseInterface
    {
        $residence = Residence::find($id);

        if (! $residence) {
            return new JsonResponse(['errors' => [['detail' => '房屋不存在。']]], 404);
        }

        if (ResidenceMembership::where('residence_id', $id)->exists()) {
            return new JsonResponse(['errors' => [['detail' => '该房屋已有认证人，请先解绑后再删除。']]], 422);
        }

        // Defensive cleanup of any orphan redemption rows for this house.
        \Hooey\Residences\InviteRedemption::where('residence_id', $id)->delete();
        $residence->delete();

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

        foreach (['forecast_area', 'inner_area', 'shared_area', 'unit_price', 'sale_total_price'] as $key) {
            if (isset($input[$key]) && $input[$key] !== '' && $input[$key] !== null && ! is_numeric($input[$key])) {
                return '面积与价格须为数字。';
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
        $members = ResidenceMembership::query()
            ->join('users', 'users.id', '=', 'hooey_residence_memberships.user_id')
            ->where('hooey_residence_memberships.residence_id', $residenceId)
            ->select('users.id as user_id', 'users.username')
            ->get();

        $out = [];

        foreach ($members as $m) {
            $out[] = ['id' => (int) $m->user_id, 'username' => $m->username];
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
