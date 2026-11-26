<?php

namespace App\Services\WorkingPapers;

use App\Enums\EngagementRole;
use App\Models\Engagement;
use App\Models\User;
use App\Support\Audit\ActivityLogger;
use App\Support\EngagementGuard;
use Illuminate\Validation\ValidationException;

/**
 * Who may sign each level of a working paper on an engagement (ADR-055).
 *
 * Levels: prepare → review → final_review. The engagement's own setting (chosen by whoever manages
 * the engagement team) wins over the firm default in config('audira.signoff_hierarchy'). EQR
 * reviewers never sign working papers. Segregation (three different people) is enforced by
 * WorkingPaperService, whatever the hierarchy says.
 */
class SignoffHierarchy
{
    public const LEVELS = ['prepare' => 'Prepare', 'review' => 'Review', 'final_review' => 'Final review'];

    /** Engagement roles that can appear in a hierarchy, most senior first. */
    public const ROLES = ['engagement_partner', 'manager', 'senior', 'staff'];

    public function __construct(private ActivityLogger $logger) {}

    /** @return array<string, list<string>> level => engagement role values */
    public function for(Engagement $engagement): array
    {
        $default = config('audira.signoff_hierarchy');
        $own = is_array($engagement->signoff_hierarchy) ? $engagement->signoff_hierarchy : [];
        $out = [];
        foreach (array_keys(self::LEVELS) as $level) {
            $roles = $own[$level] ?? $default[$level] ?? [];
            $out[$level] = array_values(array_intersect(self::ROLES, $roles));
        }

        return $out;
    }

    public function isCustom(Engagement $engagement): bool
    {
        return is_array($engagement->signoff_hierarchy) && $engagement->signoff_hierarchy !== [];
    }

    public function allows(User $user, Engagement $engagement, string $level): bool
    {
        $role = $engagement->roleOf($user);

        return $role !== null && $role !== EngagementRole::EqrReviewer && in_array($role->value, $this->for($engagement)[$level] ?? [], true);
    }

    /** May review or final-review (used for returning papers and raising review notes). */
    public function isReviewerLevel(User $user, Engagement $engagement): bool
    {
        return $this->allows($user, $engagement, 'review') || $this->allows($user, $engagement, 'final_review');
    }

    /**
     * @param  array<string, mixed>  $levels  level => list of role values
     */
    public function update(Engagement $engagement, array $levels, User $actor): void
    {
        EngagementGuard::assertEditable($engagement);
        $clean = [];
        foreach (array_keys(self::LEVELS) as $level) {
            $roles = array_values(array_intersect(self::ROLES, array_map('strval', (array) ($levels[$level] ?? []))));
            if ($roles === []) {
                throw ValidationException::withMessages(["hierarchy.{$level}" => 'Choose at least one role for '.strtolower(self::LEVELS[$level]).'.']);
            }
            $clean[$level] = $roles;
        }

        $before = $this->for($engagement);
        $engagement->forceFill(['signoff_hierarchy' => $clean])->save();
        $this->logger->log('engagement.signoff_hierarchy_changed', "Working-paper sign-off hierarchy changed on {$engagement->code}", $engagement,
            ['before' => $before, 'after' => $clean], $actor);
    }

    /** "Manager, Engagement partner" for display. */
    public static function label(array $roles): string
    {
        return implode(', ', array_map(fn ($r) => EngagementRole::from($r)->label(), $roles));
    }
}
