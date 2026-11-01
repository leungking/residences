<?php

namespace Hooey\Residences\Api\Controllers;

use Hooey\Residences\Residence;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Guest-usable house search for the registration form.
 *
 * Returns only the fields the form needs (id + community/building/unit/
 * room_no) and never any owner or membership information. Queries shorter
 * than 2 characters return an empty list; at most 20 rows are returned.
 */
class SearchResidencesController implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $params = $request->getQueryParams();
        $q = trim((string) ($params['q'] ?? ''));

        if (mb_strlen($q) < 2) {
            return new JsonResponse(['data' => []]);
        }

        $q = mb_substr($q, 0, 50);
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';

        $rows = Residence::query()
            ->where(function ($query) use ($like) {
                $query->where('community', 'like', $like)
                    ->orWhere('building', 'like', $like)
                    ->orWhere('unit', 'like', $like)
                    ->orWhere('room_no', 'like', $like);
            })
            ->orderBy('community')
            ->orderBy('building')
            ->orderBy('unit')
            ->orderBy('room_no')
            ->limit(20)
            ->get(['id', 'community', 'building', 'unit', 'room_no']);

        $data = [];

        foreach ($rows as $r) {
            $data[] = [
                'id' => $r->id,
                'community' => $r->community,
                'building' => $r->building,
                'unit' => $r->unit,
                'room_no' => $r->room_no,
            ];
        }

        return new JsonResponse(['data' => $data]);
    }
}
