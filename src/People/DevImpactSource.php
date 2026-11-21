<?php

namespace Platform\Dev\People;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\Relation;
use Platform\Dev\Enums\IssueStoryPoints;
use Platform\Dev\Models\DevBoard;
use Platform\Dev\Models\DevIssue;
use Platform\Dev\Models\DevPackage;
use Platform\People\Support\ImpactSourceBase;

/**
 * Wirkungs-Quelle des Dev-Moduls für people (Registry-Muster, lose gekoppelt).
 *
 * Liefert nur die WORK-Facette: im Zeitraum erledigte Issues je Mitarbeiter. Zuordnung über
 * user_in_charge_id (der Verantwortliche ist der, dessen Arbeit es ist — Mensch wie Agent).
 *
 * „Erledigt" = is_done mit done_at im Zeitraum. DevIssue::close() setzt beides (Board-Toggle,
 * Agent-complete, UpdateIssueTool status=closed/is_done=true); done_at ist der Abschluss-Zeitpunkt.
 *
 * Wieder geöffnet: Dev hält das nicht günstig fest — reopen() setzt is_done=false und done_at=null,
 * es bleibt keine Spur am Datensatz (nur im Activity-Log). reopened ist darum immer false.
 *
 * Registrierung in DevServiceProvider::boot() nur, wenn people geladen ist (diese Klasse erbt
 * von einer people-Klasse und darf ohne people nie instanziiert werden).
 */
class DevImpactSource extends ImpactSourceBase
{
    /**
     * Nicht-dokumentierende agent_summary-Werte: Rückfrage/Fehler-Notizen des Workers bleiben nach
     * einem späteren (menschlichen) Abschluss stehen und sagen nichts über die erledigte Arbeit.
     */
    protected const NON_DOCUMENTING_SUMMARY_PREFIXES = ['RÜCKFRAGE:', 'TRIAGE-RÜCKFRAGE:', 'FAILED:'];

    public function key(): string
    {
        return 'dev';
    }

    public function work(int $teamId, array $subjects, CarbonInterface $from, CarbonInterface $to): array
    {
        // user_id → employee_id (Subjekte ohne User haben keine Dev-Issues).
        $employeeByUser = [];
        foreach ($subjects as $subject) {
            $userId = $subject['user_id'] ?? null;
            if ($userId) {
                $employeeByUser[(int) $userId] = (int) $subject['employee_id'];
            }
        }
        if (empty($employeeByUser)) {
            return [];
        }

        // Team-Scope wie die Dev-Listen-Tools (ListIssuesTool: exakt team_id, keine Kind-Teams).
        $issues = DevIssue::query()
            ->where('team_id', $teamId)
            ->whereIn('user_in_charge_id', array_keys($employeeByUser))
            ->where('is_done', true)
            ->whereBetween('done_at', [$from, $to])
            ->get();

        if ($issues->isEmpty()) {
            return [];
        }

        // Board → Package in einem Query (Package ist der Kontext; dev_board hat keinen Morph-Alias).
        $packageByBoard = DevBoard::query()
            ->withTrashed()
            ->whereIn('id', $issues->pluck('dev_board_id')->filter()->unique()->all())
            ->pluck('dev_package_id', 'id')
            ->all();

        $minutes = $this->bookedMinutes($issues->pluck('id')->all());
        $issueAlias = $this->morphAlias(DevIssue::class, 'dev_issue');
        $packageAlias = $this->morphAlias(DevPackage::class, 'dev_package');

        $rows = [];
        foreach ($issues as $issue) {
            $userId = (int) $issue->user_in_charge_id;
            $employeeId = $employeeByUser[$userId] ?? null;
            if ($employeeId === null || ! $issue->done_at) {
                continue;
            }

            $contextRefs = [$issueAlias.':'.$issue->id];
            $packageId = $packageByBoard[$issue->dev_board_id] ?? null;
            if ($packageId) {
                $contextRefs[] = $packageAlias.':'.$packageId;
            }

            $rows[] = [
                'employee_id' => $employeeId,
                'ref' => $issueAlias.':'.$issue->id,
                'title' => $issue->title,
                'points' => $issue->story_points instanceof IssueStoryPoints ? $issue->story_points->points() : null,
                'accepted_at' => $issue->done_at,
                'documented' => $this->isDocumented($issue),
                'reopened' => false, // siehe Klassen-Doc: Dev hält ein Wiederöffnen nicht fest
                'minutes' => $minutes[$issue->id][$userId] ?? null,
                'context_refs' => $contextRefs,
                'self_initiated' => (int) $issue->created_by_user_id === $userId,
            ];
        }

        return $rows;
    }

    /**
     * „Dokumentiert" = nachvollziehbar, WAS getan wurde bzw. dass das Vereinbarte erfüllt ist:
     *  - eine inhaltliche agent_summary (Abschluss-Notiz des Workers aus complete; Rückfrage/
     *    Fehler-Notizen zählen nicht), ODER
     *  - eine DoD (acceptance_criteria, Liste von {text, checked}), die nicht leer und vollständig
     *    abgehakt ist. Eine nur teilweise abgehakte DoD zählt bewusst nicht.
     */
    protected function isDocumented(DevIssue $issue): bool
    {
        $summary = trim((string) $issue->agent_summary);
        if ($summary !== '') {
            $isMarker = false;
            foreach (self::NON_DOCUMENTING_SUMMARY_PREFIXES as $prefix) {
                if (str_starts_with($summary, $prefix)) {
                    $isMarker = true;
                    break;
                }
            }
            if (! $isMarker) {
                return true;
            }
        }

        $criteria = is_array($issue->acceptance_criteria) ? $issue->acceptance_criteria : [];
        if (empty($criteria)) {
            return false;
        }
        foreach ($criteria as $item) {
            if (! is_array($item) || empty($item['checked'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Gebuchte Minuten je Issue und User (Organization-Zeiteinträge, DevIssue nutzt HasTimeEntries).
     * Ein Aggregat-Query; ohne organization-Modul leer (→ minutes null). context_type kann FQCN
     * oder Morph-Alias sein — beides wird gezählt.
     *
     * @param  array<int,int>  $issueIds
     * @return array<int,array<int,int>> issue_id → user_id → minutes
     */
    protected function bookedMinutes(array $issueIds): array
    {
        $entryClass = \Platform\Organization\Models\OrganizationTimeEntry::class;
        if (empty($issueIds) || ! class_exists($entryClass)) {
            return [];
        }

        try {
            $rows = $entryClass::query()
                ->whereIn('context_type', array_values(array_unique([
                    DevIssue::class,
                    $this->morphAlias(DevIssue::class, 'dev_issue'),
                ])))
                ->whereIn('context_id', $issueIds)
                ->selectRaw('context_id, user_id, sum(minutes) as total')
                ->groupBy('context_id', 'user_id')
                ->get();
        } catch (\Throwable $e) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->context_id][(int) $row->user_id] = (int) $row->total;
        }

        return $out;
    }

    /** Morph-Alias aus der registrierten Relation::morphMap (Fallback, falls nicht gemappt). */
    protected function morphAlias(string $class, string $fallback): string
    {
        $alias = array_search($class, Relation::morphMap(), true);

        return is_string($alias) && $alias !== '' ? $alias : $fallback;
    }
}
