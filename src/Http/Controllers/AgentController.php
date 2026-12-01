<?php

namespace Platform\Dev\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Platform\Dev\Enums\IssueStoryPoints;
use Platform\Dev\Models\DevIssue;
use Platform\Dev\Models\DevPackage;

class AgentController extends Controller
{
    /**
     * Fetch and lock the next open issue for a package.
     *
     * POST /api/dev/agent/packages/{slug}/next-issue
     */
    public function nextIssue(Request $request, string $slug): JsonResponse
    {
        $package = $this->resolvePackage($slug);

        if (!$package) {
            return response()->json(['message' => 'Package not found'], 404);
        }

        // Gate: the worker may only pull issues from packages that were
        // explicitly released for the agent.
        if (!$package->agent_enabled) {
            return response()->json(['message' => 'Package not released for agent'], 403);
        }

        // Nächstes Issue bestimmen — wie im Planner: relevant ist der VERANTWORTLICHE,
        // KEINE Slot-Rollen mehr. Der Worker holt ihm zugewiesene Issues/Features
        // (user_in_charge_id) und, bei gesetztem Setting, zusätzlich unzugewiesene (Pool).
        //  - nur agent-freigegebene bug/feature-Boards des Packages
        //  - offen, nicht erledigt, nicht (frisch) gesperrt
        $workerId = (int) $request->user()?->id;
        $allowUnassigned = $request->boolean('allow_unassigned');
        // Gate an der QUELLE: verlangt das Package Triage, zieht die Ausführung nur bereits
        // triagierte Issues (triage_done_at gesetzt). Eigenschaft des Eingangs, nicht des
        // Workers. Default false → unverändertes Verhalten für strukturierte Packages.
        $requireTriage = (bool) $package->require_triage;

        $query = DevIssue::query()
            ->join('dev_boards', 'dev_issues.dev_board_id', '=', 'dev_boards.id')
            ->leftJoin('dev_board_slots', 'dev_issues.dev_board_slot_id', '=', 'dev_board_slots.id')
            ->whereNull('dev_boards.deleted_at')
            ->where('dev_boards.dev_package_id', $package->id)
            ->where('dev_issues.status', 'open')
            ->where('dev_issues.is_done', false)
            // Auf Antwort wartende Rückfragen überspringen — nicht als „normale“ Arbeit erneut ziehen.
            ->claimableBy($workerId, $allowUnassigned);
        if ($requireTriage) {
            $query->whereNotNull('dev_issues.triage_done_at');
        }
        // Wie im Planner: KEIN RÜCKFRAGE-Skip. Eine Rückfrage weist das Issue dem
        // Verantwortlichen zu → es fällt automatisch aus assignedTo(worker). Kommt es
        // (beantwortet) zurück an den Worker, ist es wieder claimbar; der Marker
        // verschwindet beim complete (überschreibt agent_summary).

        // Filter by max story points (worker sends this from local config)
        $maxPoints = $request->input('max_story_points');
        if ($maxPoints !== null) {
            $allowed = collect(IssueStoryPoints::cases())
                ->filter(fn ($sp) => $sp->points() <= (int) $maxPoints)
                ->pluck('value')
                ->all();
            $query->where(function ($q) use ($allowed) {
                $q->whereNull('dev_issues.story_points')
                  ->orWhereIn('dev_issues.story_points', $allowed);
            });
        }

        // Reihenfolge = Board-Layout (der Mensch priorisiert per Anordnung):
        // Board-Order → Slot-Order → Position im Slot. Backlog (ohne Slot) zuletzt.
        $issue = $query
            ->orderBy('dev_boards.order')
            ->orderByRaw('dev_board_slots.order IS NULL')
            ->orderBy('dev_board_slots.order')
            ->orderBy('dev_issues.slot_order')
            ->orderBy('dev_issues.created_at')
            ->select('dev_issues.*', 'dev_boards.type as board_type')
            ->first();

        if (!$issue) {
            return response()->json(null, 204);
        }

        // Lock the issue
        $issue->update([
            'agent_locked_at' => now(),
            'agent_locked_by' => 'worker:' . $slug,
        ]);

        return response()->json(['data' => $this->issuePayload($issue, $package, (int) $request->user()?->id)]);
    }

