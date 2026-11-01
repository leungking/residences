<?php

namespace Hooey\Residences;

use Flarum\Database\AbstractModel;

class InviteCode extends AbstractModel
{
    protected $table = 'hooey_invite_codes';

    public $timestamps = true;

    public const TYPES = ['owner', 'resident', 'merchant', 'official'];

    protected $casts = [
        'max_uses' => 'integer',
        'used_count' => 'integer',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    protected $fillable = ['code', 'type', 'max_uses', 'used_count', 'expires_at', 'revoked_at'];

    /**
     * Admin list status. Precedence: revoked > used > expired > unused.
     */
    public function status(): string
    {
        if ($this->revoked_at !== null) {
            return 'revoked';
        }

        if ($this->isExhausted()) {
            return 'used';
        }

        if ($this->isExpired()) {
            return 'expired';
        }

        return 'unused';
    }

    public function redemptions()
    {
        return $this->hasMany(InviteRedemption::class, 'invite_code_id');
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
}
