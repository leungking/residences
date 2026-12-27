<?php
namespace Hooey\Residences;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\Capsule\Manager as DB;
/**
 * Dating-board privacy, integrated into residences because it keys
 * off residence certification: discussions in the dating tag are
 * visible only to certified residents (active residence membership
 * or the resident group), admins and the author, unless the author
 * explicitly sets the discussion public. Contact details are stored
 * separately and hidden unless the author turns them on.
 */
class DatingPrivacy
{
    public function __construct(private SettingsRepositoryInterface $settings) {}
    public function enabled(): bool
    {
        $v = $this->settings->get('hooey-residences.dating_privacy_enabled', '1');
        return $v === null || (string) $v !== '0';
    }
    public function tagSlug(): string
    {
        $v = trim((string) $this->settings->get('hooey-residences.dating_tag_slug', 'dating'));
        return $v === '' ? 'dating' : $v;
    }
    public function isCertified(User $actor): bool
    {
        if ($actor->isGuest()) return false;
        if ($actor->isAdmin()) return true;
        if (VerifiedResident::isVerified((int) $actor->id)) return true;
        // Resident group (default group 5 on this site, resolved by
        // setting/name so no site id is hardcoded in behaviour).
        $groupId = GroupResolver::resolveResidentIdFromSettingValue(
            $this->settings->get('hooey-residences.group_resident', ''));
        if ($groupId) {
            return DB::table('group_user')->where('user_id', (int) $actor->id)
                ->where('group_id', $groupId)->exists();
        }
        return false;
    }
    public function isDatingDiscussion(int $discussionId): bool
    {
        if (! DB::schema()->hasTable('discussion_tag') || ! DB::schema()->hasTable('tags')) return false;
        return DB::table('discussion_tag')->join('tags', 'tags.id', '=', 'discussion_tag.tag_id')
            ->where('discussion_tag.discussion_id', $discussionId)
            ->where('tags.slug', $this->tagSlug())->exists();
    }
    /** Subquery of restricted (certified-only) dating discussion ids. */
    public function restrictedIds($query)
    {
        $query->from('discussion_tag')
            ->join('tags', 'tags.id', '=', 'discussion_tag.tag_id')
            ->leftJoin('hooey_dating_privacy', 'hooey_dating_privacy.discussion_id', '=', 'discussion_tag.discussion_id')
            ->where('tags.slug', $this->tagSlug())
            ->where(function ($q) {
                $q->whereNull('hooey_dating_privacy.id')
                    ->orWhere('hooey_dating_privacy.visibility', '!=', 'public');
            })
            ->select('discussion_tag.discussion_id');
        return $query;
    }
    public function tablesReady(): bool
    {
        return DB::schema()->hasTable('hooey_dating_privacy')
            && DB::schema()->hasTable('discussion_tag')
            && DB::schema()->hasTable('tags');
    }
}
