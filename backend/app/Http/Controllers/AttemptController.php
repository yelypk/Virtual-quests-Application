<?php

namespace App\Http\Controllers;

use App\Http\Requests\PaginationRequest;
use App\Http\Requests\SubmitAnswerRequest;
use App\Http\Requests\SubmitReviewRequest;
use App\Http\Resources\AttemptResource;
use App\Models\Attempt;
use App\Models\Quest;
use App\Services\AttemptService;
use App\Services\QuestCatalogCache;
use Illuminate\Http\Request;

class AttemptController extends Controller
{
    public function __construct(private AttemptService $service) {}

    public function start(Request $request, Quest $quest)
    {
        return new AttemptResource($this->service->start($request->user(), $quest));
    }

    public function show(Attempt $attempt)
    {
        return new AttemptResource($this->service->status($attempt));
    }

    public function answer(SubmitAnswerRequest $request, Attempt $attempt, int $taskId)
    {
        $data = $request->validated();

        return new AttemptResource($this->service->answer($attempt, $taskId, $data['value']));
    }

    public function finish(Attempt $attempt)
    {
        return new AttemptResource($this->service->finish($attempt));
    }

    public function review(SubmitReviewRequest $request, Attempt $attempt, QuestCatalogCache $cache)
    {
        $data = $request->validated();
        $attempt = $this->service->status($attempt);
        abort_unless($attempt->finished_at, 409, 'Finish the quest before rating.');
        $attempt->update(['rating' => $data['rating'], 'review' => $data['review'] ?? null]);
        if ($attempt->wasChanged('rating')) {
            $cache->invalidate();
        }

        return new AttemptResource($attempt);
    }

    public function history(PaginationRequest $request)
    {
        $user = $request->user();
        foreach ($user->attempts()->whereNull('finished_at')->where('expires_at', '<=', now())->cursor() as $attempt) {
            $this->service->status($attempt);
        }
        $attempts = $user->attempts()->with('quest')->latest('started_at')->paginate(20);

        return $attempts->through(fn ($attempt) => [
            'id' => $attempt->id, 'quest_id' => $attempt->quest_id, 'title' => $attempt->quest->title,
            'finished_at' => $attempt->finished_at?->toISOString(), 'score' => $attempt->score, 'rating' => $attempt->rating,
        ]);
    }
}
