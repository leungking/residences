<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Flarum\User\User;
use Hooey\Residences\RoleService;
use Illuminate\Database\Capsule\Manager as DB;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Backend 身份与临时受邀 tab: role applications/records, current role
 * members, temporary guests. Actions: review, appoint, revoke,
 * guest-extend, guest-revoke.
 */
class AdminRolesController implements RequestHandlerInterface
{
    use RequiresAdmin;

    public function __construct(protected RoleService $roles)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $admin = $this->assertAdmin($request);

        if ($request->getMethod() === 'POST') {
            $input = $this->body($request);
            try {
                switch ((string) ($input['action'] ?? '')) {
                    case 'review':
                        $this->roles->review(
                            (int) ($input['id'] ?? 0),
                            ($input['decision'] ?? '') === 'approve',
                            isset($input['review_note']) ? mb_substr(trim((string) $input['review_note']), 0, 500) : null,
                            $admin
                        );
                        break;
                    case 'appoint':
                        $this->roles->appoint($this->findUser($input), (string) ($input['role'] ?? ''), $admin);
                        break;
                    case 'revoke':
                        $this->roles->revokeRole(
                            $this->findUser($input),
                            (string) ($input['role'] ?? ''),
                            isset($input['review_note']) ? mb_substr(trim((string) $input['review_note']), 0, 500) : null,
                            $admin
                        );
                        break;
                    case 'guest-extend':
                        $this->roles->extendGuest($this->findUser($input), (int) ($input['days'] ?? 30), $admin);
                        break;
                    case 'guest-revoke':
                        $this->roles->revokeGuest($this->findUser($input), $admin);
                        break;
                    default:
                        return $this->error('操作无效。');
                }
            } catch (\DomainException $e) {
                return $this->error($e->getMessage());
            }
        }

        return new JsonResponse(['data' => $this->overview()]);
    }

    private function findUser(array $input): User
    {
        $user = ! empty($input['user_id'])
            ? User::find((int) $input['user_id'])
            : User::where('username', (string) ($input['username'] ?? ''))->first();
        if (! $user) {
            throw new \DomainException('用户不存在。');
        }

        return $user;
    }

    private function overview(): array
    {
        $names = DB::table('users')->pluck('username', 'id');
        $nicknames = DB::table('users')->pluck('nickname', 'id');
        $label = fn ($id) => $id ? (($nicknames[$id] ?? null) ?: ($names[$id] ?? ('#'.$id))) : null;

        $records = DB::table('hooey_role_applications')->orderByDesc('id')->limit(100)->get()
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'user_id' => (int) $r->user_id,
                'username' => $label($r->user_id),
                'role' => $r->role,
                'role_label' => RoleService::ROLES[$r->role][1] ?? $r->role,
                'status' => $r->status,
                'source' => $r->source,
                'scope' => $r->scope,
                'note' => $r->note,
                'review_note' => $r->review_note,
                'reviewer' => $label($r->reviewer_id),
                'created_at' => $r->created_at,
            ])->all();

        $members = [];
        foreach (RoleService::ROLES as $key => [, $roleLabel]) {
            $gid = $this->roles->groupIdForRole($key);
            $ids = $gid ? DB::table('group_user')->where('group_id', $gid)->pluck('user_id') : collect();
            foreach ($ids as $uid) {
                $members[] = [
                    'user_id' => (int) $uid,
                    'username' => $label($uid),
                    'role' => $key,
                    'role_label' => $roleLabel,
                ];
            }
        }

        $guests = DB::table('hooey_guest_access')->orderByDesc('id')->limit(100)->get()
            ->map(fn ($r) => [
                'user_id' => (int) $r->user_id,
                'username' => $label($r->user_id),
                'status' => $r->status,
                'expires_at' => $r->expires_at,
            ])->all();

        return ['records' => $records, 'members' => $members, 'guests' => $guests];
    }
}
