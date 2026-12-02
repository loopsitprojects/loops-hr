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
            $endDay = strtotime(date('Y-m-d', strtotime($end)));
            $startDay = strtotime(date('Y-m-d', strtotime($start)));
            return (int) round(($endDay - $startDay) / 86400);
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

test('avg speed averages time to join for joined candidates only and excludes offer accepted', function () {
    $admin = User::factory()->create(['role' => User::ROLE_HR_ADMIN]);
    $department = Department::create(['name' => 'Design']);
    $designation = Designation::create([
        'name' => 'UI Designer',
        'department_id' => $department->id,
        'is_active' => true,
    ]);

    $baseDate = now()->startOfYear()->addDays(1);

    // 5 joined candidates: 6, 8, 10, 12, 14 days => avg 10.0d
    foreach ([6, 8, 10, 12, 14] as $idx => $days) {
        $candidate = Candidate::create([
            'name' => "Joined {$idx}",
            'email' => "joined{$idx}@example.com",
            'cv_path' => "cvs/joined{$idx}.pdf",
            'department_id' => $department->id,
            'designation_id' => $designation->id,
            'stage' => 'joined',
            'finalized_at' => $baseDate->copy()->addDays($days),
        ]);
        $candidate->forceFill(['created_at' => $baseDate])->save();
    }

    // 2 offer_accepted (must NOT count in avg speed)
    foreach ([1, 2] as $idx) {
        $candidate = Candidate::create([
            'name' => "Offer Accepted {$idx}",
            'email' => "offer{$idx}@example.com",
            'cv_path' => "cvs/offer{$idx}.pdf",
            'department_id' => $department->id,
            'designation_id' => $designation->id,
            'stage' => 'offer_accepted',
            'finalized_at' => $baseDate->copy()->addDays(40),
        ]);
        $candidate->forceFill(['created_at' => $baseDate])->save();
    }

    // 3 rejected/in-interview (must NOT count in avg speed)
    foreach (['rejected', 'rejected', '1st_interview'] as $idx => $stage) {
        $candidate = Candidate::create([
            'name' => "Other {$idx}",
            'email' => "other{$idx}@example.com",
            'cv_path' => "cvs/other{$idx}.pdf",
            'department_id' => $department->id,
            'designation_id' => $designation->id,
            'stage' => $stage,
            'finalized_at' => $stage === 'rejected' ? $baseDate->copy()->addDays(5) : null,
        ]);
        $candidate->forceFill(['created_at' => $baseDate])->save();
    }

    $response = $this->actingAs($admin)->get(route('analytics.index', [
        'year' => now()->format('Y'),
        'report_type' => 'annual',
    ]));

    $response->assertStatus(200);
    $response->assertViewHas('designationBreakdown', function ($breakdown) use ($designation) {
        $row = $breakdown->firstWhere('id', $designation->id);
        return $row
            && (int) $row->total_applications === 10
            && (int) ($row->stages['joined'] ?? 0) === 5
            && (int) ($row->stages['offer_accepted'] ?? 0) === 2
            && $row->avg_time_to_hire === 10.0;
    });

    $response->assertViewHas('deptComparison', function ($comparison) {
        return ($comparison['speeds'][0] ?? null) === 10.0;
    });
});

test('avg speed aligns with cross-month cohort and falls back to updated_at when finalized_at is null', function () {
    $admin = User::factory()->create(['role' => User::ROLE_HR_ADMIN]);
    $department = Department::create(['name' => 'Marketing']);
    $designation = Designation::create([
        'name' => 'Growth Lead',
        'department_id' => $department->id,
        'is_active' => true,
    ]);

    // Applied in January, joined in February (20 days later), with null finalized_at (uses updated_at)
    $janCreated = now()->startOfYear()->addDays(15); // Jan 16
    $febJoined = $janCreated->copy()->addDays(20);   // Feb 5

    $candidate = Candidate::create([
        'name' => 'Cross Month Joiner',
        'email' => 'crossmonth@example.com',
        'cv_path' => 'cvs/cross.pdf',
        'department_id' => $department->id,
        'designation_id' => $designation->id,
        'stage' => 'joined',
        'finalized_at' => null,
    ]);
    $candidate->forceFill([
        'created_at' => $janCreated,
        'updated_at' => $febJoined,
    ])->saveQuietly();

    // Check January monthly report: both Joined count and Avg Speed reflect this cohort
    $response = $this->actingAs($admin)->get(route('analytics.index', [
        'month' => $janCreated->format('Y-m'),
        'report_type' => 'monthly',
    ]));

    $response->assertStatus(200);
    $response->assertViewHas('designationBreakdown', function ($breakdown) use ($designation) {
        $row = $breakdown->firstWhere('id', $designation->id);
        return $row
            && (int) ($row->stages['joined'] ?? 0) === 1
            && $row->avg_time_to_hire === 20.0;
    });
});

test('designations with zero joined candidates display dash in dashboard and csv export', function () {
    $admin = User::factory()->create(['role' => User::ROLE_HR_ADMIN]);
    $department = Department::create(['name' => 'Operations']);
    $designation = Designation::create([
        'name' => 'Coordinator',
        'department_id' => $department->id,
        'is_active' => true,
    ]);

    $candidate = Candidate::create([
        'name' => 'Pending Candidate',
        'email' => 'pending@example.com',
        'cv_path' => 'cvs/pending.pdf',
        'department_id' => $department->id,
        'designation_id' => $designation->id,
        'stage' => '1st_interview',
    ]);
    $candidate->forceFill(['created_at' => now()->startOfYear()->addDays(5)])->save();

    $response = $this->actingAs($admin)->get(route('analytics.index', [
        'year' => now()->format('Y'),
        'report_type' => 'annual',
    ]));

    $response->assertStatus(200);
    $response->assertViewHas('designationBreakdown', function ($breakdown) use ($designation) {
        $row = $breakdown->firstWhere('id', $designation->id);
        return $row && $row->avg_time_to_hire === null;
    });

    // CSV export should render '-' for Avg Speed when null
    $csvResponse = $this->actingAs($admin)->get(route('analytics.export', [
        'year' => now()->format('Y'),
        'report_type' => 'annual',
        'format' => 'csv',
    ]));

    $csvResponse->assertStatus(200);
    $csvContent = $csvResponse->streamedContent();
    expect($csvContent)->toContain('Coordinator,1,0,0,0,1,0,0,0,0,0,-,-');
});
