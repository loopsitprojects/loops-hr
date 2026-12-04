<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;
use App\Models\User;
use App\Models\Designation;
use App\Models\Department;
use App\Notifications\NewCandidateApplication;
use Illuminate\Http\UploadedFile;

class CandidateNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_admin_receives_notification_on_new_application()
    {
        Notification::fake();

        // Create Dept & Designation
        $dept = Department::create(['name' => 'IT']);
        $designation = Designation::create([
            'department_id' => $dept->id,
            'name' => 'Developer',
            'is_active' => true
        ]);

        // Create HR Admin
        $hrAdmin = User::factory()->create([
            'role' => User::ROLE_HR_ADMIN,
        ]);

        // Create Super Admin
        $superAdmin = User::factory()->create([
            'role' => User::ROLE_SUPER_ADMIN,
        ]);

        $otherDept = Department::create(['name' => 'Finance']);
        $unnotifiedUser = User::factory()->create([
            'role' => User::ROLE_HOD,
            'department_id' => $otherDept->id,
        ]);

        // Submit Application via API
        config(['app.candidate_api_token' => 'test-token']);

        $token = 'loops_hr_secret_api_token_2026';

        $response = $this->withHeader('X-API-TOKEN', $token)
             ->postJson('/api/candidates', [
                'name' => 'John Doe',
                'email' => 'john@example.com',
                'designation_id' => $designation->id,
                'cv' => UploadedFile::fake()->create('resume.pdf'),
             ]);

        if ($response->status() !== 201) {
            $response->dump();
        }
        $response->assertStatus(201);

        // Assert Notification Sent
        Notification::assertSentTo(
            [$hrAdmin, $superAdmin],
            NewCandidateApplication::class
        );

        Notification::assertNotSentTo(
            [$unnotifiedUser],
            NewCandidateApplication::class
        );
    }

    public function test_candidate_status_changed_email_uses_branded_layout()
    {
        $dept = Department::create(['name' => 'Design']);
        $designation = Designation::create([
            'department_id' => $dept->id,
            'name' => 'Brand Designer',
            'is_active' => true,
        ]);

        $candidate = \App\Models\Candidate::create([
            'name' => 'Gnei Safaa Ahamath',
            'email' => 'gnei@example.com',
            'cv_path' => 'cvs/gnei.pdf',
            'department_id' => $dept->id,
            'designation_id' => $designation->id,
            'stage' => 'shortlisted',
        ]);

        $recipient = User::factory()->create([
            'name' => 'Dilmith Ranasinghe',
            'role' => User::ROLE_HR_ADMIN,
        ]);

        $notification = new \App\Notifications\CandidateStatusChanged($candidate, 'shortlisted', 'Anoj Wijayaratne');
        $mailMessage = $notification->toMail($recipient);

        $this->assertSame('Candidate Status Update: Gnei Safaa Ahamath', $mailMessage->subject);
        $this->assertSame('Loops HR Team', $mailMessage->from[1]);

        $html = view($mailMessage->view, $mailMessage->viewData)->render();

        $this->assertStringContainsString('Loops Integrated', $html);
        $this->assertStringContainsString('LoopsHR Recruitment System', $html);
        $this->assertStringContainsString('Hello Dilmith Ranasinghe,', $html);
        $this->assertStringContainsString('Gnei Safaa Ahamath', $html);
        $this->assertStringContainsString('Brand Designer', $html);
        $this->assertStringContainsString('Shortlisted', $html);
        $this->assertStringContainsString('Anoj Wijayaratne', $html);
        $this->assertStringContainsString('View Candidate', $html);
        $this->assertStringNotContainsString('Regards, Laravel', $html);
        $this->assertStringNotContainsString('© ' . date('Y') . ' Laravel', $html);
    }

    public function test_new_candidate_application_email_uses_branded_layout()
    {
        $dept = Department::create(['name' => 'Engineering']);
        $designation = Designation::create([
            'department_id' => $dept->id,
            'name' => 'Backend Developer',
            'is_active' => true,
        ]);

        $candidate = \App\Models\Candidate::create([
            'name' => 'Jane Applicant',
            'email' => 'jane.applicant@example.com',
            'cv_path' => 'cvs/jane.pdf',
            'department_id' => $dept->id,
            'designation_id' => $designation->id,
            'stage' => 'default',
        ]);

        $anonymous = new \Illuminate\Notifications\AnonymousNotifiable();
        $notification = new NewCandidateApplication($candidate);
        $mailMessage = $notification->toMail($anonymous);

        $this->assertSame('New Candidate Application: Jane Applicant', $mailMessage->subject);
        $this->assertSame('Loops HR Team', $mailMessage->from[1]);

        $html = view($mailMessage->view, $mailMessage->viewData)->render();

        $this->assertStringContainsString('Loops Integrated', $html);
        $this->assertStringContainsString('Hello HR Team,', $html);
        $this->assertStringContainsString('Jane Applicant', $html);
        $this->assertStringContainsString('jane.applicant@example.com', $html);
        $this->assertStringContainsString('Backend Developer', $html);
        $this->assertStringContainsString('Engineering', $html);
        $this->assertStringContainsString('View Application', $html);
        $this->assertStringNotContainsString('Regards, Laravel', $html);
    }

    public function test_interview_scheduled_mailable_uses_branded_layout()
    {
        $dept = Department::create(['name' => 'Engineering']);
        $designation = Designation::create([
            'department_id' => $dept->id,
            'name' => 'QA Engineer',
            'is_active' => true,
        ]);

        $candidate = \App\Models\Candidate::create([
            'name' => 'Alex Candidate',
            'email' => 'alex@example.com',
            'cv_path' => 'cvs/alex.pdf',
            'department_id' => $dept->id,
            'designation_id' => $designation->id,
            'stage' => '1st_interview',
        ]);

        $interviewer = User::factory()->create(['name' => 'Sarah HOD']);

        $interview = new \App\Models\Interview([
            'scheduled_at' => now()->addDay(),
            'duration' => 45,
            'meet_link' => 'https://meet.google.com/abc-defg-hij',
        ]);
        $interview->setRelation('candidate', $candidate);
        $interview->setRelation('interviewer', $interviewer);

        $mailable = new \App\Mail\InterviewScheduled($interview, 'Alex Candidate');
        $mailable->assertFrom(config('mail.from.address') ?: 'careers@loopsintegrated.com', 'Loops HR Team');
        $mailable->assertHasSubject('Interview Invitation: Alex Candidate');
        $mailable->assertSeeInHtml('Loops Integrated');
        $mailable->assertSeeInHtml('Interview Invitation');
        $mailable->assertSeeInHtml('QA Engineer');
        $mailable->assertSeeInHtml('Sarah HOD');
        $mailable->assertSeeInHtml('https://meet.google.com/abc-defg-hij');
        $mailable->assertDontSeeInHtml('Laravel');
    }
}
