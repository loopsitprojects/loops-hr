<?php

use App\Models\Candidate;
use App\Models\Department;
use App\Models\Designation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    if (DB::getDriverName() === 'sqlite') {
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('DATEDIFF', function ($end, $start) {
            if (!$end || !$start) {
                return null;
            }
            return (int) ((strtotime($end) - strtotime($start)) / 86400);
        }, 2);
    }
});

test('analytics dashboard and breakdown include archived candidates', function () {
    $admin = User::factory()->create([
        'role' => User::ROLE_HR_ADMIN,
    ]);

    $department = Department::create(['name' => 'Engineering']);
    $designation = Designation::create([
        'name' => 'Software Engineer',
        'department_id' => $department->id,
        'is_active' => true,
    ]);

    $createdAt = now()->startOfYear()->addDays(1);
    $finalizedAt = now()->startOfYear()->addDays(11);

    // Active candidate
    $activeCandidate = Candidate::create([
        'name' => 'Active Candidate',
        'email' => 'active@example.com',
        'cv_path' => 'cvs/active.pdf',
        'department_id' => $department->id,
        'designation_id' => $designation->id,
        'stage' => 'shortlisted',
        'is_archived' => false,
        'expected_salary' => '100000',
    ]);
    $activeCandidate->forceFill(['created_at' => $createdAt])->save();

    // Archived candidate (joined)
    $archivedJoined = Candidate::create([
        'name' => 'Archived Joined Candidate',
        'email' => 'archived-joined@example.com',
        'cv_path' => 'cvs/archived-joined.pdf',
        'department_id' => $department->id,
        'designation_id' => $designation->id,
        'stage' => 'joined',
        'is_archived' => true,
        'finalized_at' => $finalizedAt,
        'expected_salary' => '200000',
    ]);
    $archivedJoined->forceFill(['created_at' => $createdAt])->save();

    // Archived candidate (rejected)
    $archivedRejected = Candidate::create([
        'name' => 'Archived Rejected Candidate',
        'email' => 'archived-rejected@example.com',
        'cv_path' => 'cvs/archived-rejected.pdf',
        'department_id' => $department->id,
        'designation_id' => $designation->id,
        'stage' => 'rejected',
        'is_archived' => true,
        'finalized_at' => $finalizedAt,
        'expected_salary' => '150000',
    ]);
    $archivedRejected->forceFill(['created_at' => $createdAt])->save();

    $response = $this->actingAs($admin)->get(route('analytics.index', [
        'year' => now()->format('Y'),
        'report_type' => 'annual',
    ]));

    $response->assertStatus(200);
    $response->assertViewHas('overviewStats', function ($stats) {
        return $stats['total_apps'] === 3
            && (int) $stats['hired'] === 1
            && (float) $stats['avg_time_to_hire'] === 10.0;
    });

    $response->assertViewHas('designationBreakdown', function ($breakdown) use ($designation) {
        $row = $breakdown->firstWhere('id', $designation->id);
        return $row
            && (int) $row->total_applications === 3
            && (int) ($row->stages['shortlisted'] ?? 0) === 1
            && (int) ($row->stages['joined'] ?? 0) === 1
            && (int) ($row->stages['rejected'] ?? 0) === 1
            && (float) $row->avg_time_to_hire === 10.0
            && (float) $row->avg_expected_salary === 150000.0;
    });

    $response->assertViewHas('deptComparison', function ($comparison) {
        return ($comparison['volumes'][0] ?? 0) === 3;
    });
});

test('analytics summary report includes archived candidates', function () {
    $department = Department::create(['name' => 'Product']);
    $designation = Designation::create([
        'name' => 'Product Manager',
        'department_id' => $department->id,
        'is_active' => true,
    ]);

    $createdAt = now()->startOfYear()->addDays(2);
    $finalizedAt = now()->startOfYear()->addDays(7);

    $archivedJoined = Candidate::create([
        'name' => 'Archived PM',
        'email' => 'archived-pm@example.com',
        'cv_path' => 'cvs/archived-pm.pdf',
        'department_id' => $department->id,
        'designation_id' => $designation->id,
        'stage' => 'joined',
        'is_archived' => true,
        'finalized_at' => $finalizedAt,
    ]);
    $archivedJoined->forceFill(['created_at' => $createdAt])->save();

    $service = app(\App\Services\AnalyticsService::class);
    $report = $service->getSummaryReport(
        now()->startOfYear()->toDateTimeString(),
        now()->endOfYear()->toDateTimeString()
    );

    $row = $report->firstWhere('department_name', 'Product');
    expect($row)->not->toBeNull();
    expect((int) $row->total_applicants)->toBe(1);
    expect((int) $row->total_hired)->toBe(1);
    expect((float) $row->avg_days_to_hire)->toBe(5.0);
});
