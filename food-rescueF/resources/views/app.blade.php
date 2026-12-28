<!DOCTYPE html>
<html lang="ar" dir="rtl">
  <head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="theme-color" content="#596B42" />
    <meta name="description" content="منصة إكرام لحفظ فائض الطعام — نحفظ النعمة، ونشارك الخير." />
    <title>إكرام | نحفظ النعمة، ونشارك الخير.</title>

    {{-- Official IKRAM Favicons & App Icons (public/brand/) --}}
    <link rel="icon" type="image/svg+xml" href="{{ asset('brand/ikram_app_icon_olive_bg.svg') }}" />
    <link rel="alternate icon" type="image/png" href="{{ asset('brand/ikram_primary_full_color.png') }}" />
    <link rel="apple-touch-icon" href="{{ asset('brand/ikram_primary_full_color.png') }}" />

    {{-- Official IKRAM Arabic Typography: IBM Plex Sans Arabic, Tajawal, Noto Kufi Arabic --}}
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link
      href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@300;400;500;600;700&family=Noto+Kufi+Arabic:wght@400;500;600;700&family=Tajawal:wght@400;500;700;800&display=swap"
      rel="stylesheet"
    />

    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.jsx'])
  </head>
  <body class="bg-ikram-ivory text-ikram-deep antialiased">
    <div id="root"></div>
  </body>
</html>
