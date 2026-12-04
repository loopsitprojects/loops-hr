@extends('emails.layouts.branded')

@section('title', 'Reset Password - LoopsHR')

@section('content')
    <!-- Status Badge & Heading -->
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-bottom: 24px;">
        <tr>
            <td>
                <span style="display: inline-block; padding: 5px 12px; background-color: #f0fdfa; color: #0f766e; border: 1px solid #99f6e4; border-radius: 9999px; font-size: 11px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase;">
                    Security Request
                </span>
                <h1 style="margin: 14px 0 0 0; font-size: 22px; font-weight: 800; color: #0f172a; letter-spacing: -0.02em; line-height: 1.3;">
                    Reset your password
                </h1>
            </td>
        </tr>
    </table>

    <!-- Greeting & Intro -->
    <p style="margin: 0 0 12px 0; font-size: 15px; font-weight: 600; color: #0f172a; line-height: 1.6;">
        Hello {{ $recipientName }},
    </p>
    <p style="margin: 0 0 22px 0; font-size: 15px; color: #334155; line-height: 1.7;">
        You are receiving this email because we received a password reset request for your LoopsHR account.
    </p>

    @include('emails.partials.cta', [
        'url' => $resetUrl,
        'label' => 'Reset Password',
        'prompt' => "This password reset link will expire in {$expireMinutes} minutes.",
    ])

    <p style="margin: 24px 0 0 0; font-size: 13px; color: #64748b; line-height: 1.6;">
        If you did not request a password reset, no further action is required and your password will remain unchanged.
    </p>
@endsection
