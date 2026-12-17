<?php

declare(strict_types=1);

use App\Core\Audit\AuditTrigger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $conn = Schema::connection('tenant');
        $db = DB::connection('tenant');

        // 1. assessment_schemes
        if (! $conn->hasTable('assessment_schemes')) {
            $conn->create('assessment_schemes', function (Blueprint $table) {
                $table->char('id', 26)->primary();
                $table->char('regulation_id', 26);
                $table->foreign('regulation_id')->references('id')->on('regulations')->restrictOnDelete();
                $table->string('code', 40);
                $table->string('name', 120);
                $table->string('course_type', 32);
                $table->decimal('max_cia', 6, 2);
                $table->decimal('max_ese', 6, 2);
                $table->decimal('max_total', 6, 2);
                $table->jsonb('pass_rules_json');
                $table->jsonb('rounding_rule_json');
                $table->timestamps();

                $table->unique(['regulation_id', 'code']);
            });
            AuditTrigger::attach(table: 'assessment_schemes', secretColumns: [], piiColumns: []);
        }

        // Add nullable assessment_scheme_id to course_offerings after assessment_schemes exists
        if ($conn->hasTable('course_offerings') && ! $conn->hasColumn('course_offerings', 'assessment_scheme_id')) {
            $conn->table('course_offerings', function (Blueprint $table) {
                $table->char('assessment_scheme_id', 26)->nullable()->index();
                $table->foreign('assessment_scheme_id')->references('id')->on('assessment_schemes')->nullOnDelete();
            });
        }

        // 2. assessment_components
        if (! $conn->hasTable('assessment_components')) {
            $conn->create('assessment_components', function (Blueprint $table) {
                $table->char('id', 26)->primary();
                $table->char('assessment_scheme_id', 26);
                $table->foreign('assessment_scheme_id')->references('id')->on('assessment_schemes')->cascadeOnDelete();
                $table->char('parent_id', 26)->nullable();
                $table->string('code', 40);
                $table->string('name', 120);
                $table->decimal('weight_max', 6, 2);
                $table->string('entry_mode', 24); // direct|item_average|best_k_of_n|attendance_prop|attendance_slab|sum
                $table->jsonb('aggregation_rule_json')->nullable();
                $table->jsonb('attendance_slab_json')->nullable();
                $table->jsonb('rubric_schema_json')->nullable();
                $table->smallInteger('sort_order')->default(0);
                $table->timestamps();

                $table->unique(['assessment_scheme_id', 'code']);
            });
            AuditTrigger::attach(table: 'assessment_components', secretColumns: [], piiColumns: []);
        }

        // 3. assessment_items
        if (! $conn->hasTable('assessment_items')) {
            $conn->create('assessment_items', function (Blueprint $table) {
                $table->char('id', 26)->primary();
                $table->char('course_offering_id', 26);
                $table->foreign('course_offering_id')->references('id')->on('course_offerings')->cascadeOnDelete();
                $table->char('assessment_component_id', 26);
                $table->foreign('assessment_component_id')->references('id')->on('assessment_components')->restrictOnDelete();
                $table->string('title', 160);
                $table->decimal('max_marks', 6, 2);
                $table->jsonb('co_weights_json')->nullable();
                $table->date('item_date')->nullable();
                $table->boolean('is_published')->default(true);
                $table->timestamps();

                $table->index(['course_offering_id', 'assessment_component_id']);
            });
            AuditTrigger::attach(table: 'assessment_items', secretColumns: [], piiColumns: []);
        }

        // 4. assessment_scores
        if (! $conn->hasTable('assessment_scores')) {
            $conn->create('assessment_scores', function (Blueprint $table) {
                $table->char('id', 26)->primary();
                $table->char('assessment_item_id', 26);
                $table->foreign('assessment_item_id')->references('id')->on('assessment_items')->cascadeOnDelete();
                $table->char('student_id', 26);
                $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
                $table->decimal('marks_obtained', 6, 2)->default(0);
                $table->jsonb('rubric_breakdown_json')->nullable();
                $table->boolean('is_absent')->default(false);
                $table->char('entered_by_user_id', 26);
                $table->foreign('entered_by_user_id')->references('id')->on('users')->restrictOnDelete();
                $table->timestamp('locked_at')->nullable();
                $table->timestamps();

                $table->unique(['assessment_item_id', 'student_id']);
            });
            AuditTrigger::attach(table: 'assessment_scores', secretColumns: [], piiColumns: []);
        }

        // 5. cia_summaries
        if (! $conn->hasTable('cia_summaries')) {
            $conn->create('cia_summaries', function (Blueprint $table) {
                $table->char('id', 26)->primary();
                $table->char('course_offering_id', 26);
                $table->foreign('course_offering_id')->references('id')->on('course_offerings')->cascadeOnDelete();
                $table->char('student_id', 26);
                $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
                $table->jsonb('component_totals_json');
                $table->decimal('attendance_pct', 5, 2)->default(0);
                $table->decimal('attendance_marks', 6, 2)->default(0);
                $table->decimal('total_cia', 6, 2)->default(0);
                $table->decimal('ese_marks', 6, 2)->nullable();
                $table->decimal('total_marks', 6, 2)->nullable();
                $table->boolean('is_cia_eligible')->default(true);
                $table->string('pass_status', 24)->default('pending');
                $table->string('status', 24)->default('draft');
                $table->timestamps();

                $table->unique(['course_offering_id', 'student_id']);
            });
            $db->statement("ALTER TABLE cia_summaries ADD CONSTRAINT cia_summaries_pass_status_check CHECK (pass_status IN ('pending', 'pass', 'fail_cia', 'fail_ese', 'fail_total', 'detained'))");
            $db->statement("ALTER TABLE cia_summaries ADD CONSTRAINT cia_summaries_status_check CHECK (status IN ('draft', 'submitted', 'locked'))");
            AuditTrigger::attach(table: 'cia_summaries', secretColumns: [], piiColumns: []);
        }

        // 6. consolidated_cia_approvals
        if (! $conn->hasTable('consolidated_cia_approvals')) {
            $conn->create('consolidated_cia_approvals', function (Blueprint $table) {
                $table->char('id', 26)->primary();
                $table->char('batch_id', 26);
                $table->foreign('batch_id')->references('id')->on('batches')->cascadeOnDelete();
                $table->smallInteger('semester');
                $table->string('status', 24)->default('draft');
                $table->char('submitted_by_user_id', 26)->nullable();
                $table->foreign('submitted_by_user_id')->references('id')->on('users')->nullOnDelete();
                $table->timestamp('submitted_at')->nullable();
                $table->char('approved_by_user_id', 26)->nullable();
                $table->foreign('approved_by_user_id')->references('id')->on('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->text('remarks')->nullable();
                $table->timestamps();

                $table->unique(['batch_id', 'semester']);
            });
            $db->statement("ALTER TABLE consolidated_cia_approvals ADD CONSTRAINT consolidated_cia_approvals_status_check CHECK (status IN ('draft', 'submitted', 'locked'))");
            $db->statement('ALTER TABLE consolidated_cia_approvals ADD CONSTRAINT consolidated_cia_approvals_semester_check CHECK (semester BETWEEN 1 AND 6)');
            AuditTrigger::attach(table: 'consolidated_cia_approvals', secretColumns: [], piiColumns: []);
        }

        // Seed 13 archetypes for regulations REV2021 & REV2026 if present
        $regulations = $db->table('regulations')->whereIn('code', ['REV2021', 'REV2026'])->get();
        foreach ($regulations as $reg) {
            $is21 = ($reg->code === 'REV2021');
            $archetypes = $is21 ? [
                [
                    'code' => 'r21_theory',
                    'name' => 'R21 Theory Course',
                    'course_type' => 'theory',
                    'max_cia' => 50.00,
                    'max_ese' => 75.00,
                    'max_total' => 125.00,
                    'pass_rules' => ['min_cia' => 20.00, 'min_ese' => 30.00, 'min_total' => 50.00],
                    'components' => [
                        ['code' => 'internal_tests', 'name' => 'Internal Tests', 'weight_max' => 30.00, 'entry_mode' => 'best_k_of_n', 'aggregation_rule' => ['k' => 2]],
                        ['code' => 'assignments', 'name' => 'Assignments', 'weight_max' => 10.00, 'entry_mode' => 'item_average'],
                        ['code' => 'attendance', 'name' => 'Attendance', 'weight_max' => 10.00, 'entry_mode' => 'attendance_prop', 'attendance_slab' => [['min_pct' => 65, 'marks' => 10]]],
                    ],
                ],
                [
                    'code' => 'r21_practical',
                    'name' => 'R21 Practical Course',
                    'course_type' => 'practical',
                    'max_cia' => 75.00,
                    'max_ese' => 50.00,
                    'max_total' => 125.00,
                    'pass_rules' => ['min_cia' => 30.00, 'min_ese' => 20.00, 'min_total' => 50.00],
                    'components' => [
                        ['code' => 'experiments', 'name' => 'Continuous Experiments', 'weight_max' => 50.00, 'entry_mode' => 'item_average'],
                        ['code' => 'record', 'name' => 'Lab Record', 'weight_max' => 15.00, 'entry_mode' => 'direct'],
                        ['code' => 'viva', 'name' => 'Viva Voce', 'weight_max' => 10.00, 'entry_mode' => 'direct'],
                    ],
                ],
                [
                    'code' => 'r21_drawing',
                    'name' => 'R21 Drawing Course',
                    'course_type' => 'drawing',
                    'max_cia' => 50.00,
                    'max_ese' => 75.00,
                    'max_total' => 125.00,
                    'pass_rules' => ['min_cia' => 20.00, 'min_ese' => 30.00, 'min_total' => 50.00],
                    'components' => [
                        ['code' => 'sheets', 'name' => 'Drawing Sheets', 'weight_max' => 40.00, 'entry_mode' => 'item_average'],
                        ['code' => 'test', 'name' => 'Internal Test', 'weight_max' => 10.00, 'entry_mode' => 'direct'],
                    ],
                ],
                [
                    'code' => 'r21_workshop',
                    'name' => 'R21 Workshop Course',
                    'course_type' => 'workshop',
                    'max_cia' => 75.00,
                    'max_ese' => 50.00,
                    'max_total' => 125.00,
                    'pass_rules' => ['min_cia' => 30.00, 'min_ese' => 20.00, 'min_total' => 50.00],
                    'components' => [
                        ['code' => 'jobs', 'name' => 'Job Fabrication', 'weight_max' => 50.00, 'entry_mode' => 'item_average'],
                        ['code' => 'model_record', 'name' => 'Model & Record', 'weight_max' => 25.00, 'entry_mode' => 'direct'],
                    ],
                ],
                [
                    'code' => 'r21_major_project',
                    'name' => 'R21 Major Project',
                    'course_type' => 'project',
                    'max_cia' => 100.00,
                    'max_ese' => 100.00,
                    'max_total' => 200.00,
                    'pass_rules' => ['min_cia' => 50.00, 'min_ese' => 50.00, 'min_total' => 100.00],
                    'components' => [
                        ['code' => 'reviews', 'name' => 'Project Reviews', 'weight_max' => 70.00, 'entry_mode' => 'item_average'],
                        ['code' => 'report_draft', 'name' => 'Report Draft', 'weight_max' => 30.00, 'entry_mode' => 'direct'],
                    ],
                ],
                [
                    'code' => 'r21_seminar',
                    'name' => 'R21 Seminar',
                    'course_type' => 'seminar',
                    'max_cia' => 75.00,
                    'max_ese' => 0.00,
                    'max_total' => 75.00,
                    'pass_rules' => ['min_cia' => 30.00, 'min_ese' => 0.00, 'min_total' => 30.00, 'require_positive_components' => ['report']],
                    'components' => [
                        ['code' => 'presentation', 'name' => 'Presentation', 'weight_max' => 45.00, 'entry_mode' => 'direct'],
                        ['code' => 'report', 'name' => 'Seminar Report', 'weight_max' => 30.00, 'entry_mode' => 'direct'],
                    ],
                ],
            ] : [
                [
                    'code' => 'r26_theory',
                    'name' => 'R26 Theory Course',
                    'course_type' => 'theory',
                    'max_cia' => 40.00,
                    'max_ese' => 60.00,
                    'max_total' => 100.00,
                    'pass_rules' => ['min_cia' => 16.00, 'min_ese' => 24.00, 'min_total' => 40.00],
                    'components' => [
                        ['code' => 'tests', 'name' => 'Internal Tests', 'weight_max' => 25.00, 'entry_mode' => 'best_k_of_n', 'aggregation_rule' => ['k' => 2]],
                        ['code' => 'quiz_assignment', 'name' => 'Quiz & Assignment', 'weight_max' => 10.00, 'entry_mode' => 'item_average'],
                        ['code' => 'attendance_slab', 'name' => 'Attendance Slab', 'weight_max' => 5.00, 'entry_mode' => 'attendance_slab', 'attendance_slab' => [
                            ['min_pct' => 90, 'marks' => 5],
                            ['min_pct' => 80, 'marks' => 4],
                            ['min_pct' => 75, 'marks' => 3],
                            ['min_pct' => 70, 'marks' => 2],
                            ['min_pct' => 65, 'marks' => 1],
                        ]],
                    ],
                ],
                [
                    'code' => 'r26_practical',
                    'name' => 'R26 Practical Course',
                    'course_type' => 'practical',
                    'max_cia' => 60.00,
                    'max_ese' => 40.00,
                    'max_total' => 100.00,
                    'pass_rules' => ['min_cia' => 24.00, 'min_ese' => 16.00, 'min_total' => 40.00],
                    'components' => [
                        ['code' => 'experiments', 'name' => 'Experiments', 'weight_max' => 40.00, 'entry_mode' => 'item_average'],
                        ['code' => 'record', 'name' => 'Record', 'weight_max' => 20.00, 'entry_mode' => 'direct'],
                    ],
                ],
                [
                    'code' => 'r26_practicum_basic',
                    'name' => 'R26 Practicum Basic',
                    'course_type' => 'practicum',
                    'max_cia' => 50.00,
                    'max_ese' => 50.00,
                    'max_total' => 100.00,
                    'pass_rules' => ['min_cia' => 20.00, 'min_ese' => 20.00, 'min_total' => 40.00],
                    'components' => [
                        ['code' => 'practical_tasks', 'name' => 'Practical Tasks', 'weight_max' => 30.00, 'entry_mode' => 'item_average'],
                        ['code' => 'viva', 'name' => 'Viva', 'weight_max' => 20.00, 'entry_mode' => 'direct'],
                    ],
                ],
                [
                    'code' => 'r26_practicum_core',
                    'name' => 'R26 Practicum Core',
                    'course_type' => 'practicum',
                    'max_cia' => 60.00,
                    'max_ese' => 40.00,
                    'max_total' => 100.00,
                    'pass_rules' => ['min_cia' => 24.00, 'min_ese' => 16.00, 'min_total' => 40.00],
                    'components' => [
                        ['code' => 'tasks', 'name' => 'Tasks', 'weight_max' => 40.00, 'entry_mode' => 'item_average'],
                        ['code' => 'portfolio', 'name' => 'Portfolio', 'weight_max' => 20.00, 'entry_mode' => 'direct'],
                    ],
                ],
                [
                    'code' => 'r26_drawing',
                    'name' => 'R26 Drawing Course',
                    'course_type' => 'drawing',
                    'max_cia' => 40.00,
                    'max_ese' => 60.00,
                    'max_total' => 100.00,
                    'pass_rules' => ['min_cia' => 16.00, 'min_ese' => 24.00, 'min_total' => 40.00],
                    'components' => [
                        ['code' => 'sheets', 'name' => 'Sheets', 'weight_max' => 30.00, 'entry_mode' => 'item_average'],
                        ['code' => 'test', 'name' => 'Test', 'weight_max' => 10.00, 'entry_mode' => 'direct'],
                    ],
                ],
                [
                    'code' => 'r26_english_1001',
                    'name' => 'R26 English Communication',
                    'course_type' => 'language',
                    'max_cia' => 40.00,
                    'max_ese' => 60.00,
                    'max_total' => 100.00,
                    'pass_rules' => ['min_cia' => 16.00, 'min_ese' => 24.00, 'min_total' => 40.00],
                    'components' => [
                        ['code' => 'speaking_listening', 'name' => 'Speaking & Listening', 'weight_max' => 25.00, 'entry_mode' => 'item_average'],
                        ['code' => 'writing', 'name' => 'Writing', 'weight_max' => 15.00, 'entry_mode' => 'direct'],
                    ],
                ],
                [
                    'code' => 'r26_health_1009',
                    'name' => 'R26 Health & Wellness',
                    'course_type' => 'activity',
                    'max_cia' => 60.00,
                    'max_ese' => 40.00,
                    'max_total' => 100.00,
                    'pass_rules' => ['min_cia' => 24.00, 'min_ese' => 16.00, 'min_total' => 40.00, 'include_logbook' => true],
                    'components' => [
                        ['code' => 'practical_activity', 'name' => 'Practical Activity', 'weight_max' => 40.00, 'entry_mode' => 'item_average'],
                        ['code' => 'logbook', 'name' => 'Logbook', 'weight_max' => 20.00, 'entry_mode' => 'direct'],
                    ],
                ],
            ];

            foreach ($archetypes as $arch) {
                $schemeId = (string) Str::ulid();
                $db->table('assessment_schemes')->updateOrInsert(
                    ['regulation_id' => $reg->id, 'code' => $arch['code']],
                    [
                        'id' => $schemeId,
                        'name' => $arch['name'],
                        'course_type' => $arch['course_type'],
                        'max_cia' => $arch['max_cia'],
                        'max_ese' => $arch['max_ese'],
                        'max_total' => $arch['max_total'],
                        'pass_rules_json' => json_encode($arch['pass_rules']),
                        'rounding_rule_json' => json_encode(['mode' => 'round_half_up', 'step' => 1.0]),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]
                );

                $existingScheme = $db->table('assessment_schemes')->where('regulation_id', $reg->id)->where('code', $arch['code'])->first();
                $actualSchemeId = $existingScheme->id;

                foreach ($arch['components'] as $idx => $comp) {
                    $db->table('assessment_components')->updateOrInsert(
                        ['assessment_scheme_id' => $actualSchemeId, 'code' => $comp['code']],
                        [
                            'id' => (string) Str::ulid(),
                            'name' => $comp['name'],
                            'weight_max' => $comp['weight_max'],
                            'entry_mode' => $comp['entry_mode'],
                            'aggregation_rule_json' => isset($comp['aggregation_rule']) ? json_encode($comp['aggregation_rule']) : null,
                            'attendance_slab_json' => isset($comp['attendance_slab']) ? json_encode($comp['attendance_slab']) : null,
                            'sort_order' => $idx,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]
                    );
                }
            }
        }

        if ($conn->hasTable('permissions') && $conn->hasTable('roles') && $conn->hasTable('role_permission')) {
            $now = now();
            $definitions = [
                [
                    'key' => 'assessment.schemes.view',
                    'name' => 'View Assessment Schemes',
                    'description' => 'View R21/R26 assessment schemes and component rules.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'gen_dept_coordinator', 'tutor', 'lecturer', 'student'],
                ],
                [
                    'key' => 'assessment.items.view',
                    'name' => 'View Assessment Items',
                    'description' => 'View assessment items such as tests, assignments, and labs.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'gen_dept_coordinator', 'tutor', 'lecturer', 'student'],
                ],
                [
                    'key' => 'assessment.items.manage',
                    'name' => 'Manage Assessment Items',
                    'description' => 'Create, update, and delete assessment items.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'gen_dept_coordinator', 'tutor', 'lecturer'],
                ],
                [
                    'key' => 'assessment.scores.view',
                    'name' => 'View Assessment Scores',
                    'description' => 'View student assessment marks.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'gen_dept_coordinator', 'tutor', 'lecturer', 'student'],
                ],
                [
                    'key' => 'assessment.scores.enter',
                    'name' => 'Enter Assessment Scores',
                    'description' => 'Enter and update student assessment scores.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'gen_dept_coordinator', 'tutor', 'lecturer'],
                ],
                [
                    'key' => 'assessment.cia.view',
                    'name' => 'View CIA Summaries',
                    'description' => 'View calculated CIA summaries and pass eligibility.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'gen_dept_coordinator', 'tutor', 'lecturer', 'student'],
                ],
                [
                    'key' => 'assessment.cia.calculate',
                    'name' => 'Calculate CIA Summaries',
                    'description' => 'Run R21/R26 CIA calculation for course offerings.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'tutor', 'lecturer'],
                ],
                [
                    'key' => 'assessment.cia.approve',
                    'name' => 'Approve Consolidated CIA',
                    'description' => 'Submit, lock, and approve consolidated semester CIA.',
                    'roles' => ['super_admin', 'principal', 'hod'],
                ],
            ];

            foreach ($definitions as $def) {
                $perm = $db->table('permissions')->where('key', $def['key'])->first();
                if ($perm === null) {
                    $permId = (string) Str::ulid();
                    $db->table('permissions')->insert([
                        'id' => $permId,
                        'key' => $def['key'],
                        'name' => $def['name'],
                        'module' => 'assessment',
                        'description' => $def['description'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    $permId = $perm->id;
                }

                foreach ($def['roles'] as $roleKey) {
                    $role = $db->table('roles')->where('key', $roleKey)->first();
                    if ($role !== null) {
                        $db->table('role_permission')->insertOrIgnore([
                            'role_id' => $role->id,
                            'permission_id' => $permId,
                        ]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        $conn = Schema::connection('tenant');

        if ($conn->hasTable('course_offerings') && $conn->hasColumn('course_offerings', 'assessment_scheme_id')) {
            $conn->table('course_offerings', function (Blueprint $table) {
                $table->dropForeign(['assessment_scheme_id']);
                $table->dropColumn('assessment_scheme_id');
            });
        }

        $conn->dropIfExists('consolidated_cia_approvals');
        $conn->dropIfExists('cia_summaries');
        $conn->dropIfExists('assessment_scores');
        $conn->dropIfExists('assessment_items');
        $conn->dropIfExists('assessment_components');
        $conn->dropIfExists('assessment_schemes');
    }
};
