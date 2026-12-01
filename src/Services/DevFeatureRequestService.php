<?php

namespace Platform\Dev\Services;

use Illuminate\Support\Collection;
use Platform\Dev\Models\DevIssue;
use Platform\Dev\Models\DevPackage;

/**
 * Turns an incoming feature request into a DevIssue on a package's inbox board.
 * Shared by the HTTP ingest endpoint (FeatureIngestController) and in-process
 * callers such as the core Terminal "Feature Request" tab.
 */
class DevFeatureRequestService
{
    public function __construct(private DevPackageService $packages)
    {
    }

    /**
     * All packages of a team, for manual target selection in UIs.
     *
     * @return Collection<int, DevPackage>
     */
    public function packagesForTeam(int $teamId): Collection
    {
        return DevPackage::where('team_id', $teamId)->orderBy('name')->get();
    }

    /**
     * Resolve the package for a platform module within a team. Prefers the
     * explicit module_key mapping; falls back to loose name matching for
     * packages that have not been mapped yet.
     */
    public function resolveForModule(int $teamId, ?string $moduleKey): ?DevPackage
    {
        if (!$moduleKey) {
            return null;
        }

        $mapped = DevPackage::where('team_id', $teamId)
            ->where('module_key', $moduleKey)
            ->first();

        return $mapped ?? $this->resolvePackageByKey($teamId, $moduleKey);
    }

    /**
     * Persist the explicit mapping of a package to a platform module. Clears the
     * mapping from any other package in the team that currently claims the same
     * module, so a module always points to exactly one package.
     */
    public function mapModule(DevPackage $package, string $moduleKey): DevPackage
    {
        DevPackage::where('team_id', $package->team_id)
            ->where('module_key', $moduleKey)
            ->where('id', '!=', $package->id)
            ->update(['module_key' => null]);

        $package->update(['module_key' => $moduleKey]);

        return $package->refresh();
    }

    /**
     * Resolve a DevPackage by a loose key (module key or package name) within a
     * team. Tries exact name, prefix-stripped name, and kebab suffix.
     */
    public function resolvePackageByKey(int $teamId, ?string $key): ?DevPackage
    {
        if (!$key) {
            return null;
        }

        foreach (DevPackage::where('team_id', $teamId)->get() as $package) {
            if ($package->name === $key) {
                return $package;
            }

            $shortName = preg_replace('/^platforms?-/', '', $package->name);
            if ($shortName === $key) {
                return $package;
            }

            if (str_ends_with($package->name, '-' . $key)) {
                return $package;
            }
        }

        return null;
    }

    /**
     * Recent feature-request issues of a package, newest first, as plain arrays
     * so in-process callers (core Feature tab) stay decoupled from DevIssue.
     *
     * Each row: id, title, type (bug|change|ui|idea|null), labels[], priority,
     *   state (inbox|building|waiting|done), state_label, done, created_at (ISO),
     *   agent_branch, agent_summary.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recentForPackage(DevPackage $package, int $limit = 12): array
    {
        $board = $package->boards()->where('type', 'inbox')->first();
        if (!$board) {
            return [];
        }

        return DevIssue::where('dev_board_id', $board->id)
            ->whereJsonContains('labels', 'feature-request')
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (DevIssue $i) => $this->toRow($i))
            ->all();
    }

    /** Known request types (mirrors the core Feature tab); used to pull the type off an issue's labels. */
    private const TYPES = ['bug', 'change', 'ui', 'idea'];

    /** Shape one issue into a decoupled row with a derived lifecycle state. */
    private function toRow(DevIssue $issue): array
    {
        $labels = (array) ($issue->labels ?? []);
        $type = null;
        foreach (self::TYPES as $t) {
            if (in_array($t, $labels, true)) {
                $type = $t;
                break;
            }
        }

        [$state, $stateLabel] = $this->deriveState($issue);

        return [
            'id' => $issue->id,
            'title' => $issue->title,
            'type' => $type,
            'labels' => array_values(array_diff($labels, ['feature-request'])),
            'priority' => $issue->priority?->value ?? 'normal',
            'state' => $state,
            'state_label' => $stateLabel,
            'done' => (bool) $issue->is_done,
            'created_at' => optional($issue->created_at)->toIso8601String(),
            'agent_branch' => $issue->agent_branch,
            'agent_summary' => $issue->agent_summary,
        ];
    }

    /** @return array{0:string,1:string} [state, label] */
    private function deriveState(DevIssue $issue): array
    {
        if ($issue->is_done || $issue->status === 'closed' || $issue->agent_completed_at) {
            return ['done', 'erledigt'];
        }
        if ($issue->agent_waiting_at) {
            return ['waiting', 'Agent wartet'];
        }
        if ($issue->agent_locked_at) {
            return ['building', 'Agent baut'];
        }

        return ['inbox', 'Inbox'];
    }

    /**
     * Create a feature-request issue on the package's inbox board.
     *
     * $data keys: title (required), description, priority, story_points,
     *   labels[], instance, submitted_by, url, extra[], created_by_user_id.
     */
    public function create(DevPackage $package, array $data): DevIssue
    {
        $board = $this->packages->getOrCreateInboxBoard($package);

        $instance = $data['instance'] ?? null;

        $labels = array_values(array_unique(array_filter(array_merge(
            ['feature-request'],
            $data['labels'] ?? [],
            $instance ? [$instance] : []
        ))));

        return DevIssue::create([
            'dev_board_id' => $board->id,
            'team_id' => $package->team_id,
            'created_by_user_id' => $data['created_by_user_id']
                ?? $package->user_in_charge_id
                ?? $package->created_by_user_id,
            'title' => $data['title'],
            'description' => $this->buildDescription($data, $instance),
            'priority' => $data['priority'] ?? 'normal',
            'story_points' => $data['story_points'] ?? null,
            'labels' => $labels,
        ]);
    }

    /**
     * Compose a markdown description from the request body and its metadata.
     */
    public function buildDescription(array $data, ?string $instance): string
    {
        $lines = array_filter([
            $data['description'] ?? null,
            !empty($data['description']) ? '' : null,
            !empty($data['submitted_by']) ? "**Submitted by:** {$data['submitted_by']}" : null,
            $instance ? "**Instance:** {$instance}" : null,
            !empty($data['url']) ? "**URL:** {$data['url']}" : null,
        ], fn ($line) => $line !== null);

        if (!empty($data['extra'])) {
            $lines[] = '';
            $lines[] = '**Extra:**';
            foreach ($data['extra'] as $key => $value) {
                $rendered = is_scalar($value) ? $value : json_encode($value);
                $lines[] = "- {$key}: {$rendered}";
            }
        }

        return implode("\n", $lines);
    }
}