    /**
     * Kohorten-Claim: das nächste zu bearbeitende BOARD als Ganzes. Statt Ticket-für-Ticket
     * greift der Worker die gesamte ready-Menge EINES Boards (das Board des obersten Tickets),
     * damit er das zusammenhängende Paket (z. B. eine Refactor-Kette) versteht, die Reihenfolge
     * selbst bestimmt und es sequenziell abarbeitet. Alle Tickets werden gesperrt; nicht
     * begonnene gibt der Worker per /release wieder frei (Stop-on-Fail).
     *
     * POST /api/dev/agent/packages/{slug}/next-cohort
     */
    public function nextCohort(Request $request, string $slug): JsonResponse
    {
        $package = $this->resolvePackage($slug);
        if (!$package) {
            return response()->json(['message' => 'Package not found'], 404);
        }
        if (!$package->agent_enabled) {
            return response()->json(['message' => 'Package not released for agent'], 403);
        }

        $workerId = (int) $request->user()?->id;
        $allowUnassigned = $request->boolean('allow_unassigned');
        $requireTriage = (bool) $package->require_triage;
        $limit = max(1, min(20, (int) ($request->input('cohort_limit') ?? 8)));

        // Basis-Query: claimbare Issues des Packages (identische Filter wie nextIssue).
        $base = DevIssue::query()
            ->join('dev_boards', 'dev_issues.dev_board_id', '=', 'dev_boards.id')
            ->leftJoin('dev_board_slots', 'dev_issues.dev_board_slot_id', '=', 'dev_board_slots.id')
            ->whereNull('dev_boards.deleted_at')
            ->where('dev_boards.dev_package_id', $package->id)
            ->where('dev_issues.status', 'open')
            ->where('dev_issues.is_done', false)
            ->claimableBy($workerId, $allowUnassigned);
        if ($requireTriage) {
            $base->whereNotNull('dev_issues.triage_done_at');
        }

        $order = fn ($q) => $q
            ->orderBy('dev_boards.order')
            ->orderByRaw('dev_board_slots.order IS NULL')
            ->orderBy('dev_board_slots.order')
            ->orderBy('dev_issues.slot_order')
            ->orderBy('dev_issues.created_at');

        // Führungs-Ticket bestimmen → dessen Board ist die Kohorte.
        $lead = $order(clone $base)
            ->select('dev_issues.*', 'dev_boards.type as board_type', 'dev_boards.name as board_name')
            ->first();
        if (!$lead) {
            return response()->json(null, 204);
        }

        // Die ready-Menge DIESES Boards, in Reihenfolge, gedeckelt.
        $issues = $order((clone $base)->where('dev_boards.id', $lead->dev_board_id))
            ->limit($limit)
            ->select('dev_issues.*', 'dev_boards.type as board_type', 'dev_boards.name as board_name')
            ->get();

        $now = now();
        $payloads = [];
        foreach ($issues as $iss) {
            $iss->update(['agent_locked_at' => $now, 'agent_locked_by' => 'worker:' . $slug]);
            $payloads[] = $this->issuePayload($iss, $package, $workerId);
        }

        return response()->json(['data' => [
            'board' => [
                'id' => (int) $lead->dev_board_id,
                'name' => $lead->board_name,
                'type' => $lead->board_type,
            ],
            'issues' => $payloads,
        ]]);
    }


    /**
     * Triage-Claim: nächstes NOCH UNGEPRÜFTES Issue (triage_done_at NULL) eines Packages —
     * für die Reife-Prüfung (Story-Points + Inhalt) vor der Ausführung. Reihenfolge und
     * Zuweisungs-/Lock-Logik wie nextIssue, nur gefiltert auf ungeprüft. Resume-First holt
     * eine beantwortete Triage-Rückfrage zuerst (der Reife-Check läuft dann erneut).
     *
     * POST /api/dev/agent/packages/{slug}/next-untriaged
     */
    public function nextUntriaged(Request $request, string $slug): JsonResponse
    {
        $package = $this->resolvePackage($slug);
        if (!$package) {
            return response()->json(['message' => 'Package not found'], 404);
        }
        if (!$package->agent_enabled) {
            return response()->json(['message' => 'Package not released for agent'], 403);
        }
        // Triage ist eine Eigenschaft der Quelle: verlangt das Package keine Triage, gibt es
        // hier nichts zu tun (der Reife-Check würde nur Läufe verbrennen).
        if (!$package->require_triage) {
            return response()->json(null, 204);
        }

        $workerId = (int) $request->user()?->id;
        $allowUnassigned = $request->boolean('allow_unassigned');

        $query = DevIssue::query()
            ->join('dev_boards', 'dev_issues.dev_board_id', '=', 'dev_boards.id')
            ->leftJoin('dev_board_slots', 'dev_issues.dev_board_slot_id', '=', 'dev_board_slots.id')
            ->whereNull('dev_boards.deleted_at')
            ->where('dev_boards.dev_package_id', $package->id)
            ->where('dev_issues.status', 'open')
            ->where('dev_issues.is_done', false)
            ->whereNull('dev_issues.triage_done_at')       // noch ungeprüft
            ->claimableBy($workerId, $allowUnassigned);

        // KEIN Story-Points-Filter: die Triage SCHÄTZT die Größe — sie darf große Items nicht
        // überspringen. Das max_story_points-Limit ist ein Execute-Konzept, kein Triage-Konzept.

        $issue = $query
            ->orderBy('dev_boards.order')
            ->orderByRaw('dev_board_slots.order IS NULL')
            ->orderBy('dev_board_slots.order')
            ->orderBy('dev_issues.slot_order')
            ->orderBy('dev_issues.created_at')
            ->select('dev_issues.*', 'dev_boards.type as board_type')
            ->first();

        if (!$issue) {
            return response()->json(null, 204);
        }

        $issue->update([
            'agent_locked_at' => now(),
            'agent_locked_by' => 'triage:' . $slug,
        ]);

        return response()->json(['data' => $this->issuePayload($issue, $package, $workerId)]);
    }

