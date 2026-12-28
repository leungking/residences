<?php

namespace Hooey\Residences;

use Flarum\Database\AbstractModel;
use Flarum\User\User;

/**
 * One 房号异议 record: a certified housemate reports another certified
 * account of the same house as 冒填/填错. Names, the house label and
 * the reported role are snapshotted at submission so the admin record
 * stays readable after a membership (or account) is removed.
 */
class HouseDispute extends AbstractModel
{
    protected $table = 'hooey_house_disputes';

    public $timestamps = true;

    public const STATUSES = HouseDisputeLogic::STATUSES;

    protected $fillable = [
        'residence_id', 'reporter_id', 'reported_user_id',
        'reporter_name', 'reported_name', 'house_label', 'reported_role',
        'reason', 'status', 'reviewed_by', 'reviewed_at', 'review_note',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    public function residence()
    {
        return $this->belongsTo(Residence::class, 'residence_id');
    }

    public function reporter()
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function reportedUser()
    {
        return $this->belongsTo(User::class, 'reported_user_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Reporter-facing shape: never carries another account's backend
     * username/email. $forAdmin adds usernames + live membership state
     * so the admin can act (incl. the existing 改房号 move) precisely.
     */
    public function toApiArray(bool $forAdmin = false): array
    {
        $data = [
            'id' => (int) $this->id,
            'residence_id' => $this->residence_id ? (int) $this->residence_id : null,
            'house_label' => $this->house_label,
            'reporter_id' => $this->reporter_id ? (int) $this->reporter_id : null,
            'reporter_name' => $this->reporter_name,
            'reported_user_id' => $this->reported_user_id ? (int) $this->reported_user_id : null,
            'reported_name' => $this->reported_name,
            'reported_role' => $this->reported_role,
            'reason' => $this->reason,
            'status' => $this->status,
            'reviewed_by' => $this->reviewed_by ? (int) $this->reviewed_by : null,
            'reviewed_at' => $this->reviewed_at ? $this->reviewed_at->toDateTimeString() : null,
            'review_note' => $this->review_note,
            'created_at' => $this->created_at ? $this->created_at->toDateTimeString() : null,
        ];

        if ($forAdmin) {
            $data['reporter_username'] = $this->reporter ? $this->reporter->username : null;
            $data['reported_username'] = $this->reportedUser ? $this->reportedUser->username : null;
            $data['reviewer_username'] = $this->reviewer ? $this->reviewer->username : null;
            $data['reported_still_member'] = $this->residence_id && $this->reported_user_id
                ? ResidenceMembership::query()->active()
                    ->where('residence_id', $this->residence_id)
                    ->where('user_id', $this->reported_user_id)->exists()
                : false;
            $data['house_member_count'] = $this->residence_id
                ? ResidenceMembership::activeCountForHouse((int) $this->residence_id)
                : 0;
        }

        return $data;
    }
}
