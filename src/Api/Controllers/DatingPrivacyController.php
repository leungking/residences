<?php
namespace Hooey\Residences\Api\Controllers;
use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Http\RequestUtil;
use Hooey\Residences\DatingPrivacy;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
/**
 * GET  /api/hooey/dating-privacy/status  enabled/logged_in/is_certified/tag_slug
 * GET  /api/hooey/dating-privacy/mine    actor's own dating posts + privacy
 * GET  /api/hooey/dating-privacy/{id}    privacy state for one discussion
 * POST /api/hooey/dating-privacy/{id}    {visibility, show_contact, contact} author/admin
 * Contact is returned only when the author turned it on (and the
 * viewer may see the discussion); the author/admin always see it.
 */
class DatingPrivacyController implements RequestHandlerInterface
{
    public function __construct(private DatingPrivacy $privacy) {}
    private function error(string $d, int $s): JsonResponse
    {
        return new JsonResponse(['errors' => [['detail' => $d]]], $s);
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $path = $request->getUri()->getPath();
        if (str_ends_with($path, '/status')) {
            return new JsonResponse(['data' => [
                'enabled' => $this->privacy->enabled(),
                'logged_in' => ! $actor->isGuest(),
                'is_certified' => $this->privacy->isCertified($actor),
                'tag_slug' => $this->privacy->tagSlug(),
            ]]);
        }
        if (str_ends_with($path, '/mine')) {
            if ($actor->isGuest()) return $this->error('请先登录。', 403);
            $rows = DB::table('discussions')
                ->join('discussion_tag', 'discussion_tag.discussion_id', '=', 'discussions.id')
                ->join('tags', 'tags.id', '=', 'discussion_tag.tag_id')
                ->leftJoin('hooey_dating_privacy', 'hooey_dating_privacy.discussion_id', '=', 'discussions.id')
                ->where('tags.slug', $this->privacy->tagSlug())
                ->where('discussions.user_id', $actor->id)
                ->whereNull('discussions.hidden_at')
                ->orderByDesc('discussions.created_at')
                ->get(['discussions.id', 'discussions.title', 'discussions.slug',
                    'hooey_dating_privacy.visibility', 'hooey_dating_privacy.show_contact',
                    'hooey_dating_privacy.contact']);
            return new JsonResponse(['data' => [
                'enabled' => $this->privacy->enabled(),
                'tag_slug' => $this->privacy->tagSlug(),
                'items' => $rows->map(fn ($r) => [
                    'discussion_id' => (int) $r->id,
                    'title' => (string) $r->title,
                    'slug' => (string) $r->slug,
                    'visibility' => $r->visibility ? (string) $r->visibility : 'certified',
                    'show_contact' => (bool) $r->show_contact,
                    'contact' => $r->contact,
                ])->values()->all(),
            ]]);
        }
        $id = (int) Arr::get($request->getAttribute('routeParameters'), 'id');
        // whereVisibleTo applies the dating scope: guests/uncertified
        // get 404 for certified-only discussions, no content leaks.
        $discussion = Discussion::query()->whereVisibleTo($actor)->find($id);
        if (! $discussion) return $this->error('帖子不存在或不可见。', 404);
        $isDating = $this->privacy->isDatingDiscussion($id);
        if (! $isDating) {
            return new JsonResponse(['data' => ['enabled' => $this->privacy->enabled(),
                'is_dating' => false, 'discussion_id' => $id]]);
        }
        $canEdit = ! $actor->isGuest()
            && ($actor->isAdmin() || (int) $actor->id === (int) $discussion->user_id);
        if ($request->getMethod() === 'POST') {
            if (! $canEdit) return $this->error('只有作者或管理员可以改隐私设置。', 403);
            $body = $request->getParsedBody();
            $body = is_array($body) ? $body : [];
            $visibility = (string) ($body['visibility'] ?? 'certified');
            if (! in_array($visibility, ['certified', 'public'], true)) {
                return $this->error('可见范围不正确。', 422);
            }
            $contact = trim((string) ($body['contact'] ?? ''));
            if (mb_strlen($contact) > 200) return $this->error('联系方式太长。', 422);
            $show = ! empty($body['show_contact']);
            if ($show && $contact === '') return $this->error('请填写联系方式。', 422);
            $now = Carbon::now('UTC')->toDateTimeString();
            DB::table('hooey_dating_privacy')->updateOrInsert(
                ['discussion_id' => $id],
                ['visibility' => $visibility, 'show_contact' => $show,
                 'contact' => $contact === '' ? null : $contact,
                 'created_at' => $now, 'updated_at' => $now]
            );
            // A public -> certified switch must not keep serving the
            // guest-cached copy: drop guest page/API caches (the site
            // guest cache, when present). Privacy changes are rare.
            foreach (['main-guest', 'api-guest'] as $dir) {
                foreach (glob(dirname(__DIR__, 6).'/storage/cache/'.$dir.'/*.cache') ?: [] as $file) {
                    @unlink($file);
                }
            }
        }
        $row = DB::schema()->hasTable('hooey_dating_privacy')
            ? DB::table('hooey_dating_privacy')->where('discussion_id', $id)->first() : null;
        $showContact = $row ? (bool) $row->show_contact : false;
        return new JsonResponse(['data' => [
            'enabled' => $this->privacy->enabled(),
            'is_dating' => true,
            'discussion_id' => $id,
            'visibility' => $row ? (string) $row->visibility : 'certified',
            'show_contact' => $showContact,
            // Default hidden: only when author enabled it, or author/admin.
            'contact' => ($showContact || $canEdit) ? ($row->contact ?? null) : null,
            'can_edit' => $canEdit,
            'is_certified' => $this->privacy->isCertified($actor),
            'logged_in' => ! $actor->isGuest(),
        ]]);
    }
}