    /**
     * Triage-Entscheidung committen. ready=true → Issue für die Ausführung freigeben
     * (triage_done_at setzen, optional Story-Points korrigieren, Lock lösen). ready=false →
     * Rückfrage am Datensatz festhalten + Warten-Zustand; triage_done_at bleibt leer. Ohne
     * Chat gibt es keinen automatischen Resume mehr — das Warten löst ein Mensch auf.
     *
     * POST /api/dev/agent/issues/{id}/triage  { ready, story_points?, question?, session_id? }
     */
    public function triage(Request $request, int $id): JsonResponse
    {
        $issue = DevIssue::find($id);
        if (!$issue) {
            return response()->json(['message' => 'Issue not found'], 404);
        }
        $data = $request->validate([
            'ready' => 'required|boolean',
            'story_points' => 'nullable|string|max:8',
            'question' => 'nullable|string|max:5000',
            'session_id' => 'nullable|string|max:255',
        ]);

        // Story-Points übernehmen, wenn eine gültige Größe geliefert wurde (xs..xxl).
        $spValue = strtolower(trim((string) ($data['story_points'] ?? '')));
        $allowedSp = collect(IssueStoryPoints::cases())->map(fn ($s) => $s->value)->all();
        $storyPoints = in_array($spValue, $allowedSp, true) ? $spValue : null;

        if ($data['ready']) {
            $issue->update([
                'triage_done_at' => now(),
                'story_points' => $storyPoints ?? $issue->story_points,
                'agent_waiting_at' => null,
                'agent_session_id' => null,
                'agent_locked_at' => null,
                'agent_locked_by' => null,
            ]);
            $issue->logActivity('Triage: Issue auf Reife geprüft und für die Bearbeitung freigegeben.'
                . ($storyPoints ? "\nStory Points: {$storyPoints}" : ''), [
                'source' => 'agent',
                'status' => 'triaged',
            ]);
            Log::info('[Dev Agent] Issue triaged (ready)', ['issue_id' => $issue->id]);

            return response()->json(['message' => 'Issue triaged', 'data' => [
                'id' => $issue->id,
                'triage_done_at' => $issue->triage_done_at?->toIso8601String(),
                'story_points' => $issue->story_points?->value ?? $issue->story_points,
            ]]);
        }

        // Nicht reif → Rückfrage am Issue festhalten (agent_summary + Activity-Log), ungeprüft
        // lassen. Kein Chat mehr — die Antwort kommt nicht über einen Thread zurück.
        $question = trim((string) ($data['question'] ?? ''));
        if ($question === '') {
            return response()->json(['message' => 'Question required when not ready'], 422);
        }
        $issue->update([
            'agent_waiting_at' => now(),
            'agent_session_id' => $data['session_id'] ?? $issue->agent_session_id,
            'agent_summary' => 'TRIAGE-RÜCKFRAGE: ' . $question,
            'agent_locked_at' => null,
            'agent_locked_by' => null,
        ]);
        $issue->logActivity("Triage: Rückfrage zur Reife gestellt.\n\nFrage: {$question}", [
            'source' => 'agent',
            'status' => 'deferred',
        ]);
        Log::info('[Dev Agent] Issue triage question', ['issue_id' => $issue->id]);

        return response()->json(['message' => 'Triage question recorded', 'data' => ['id' => $issue->id]]);
    }

