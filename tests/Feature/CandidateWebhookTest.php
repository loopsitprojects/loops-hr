<?php

namespace Tests\Feature;

use App\Models\Candidate;
use App\Models\Department;
use App\Models\Designation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CandidateWebhookTest extends TestCase
{
    use RefreshDatabase;

    private function apply(string $postName, string $department): Candidate
    {
        Notification::fake();

        $response = $this->withHeaders(['X-Webhook-Token' => (string) env('WPFORMS_WEBHOOK_TOKEN')])
            ->postJson('/api/webhook/wpforms', [
                'full_name' => 'Test Candidate',
                'email' => 'candidate@example.com',
                'post_name' => $postName,
                'department' => $department,
            ]);

        $response->assertCreated();

        return Candidate::findOrFail($response->json('candidate_id'));
    }

    public function test_application_is_saved_under_the_exact_designation()
    {
        $dept = Department::create(['name' => 'Digital Marketing']);
        $ai = Designation::create(['name' => 'AI Content Creator', 'department_id' => $dept->id, 'is_active' => true]);
        $content = Designation::create(['name' => 'Content Creator', 'department_id' => $dept->id, 'is_active' => true]);

        $this->assertSame($content->id, (int) $this->apply(' content creator ', 'Digital Marketing')->designation_id);
        $this->assertSame($ai->id, (int) $this->apply('AI Content Creator', 'Digital Marketing')->designation_id);
        $this->assertSame(2, Designation::count());
    }

    public function test_missing_designation_is_created_instead_of_using_a_similar_one()
    {
        $dept = Department::create(['name' => 'Digital Marketing']);
        Designation::create(['name' => 'AI Content Creator', 'department_id' => $dept->id, 'is_active' => false]);

        $candidate = $this->apply('Content Creator', 'Digital Marketing');

        $this->assertSame('Content Creator', $candidate->designation);
        $this->assertSame('Content Creator', Designation::find($candidate->designation_id)->name);
    }

    public function test_active_designation_is_preferred_over_an_inactive_duplicate()
    {
        $dept = Department::create(['name' => 'Digital Marketing']);
        Designation::create(['name' => 'Content Creator', 'department_id' => $dept->id, 'is_active' => false]);
        $active = Designation::create(['name' => 'Content Creator', 'department_id' => $dept->id, 'is_active' => true]);

        $this->assertSame($active->id, (int) $this->apply('Content Creator', 'Digital Marketing')->designation_id);
    }

    public function test_department_prefers_exact_name_and_falls_back_to_partial()
    {
        Department::create(['name' => 'Digital Marketing']);
        $hr = Department::create(['name' => 'HR / Admin']);
        $it = Department::create(['name' => 'IT']);

        $this->assertSame($it->id, (int) $this->apply('Developer', 'IT')->department_id);
        $this->assertSame($hr->id, (int) $this->apply('HR Executive', 'HR')->department_id);
        $this->assertSame(3, Department::count());
    }
}
