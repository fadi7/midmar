<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>التحقق من الشهادة | المنظمة</title>
    <style>
        * { box-sizing:border-box }
        body { margin:0; background:#f2f6fb; color:#202d5c; font:16px/1.7 "Readex Pro",Arial,sans-serif }
        header { background:#202d5c; color:white; padding:26px 20px 76px; border-top:5px solid #3276b8 }
        .brand,main { max-width:720px; margin:auto }
        .brand { display:flex; align-items:center; gap:15px; font-size:1.18rem; font-weight:bold }
        .brand img { width:72px; background:white; border-radius:50% }
        small { display:block; font:11px/1.6 Arial,sans-serif; letter-spacing:1.4px; color:#c7d9ef }
        main { margin:-48px auto 32px; padding:0 16px }
        article { background:white; border-radius:20px; box-shadow:0 10px 36px #202d5c10; overflow:hidden }
        section { padding:24px 32px; border-bottom:1px solid #e1e8f1 }
        .summary { text-align:center; padding-block:32px }
        .status { display:inline-flex; align-items:center; gap:8px; border-radius:30px; background:#e4f7ef; color:#09644a; padding:4px 16px; font-weight:bold }
        .invalid { background:#fff0f1; color:#a32737 }
        h1,h2,p,dl,dd { margin:0 }
        h1 { margin-top:14px; font-size:clamp(24px,4vw,32px); overflow-wrap:anywhere }
        h2 { font-size:18px; margin-bottom:12px }
        p,dt { color:#526987 }
        dl { display:grid; grid-template-columns:1fr 1fr; gap:14px 24px }
        dl div { min-width:0 }
        dt { font-size:14px }
        dd { overflow-wrap:anywhere; font-weight:bold }
        .wide { grid-column:1/-1 }
        footer { padding:16px 32px; display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:4px; background:#f8fafd; color:#526987; font-size:14px }
        code { direction:ltr; overflow-wrap:anywhere; font-size:13px }
        @media(max-width:520px) {
            .brand { font-size:16px; gap:10px }
            .brand img { width:54px }
            small { letter-spacing:.6px; font-size:10px }
            section,footer { padding:18px }
            dl { gap:12px }
            code { font-size:12px }
        }
    </style>
</head>
<body>
<header>
    <div class="brand">
        <img src="/images/brand/midmar-mark.svg" alt="">
        <div>المنظمة<small lang="en" dir="ltr">MIDMAR MANAGEMENT SYSTEM</small></div>
    </div>
</header>
<main>
    <article>
        @if (!$certificate || $certificate->revoked_at)
            <section class="summary">
                <span class="status invalid">{{ $certificate ? 'شهادة ملغاة' : 'رمز غير معروف' }}</span>
                <h1>{{ $certificate ? 'أُلغي اعتماد هذه الشهادة' : 'لم يُعثر على الشهادة' }}</h1>
                <p>{{ $certificate ? 'للاستفسار، تواصل مع جهة الإصدار.' : 'تأكد من الرابط أو امسح رمز الشهادة من جديد.' }}</p>
            </section>
        @else
            <section class="summary">
                <span class="status"><span aria-hidden="true">✓</span> شهادة صالحة</span>
                <h1>{{ $certificate->recipient }}</h1>
                <p>{{ \App\Services\CertificatePdf::type($certificate->type) }} · {{ \App\Services\CertificatePdf::country($certificate->country) }}</p>
            </section>
            <section>
                <h2>تفاصيل الفعالية</h2>
                <dl>
                    <div class="wide"><dt>الفعالية</dt><dd>{{ $event->name }}</dd></div>
                    <div><dt>المكان</dt><dd>{{ $event->location }}</dd></div>
                    <div class="wide"><dt>التاريخ</dt><dd><bdi dir="ltr">{{ $event->starts_on }}@if ($event->ends_on !== $event->starts_on) – {{ $event->ends_on }}@endif</bdi></dd></div>
                    @if ($certificate->type === 'merit')
                        <div><dt>السباق</dt><dd>{{ $certificate->discipline }}</dd></div>
                        <div><dt>المركز</dt><dd>{{ $certificate->placement }}</dd></div>
                    @else
                        <div class="wide"><dt>الصفة</dt><dd>{{ $certificate->participation_role ?: \App\Services\CertificatePdf::defaultRole($certificate->type) }}</dd></div>
                    @endif
                </dl>
            </section>
            <section>
                <h2>بيانات الإصدار</h2>
                <dl>
                    <div class="wide"><dt>جهة الإصدار</dt><dd>{{ \App\Services\CertificatePdf::issuer($event->issuer) }}</dd></div>
                    <div><dt>مكان الإصدار</dt><dd>{{ $certificate->issue_location }}</dd></div>
                    <div><dt>تاريخ الإصدار</dt><dd><bdi>{{ $certificate->issue_date }}</bdi></dd></div>
                </dl>
            </section>
            <footer>رمز التحقق <code>{{ $certificate->verification_code }}</code></footer>
        @endif
    </article>
</main>
</body>
</html>
