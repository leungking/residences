<?php

namespace Hooey\Residences\Notification;

use Flarum\Database\AbstractModel;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\User\User;

class RoleBlueprint implements BlueprintInterface, AlertableInterface
{
    public function __construct(
        public User $user,
        public string $role,
        public string $status,
        public ?string $note = null,
        public ?User $fromUser = null,
    ) {
    }

    public function getSubject(): ?AbstractModel
    {
        return $this->user;
    }

    public function getFromUser(): ?User
    {
        return $this->fromUser;
    }

    public function getData(): mixed
    {
        return [
            'role' => $this->role,
            'status' => $this->status,
            'note' => $this->note,
            'applicant_name' => $this->user->display_name,
        ];
    }

    public static function getType(): string
    {
        return 'residenceRole';
    }

    public static function getSubjectModel(): string
    {
        return User::class;
    }
}
