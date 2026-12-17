<?php

declare(strict_types=1);

namespace Tests\Unit\Assessment;

use App\Modules\Assessment\Services\CiaCalculationEngine;
use PHPUnit\Framework\TestCase;

class CiaCalculationEngineTest extends TestCase
{
    public function test_r21_theory_calculation(): void
    {
        $engine = new CiaCalculationEngine;
        $scheme = [
            'max_cia' => 50.0,
            'max_ese' => 75.0,
            'pass_rules_json' => ['min_cia' => 20.0, 'min_ese' => 30.0, 'min_total' => 50.0],
            'rounding_rule_json' => ['step' => 1.0],
        ];
        $components = [
            ['code' => 'internal_tests', 'weight_max' => 30.0, 'entry_mode' => 'best_k_of_n', 'aggregation_rule_json' => ['k' => 2]],
            ['code' => 'assignments', 'weight_max' => 10.0, 'entry_mode' => 'item_average'],
            ['code' => 'attendance', 'weight_max' => 10.0, 'entry_mode' => 'attendance_prop'],
        ];
        $itemScores = [
            ['component_code' => 'internal_tests', 'marks_obtained' => 12, 'max_marks' => 15],
            ['component_code' => 'internal_tests', 'marks_obtained' => 13, 'max_marks' => 15],
            ['component_code' => 'internal_tests', 'marks_obtained' => 8, 'max_marks' => 15],
            ['component_code' => 'assignments', 'marks_obtained' => 9, 'max_marks' => 10],
        ];

        $res = $engine->calculateStudent($scheme, $components, $itemScores, 90.0, 50.0);

        $this->assertTrue($res['is_cia_eligible']);
        $this->assertEquals('pass', $res['pass_status']);
        $this->assertEquals(48.0, $res['total_cia']);
        $this->assertEquals(50.0, $res['ese_marks']);
        $this->assertEquals(98.0, $res['total_marks']);
    }

    public function test_r21_seminar_positive_component_requirement(): void
    {
        $engine = new CiaCalculationEngine;
        $scheme = [
            'max_cia' => 75.0,
            'max_ese' => 0.0,
            'pass_rules_json' => ['min_cia' => 30.0, 'require_positive_components' => ['report']],
            'rounding_rule_json' => ['step' => 1.0],
        ];
        $components = [
            ['code' => 'presentation', 'weight_max' => 45.0, 'entry_mode' => 'direct'],
            ['code' => 'report', 'weight_max' => 30.0, 'entry_mode' => 'direct'],
        ];
        $itemScores = [
            ['component_code' => 'presentation', 'marks_obtained' => 40, 'max_marks' => 45],
            ['component_code' => 'report', 'marks_obtained' => 0, 'max_marks' => 30],
        ];

        $res = $engine->calculateStudent($scheme, $components, $itemScores, 90.0, null);

        $this->assertFalse($res['is_cia_eligible']);
        $this->assertEquals('fail_cia', $res['pass_status']);
    }

    public function test_r26_theory_attendance_slab(): void
    {
        $engine = new CiaCalculationEngine;
        $scheme = [
            'max_cia' => 40.0,
            'max_ese' => 60.0,
            'pass_rules_json' => ['min_cia' => 16.0, 'min_ese' => 24.0, 'min_total' => 40.0],
            'rounding_rule_json' => ['step' => 1.0],
        ];
        $components = [
            ['code' => 'tests', 'weight_max' => 25.0, 'entry_mode' => 'best_k_of_n', 'aggregation_rule_json' => ['k' => 2]],
            ['code' => 'quiz_assignment', 'weight_max' => 10.0, 'entry_mode' => 'item_average'],
            ['code' => 'attendance_slab', 'weight_max' => 5.0, 'entry_mode' => 'attendance_slab', 'attendance_slab_json' => [
                ['min_pct' => 90, 'marks' => 5],
                ['min_pct' => 80, 'marks' => 4],
                ['min_pct' => 75, 'marks' => 3],
                ['min_pct' => 70, 'marks' => 2],
                ['min_pct' => 65, 'marks' => 1],
            ]],
        ];
        $itemScores = [
            ['component_code' => 'tests', 'marks_obtained' => 10, 'max_marks' => 15],
            ['component_code' => 'tests', 'marks_obtained' => 12, 'max_marks' => 15],
            ['component_code' => 'quiz_assignment', 'marks_obtained' => 8, 'max_marks' => 10],
        ];

        $res92 = $engine->calculateStudent($scheme, $components, $itemScores, 92.0, 35.0);
        $this->assertEquals(5.0, $res92['attendance_marks']);
        $this->assertEquals('pass', $res92['pass_status']);

        $res75 = $engine->calculateStudent($scheme, $components, $itemScores, 75.0, 35.0);
        $this->assertEquals(3.0, $res75['attendance_marks']);

        $res64 = $engine->calculateStudent($scheme, $components, $itemScores, 64.0, 35.0);
        $this->assertEquals(0.0, $res64['attendance_marks']);
        $this->assertEquals('detained', $res64['pass_status']);
    }
}
