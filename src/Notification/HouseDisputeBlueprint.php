<?php

namespace Hooey\Residences\Notification;

use Flarum\Database\AbstractModel;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\User\User;

/**
 * In-site 房号异议 notification. Subject is the reported account;
 * recipients are always admins + reporter + reported (see
 * HouseDisputeService), so the reason/review note in the payload only
 * ever reaches those parties. Status: submitted | rejected | revoked.
 */
class HouseDisputeBlueprint implements BlueprintInterface, AlertableInterface
{
    public function __construct(
        public User $reportedUser,
        public string $status,
        public int $disputeId,
        public ?string $houseLabel = null,
        public ?string $reporterName = null,
        public ?string $reportedName = null,
        public ?string $reason = null,
        public ?string $reviewNote = null,
        public ?User $fromUser = null,
    ) {
    }

    public function getSubject(): ?AbstractModel
    {
        return $this->reportedUser;
    }

    public function getFromUser(): ?User
    {
        return $this->fromUser;
    }

    public function getData(): mixed
    {
        return [
            'status' => $this->status,
            'dispute_id' => $this->disputeId,
            'house_label' => $this->houseLabel,
            'reporter_name' => $this->reporterName,
            'reported_name' => $this->reportedName,
            'reason' => $this->reason,
            'review_note' => $this->reviewNote,
        ];
    }

    public static function getType(): string
    {
        return 'houseDispute';
    }

    public static function getSubjectModel(): string
    {
        return User::class;
    }
}
