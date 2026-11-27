<?php

namespace Platform\Dev\Organization;

use Platform\Dev\Models\DevIssue;
use Platform\Dev\Models\DevPackage;
use Platform\Organization\Contracts\AgentFieldSource;
use Platform\Organization\Models\OrganizationEntity;
use Platform\Organization\Services\EntityDimensionBridge;
use Platform\Organization\Support\AgentDomain;

/**
 * Organization-Bridge: Packages und Issues im Arbeitsfeld eines Agenten (GET /api/org/agent/field).
 *
 * Im Feld: meine offenen Issues; die Packages, in denen sie liegen; die Packages an den Einheiten, die ich
 * verantworte — je Package seine offenen Issues (dringendste zuerst), auch die anderer. Angelegt wird hier
 * nichts: Issues entstehen im Dev-Modul (Board, Inbox), nicht aus dem Takt eines Agenten.
 */
class DevAgentField implements AgentFieldSource
{
    private const MAX_PACKAGES = 12;

    private const ISSUES_PER_PACKAGE = 8;

    public function key(): string
    {
        return 'dev';
    }

    public function creatable(): array
    {
        return [];
    }

    public function create(OrganizationEntity $agent, string $type, array $input): array
    {
        throw new \InvalidArgumentException('Issues entstehen im Dev-Modul, nicht über das Arbeitsfeld.');
    }

    public function fieldFor(OrganizationEntity $agent, AgentDomain $domain): array
    {
        $userId = (int) $agent->linked_user_id;
        if ($userId < 1) {
            return [];
        }
        $today = now()->toDateString();

        $mine = DevIssue::query()->with(['board:id,dev_package_id', 'userInCharge:id,name'])
            ->where('user_in_charge_id', $userId)->where('is_done', false)
            ->latest('updated_at')->limit(30)->get();

        $ids = array_values(array_unique(array_merge(
            $mine->map(fn ($i) => (int) ($i->board?->dev_package_id ?? 0))->filter()->all(),
            EntityDimensionBridge::linksForEntities($domain->roots)->where('linkable_type', 'dev_package')
                ->pluck('linkable_id')->map(fn ($id) => (int) $id)->all(),
        )));
        $packages = DevPackage::query()->whereIn('id', $ids)->latest('updated_at')->limit(self::MAX_PACKAGES)->get();

        $units = [];
        foreach (EntityDimensionBridge::linksForLinkables(['dev_package'], $packages->pluck('id')->all()) as $l) {
            $units[(int) $l->linkable_id] ??= $l->entity ? ['id' => (int) $l->entity_id, 'name' => (string) $l->entity->name] : null;
        }

        $objects = [];
        $seen = [];
        foreach ($packages as $p) {
            $open = DevIssue::query()->with(['board:id,dev_package_id', 'userInCharge:id,name'])
                ->whereHas('board', fn ($q) => $q->where('dev_package_id', $p->id))->where('is_done', false);
            $objects[] = [
                'type' => 'dev_package', 'id' => (int) $p->id, 'title' => (string) $p->name,
                'state' => (string) ($p->status instanceof \BackedEnum ? $p->status->value : ($p->status ?? '')), 'open' => true,
                'parent' => null, 'unit' => $units[(int) $p->id] ?? null, 'mine' => false,
                'open_tasks' => (clone $open)->count(),
            ];
            foreach ($open->orderByRaw('due_date is null')->orderBy('due_date')->latest('updated_at')->limit(self::ISSUES_PER_PACKAGE)->get() as $i) {
                $objects[] = $this->issue($i, $userId, $today);
                $seen[(int) $i->id] = true;
            }
        }
        foreach ($mine as $i) {
            if (! isset($seen[(int) $i->id])) {
                $objects[] = $this->issue($i, $userId, $today);
            }
        }

        return $objects;
    }

    /** @return array<string,mixed> */
    private function issue(DevIssue $i, int $userId, string $today): array
    {
        $due = $i->due_date?->toDateString();
        $pkg = (int) ($i->board?->dev_package_id ?? 0);

        return [
            'type' => 'dev_issue', 'id' => (int) $i->id, 'title' => (string) $i->title,
            'state' => (string) ($i->status instanceof \BackedEnum ? $i->status->value : ($i->status ?? 'offen')), 'open' => true,
            'parent' => $pkg > 0 ? ['type' => 'dev_package', 'id' => $pkg] : null,
            'mine' => (int) $i->user_in_charge_id === $userId,
            'assignee' => $i->userInCharge?->name,
            'due' => $due, 'overdue' => $due !== null && $due < $today,
            'points' => $i->story_points?->value,
            'updated_at' => $i->updated_at?->toIso8601String(),
        ];
    }
}
