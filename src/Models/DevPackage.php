<?php

namespace Platform\Dev\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Route;
use Platform\ActivityLog\Traits\LogsActivity;
use Platform\Core\Contracts\HasDisplayName;
use Platform\Core\Contracts\MeetingHost;
use Platform\Core\Models\Concerns\HasEntityLinks;
use Platform\Core\Traits\HasTags;
use Platform\Organization\Contracts\HasChildContextRelations;
use Platform\Organization\Traits\HasTimeEntries;
use Symfony\Component\Uid\UuidV7;

class DevPackage extends Model implements HasChildContextRelations, HasDisplayName, MeetingHost
{
    use SoftDeletes, LogsActivity, HasEntityLinks, HasTags, HasTimeEntries;

    protected $table = 'dev_packages';

    protected $fillable = [
        'uuid',
        'team_id',
        'created_by_user_id',
        'user_in_charge_id',
        'locked_by_user_id',
        'locked_at',
        'lock_reason',
        'name',
        'module_key',
        'description',
        'github_repo_full_name',
        'github_repo_id',
        'status',
        'agent_enabled',
        'require_triage',
        'icon',
        'order',
    ];

    protected $casts = [
        'locked_at' => 'datetime',
        'agent_enabled' => 'boolean',
        'require_triage' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (empty($model->uuid)) {
                do {
                    $uuid = UuidV7::generate();
                } while (self::where('uuid', $uuid)->exists());
                $model->uuid = $uuid;
            }
        });
    }

    public function getDisplayName(): ?string
    {
        return $this->name;
    }

    // ── MeetingHost: an einem Package hängen Meetings (worum geht's). ─────────

    public function meetingHostIcon(): ?string
    {
        return 'cube';
    }

    public function meetingHostUrl(): ?string
    {
        return Route::has('dev.packages.show')
            ? route('dev.packages.show', $this)
            : null;
    }

    public function meetingHostTypeLabel(): ?string
    {
        return 'Package';
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(\Platform\Core\Models\Team::class, 'team_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(\Platform\Core\Models\User::class, 'created_by_user_id');
    }

    public function userInCharge(): BelongsTo
    {
        return $this->belongsTo(\Platform\Core\Models\User::class, 'user_in_charge_id');
    }

    public function lockedByUser(): BelongsTo
    {
        return $this->belongsTo(\Platform\Core\Models\User::class, 'locked_by_user_id');
    }

    public function isLocked(): bool
    {
        return $this->locked_by_user_id !== null;
    }

    public function githubRepo(): BelongsTo
    {
        return $this->belongsTo(\Platform\Integrations\Models\IntegrationsGithubRepository::class, 'github_repo_id');
    }

    public function boards(): HasMany
    {
        return $this->hasMany(DevBoard::class, 'dev_package_id')->orderBy('order');
    }

    /**
     * Deklarierter Reifegrad des Moduls, an das dieses Package gebunden ist
     * (über module_key → Core-Registry). Nicht gemappt → Undeclared.
     */
    public function moduleMaturity(): \Platform\Core\Modules\ModuleMaturity
    {
        return $this->module_key
            ? \Platform\Core\PlatformCore::moduleMaturity($this->module_key)
            : \Platform\Core\Modules\ModuleMaturity::Undeclared;
    }

    /**
     * The board where incoming feature requests land. Null if the package has
     * no inbox board yet (created lazily via DevPackageService).
     */
    public function inboxBoard(): ?DevBoard
    {
        return $this->boards()->where('type', 'inbox')->first();
    }

    public function discussions(): HasMany
    {
        return $this->hasMany(DevDiscussion::class, 'dev_package_id')->orderByDesc('is_pinned')->orderByDesc('updated_at');
    }

    public function docPages(): HasMany
    {
        return $this->hasMany(DevDocPage::class, 'dev_package_id')->orderBy('position');
    }

    public function errorSettings(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(DevPackageErrorSettings::class, 'dev_package_id');
    }

    public function errorOccurrences(): HasMany
    {
        return $this->hasMany(DevErrorOccurrence::class, 'dev_package_id');
    }

    public function scopeForTeam($query, int $teamId)
    {
        return $query->where('team_id', $teamId);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    /**
     * Packages that are released for the autonomous worker. A package is only
     * in the agent's scope when it is both active and explicitly agent-enabled.
     */
    public function scopeAgentEnabled($query)
    {
        return $query->where('status', 'active')->where('agent_enabled', true);
    }

    // ── HasChildContextRelations ─────────────────────────────

    public static function childContextRelations(): array
    {
        return ['boards.issues'];
    }
}
