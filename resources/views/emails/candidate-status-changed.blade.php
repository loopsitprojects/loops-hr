@extends('emails.layouts.branded')

@section('title', 'Candidate Status Update: ' . $candidateName)

@section('content')
    @php
        $badgeStyles = match($statusKey ?? '') {
            'rejected' => 'background-color: #fef2f2; color: #b91c1c; border: 1px solid #fecaca;',
            'joined', 'offer_accepted' => 'background-color: #ecfdf5; color: #047857; border: 1px solid #a7f3d0;',
            'offer_sent' => 'background-color: #fffbeb; color: #b45309; border: 1px solid #fde68a;',
            default => 'background-color: #f0fdfa; color: #0f766e; border: 1px solid #99f6e4;',
        };
    @endphp

    <!-- Status Badge & Heading -->
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-bottom: 24px;">
        <tr>
            <td>
                <span style="display: inline-block; padding: 5px 12px; {{ $badgeStyles }} border-radius: 9999px; font-size: 11px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase;">
                    Status Updated &middot; {{ $statusLabel }}
                </span>
                <h1 style="margin: 14px 0 0 0; font-size: 22px; font-weight: 800; color: #0f172a; letter-spacing: -0.02em; line-height: 1.3;">
                    Candidate status updated
                </h1>
            </td>
        </tr>
    </table>

    <!-- Greeting & Intro -->
    <p style="margin: 0 0 12px 0; font-size: 15px; font-weight: 600; color: #0f172a; line-height: 1.6;">
        Hello {{ $recipientName }},
    </p>
    <p style="margin: 0 0 26px 0; font-size: 15px; color: #334155; line-height: 1.7;">
        The recruitment stage for <strong style="color: #0f172a;">{{ $candidateName }}</strong> has been updated by <strong style="color: #0f172a;">{{ $updatedBy }}</strong>.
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
                            New Status
                        </td>
                        <td class="detail-value" style="padding: 8px 0; font-size: 14px; border-top: 1px solid #e2e8f0; vertical-align: top;">
                            <span style="display: inline-block; padding: 3px 10px; {{ $badgeStyles }} border-radius: 6px; font-size: 12px; font-weight: 700;">
                                {{ $statusLabel }}
                            </span>
                        </td>
                    </tr>
                    <tr>
                        <td class="detail-label" width="140" style="padding: 8px 12px 8px 0; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: #64748b; border-top: 1px solid #e2e8f0; vertical-align: top;">
                            Updated By
                        </td>
                        <td class="detail-value" style="padding: 8px 0; font-size: 14px; font-weight: 600; color: #0f172a; border-top: 1px solid #e2e8f0; vertical-align: top;">
                            {{ $updatedBy }}
                        </td>
                    </tr>
                    @if(!empty($updatedAt))
                        <tr>
                            <td class="detail-label" width="140" style="padding: 8px 12px 4px 0; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: #64748b; border-top: 1px solid #e2e8f0; vertical-align: top;">
                                Updated At
                            </td>
                            <td class="detail-value" style="padding: 8px 0 4px 0; font-size: 14px; color: #334155; border-top: 1px solid #e2e8f0; vertical-align: top;">
                                {{ $updatedAt }}
                            </td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    @include('emails.partials.cta', [
        'url' => $candidateUrl,
        'label' => 'View Candidate',
        'prompt' => 'Open the candidate profile to review feedback or take the next step.',
    ])
@endsection
