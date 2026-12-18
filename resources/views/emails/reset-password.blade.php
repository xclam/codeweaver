<!DOCTYPE html>
<html>
<head><meta charset="utf-8"></head>
<body style="margin:0;padding:24px;background:#f3f4f6;font-family:Arial,Helvetica,sans-serif;color:#374151;">
    <div style="max-width:480px;margin:0 auto;background:#ffffff;border-radius:8px;overflow:hidden;border:1px solid #e5e7eb;">
        <div style="padding:20px 24px;background:#111827;color:#ffffff;">
            <strong>CodeWeaver <span style="color:#818cf8;">Studio</span></strong>
        </div>
        <div style="padding:24px;">
            <p style="margin:0 0 16px;">You requested a password reset. Click the button below to choose a new password. The link is valid for <strong>60 minutes</strong>.</p>
            <p style="margin:0 0 16px;text-align:center;">
                <a href="{{ $resetUrl }}" style="display:inline-block;background:#4f46e5;color:#ffffff;text-decoration:none;padding:10px 24px;border-radius:6px;font-weight:bold;">Reset password</a>
            </p>
            <p style="margin:16px 0 0;font-size:12px;color:#6b7280;word-break:break-all;">Or copy this link: {{ $resetUrl }}</p>
            <p style="margin:8px 0 0;font-size:12px;color:#6b7280;">If you did not request a reset, you can safely ignore this e-mail.</p>
        </div>
    </div>
</body>
</html>
