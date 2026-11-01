<?php

namespace Hooey\Residences;

use Flarum\Database\AbstractModel;
use Flarum\User\User;

class ResidenceMembership extends AbstractModel
{
    protected $table = 'hooey_residence_memberships';

    public $timestamps = true;

    protected $fillable = ['user_id', 'residence_id'];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function residence()
    {
        return $this->belongsTo(Residence::class, 'residence_id');
    }
}
