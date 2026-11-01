<?php

namespace Hooey\Residences;

use Flarum\Database\AbstractModel;
use Flarum\User\User;

class InviteRedemption extends AbstractModel
{
    protected $table = 'hooey_invite_redemptions';

    public $timestamps = true;

    protected $fillable = ['invite_code_id', 'user_id', 'residence_id'];

    public function code()
    {
        return $this->belongsTo(InviteCode::class, 'invite_code_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function residence()
    {
        return $this->belongsTo(Residence::class, 'residence_id');
    }
}
