<?php

namespace Hooey\Residences;

use Flarum\Database\AbstractModel;
use Flarum\User\User;

class ResidenceCorrection extends AbstractModel
{
    protected $table = 'hooey_residence_corrections';

    public $timestamps = true;

    public const STATUSES = ['pending', 'approved', 'rejected'];

    protected $fillable = [
        'user_id', 'current_residence_id', 'requested_residence_id',
        'reason', 'status', 'reviewed_by', 'reviewed_at', 'review_note',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function currentResidence()
    {
        return $this->belongsTo(Residence::class, 'current_residence_id');
    }

    public function requestedResidence()
    {
        return $this->belongsTo(Residence::class, 'requested_residence_id');
    }
}