    /**
     * Einheitliches Issue-Payload für Claim + Resume. Bei $resume=true weiß der Worker,
     * dass er die gemerkte Claude-Session fortsetzt.
     *
     * @return array<string, mixed>
     */
    /**
     * GET /api/dev/agent/stats — Agenten-Kennzahlen fürs Dashboard: erledigte Aufgaben + Σ Story
     * Points in den letzten 24 h und im laufenden Monat (agent_completed_at im Fenster; SP aus dem
     * xs..xxl-Punktwert). Attribution = agent-erledigt in agent-freigegebenen Packages.
     */
    public function stats(Request $request): JsonResponse
    {
        $ids = DevPackage::agentEnabled()->pluck('id');

        $calc = function ($since) use ($ids): array {
            $sps = DevIssue::query()
                ->join('dev_boards', 'dev_issues.dev_board_id', '=', 'dev_boards.id')
                ->whereNull('dev_boards.deleted_at')
                ->whereIn('dev_boards.dev_package_id', $ids)
                ->whereNotNull('dev_issues.agent_completed_at')
                ->where('dev_issues.agent_completed_at', '>=', $since)
                ->pluck('dev_issues.story_points');

            $points = 0;
            foreach ($sps as $v) {
                if (! $v) {
                    continue;
                }
                // story_points ist auf IssueStoryPoints gecastet → pluck() liefert bereits
                // Enum-Instanzen; nur ein evtl. roher String muss noch geparst werden.
                $sp = $v instanceof IssueStoryPoints ? $v : IssueStoryPoints::tryFrom((string) $v);
                if ($sp) {
                    $points += $sp->points();
                }
            }

            return ['tasks' => $sps->count(), 'sp' => $points];
        };

        $day = $calc(now()->subDay());
        $month = $calc(now()->startOfMonth());

        return response()->json(['data' => [
            'tasks_24h' => $day['tasks'],
            'sp_24h' => $day['sp'],
            'tasks_month' => $month['tasks'],
            'sp_month' => $month['sp'],
        ]]);
    }

    protected function issuePayload(DevIssue $issue, DevPackage $package, int $workerId, bool $resume = false): array
    {
        // Reifegrad als Haltungs-Kontext: Snapshot = unter welchem Grad das Ticket
        // entstand; current = wie das Modul jetzt steht (maßgeblich fürs Verhalten).
        $snapshot = $issue->maturity ?? \Platform\Core\Modules\ModuleMaturity::Undeclared;
        $current = $package->moduleMaturity();
        $frozen = $package->module_key ? \Platform\Core\PlatformCore::moduleFrozen($package->module_key) : false;
        // Unbekannt (undeclared) und Auslaufend → vorsichtig behandeln (hardened):
        // bei Unwissen lieber nichts brechen. Nur explizit fluid erlaubt freies Bauen.
        $posture = $frozen ? 'frozen' : ($current->isFluid() ? 'fluid' : 'hardened');

        return [
            'id' => $issue->id,
            'uuid' => $issue->uuid,
            'title' => $issue->title,
            'description' => $issue->description,
            'priority' => $issue->priority?->value ?? $issue->priority,
            'acceptance_criteria' => $issue->acceptance_criteria,
            'dev_board_id' => $issue->dev_board_id,
            'board_type' => $issue->board_type ?? null, // bug | feature — für den Feature-Sweep im Worker
            'dev_package_id' => $package->id,
            'package_name' => $package->name,
            'github_repo' => $package->github_repo_full_name,
            'labels' => $issue->labels,
            // Reifegrad: Haltung wählen (fluid = schnell/spezifisch, hardened = abwärtskompatibel/gated, frozen = nicht anfassen)
            'maturity' => $snapshot->value,
            'maturity_label' => $snapshot->label(),
            'maturity_current' => $current->value,
            'module_frozen' => $frozen,
            'posture' => $posture,
            // Empfänger für Rückfragen/Meldungen (Package-Verantwortlicher) — fürs Comms-Panel.
            'responsible_name' => optional(\Platform\Core\Models\User::find($this->packageResponsibleId($issue)))->name,
            // Resume-Signal: gemerkte Session + Branch → Worker setzt fort statt neu.
            'resume' => $resume,
            'agent_session_id' => $resume ? $issue->agent_session_id : null,
            'agent_branch' => $resume ? $issue->agent_branch : null,
        ];
    }

    /** Empfänger einer Dev-Rückfrage: Verantwortlicher des Packages (Fallback Package-/Issue-Ersteller). */
    protected function packageResponsibleId(DevIssue $issue): ?int
    {
        $package = DevPackage::find((int) $issue->board?->dev_package_id);
        $id = (int) ($package?->user_in_charge_id ?: $package?->created_by_user_id ?: $issue->created_by_user_id);

        return $id > 0 ? $id : null;
    }

