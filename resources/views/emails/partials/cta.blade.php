<!-- Primary CTA Box -->
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 14px;">
    <tr>
        <td align="center" style="padding: 28px 24px;">
            <p style="margin: 0 0 16px 0; font-size: 13px; font-weight: 500; color: #64748b;">
                {{ $prompt ?? 'Ready to review this candidate in LoopsHR?' }}
            </p>
            <a href="{{ $url }}" class="cta-btn" style="display: inline-block; background-color: #0d9488; color: #ffffff; padding: 14px 32px; border-radius: 10px; font-size: 14px; font-weight: 700; text-decoration: none; letter-spacing: 0.01em; box-shadow: 0 4px 12px rgba(13, 148, 136, 0.25);">
                {{ $label ?? 'View Candidate' }}
            </a>
            <p style="margin: 18px 0 0 0; font-size: 11px; line-height: 1.6; color: #94a3b8; word-break: break-all;">
                If you're having trouble clicking the "{{ $label ?? 'View Candidate' }}" button, copy and paste this URL into your browser:<br>
                <a href="{{ $url }}" style="color: #0d9488; text-decoration: none;">{{ $url }}</a>
            </p>
        </td>
    </tr>
</table>
