<?php

namespace Platform\Dev\Services;

use Platform\Core\Modules\ModuleMaturity;
use Platform\Core\PlatformCore;
use Platform\Dev\Models\DevPackage;

/**
 * Reifegrad-Readiness: stellt den *deklarierten* Modul-Reifegrad dem gemessenen
 * Health-Score (0–100, aus DevPackageSnapshot) gegenüber und bildet das Delta.
 *
 * Rein beratend — ändert NIE das Verhalten (das regiert der deklarierte Grad).
 * Der Score zeigt nur, ob die Deklaration getragen wird: trägt der Health einen
 * höheren Grad (promote) oder liegt er unter dem, was der Grad verspricht
 * (demote). Bewusst grob (Thin-Score, erste Stufe), daher die Konfidenz-Caveats.
 */
class DevMaturityService
{
    /** Health-Schwellen je Grad (grobe Bänder, später verfeinerbar). */
    public static function suggestFromHealth(int $health): ModuleMaturity
    {
        return match (true) {
            $health >= 88 => ModuleMaturity::Lts,
            $health >= 75 => ModuleMaturity::V1,
            $health >= 50 => ModuleMaturity::Beta,
            default => ModuleMaturity::Sandbox,
        };
    }

    /**
     * @return array{declared:ModuleMaturity,declared_label:string,frozen:bool,
     *   health:?int,confidence:?int,suggested:?ModuleMaturity,suggested_label:?string,
     *   delta:string,message:string}
     */
    public function readiness(DevPackage $package, ?int $health, ?int $confidence = null): array
    {
        $declared = $package->moduleMaturity();
        $frozen = $package->module_key ? PlatformCore::moduleFrozen($package->module_key) : false;

        $base = [
            'declared' => $declared,
            'declared_label' => $declared->label(),
            'frozen' => $frozen,
            'health' => $health,
            'confidence' => $confidence,
            'suggested' => null,
            'suggested_label' => null,
        ];

        if ($health === null) {
            return $base + ['delta' => 'no_data', 'message' => 'Noch keine Messung — Reife-Delta, sobald ein Health-Snapshot vorliegt.'];
        }

        $suggested = self::suggestFromHealth($health);
        $base['suggested'] = $suggested;
        $base['suggested_label'] = $suggested->label();

        // Keine Auf-/Abstufungs-Empfehlung bei gesperrt, auslaufend oder (noch) nicht deklariert.
        if ($frozen) {
            return $base + ['delta' => 'hold', 'message' => 'Gesperrt — keine Reife-Empfehlung.'];
        }
        if ($declared === ModuleMaturity::Deprecated) {
            return $base + ['delta' => 'hold', 'message' => 'Auslaufend — keine Reife-Empfehlung.'];
        }
        if ($declared === ModuleMaturity::Undeclared) {
            return $base + ['delta' => 'undeclared', 'message' => "Noch nicht deklariert. Health trägt am ehesten „{$suggested->label()}“."];
        }

        $lowConf = $confidence !== null && $confidence < 50;
        $caveat = $lowConf ? ' (niedrige Konfidenz — grob)' : '';
        $cmp = $suggested->rank() <=> $declared->rank();

        if ($cmp > 0) {
            return $base + ['delta' => 'promote', 'message' => "Health {$health} trägt einen höheren Grad ({$suggested->label()}) — Hochstufung prüfen{$caveat}."];
        }
        if ($cmp < 0) {
            return $base + ['delta' => 'demote', 'message' => "Health {$health} unter dem, was {$declared->label()} verspricht — Härtung oder Rückstufung prüfen{$caveat}."];
        }

        return $base + ['delta' => 'aligned', 'message' => "Deklaration und Health passen zusammen{$caveat}."];
    }
}
