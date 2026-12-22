<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateQuestRequest;
use App\Http\Resources\QuestResource;
use App\Models\Attempt;
use App\Models\Quest;
use App\Models\Task;
use App\Services\QuestService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class QuestController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'sort' => ['nullable', 'in:rating,rating_asc,newest,title'],
            'page' => ['nullable', 'integer', 'min:1'],
            'mine' => ['nullable', 'boolean'],
        ]);
        $query = Quest::query()->with('owner')->withCount('tasks')->withAvg('attempts', 'rating');
        if ($request->boolean('mine')) {
            $query->where('owner_id', $request->user()->id);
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

    public function media(Request $request, Task $task)
    {
        abort_unless($task->media_path && Storage::disk('local')->exists($task->media_path), 404);
        abort_unless(Quest::whereKey($task->quest_id)->where('owner_id', $request->user()->id)->exists()
            || Attempt::where('quest_id', $task->quest_id)->where('user_id', $request->user()->id)->exists(), 403);

        return response()->file(Storage::disk('local')->path($task->media_path), [
            'Content-Type' => $task->media_type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
