<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0a2559">
    <title>{{ isset($verificationPath) ? 'التحقق من وثيقة' : 'مضمار' }} | المنظمة</title>
    <link rel="icon" type="image/svg+xml" href="/images/brand/midmar-mark.svg?v=3">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <div id="archive" data-authenticated="{{ auth()->check() ? '1' : '0' }}" data-verification-path="{{ $verificationPath ?? '' }}" data-site-url="{{ config('app.organization_url') }}"></div>
</body>
</html>
