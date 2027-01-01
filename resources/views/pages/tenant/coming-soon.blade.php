{{-- Opens alone or inside a workspace tab, so its link leaves the tab's frame. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>قريباً</title>
    <style>
        :root { color-scheme: light dark; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 1.5rem; box-sizing: border-box; background: light-dark(#f8fafc, #0b1220); color: light-dark(#0f172a, #e2e8f0); font-family: system-ui, "Segoe UI", Tahoma, Arial, sans-serif; }
        main { max-width: 36rem; border: 1px solid light-dark(#e2e8f0, #263248); border-radius: .75rem; background: light-dark(#fff, #111a2b); padding: 1.5rem; }
        h1 { margin: 0 0 .75rem; font-size: 1.25rem; }
        p { margin: 0; line-height: 1.9; }
        a { display: inline-flex; align-items: center; margin-top: 1.25rem; min-height: 2.75rem; padding: 0 1.25rem; border-radius: .5rem; background: #1d4ed8; color: #fff; font-weight: 600; text-decoration: none; }
        a:focus-visible { outline: 3px solid #93c5fd; outline-offset: 2px; }
    </style>
</head>
<body>
    <main>
        <h1>قريباً</h1>
        <p>هذه الصفحة غير متاحة حالياً، وستتوفر قريباً.</p>
        <a href="{{ route('tenant.dashboard') }}" target="_top">العودة إلى الرئيسية</a>
    </main>
</body>
</html>
