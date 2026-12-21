<?php

namespace Hooey\Residences;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;
use Flarum\User\User;

class ResidenceMembership extends AbstractModel
{
    protected $table = 'hooey_residence_memberships';

    public $timestamps = true;

    public const ROLES = ['owner', 'family', 'tenant'];
    public const STATUSES = ['active', 'pending', 'revoked'];

    protected $fillable = [
        'user_id', 'residence_id', 'role', 'status',
        'approved_by', 'approved_at', 'expires_at',
    ];

    protected $casts = [
        'approved_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function residence()
    {
        return $this->belongsTo(Residence::class, 'residence_id');
    }

    /** Active = status active and not past its expiry (if any). */
    public function scopeActive($query)
    {
        return $query->where('hooey_residence_memberships.status', 'active')
            ->where(function ($q) {
                $q->whereNull('hooey_residence_memberships.expires_at')
                    ->orWhere('hooey_residence_memberships.expires_at', '>', Carbon::now());
            });
    }

    public static function activeCountForHouse(int $residenceId): int
    {
        return self::query()->active()->where('residence_id', $residenceId)->count();
    }

    public static function userHasActiveMembership(int $userId): bool
    {
        return self::query()->active()->where('user_id', $userId)->exists();
    }
}
