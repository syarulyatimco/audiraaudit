<?php

namespace App\Http\Controllers\Engagements;

use App\Enums\EngagementRole;
use App\Http\Controllers\Controller;
use App\Models\Engagement;
use App\Models\EngagementMember;
use App\Models\User;
use App\Services\Engagements\EngagementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class EngagementTeamController extends Controller
{
    public function store(Request $request, Engagement $engagement, EngagementService $service): RedirectResponse
    {
        Gate::authorize('manageTeam', $engagement);

        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'role' => ['required', Rule::enum(EngagementRole::class), Rule::notIn([EngagementRole::EngagementPartner->value])],
        ]);
        $user = User::where('firm_id', $request->user()->firm_id)->findOrFail($data['user_id']);

        $service->addMember($engagement, $user, EngagementRole::from($data['role']), $request->user());

        return back()->with('status', "{$user->name} added to the team.");
    }

    public function destroy(Request $request, Engagement $engagement, EngagementMember $member, EngagementService $service): RedirectResponse
    {
        Gate::authorize('manageTeam', $engagement);
        $service->removeMember($member, $request->user());

        return back()->with('status', 'Team member removed.');
    }

    /** Who may prepare, review and final-review working papers on this engagement (ADR-055). */
    public function updateHierarchy(Request $request, Engagement $engagement, \App\Services\WorkingPapers\SignoffHierarchy $hierarchy): RedirectResponse
    {
        Gate::authorize('manageTeam', $engagement);
        $roles = \App\Services\WorkingPapers\SignoffHierarchy::ROLES;
        $data = $request->validate([
            'hierarchy' => ['required', 'array'],
            'hierarchy.prepare' => ['required', 'array'], 'hierarchy.prepare.*' => [Rule::in($roles)],
            'hierarchy.review' => ['required', 'array'], 'hierarchy.review.*' => [Rule::in($roles)],
            'hierarchy.final_review' => ['required', 'array'], 'hierarchy.final_review.*' => [Rule::in($roles)],
        ], ['hierarchy.*.required' => 'Choose at least one role for each level.']);
        $hierarchy->update($engagement, $data['hierarchy'], $request->user());

        return back()->with('status', 'Sign-off hierarchy saved. It applies to sign-offs from now on.');
    }

    public function replacePartner(Request $request, Engagement $engagement, EngagementService $service): RedirectResponse
    {
        Gate::authorize('manageTeam', $engagement);
        abort_unless($request->user()->hasPermission('engagements.view_all'), 403, 'Only partners or firm admins can reassign the engagement partner.');

        $data = $request->validate(['user_id' => ['required', 'integer']]);
        $user = User::where('firm_id', $request->user()->firm_id)->findOrFail($data['user_id']);
        $service->replacePartner($engagement, $user, $request->user());

        return back()->with('status', "{$user->name} is now the engagement partner.");
    }
}
