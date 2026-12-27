<?php

namespace Hooey\Residences;

use Flarum\Database\AbstractModel;
use Flarum\User\User;
use Illuminate\Support\Str;

/**
 * Invite code. The `code` column stores ONLY the SHA-256 hash of the
 * plaintext (64 hex chars); the plaintext is shown exactly once, at
 * generation time. `code_hint` keeps a masked hint for admin lists.
 * Legacy plaintext rows are hashed by the 2026_12_21 migration.
 */
class InviteCode extends AbstractModel
{
    protected $table = 'hooey_invite_codes';

    public $timestamps = true;

    public const TYPES = ['owner', 'resident', 'merchant', 'official', 'guest'];

    protected $casts = [
        'max_uses' => 'integer',
        'used_count' => 'integer',
        'assigned_residence_id' => 'integer',
        'created_by' => 'integer',
        'access_days' => 'integer',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    protected $fillable = [
        'code', 'code_hint', 'type', 'max_uses', 'used_count',
        'expires_at', 'revoked_at', 'assigned_residence_id',
        'created_by', 'batch_label', 'access_days',
    ];

    public function status(): string
    {
        return InviteLogic::status(
            $this->revoked_at !== null,
            (int) $this->used_count,
            (int) $this->max_uses,
            $this->isExpired()
        );
    }

    public function redemptions()
    {
        return $this->hasMany(InviteRedemption::class, 'invite_code_id');
    }

    public function assignedResidence()
    {
        return $this->belongsTo(Residence::class, 'assigned_residence_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isExhausted(): bool
    {
        return $this->used_count >= $this->max_uses;
    }

    public function requiresResidence(): bool
    {
        return in_array($this->type, ['owner', 'resident'], true);
    }

    public function maskedCode(): string
    {
        return $this->code_hint ?: '••••';
    }

    public static function findByPlaintext(string $plaintext): ?self
    {
        $plaintext = strtoupper(trim($plaintext));

        if ($plaintext === '') {
            return null;
        }

        return self::where('code', InviteLogic::hashCode($plaintext))->first();
    }

    /**
     * Create a code and return [model, plaintext]. The plaintext is
     * never stored; callers must surface it to the admin immediately.
     *
     * @return array{0: self, 1: string}
     */
    public static function generate(array $attributes): array
    {
        do {
            $plaintext = strtoupper(Str::random(12));
            $hash = InviteLogic::hashCode($plaintext);
        } while (self::where('code', $hash)->exists());

        $model = self::create(array_merge($attributes, [
            'code' => $hash,
            'code_hint' => InviteLogic::maskCode($plaintext),
            'used_count' => 0,
        ]));

        return [$model, $plaintext];
    }
}
