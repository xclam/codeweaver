<!DOCTYPE html>
<html>
<head><meta charset="utf-8"></head>
<body style="margin:0;padding:24px;background:#f3f4f6;font-family:Arial,Helvetica,sans-serif;color:#374151;">
    <div style="max-width:480px;margin:0 auto;background:#ffffff;border-radius:8px;overflow:hidden;border:1px solid #e5e7eb;">
        <div style="padding:20px 24px;background:#111827;color:#ffffff;">
            <strong>CodeWeaver <span style="color:#818cf8;">Studio</span></strong>
        </div>
        <div style="padding:24px;">
            @if ($temporary)
                <p style="margin:0 0 16px;">An administrator generated a <strong>temporary password</strong> for your account.</p>
            @else
                <p style="margin:0 0 16px;">Welcome! An account has been created for you.</p>
            @endif
            <p style="margin:0 0 8px;">Email: <strong>{{ $email }}</strong></p>
            <p style="margin:0 0 16px;">Password: <strong style="font-family:monospace;">{{ $password }}</strong></p>
            <p style="margin:0 0 16px;text-align:center;">
                <a href="{{ $loginUrl }}" style="display:inline-block;background:#4f46e5;color:#ffffff;text-decoration:none;padding:10px 24px;border-radius:6px;font-weight:bold;">Sign in</a>
            </p>
            @if ($temporary)
                <p style="margin:8px 0 0;font-size:12px;color:#6b7280;">This password is temporary — please change it from your profile after signing in.</p>
            @endif
        </div>
    </div>
</body>
</html>
