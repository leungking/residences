<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Carbon\Carbon;
use Hooey\Residences\Audit;
use Hooey\Residences\InviteCode;
use Flarum\Settings\SettingsRepositoryInterface;
use Hooey\Residences\Residence;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Admin invite generation. Owner codes are universal by default
 * (unbound; registrant picks their room, no review) and may still be
 * bound to one house. Resident codes MUST be bound to a residence.
 * Only resident codes are house-bound; owner (universal), merchant,
 * official and guest codes never bind a house. Plaintext codes
 * are returned exactly once, here; only their hashes are stored.
 */
class AdminInviteGenerateController implements RequestHandlerInterface
{
    use RequiresAdmin;

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->assertAdmin($request);
        $input = $this->body($request);
        $type = (string) ($input['type'] ?? '');
        $count = (int) ($input['count'] ?? 0);
        $maxUses = (int) ($input['max_uses'] ?? max(1, min(100, (int) $this->settings->get('hooey-residences.default_invite_max_uses', 1))));
        $defaultDays = max(0, min(3650, (int) $this->settings->get('hooey-residences.default_invite_expires_days', 0)));
        $expiresDays = $input['expires_days'] ?? ($defaultDays > 0 ? $defaultDays : null);
        $residenceId = isset($input['residence_id']) && (int) $input['residence_id'] > 0
            ? (int) $input['residence_id'] : null;
        $batchLabel = trim((string) ($input['batch_label'] ?? ''));
        $accessDays = isset($input['access_days']) ? (int) $input['access_days'] : 30;

        if (! in_array($type, InviteCode::TYPES, true)) {
            return $this->error('邀请链接类型无效。');
        }
        if ($count < 1 || $count > 100) {
            return $this->error('生成数量须在 1-100 之间。');
        }
        $maxUsesLimit = $type === 'owner' ? 10000 : 100;
        if ($maxUses < 1 || $maxUses > $maxUsesLimit) {
            return $this->error('可用次数须在 1-'.$maxUsesLimit.' 之间。');
        }
        if (mb_strlen($batchLabel) > 100) {
            return $this->error('批次标签不能超过 100 字。');
        }

        if ($type !== 'resident') {
            // Only resident invite links bind a house. Owner links are
            // universal (registrant picks room); merchant/official/guest
            // never bind, even if a residence_id was sent.
            $residenceId = null;
        }
        if ($type === 'guest') {
            // 限时邀请链接: never house-bound, access window is mandatory
            // and the code itself expires with it.
            if ($accessDays < 1 || $accessDays > 365) {
                return $this->error('限时邀请链接有效天数须在 1-365 之间。');
            }
            $residenceId = null;
            $expiresDays = $accessDays;
        }

        $residence = null;
        if ($type === 'resident' && $residenceId === null) {
            return $this->error('住户邀请链接必须绑定房屋，请先搜索并选择房屋。');
        }
        if ($residenceId !== null) {
            $residence = Residence::find($residenceId);
            if (! $residence) {
                return $this->error('绑定的房屋不存在。');
            }
        }

        $expiresAt = null;
        if ($expiresDays !== null && $expiresDays !== '') {
            if (! is_numeric($expiresDays) || (int) $expiresDays < 1) {
                return $this->error('有效天数须为正整数。');
            }
            $expiresAt = Carbon::now()->addDays((int) $expiresDays);
        }

        $data = [];
        for ($i = 0; $i < $count; $i++) {
            [$code, $plaintext] = InviteCode::generate([
                'type' => $type,
                'max_uses' => $maxUses,
                'expires_at' => $expiresAt,
                'assigned_residence_id' => $residenceId,
                'created_by' => (int) $actor->id,
                'batch_label' => $batchLabel !== '' ? $batchLabel : null,
                'access_days' => $type === 'guest' ? $accessDays : null,
            ]);

            Audit::log((int) $actor->id, 'invite_generate', null, $residenceId,
                (int) $code->id, ['type' => $type, 'batch_label' => $batchLabel ?: null]);

            $data[] = [
                'id' => (int) $code->id,
                // Plaintext: shown once at generation, never stored.
                'code' => $plaintext,
                'code_hint' => $code->maskedCode(),
                'type' => $code->type,
                'max_uses' => (int) $code->max_uses,
                'used_count' => 0,
                'expires_at' => $expiresAt ? $expiresAt->toDateTimeString() : null,
                'status' => 'unused',
                'assigned_residence' => $residence ? $residence->toApiArray() : null,
                'batch_label' => $code->batch_label,
                'access_days' => $code->access_days ? (int) $code->access_days : null,
            ];
        }

        return new JsonResponse(['data' => $data], 201);
    }
}
