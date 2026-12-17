<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Services;

class CiaCalculationEngine
{
    /**
     * @param  array<string, mixed>  $scheme
     * @param  list<array<string, mixed>>  $components
     * @param  list<array<string, mixed>>  $itemScores  Each item score has component_code, marks_obtained, max_marks, is_absent
     * @return array{component_totals: array<string, float>, attendance_pct: float, attendance_marks: float, total_cia: float, ese_marks: float|null, total_marks: float|null, is_cia_eligible: bool, pass_status: string}
     */
    public function calculateStudent(
        array $scheme,
        array $components,
        array $itemScores,
        float $attendancePct,
        ?float $eseMarks = null
    ): array {
        $passRules = $scheme['pass_rules_json'] ?? [];
        $roundingRule = $scheme['rounding_rule_json'] ?? ['mode' => 'round_half_up', 'step' => 1.0];
        $step = (float) ($roundingRule['step'] ?? 1.0);

        // Group item scores by component code
        $scoresByComponent = [];
        foreach ($itemScores as $sc) {
            $compCode = $sc['component_code'] ?? '';
            if ($compCode !== '') {
                $scoresByComponent[$compCode][] = $sc;
            }
        }

        $componentTotals = [];
        $attendanceMarks = 0.0;

        foreach ($components as $comp) {
            $code = $comp['code'];
            $weightMax = (float) $comp['weight_max'];
            $entryMode = $comp['entry_mode'];
            $compScores = $scoresByComponent[$code] ?? [];

            $calculatedMarks = 0.0;

            if ($entryMode === 'attendance_prop') {
                $minPct = (float) ($passRules['min_attendance_pct'] ?? 65.0);
                if ($attendancePct >= $minPct) {
                    $rawProp = ($attendancePct / 100.0) * $weightMax;
                    $calculatedMarks = round($rawProp / $step, 0, PHP_ROUND_HALF_UP) * $step;
                    if ($calculatedMarks > $weightMax) {
                        $calculatedMarks = $weightMax;
                    }
                }
                $attendanceMarks = $calculatedMarks;
            } elseif ($entryMode === 'attendance_slab') {
                $slabs = $comp['attendance_slab_json'] ?? [];
                usort($slabs, fn ($a, $b) => ($b['min_pct'] ?? 0) <=> ($a['min_pct'] ?? 0));
                $earnedSlabMarks = 0.0;
                foreach ($slabs as $slab) {
                    if ($attendancePct >= (float) ($slab['min_pct'] ?? 0)) {
                        $earnedSlabMarks = (float) ($slab['marks'] ?? 0);
                        break;
                    }
                }
                $calculatedMarks = min($weightMax, $earnedSlabMarks);
                $attendanceMarks = $calculatedMarks;
            } elseif ($entryMode === 'best_k_of_n') {
                $k = (int) (($comp['aggregation_rule_json']['k'] ?? 2));
                $normalized = [];
                foreach ($compScores as $sc) {
                    if (! empty($sc['is_absent'])) {
                        continue;
                    }
                    $obtained = (float) ($sc['marks_obtained'] ?? 0);
                    $maxMarks = (float) ($sc['max_marks'] ?? 1);
                    if ($maxMarks > 0) {
                        // Scale directly to weight_max: if obtained out of 30, scale to weight_max 30 means obtained marks directly.
                        $normalized[] = ($obtained / $maxMarks) * $weightMax;
                    }
                }
                rsort($normalized);
                $topK = array_slice($normalized, 0, $k);
                if (count($topK) > 0) {
                    // Sum of top k items if weight_max represents total component weight (e.g. internal tests weight_max 30 summing two tests of 15 each or average)
                    // Wait, let's check how best_k_of_n is defined: sum or average? Usually sum of best k tests (e.g. Test 1 (15) + Test 2 (15) = 30).
                    $calculatedMarks = array_sum($topK);
                }
                $calculatedMarks = min($weightMax, max(0.0, $calculatedMarks));
            } elseif ($entryMode === 'item_average' || $entryMode === 'sum') {
                $normalized = [];
                foreach ($compScores as $sc) {
                    if (! empty($sc['is_absent'])) {
                        continue;
                    }
                    $obtained = (float) ($sc['marks_obtained'] ?? 0);
                    $maxMarks = (float) ($sc['max_marks'] ?? 1);
                    if ($maxMarks > 0) {
                        $normalized[] = ($obtained / $maxMarks) * $weightMax;
                    }
                }
                if (count($normalized) > 0) {
                    $calculatedMarks = ($entryMode === 'sum') ? array_sum($normalized) : (array_sum($normalized) / count($normalized));
                }
                $calculatedMarks = min($weightMax, max(0.0, $calculatedMarks));
            } else { // direct or default
                $sumObtained = 0.0;
                $sumMax = 0.0;
                foreach ($compScores as $sc) {
                    if (! empty($sc['is_absent'])) {
                        continue;
                    }
                    $sumObtained += (float) ($sc['marks_obtained'] ?? 0);
                    $sumMax += (float) ($sc['max_marks'] ?? $weightMax);
                }
                if ($sumMax > 0) {
                    $calculatedMarks = ($sumObtained / $sumMax) * $weightMax;
                } else {
                    $calculatedMarks = $sumObtained;
                }
                $calculatedMarks = min($weightMax, max(0.0, $calculatedMarks));
            }

            $componentTotals[$code] = round($calculatedMarks / $step, 0, PHP_ROUND_HALF_UP) * $step;
        }

        $totalCia = array_sum($componentTotals);
        $maxCia = (float) ($scheme['max_cia'] ?? 50.0);
        if ($totalCia > $maxCia) {
            $totalCia = $maxCia;
        }
        $totalCia = round($totalCia / $step, 0, PHP_ROUND_HALF_UP) * $step;

        $detainThreshold = (float) ($passRules['detain_threshold_pct'] ?? 65.0);
        $isDetained = $attendancePct < $detainThreshold;

        $requirePositive = $passRules['require_positive_components'] ?? [];
        $positiveComponentsMet = true;
        foreach ($requirePositive as $reqComp) {
            if (($componentTotals[$reqComp] ?? 0.0) <= 0.0) {
                $positiveComponentsMet = false;
                break;
            }
        }

        $minCia = (float) ($passRules['min_cia'] ?? 0.0);
        $isCiaEligible = (! $isDetained) && ($totalCia >= $minCia) && $positiveComponentsMet;

        $passStatus = 'pending';
        $totalMarks = null;

        if ($isDetained) {
            $passStatus = 'detained';
        } elseif (! $isCiaEligible) {
            $passStatus = 'fail_cia';
        } elseif ($eseMarks !== null) {
            $maxEse = (float) ($scheme['max_ese'] ?? 0.0);
            $minEse = (float) ($passRules['min_ese'] ?? 0.0);
            $minTotal = (float) ($passRules['min_total'] ?? 0.0);

            $totalMarks = round(($totalCia + $eseMarks) / $step, 0, PHP_ROUND_HALF_UP) * $step;

            if ($eseMarks < $minEse) {
                $passStatus = 'fail_ese';
            } elseif ($totalMarks < $minTotal) {
                $passStatus = 'fail_total';
            } else {
                $passStatus = 'pass';
            }
        }

        return [
            'component_totals' => $componentTotals,
            'attendance_pct' => $attendancePct,
            'attendance_marks' => $attendanceMarks,
            'total_cia' => $totalCia,
            'ese_marks' => $eseMarks,
            'total_marks' => $totalMarks,
            'is_cia_eligible' => $isCiaEligible,
            'pass_status' => $passStatus,
        ];
    }
}
