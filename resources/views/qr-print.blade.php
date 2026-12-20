@php
    /** @var \Modules\Surveys\Domain\Enums\QrPrintPaper $paper */
    /** @var list<\Modules\Surveys\Domain\Enums\QrPrintPaper> $papers */
    $isA4 = $paper === \Modules\Surveys\Domain\Enums\QrPrintPaper::A4;
@endphp
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('surveys::messages.qr_print.title', ['title' => $title, 'paper' => $paper->label()]) }}</title>
    <style>
        /* Always an A4 sheet: the A6 option is four copies on it, to cut */
        @page { size: A4 portrait; margin: 0; }

        :root {
            --code-side: {{ $paper->codeSideCm() }}cm;
            --site-size: {{ $isA4 ? '16pt' : '9pt' }};
            --title-size: {{ $isA4 ? '28pt' : '13pt' }};
            --scan-size: {{ $isA4 ? '20pt' : '11pt' }};
            --closes-size: {{ $isA4 ? '13pt' : '8pt' }};
            --address-size: {{ $isA4 ? '11pt' : '6.5pt' }};
            --gap: {{ $isA4 ? '9mm' : '3mm' }};
            color-scheme: light;
        }

        * { box-sizing: border-box; }

        html, body { margin: 0; padding: 0; }

        body {
            background: #e7e5e4;
            color: #1c1917;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
        }

        .toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: 8px 16px;
            align-items: center;
            justify-content: space-between;
            padding: 12px 16px;
            background: #ffffff;
            border-bottom: 1px solid #d6d3d1;
            font-size: 14px;
        }

        .toolbar p { margin: 0; color: #57534e; max-width: 52ch; }

        .toolbar nav { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }

        .toolbar a, .toolbar button {
            display: inline-flex;
            align-items: center;
            min-height: 40px;
            padding: 0 14px;
            border: 1px solid #a8a29e;
            border-radius: 8px;
            background: #ffffff;
            color: #1c1917;
            font: inherit;
            text-decoration: none;
            cursor: pointer;
        }

        .toolbar a[aria-current="page"] { background: #1c1917; border-color: #1c1917; color: #ffffff; }

        .toolbar button.print { background: #b45309; border-color: #b45309; color: #ffffff; font-weight: 600; }

        .toolbar a:focus-visible, .toolbar button:focus-visible { outline: 3px solid #2563eb; outline-offset: 2px; }

        .stage { padding: 24px 16px; overflow-x: auto; }

        .sheet {
            width: 210mm;
            height: 297mm;
            margin: 0 auto;
            background: #ffffff;
            box-shadow: 0 2px 12px rgb(0 0 0 / 0.15);
            display: grid;
            grid-template-columns: repeat({{ $isA4 ? 1 : 2 }}, 1fr);
            grid-template-rows: repeat({{ $isA4 ? 1 : 2 }}, 1fr);
        }

        .copy {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: var(--gap);
            min-width: 0;
            min-height: 0;
            padding: {{ $isA4 ? '20mm' : '8mm' }};
            text-align: center;
        }

        /* Cut marks: dashed lines between the four copies only, never on the sheet's edge */
        .sheet.cut .copy:nth-child(odd) { border-right: 0.3mm dashed #a8a29e; }
        .sheet.cut .copy:nth-child(-n + 2) { border-bottom: 0.3mm dashed #a8a29e; }

        .site {
            margin: 0;
            font-size: var(--site-size);
            font-weight: 600;
            color: #44403c;
            overflow-wrap: anywhere;
        }

        .copy h1, .copy h2 {
            margin: 0;
            font-size: var(--title-size);
            line-height: 1.15;
            overflow-wrap: anywhere;
        }

        .code { display: block; width: var(--code-side); height: var(--code-side); }

        .scan {
            margin: 0;
            font-size: var(--scan-size);
            line-height: 1.25;
            font-weight: 600;
        }

        .closes { margin: 0; font-size: var(--closes-size); color: #44403c; }

        .address {
            margin: 0;
            max-width: 100%;
            font-size: var(--address-size);
            color: #44403c;
            font-family: ui-monospace, "SF Mono", Menlo, Consolas, monospace;
            overflow-wrap: anywhere;
        }

        @media screen and (max-width: 640px) {
            /* A phone shows the sheet scaled down instead of scrolling sideways */
            .stage { overflow-x: hidden; }
            .sheet { zoom: 0.45; }
        }

        @media screen and (min-width: 641px) and (max-width: 900px) {
            .sheet { zoom: 0.8; }
        }

        @media print {
            body { background: #ffffff; }
            .toolbar { display: none; }
            .stage { padding: 0; overflow: visible; }
            .sheet { box-shadow: none; margin: 0; zoom: 1; }
        }
    </style>
</head>
<body>
    <header class="toolbar">
        <p>{{ $isA4 ? __('surveys::messages.qr_print.help') : __('surveys::messages.qr_print.cut_help') }}</p>
        <nav aria-label="{{ __('surveys::messages.qr_print.paper') }}">
            @foreach ($papers as $option)
                <a href="{{ route($route, [$surveyId, $option->value]) }}" @if ($option === $paper) aria-current="page" @endif>{{ __('surveys::messages.qr_print.papers.'.$option->value) }}</a>
            @endforeach
            <button type="button" class="print" onclick="window.print()">{{ __('surveys::messages.qr_print.print') }}</button>
        </nav>
    </header>

    <main class="stage">
        <article class="sheet @if (! $isA4) cut @endif" aria-label="{{ __('surveys::messages.qr_print.sheet', ['paper' => __('surveys::messages.qr_print.papers.'.$paper->value)]) }}">
            @for ($copy = 1; $copy <= $paper->copies(); $copy++)
                {{-- The copies repeat what the first one says: screen readers hear it once --}}
                <section class="copy" @if ($copy > 1) aria-hidden="true" @endif>
                    <p class="site">{{ $siteName }}</p>
                    @if ($copy === 1)
                        <h1>{{ $title }}</h1>
                    @else
                        <h2>{{ $title }}</h2>
                    @endif
                    <img class="code" src="{{ $code }}" alt="{{ $copy === 1 ? __('surveys::messages.qr_print.code_alt', ['address' => $shortUrl]) : '' }}">
                    <p class="scan">{{ __('surveys::messages.qr_print.scan') }}</p>
                    @if ($closesAt !== null)
                        <p class="closes">{{ __('surveys::messages.qr_print.closes_at', ['date' => $closesAt]) }}</p>
                    @endif
                    <p class="address">{{ $shortUrl }}</p>
                </section>
            @endfor
        </article>
    </main>
</body>
</html>
