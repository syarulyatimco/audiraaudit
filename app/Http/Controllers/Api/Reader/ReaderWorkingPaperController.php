<?php

namespace App\Http\Controllers\Api\Reader;

use App\Http\Controllers\Controller;
use App\Models\CoachingNote;
use App\Models\Engagement;
use App\Models\ReviewNote;
use App\Models\WorkingPaper;
use App\Services\Reader\ReaderPresenter;
use App\Services\WorkingPapers\WorkingPaperService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Sign-offs and review notes from Excel. Every rule (segregation, gates, locks) stays in WorkingPaperService. */
class ReaderWorkingPaperController extends Controller
{
    public function __construct(private WorkingPaperService $service) {}

    public function show(Request $request, Engagement $engagement, WorkingPaper $workingPaper): JsonResponse
    {
        Gate::authorize('view', $engagement);

        return $this->payload($request, $engagement, $workingPaper);
    }

    public function signoff(Request $request, Engagement $engagement, WorkingPaper $workingPaper): JsonResponse
    {
        Gate::authorize('view', $engagement);
        $role = $request->validate(['role' => ['required', Rule::in(['preparer', 'reviewer', 'final_reviewer'])]])['role'];
        match ($role) {
            'preparer' => $this->service->signAsPreparer($workingPaper, $request->user()),
            'reviewer' => $this->service->signAsReviewer($workingPaper, $request->user()),
            'final_reviewer' => $this->service->signAsFinalReviewer($workingPaper, $request->user()),
        };

        return $this->payload($request, $engagement, $workingPaper->fresh());
    }

    public function returnToPreparer(Request $request, Engagement $engagement, WorkingPaper $workingPaper): JsonResponse
    {
        Gate::authorize('view', $engagement);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:5000']])['reason'];
        $this->service->returnToPreparer($workingPaper, $reason, $request->user());

        return $this->payload($request, $engagement, $workingPaper->fresh());
    }

    public function coach(Request $request, Engagement $engagement, WorkingPaper $workingPaper): JsonResponse
    {
        Gate::authorize('view', $engagement);
        $data = $request->validate(['body' => ['required', 'string', 'max:5000'], 'coachee' => ['nullable', 'uuid']]);
        $coachee = isset($data['coachee']) ? \App\Models\User::whereIn('id', $engagement->members()->pluck('user_id'))->where('uuid', $data['coachee'])->firstOrFail() : null;
        $this->service->addCoachingNote($workingPaper, $data['body'], $coachee, $request->user());

        return $this->payload($request, $engagement, $workingPaper->fresh(), 201);
    }

    public function readCoaching(Request $request, Engagement $engagement, WorkingPaper $workingPaper, CoachingNote $coachingNote): JsonResponse
    {
        Gate::authorize('view', $engagement);
        $this->service->acknowledgeCoachingNote($coachingNote, $request->user());

        return $this->payload($request, $engagement, $workingPaper->fresh());
    }

    public function raiseNote(Request $request, Engagement $engagement, WorkingPaper $workingPaper): JsonResponse
    {
        Gate::authorize('view', $engagement);
        $body = $request->validate(['body' => ['required', 'string', 'max:5000']])['body'];
        $this->service->raiseNote($workingPaper, $body, $request->user());

        return $this->payload($request, $engagement, $workingPaper->fresh(), 201);
    }

    public function respond(Request $request, Engagement $engagement, WorkingPaper $workingPaper, ReviewNote $reviewNote): JsonResponse
    {
        Gate::authorize('view', $engagement);
        $response = $request->validate(['response' => ['required', 'string', 'max:5000']])['response'];
        $this->service->respondToNote($reviewNote, $response, $request->user());

        return $this->payload($request, $engagement, $workingPaper->fresh());
    }

    public function clear(Request $request, Engagement $engagement, WorkingPaper $workingPaper, ReviewNote $reviewNote): JsonResponse
    {
        Gate::authorize('view', $engagement);
        $this->service->clearNote($reviewNote, $request->user());

        return $this->payload($request, $engagement, $workingPaper->fresh());
    }

    private function payload(Request $request, Engagement $engagement, WorkingPaper $wp, int $status = 200): JsonResponse
    {
        $wp->load(['activeSignoffs.user', 'reviewNotes.raiser', 'reviewNotes.responder', 'documents.currentVersion', 'coachingNotes.author', 'coachingNotes.coachee', 'coachingNotes.acknowledger']);
        $engagement->loadMissing('members.user');

        return response()->json([
            'working_paper' => ReaderPresenter::workingPaper($wp, $request->user(), $engagement),
            'permissions' => ReaderPresenter::permissions($request, $engagement),
        ], $status);
    }
}
