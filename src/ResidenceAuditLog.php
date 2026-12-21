<?php

namespace Hooey\Residences;

use Flarum\Database\AbstractModel;

class ResidenceAuditLog extends AbstractModel
{
    protected $table = 'hooey_residence_audit_log';

    public $timestamps = false;

    protected $fillable = [
        'actor_id', 'action', 'target_user_id', 'residence_id',
        'invite_id', 'detail', 'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];
}
