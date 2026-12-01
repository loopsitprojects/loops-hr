<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>@yield('title', 'LoopsHR')</title>
    <!--[if !mso]><!-->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <!--<![endif]-->
    <style>
        body {
            margin: 0;
            padding: 0;
            background-color: #f1f5f9;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            -webkit-font-smoothing: antialiased;
            color: #1e293b;
        }
        table {
            border-collapse: collapse;
        }
        a {
            color: #0d9488;
        }
        @media only screen and (max-width: 620px) {
            .email-wrapper {
                padding: 16px 10px !important;
            }
            .email-container {
                width: 100% !important;
                border-radius: 14px !important;
            }
            .email-content {
                padding: 28px 20px !important;
            }
            .email-header {
                padding: 20px !important;
            }
            .email-footer {
                padding: 22px 20px !important;
            }
            .detail-label,
            .detail-value {
                display: block !important;
                width: 100% !important;
                text-align: left !important;
                padding: 4px 0 !important;
            }
            .cta-btn {
                display: block !important;
                width: 100% !important;
                box-sizing: border-box !important;
                text-align: center !important;
            }
        }
    </style>
</head>
<body style="margin: 0; padding: 0; background-color: #f1f5f9; font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1e293b;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" class="email-wrapper" style="background-color: #f1f5f9; padding: 36px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="640" cellspacing="0" cellpadding="0" border="0" class="email-container" style="max-width: 640px; width: 100%; background-color: #ffffff; border-radius: 18px; overflow: hidden; border: 1px solid #e2e8f0; box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.06);">
                    <!-- Branded Header -->
                    <tr>
                        <td align="center" class="email-header" style="background-color: #0f172a; padding: 26px 32px; border-bottom: 4px solid #0d9488;">
                            <img src="https://ai.loopsintegrated.co/logo/LoopsWhite.png" height="46" alt="Loops Integrated" style="display: block; border: 0; height: 46px; width: auto; margin: 0 auto;">
                        </td>
                    </tr>

                    <!-- Main Body -->
                    <tr>
                        <td class="email-content" style="padding: 40px 44px;">
                            @yield('content')

                            <!-- Signature -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-top: 36px;">
                                <tr>
                                    <td style="border-left: 3px solid #0d9488; padding-left: 16px;">
                                        <p style="margin: 0 0 2px 0; font-size: 13px; color: #64748b; line-height: 1.5;">Regards,</p>
                                        <p style="margin: 0 0 2px 0; font-size: 15px; font-weight: 700; color: #0f172a; line-height: 1.4;">LoopsHR Recruitment System</p>
                                        <p style="margin: 0; font-size: 13px; color: #475569; line-height: 1.4;">Loops Integrated</p>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td align="center" class="email-footer" style="background-color: #f8fafc; padding: 24px 32px; border-top: 1px solid #e2e8f0;">
                            <p style="margin: 0 0 6px 0; font-size: 12px; color: #64748b; line-height: 1.6;">
                                &copy; {{ date('Y') }} Loops Integrated (Pvt) Ltd. All rights reserved.
                            </p>
                            <p style="margin: 0; font-size: 11px; color: #94a3b8; line-height: 1.5;">
                                Colombo, Sri Lanka &middot; Automated HR Notification
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
