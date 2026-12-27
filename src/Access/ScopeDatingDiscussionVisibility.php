<?php
namespace Hooey\Residences\Access;
use Flarum\User\User;
use Hooey\Residences\DatingPrivacy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
class ScopeDatingDiscussionVisibility
{
    public function __construct(private DatingPrivacy $privacy) {}
    public function __invoke(User $actor, Builder $query, string $ability = 'view'): void
    {
        if (Str::startsWith($ability, 'view') && $ability !== 'view') return;
        if (! $this->privacy->enabled() || ! $this->privacy->tablesReady()) return;
        if ($this->privacy->isCertified($actor)) return;
        $actorId = (int) $actor->id;
        $privacy = $this->privacy;
        $query->where(function ($q) use ($actorId, $privacy) {
            $q->whereNotIn('discussions.id', function ($sub) use ($privacy) {
                $privacy->restrictedIds($sub);
            });
            if ($actorId > 0) $q->orWhere('discussions.user_id', $actorId);
        });
    }
}
