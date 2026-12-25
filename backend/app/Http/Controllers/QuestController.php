<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateQuestRequest;
use App\Http\Requests\ListQuestsRequest;
use App\Http\Resources\QuestResource;
use App\Models\Quest;
use App\Models\Task;
use App\Security\PrivateMedia;
use App\Services\QuestCatalogCache;
use App\Services\QuestService;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;

class QuestController extends Controller
{
    public function index(ListQuestsRequest $request, QuestCatalogCache $cache)
    {
        $filters = $request->validated();
        $mine = $request->boolean('mine');
        $page = (int) ($filters['page'] ?? 1);
        $sort = $filters['sort'] ?? 'rating';
        $query = Quest::query()->with('owner')->withCount('tasks')->withAvg('attempts', 'rating');
        if ($mine) {
            $query->whereBelongsTo($request->user(), 'owner');
        }
        if (! empty($filters['search'])) {
            $query->whereRaw('LOWER(title) LIKE ?', ['%'.mb_strtolower($filters['search']).'%']);
        }
        match ($sort) {
            'newest' => $query->latest(),
            'title' => $query->orderBy('title'),
            'rating_asc' => $query->orderByRaw('attempts_avg_rating ASC NULLS LAST'),
            default => $query->orderByRaw('attempts_avg_rating DESC NULLS LAST'),
        };

        $query->orderBy('id');
        // Only the public-to-authenticated-users, unfiltered first page is shared.
        // Do not let arbitrary search terms or page numbers expand the cache.
        if ($mine || ! empty($filters['search']) || $page !== 1) {
            return QuestResource::collection($query->paginate(20, ['*'], 'page', $page));
        }

        $snapshot = $cache->remember($sort, function () use ($query, $request) {
            $paginator = $query->paginate(20, ['*'], 'page', 1);

            return [
                'data' => $paginator->getCollection()->map(
                    fn (Quest $quest) => (new QuestResource($quest))->resolve($request)
                )->all(),
                'total' => $paginator->total(),
            ];
        });

        // Rebuild the paginator per request. Never cache generated URLs, response
        // headers, cookies, session data, or Eloquent models with their relations.
        return JsonResource::collection(new LengthAwarePaginator(
            $snapshot['data'], $snapshot['total'], 20, 1,
            ['path' => Paginator::resolveCurrentPath()]
        ));
    }

    public function show(Quest $quest)
    {
        return new QuestResource($quest->load('owner')->loadCount('tasks')->loadAvg('attempts', 'rating'));
    }

    public function store(CreateQuestRequest $request, QuestService $service, QuestCatalogCache $cache)
    {
        $quest = $service->create($request->user(), $request->validated());
        $cache->invalidate(); // The service has successfully committed the quest.

        return (new QuestResource($quest))->response()->setStatusCode(201);
    }

    public function media(Task $task, PrivateMedia $media)
    {
        abort_unless($task->media_type, 404);

        return $media->response($task->media_path, 'quest-media', $task->media_type);
    }
}