    /**
     * Mark an issue as completed by the agent.
     *
     * POST /api/dev/agent/issues/{id}/complete
     */
    public function complete(Request $request, int $id): JsonResponse
    {
        $issue = DevIssue::find($id);

        if (!$issue) {
            return response()->json(['message' => 'Issue not found'], 404);
        }

        $data = $request->validate([
            'branch' => 'nullable|string|max:255',
            'summary' => 'nullable|string|max:5000',
        ]);

        $branch = $data['branch'] ?? null;
        $summary = $data['summary'] ?? null;

        // Store agent metadata — und Warten-Zustand/Session aufräumen (erledigt = nichts
        // mehr offen zum Fortsetzen).
        $issue->update([
            'agent_branch' => $branch,
            'agent_summary' => $summary,
            'agent_completed_at' => now(),
            'agent_locked_at' => null,
            'agent_locked_by' => null,
            'agent_waiting_at' => null,
            'agent_session_id' => null,
            'agent_fail_count' => 0,
        ]);

        // Log activity on the issue (visible in UI activity feed)
        $activityMessage = "Agent hat dieses Issue bearbeitet.";
        if ($branch) {
            $activityMessage .= "\nBranch: {$branch}";
        }
        if ($summary) {
            $activityMessage .= "\n\n{$summary}";
        }
        $issue->logActivity($activityMessage, [
            'source' => 'agent',
            'branch' => $branch,
        ]);

        // Close the issue
        $issue->close();

        Log::info('[Dev Agent] Issue completed', [
            'issue_id' => $issue->id,
            'branch' => $branch,
        ]);

        return response()->json([
            'message' => 'Issue completed and closed',
            'data' => [
                'id' => $issue->id,
                'status' => 'closed',
                'agent_branch' => $issue->agent_branch,
                'agent_completed_at' => $issue->agent_completed_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Log elapsed time onto an issue (autonomous worker, at end of run).
     *
     * POST /api/dev/agent/issues/{id}/log-time  { minutes, note? }
     *
     * Writes an Organization time entry with context = this DevIssue, so the run's
     * wall-clock time rolls up on the issue (and its board/package/team hierarchy).
     * The worker (its own platform token) is the user; the team comes from the issue.
     */
    public function logTime(Request $request, int $id): JsonResponse
    {
        $issue = DevIssue::find($id);

        if (!$issue) {
            return response()->json(['message' => 'Issue not found'], 404);
        }

        $data = $request->validate([
            'minutes' => 'required|integer|min:1|max:100000',
            'note' => 'nullable|string|max:1000',
        ]);

        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        // Reuse the organization time-entry service (context_type = DevIssue).
        // Guarded so the dev module stays usable if organization is absent.
        $storeClass = \Platform\Organization\Services\StoreTimeEntry::class;
        if (!class_exists($storeClass)) {
            return response()->json(['message' => 'Time tracking unavailable (organization module missing)'], 501);
        }

        $entry = app($storeClass)->store([
            'team_id' => $issue->team_id,
            'user_id' => $user->id,
            'context_type' => DevIssue::class,
            'context_id' => $issue->id,
            'work_date' => now()->toDateString(),
            'minutes' => (int) $data['minutes'],
            'note' => $data['note'] ?? null,
            'metadata' => ['source' => 'agent'],
        ]);

        Log::info('[Dev Agent] Time logged', [
            'issue_id' => $issue->id,
            'minutes' => (int) $data['minutes'],
            'entry_id' => $entry->id,
        ]);

        return response()->json([
            'message' => 'Time logged',
            'data' => [
                'id' => $entry->id,
                'minutes' => $entry->minutes,
                'issue_id' => $issue->id,
            ],
        ]);
    }

    /**
     * Mark an issue as failed by the agent.
     *
     * POST /api/dev/agent/issues/{id}/fail
     */
    public function fail(Request $request, int $id): JsonResponse
    {
        $issue = DevIssue::find($id);

        if (!$issue) {
            return response()->json(['message' => 'Issue not found'], 404);
        }

        $data = $request->validate([
            'error' => 'nullable|string|max:5000',
        ]);

        $error = $data['error'] ?? 'Unknown error';

        // Fehlversuch-Backoff gegen die Endlosschleife: früher setzte fail() agent_locked_at
        // auf null → der nächste Claim griff dasselbe Issue sofort wieder (Tight-Loop, der
        // Budget verbrennt). Jetzt:
        //  - bis MAX_FAILS-1: gesperrt lassen (agent_locked_at = now) → der 30-Min-Claim-Filter
        //    hält es zurück, der Worker macht solange ANDERE Issues.
        //  - ab MAX_FAILS: parken (agent_waiting_at) → raus aus dem Auto-Loop, der Mensch muss ran.
        $maxFails = 3;
        $failCount = (int) ($issue->agent_fail_count ?? 0) + 1;
        $park = $failCount >= $maxFails;

        $issue->update([
            'agent_summary' => 'FAILED: ' . $error,
            'agent_fail_count' => $failCount,
            'agent_locked_at' => $park ? null : now(),
            'agent_locked_by' => null,
            'agent_waiting_at' => $park ? now() : $issue->agent_waiting_at,
        ]);

        $note = $park
            ? "Agent gab nach {$failCount} Fehlversuchen auf — geparkt, bitte manuell prüfen.\n\nLetzter Fehler: {$error}"
            : "Agent-Fehlversuch {$failCount}/{$maxFails} — erneuter Versuch nach Backoff.\n\nFehler: {$error}";
        $issue->logActivity($note, [
            'source' => 'agent',
            'status' => $park ? 'parked' : 'failed',
        ]);

        Log::warning('[Dev Agent] Issue failed', [
            'issue_id' => $issue->id,
            'fail_count' => $failCount,
            'parked' => $park,
            'error' => $error,
        ]);

        return response()->json([
            'message' => $park ? 'Issue parked after repeated failures' : 'Issue marked as failed (backoff)',
            'data' => ['id' => $issue->id, 'fail_count' => $failCount, 'parked' => $park],
        ]);
    }

    /**
     * Agent stellt eine Rückfrage und weist das Issue dem Verantwortlichen zu (Park).
     * Der Mensch beantwortet und weist es zurück an den Worker — dann greift der Worker erneut.
     *
     * POST /api/dev/agent/issues/{id}/defer
     */
    public function defer(Request $request, int $id): JsonResponse
    {
        $issue = DevIssue::find($id);

        if (!$issue) {
            return response()->json(['message' => 'Issue not found'], 404);
        }

        $data = $request->validate([
            'question' => 'required|string|max:5000',
            'branch' => 'nullable|string|max:255',
            'session_id' => 'nullable|string|max:255',
        ]);
        $question = $data['question'];

        // Warten auf Antwort statt zurück-delegieren (siehe ask()): Owner bleibt der
        // Worker, Warten-Zustand + Session merken. (Legacy — der Worker nutzt jetzt
        // ask; hier kein Thread-Post.)
        $issue->update([
            'agent_waiting_at' => now(),
            'agent_session_id' => $data['session_id'] ?? $issue->agent_session_id,
            'agent_branch' => $data['branch'] ?? $issue->agent_branch,
            'agent_summary' => 'RÜCKFRAGE: ' . $question,
            'agent_locked_at' => null,
            'agent_locked_by' => null,
        ]);

        // Issue bleibt "open" — es ist eine offene Rückfrage, kein Abschluss.
        $issue->logActivity("Agent hat eine Rückfrage gestellt und das Issue zurückgestellt.\n\nFrage: {$question}", [
            'source' => 'agent',
            'status' => 'deferred',
        ]);

        Log::info('[Dev Agent] Issue deferred (Rückfrage)', ['issue_id' => $issue->id]);

        return response()->json([
            'message' => 'Issue deferred',
            'data' => ['id' => $issue->id],
        ]);
    }

    /**
     * Antwort auf eine Rückfrage ist da (sie kam über TRAAN, nicht mehr über den Chat):
     * Warten-Zustand auflösen, Antwort am Issue festhalten. Das Issue wird wieder claimbar;
     * der Worker hat die Antwort selbst und arbeitet damit weiter.
     *
     * POST /api/dev/agent/issues/{id}/answer  { answer, by? }
     */
    public function answer(Request $request, int $id): JsonResponse
    {
        $issue = DevIssue::find($id);
        if (!$issue) {
            return response()->json(['message' => 'Issue not found'], 404);
        }
        $data = $request->validate([
            'answer' => 'required|string|max:10000',
            'by' => 'nullable|string|max:255',
        ]);

        $issue->update([
            'agent_waiting_at' => null,
            'agent_locked_at' => null,
            'agent_locked_by' => null,
        ]);
        $by = trim((string) ($data['by'] ?? ''));
        $issue->logActivity('Antwort auf die Rückfrage' . ($by !== '' ? " von {$by}" : '') . " (über TRAAN):\n\n" . $data['answer'], [
            'source' => 'agent',
            'status' => 'answered',
        ]);
        Log::info('[Dev Agent] Rückfrage beantwortet', ['issue_id' => $issue->id]);

        return response()->json(['message' => 'Issue released', 'data' => ['id' => $issue->id]]);
    }

    /**
     * Unlock a stuck issue (e.g. worker crashed).
     *
     * POST /api/dev/agent/issues/{id}/unlock
     */
    public function unlock(Request $request, int $id): JsonResponse
    {
        $issue = DevIssue::find($id);

        if (!$issue) {
            return response()->json(['message' => 'Issue not found'], 404);
        }

        $issue->update([
            'agent_locked_at' => null,
            'agent_locked_by' => null,
        ]);

        Log::info('[Dev Agent] Issue unlocked', ['issue_id' => $issue->id]);

        return response()->json([
            'message' => 'Issue unlocked',
            'data' => ['id' => $issue->id],
        ]);
    }

    /**
     * Pipeline-Aggregat über alle agent-freigegebenen Packages — die Leitwarte
     * für den Worker-Betrieb: offene Bugs/Features, Ready-Queue, Rückfragen, Alter.
     *
     * GET /api/dev/agent/pipeline
     */
    public function pipeline(Request $request): JsonResponse
    {
        $packages = DevPackage::agentEnabled()->get(['id', 'name', 'github_repo_full_name', 'require_triage']);
        // Package-Scope deckungsgleich mit dem Claim: schränkt der Worker per
        // allowedPackages/Pin ein, sendet er die Namen mit → Vorschau zeigt nur diese.
        // Ohne Scope (leer) = alle agent-freigegebenen (wie targetPackages ohne Pin).
        $scope = array_values(array_filter((array) $request->input('packages', [])));
        if ($scope) {
            $packages = $packages->whereIn('name', $scope)->values();
        }
        $ids = $packages->pluck('id')->all();

        $empty = ['bugs' => 0, 'features' => 0, 'ready' => 0, 'rueckfragen' => 0, 'oldest' => null];
        if (empty($ids)) {
            return response()->json(['data' => ['totals' => $empty, 'packages' => [], 'next_up' => []]]);
        }

        $workerId = (int) $request->user()?->id;

        // Deckungsgleich mit dem echten Claim (nextIssue): die EINE claimableBy-Scope (nicht
        // wartend, nicht gesperrt, zugewiesen bzw. Pool). Zusätzlich das Triage-Gate der Quelle:
        // Triage-Packages liefern für die AUSFÜHRUNG nur Getriagetes (wie nextIssue), Nicht-
        // Triage-Packages alles. So deckt sich die Vorschau (ready/next_up) mit dem echten Claim.
        $allowUnassigned = $request->boolean('allow_unassigned');
        $triageIds = $packages->where('require_triage', true)->pluck('id')->all();
        $triaged = fn ($q) => $q->when($triageIds, fn ($w) => $w->where(fn ($t) =>
            $t->whereNotIn('dev_boards.dev_package_id', $triageIds)
              ->orWhereNotNull('dev_issues.triage_done_at')));

        // Wie im Claim: keine Slot-Rollen mehr, es zählt der Verantwortliche.
        $base = fn () => DevIssue::query()
            ->join('dev_boards', 'dev_issues.dev_board_id', '=', 'dev_boards.id')
            ->whereNull('dev_boards.deleted_at')
            ->whereIn('dev_boards.dev_package_id', $ids)
            ->where('dev_issues.status', 'open')
            ->where('dev_issues.is_done', false);

        $perPackage = [];
        foreach ($packages as $p) {
            $perPackage[$p->id] = ['name' => $p->name, 'github_repo' => $p->github_repo_full_name] + $empty;
        }

        // Bugs/Features + ältestes offenes Issue je Package.
        foreach ($base()
            ->selectRaw('dev_boards.dev_package_id as pid, dev_boards.type as btype, count(*) as c, min(dev_issues.created_at) as oldest')
            ->groupBy('dev_boards.dev_package_id', 'dev_boards.type')->get() as $r) {
            $pk = $perPackage[$r->pid];
            if ($r->btype === 'bug') $pk['bugs'] += (int) $r->c;
            if ($r->btype === 'feature') $pk['features'] += (int) $r->c;
            if ($r->oldest && ($pk['oldest'] === null || $r->oldest < $pk['oldest'])) $pk['oldest'] = $r->oldest;
            $perPackage[$r->pid] = $pk;
        }

        // Rückfragen = wartet auf Antwort: dem Worker zugewiesene Issues im Warten-Zustand
        // (agent_waiting_at). Owner bleibt der Worker — der explizite Zustand ist die Quelle,
        // nicht mehr ein Marker im Text.
        foreach ($base()->where('dev_issues.user_in_charge_id', $workerId)
            ->whereNotNull('dev_issues.agent_waiting_at')
            ->selectRaw('dev_boards.dev_package_id as pid, count(*) as c')
            ->groupBy('dev_boards.dev_package_id')->get() as $r) {
            $perPackage[$r->pid]['rueckfragen'] += (int) $r->c;
        }

        // Ready = für DIESEN Worker claimbar (nach seinem claim_unassigned-Setting), nicht
        // gesperrt, nicht auf Antwort wartend.
        foreach ($triaged($base()->claimableBy($workerId, $allowUnassigned))
            ->selectRaw('dev_boards.dev_package_id as pid, count(*) as c')
            ->groupBy('dev_boards.dev_package_id')->get() as $r) {
            $perPackage[$r->pid]['ready'] += (int) $r->c;
        }

        $totals = $empty;
        foreach ($perPackage as $pk) {
            foreach (['bugs', 'features', 'ready', 'rueckfragen'] as $k) {
                $totals[$k] += $pk[$k];
            }
            if ($pk['oldest'] && ($totals['oldest'] === null || $pk['oldest'] < $totals['oldest'])) {
                $totals['oldest'] = $pk['oldest'];
            }
        }

        // "Was kommt als Nächstes": für diesen Worker claimbare Issues (zugewiesen ODER
        // unzugewiesen), nicht gesperrt — in Board-Reihenfolge (wie der echte Claim).
        $nameById = $packages->keyBy('id');
        $nextUp = $triaged(
            $base()
                ->leftJoin('dev_board_slots', 'dev_issues.dev_board_slot_id', '=', 'dev_board_slots.id')
                ->claimableBy($workerId, $allowUnassigned)
        )
            ->orderBy('dev_boards.order')
            ->orderByRaw('dev_board_slots.order IS NULL')
            ->orderBy('dev_board_slots.order')
            ->orderBy('dev_issues.slot_order')
            ->orderBy('dev_issues.created_at')
            ->limit(12)
            ->get(['dev_issues.id', 'dev_issues.title', 'dev_issues.created_at', 'dev_issues.story_points', 'dev_boards.type as board_type', 'dev_boards.dev_package_id as pid'])
            ->map(fn ($i) => [
                'id' => $i->id,
                'title' => $i->title,
                'type' => $i->board_type,
                'package' => $nameById[$i->pid]->name ?? null,
                'story_points' => $i->story_points?->value ?? $i->story_points,
                'created_at' => optional($i->created_at)->toIso8601String(),
            ]);

        return response()->json(['data' => [
            'totals' => $totals,
            'packages' => array_values($perPackage),
            'next_up' => $nextUp,
        ]]);
    }

    /**
     * List all agent-enabled packages with their repo mapping.
     *
     * GET /api/dev/agent/packages
     */
    public function packages(Request $request): JsonResponse
    {
        $packages = DevPackage::agentEnabled()
            ->orderBy('order')
            ->get(['id', 'name', 'github_repo_full_name', 'status']);

        return response()->json([
            'data' => $packages->map(fn (DevPackage $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'github_repo_full_name' => $p->github_repo_full_name,
            ])->values(),
        ]);
    }

    /**
     * Resolve a DevPackage by slug.
     *
     * Accepts:
     *  - Composer name without vendor: "platform-planner" (from composer.json)
     *  - DB name: "platforms-planner"
     *  - Short folder name: "planner"
     *
     * Matching order: exact -> s/platforms-/platform-/ -> s/platform-/platforms-/ -> suffix
     */
    protected function resolvePackage(string $slug): ?DevPackage
    {
        // 1. Exact match (covers both composer name and DB name)
        $package = DevPackage::where('name', $slug)->active()->first();
        if ($package) {
            return $package;
        }

        // 2. Swap prefix: platform- <-> platforms-
        if (str_starts_with($slug, 'platforms-')) {
            $alt = 'platform-' . substr($slug, 10);
        } elseif (str_starts_with($slug, 'platform-')) {
            $alt = 'platforms-' . substr($slug, 9);
        } else {
            $alt = null;
        }

        if ($alt) {
            $package = DevPackage::where('name', $alt)->active()->first();
            if ($package) {
                return $package;
            }
        }

        // 3. Short slug: try both prefixes
        if (!str_contains($slug, '-') || (!str_starts_with($slug, 'platform') && !str_starts_with($slug, 'platforms'))) {
            foreach (['platforms-', 'platform-'] as $prefix) {
                $package = DevPackage::where('name', $prefix . $slug)->active()->first();
                if ($package) {
                    return $package;
                }
            }
        }

        // 4. Suffix match as last resort
        return DevPackage::where('name', 'like', '%-' . $slug)->active()->first();
    }
}
