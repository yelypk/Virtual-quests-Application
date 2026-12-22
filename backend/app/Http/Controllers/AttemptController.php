<?php

namespace App\Http\Controllers;

use App\Http\Resources\AttemptResource;
use App\Models\Attempt;
use App\Models\Quest;
use App\Services\AttemptService;
use Illuminate\Http\Request;

class AttemptController extends Controller
{
    public function __construct(private AttemptService $service) {}

    public function start(Request $request, Quest $quest)
    {
        return new AttemptResource($this->service->start($request->user(), $quest));
    }

    public function show(Request $request, Attempt $attempt)
    {
        $this->authorizeOwner($request, $attempt);

        return new AttemptResource($this->service->status($attempt));
    }

    public function answer(Request $request, Attempt $attempt, int $taskId)
    {
        $this->authorizeOwner($request, $attempt);
        $data = $request->validate(['value' => ['present']]);

        return new AttemptResource($this->service->answer($attempt, $taskId, $data['value']));
    }

    public function finish(Request $request, Attempt $attempt)
    {
        $this->authorizeOwner($request, $attempt);

        return new AttemptResource($this->service->finish($attempt));
    }

    public function review(Request $request, Attempt $attempt)
    {
        $this->authorizeOwner($request, $attempt);
        $data = $request->validate(['rating' => ['required', 'integer', 'between:1,5'], 'review' => ['nullable', 'string', 'max:1000']]);
        $attempt = $this->service->status($attempt);
        abort_unless($attempt->finished_at, 409, 'Finish the quest before rating.');
        $attempt->update(['rating' => $data['rating'], 'review' => $data['review'] ?? null]);

        return new AttemptResource($attempt);
    }

    public function history(Request $request)
    {
        $userId = $request->user()->id;
        foreach (Attempt::where('user_id', $userId)->whereNull('finished_at')->where('expires_at', '<=', now())->cursor() as $attempt) {
            $this->service->status($attempt);
        }
        $attempts = Attempt::where('user_id', $userId)->with('quest')->latest('started_at')->paginate(20);

        return $attempts->through(fn ($attempt) => [
            'id' => $attempt->id, 'quest_id' => $attempt->quest_id, 'title' => $attempt->quest->title,
            'finished_at' => $attempt->finished_at?->toISOString(), 'score' => $attempt->score, 'rating' => $attempt->rating,
        ]);
    }

    private function authorizeOwner(Request $request, Attempt $attempt): void
    {
        abort_unless($attempt->user_id === $request->user()->id, 403);
    }
}
