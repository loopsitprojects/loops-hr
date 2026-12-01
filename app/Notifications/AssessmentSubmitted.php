<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use App\Models\CandidateAssessment;

class AssessmentSubmitted extends Notification
{
    use Queueable;

    public $assessment;

    /**
     * Create a new notification instance.
     */
    public function __construct(CandidateAssessment $assessment)
    {
        $this->assessment = $assessment;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $candidate = $this->assessment->candidate;
        $url = route('recruitment.designation', [
            'department' => $candidate->department_id,
            'designation' => $candidate->designation_id,
            'candidate_id' => $candidate->id,
        ]);

        $designationName = $candidate->designation()->first()?->name
            ?? (is_string($candidate->designation) ? $candidate->designation : $candidate->designation?->name);

        $fromAddress = config('mail.from.address') ?: 'careers@loopsintegrated.com';

        return (new MailMessage)
            ->from($fromAddress, 'Loops HR Team')
            ->subject('Assessment Submitted: ' . $candidate->name)
            ->view('emails.assessment-submitted', [
                'recipientName' => $notifiable->name ?? 'Team',
                'candidateName' => $candidate->name,
                'designationName' => $designationName,
                'testName' => $this->assessment->test->name ?? 'Assessment',
                'submissionLink' => $this->assessment->submission_link,
                'submittedAt' => ($this->assessment->updated_at ?? now())->format('M j, Y \a\t g:i A'),
                'candidateUrl' => $url,
            ]);
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'candidate_id' => $this->assessment->candidate->id,
            'candidate_name' => $this->assessment->candidate->name,
            'test_name' => $this->assessment->test->name,
            'message' => $this->assessment->candidate->name . ' submitted assessment test',
            'submission_link' => $this->assessment->submission_link,
            'url' => route('recruitment.designation', [
                'department' => $this->assessment->candidate->department_id,
                'designation' => $this->assessment->candidate->designation_id,
                'candidate_id' => $this->assessment->candidate->id
            ])
        ];
    }
}
