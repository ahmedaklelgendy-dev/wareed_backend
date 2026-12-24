<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>كود استرجاع كلمة السر — وريدي</title>
</head>
<body style="margin:0;padding:0;background:#f4f6f8;font-family:Tahoma,Arial,sans-serif;color:#1f2937;">
    <div style="max-width:480px;margin:32px auto;padding:32px 28px;background:#ffffff;border-radius:16px;text-align:center;">
        <div style="font-size:28px;font-weight:bold;color:#c62828;">وريدي</div>
        <p style="font-size:16px;line-height:1.8;margin:24px 0 8px;">
            @if (!empty($name))
                أهلاً {{ $name }}،<br>
            @endif
            ده كود استرجاع كلمة السر لحسابك في وريدي:
        </p>
        <div dir="ltr" style="font-size:40px;font-weight:bold;letter-spacing:10px;color:#111827;background:#f4f6f8;border-radius:12px;padding:18px 8px;margin:16px 0;">{{ $code }}</div>
        <p style="font-size:15px;line-height:1.8;margin:8px 0;">الكود صالح لمدة 10 دقايق بس، ومتشاركهوش مع أي حد.</p>
        <p style="font-size:14px;line-height:1.8;color:#6b7280;margin:16px 0 0;">لو ماطلبتش استرجاع كلمة السر، تجاهل الرسالة دي وحسابك زي ما هو.</p>
    </div>
</body>
</html>
