<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateQuestRequest;
use App\Http\Requests\ListQuestsRequest;
use App\Http\Resources\QuestResource;
use App\Models\Quest;
use App\Models\Task;
use App\Security\PrivateMedia;
use App\Services\QuestService;

class QuestController extends Controller
{
    public function index(ListQuestsRequest $request)
    {
        $filters = $request->validated();
        $query = Quest::query()->with('owner')->withCount('tasks')->withAvg('attempts', 'rating');
        if ($request->boolean('mine')) {
            $query->whereBelongsTo($request->user(), 'owner');
        }
        if (! empty($filters['search'])) {
            $query->whereRaw('LOWER(title) LIKE ?', ['%'.mb_strtolower($filters['search']).'%']);
        }
        match ($filters['sort'] ?? 'rating') {
            'newest' => $query->latest(),
            'title' => $query->orderBy('title'),
            'rating_asc' => $query->orderByRaw('attempts_avg_rating ASC NULLS LAST'),
            default => $query->orderByRaw('attempts_avg_rating DESC NULLS LAST'),
        };

        return QuestResource::collection($query->orderBy('id')->paginate(20));
    }

    public function show(Quest $quest)
    {
        return new QuestResource($quest->load('owner')->loadCount('tasks')->loadAvg('attempts', 'rating'));
    }

    public function store(CreateQuestRequest $request, QuestService $service)
    {
        return (new QuestResource($service->create($request->user(), $request->validated())))
            ->response()->setStatusCode(201);
    }

    public function media(Task $task, PrivateMedia $media)
    {
        abort_unless($task->media_type, 404);

        return $media->response($task->media_path, 'quest-media', $task->media_type);
    }
}
