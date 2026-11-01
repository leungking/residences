<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Flarum\Group\Group;
use Flarum\Settings\SettingsRepositoryInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Editable group mappings (resident / merchant / official). Previously
 * these could only be changed in the database directly.
 */
class AdminSettingsController implements RequestHandlerInterface
{
    use RequiresAdmin;

    private const KEYS = [
        'group_resident' => 'hooey-residences.group_resident',
        'group_merchant' => 'hooey-residences.group_merchant',
        'group_official' => 'hooey-residences.group_official',
    ];

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->assertAdmin($request);

        if (strtoupper($request->getMethod()) === 'PATCH') {
            return $this->update($request);
        }

        return $this->show();
    }

    private function show(): ResponseInterface
    {
        $data = [];
        $groups = Group::whereIn('id', $this->currentValues())->get()->keyBy('id');

        foreach (self::KEYS as $field => $key) {
            $id = (int) ($this->settings->get($key) ?: 0);
            $data[$field] = [
                'group_id' => $id > 0 ? $id : null,
                'group_name' => $id > 0 && isset($groups[$id]) ? $groups[$id]->name_singular : null,
            ];
        }

        return new JsonResponse(['data' => $data]);
    }

    private function update(ServerRequestInterface $request): ResponseInterface
    {
        $input = $this->body($request);

        foreach (self::KEYS as $field => $key) {
            if (! array_key_exists($field, $input)) {
                continue;
            }

            $groupId = (int) $input[$field];

            if ($groupId <= 0 || ! Group::where('id', $groupId)->exists()) {
                return new JsonResponse(['errors' => [['detail' => '组不存在：'.$field]]], 422);
            }

            $this->settings->set($key, (string) $groupId);
        }

        return $this->show();
    }

    private function currentValues(): array
    {
        $ids = [];

        foreach (self::KEYS as $key) {
            $id = (int) ($this->settings->get($key) ?: 0);

            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
