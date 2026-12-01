@extends('emails.layouts.branded')

@section('title', 'Assessment Submitted: ' . $candidateName)

@section('content')
    <!-- Status Badge & Heading -->
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-bottom: 24px;">
        <tr>
            <td>
                <span style="display: inline-block; padding: 5px 12px; background-color: #f0fdfa; color: #0f766e; border: 1px solid #99f6e4; border-radius: 9999px; font-size: 11px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase;">
                    Assessment Received
                </span>
                <h1 style="margin: 14px 0 0 0; font-size: 22px; font-weight: 800; color: #0f172a; letter-spacing: -0.02em; line-height: 1.3;">
                    {{ $candidateName }} submitted their assessment
                </h1>
            </td>
        </tr>
    </table>

    <!-- Greeting & Intro -->
    <p style="margin: 0 0 12px 0; font-size: 15px; font-weight: 600; color: #0f172a; line-height: 1.6;">
        Hello {{ $recipientName }},
    </p>
    <p style="margin: 0 0 26px 0; font-size: 15px; color: #334155; line-height: 1.7;">
        <strong style="color: #0f172a;">{{ $candidateName }}</strong> has completed and submitted their assessment task. You can review their submission link below or open their candidate profile in LoopsHR.
    </p>

    <!-- Details Card -->
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 14px; margin-bottom: 28px;">
        <tr>
            <td style="padding: 22px 24px;">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                    <tr>
                        <td class="detail-label" width="140" style="padding: 8px 12px 8px 0; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: #64748b; vertical-align: top;">
                            Candidate
                        </td>
                        <td class="detail-value" style="padding: 8px 0; font-size: 14px; font-weight: 600; color: #0f172a; vertical-align: top;">
                            {{ $candidateName }}
                        </td>
                    </tr>
                    @if(!empty($designationName))
                        <tr>
                            <td class="detail-label" width="140" style="padding: 8px 12px 8px 0; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: #64748b; border-top: 1px solid #e2e8f0; vertical-align: top;">
                                Position
                            </td>
                            <td class="detail-value" style="padding: 8px 0; font-size: 14px; font-weight: 500; color: #1e293b; border-top: 1px solid #e2e8f0; vertical-align: top;">
                                {{ $designationName }}
                            </td>
                        </tr>
                    @endif
                    <tr>
                        <td class="detail-label" width="140" style="padding: 8px 12px 8px 0; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: #64748b; border-top: 1px solid #e2e8f0; vertical-align: top;">
                            Assessment
                        </td>
                        <td class="detail-value" style="padding: 8px 0; font-size: 14px; font-weight: 600; color: #0f172a; border-top: 1px solid #e2e8f0; vertical-align: top;">
                            {{ $testName }}
                        </td>
                    </tr>
                    @if(!empty($submittedAt))
                        <tr>
                            <td class="detail-label" width="140" style="padding: 8px 12px 8px 0; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: #64748b; border-top: 1px solid #e2e8f0; vertical-align: top;">
                                Submitted At
                            </td>
                            <td class="detail-value" style="padding: 8px 0; font-size: 14px; color: #334155; border-top: 1px solid #e2e8f0; vertical-align: top;">
                                {{ $submittedAt }}
                            </td>
                        </tr>
                    @endif
                    <tr>
                        <td class="detail-label" width="140" style="padding: 10px 12px 4px 0; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: #64748b; border-top: 1px solid #e2e8f0; vertical-align: top;">
                            Submission Link
                        </td>
                        <td class="detail-value" style="padding: 10px 0 4px 0; font-size: 14px; border-top: 1px solid #e2e8f0; vertical-align: top;">
                            <a href="{{ $submissionLink }}" target="_blank" rel="noopener noreferrer" style="display: inline-block; padding: 6px 14px; background-color: #ffffff; border: 1px solid #cbd5e1; border-radius: 8px; color: #0d9488; font-size: 13px; font-weight: 600; text-decoration: none; margin-bottom: 8px;">
                                Open Google Drive Submission &#8599;
                            </a>
                            <div style="font-size: 12px; line-height: 1.5; color: #64748b; word-break: break-all;">
                                <a href="{{ $submissionLink }}" target="_blank" rel="noopener noreferrer" style="color: #0284c7; text-decoration: underline;">{{ $submissionLink }}</a>
                            </div>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <!-- Primary CTA Box -->
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 14px;">
        <tr>
            <td align="center" style="padding: 28px 24px;">
                <p style="margin: 0 0 16px 0; font-size: 13px; font-weight: 500; color: #64748b;">
                    Ready to review and update the candidate's stage?
                </p>
                <a href="{{ $candidateUrl }}" class="cta-btn" style="display: inline-block; background-color: #0d9488; color: #ffffff; padding: 14px 32px; border-radius: 10px; font-size: 14px; font-weight: 700; text-decoration: none; letter-spacing: 0.01em; box-shadow: 0 4px 12px rgba(13, 148, 136, 0.25);">
                    View Candidate
                </a>
                <p style="margin: 18px 0 0 0; font-size: 11px; line-height: 1.6; color: #94a3b8; word-break: break-all;">
                    If you're having trouble clicking the button, copy and paste this URL into your browser:<br>
                    <a href="{{ $candidateUrl }}" style="color: #0d9488; text-decoration: none;">{{ $candidateUrl }}</a>
                </p>
            </td>
        </tr>
    </table>
@endsection
