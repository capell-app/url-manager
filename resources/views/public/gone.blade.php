<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8" />
    <meta
        name="viewport"
        content="width=device-width, initial-scale=1"
    />
    <title>{{ __('capell-url-manager::generic.gone_page_title') }}</title>
    <style>
        :root {
            color-scheme: light;
            font-family: Inter, ui-sans-serif, system-ui, sans-serif;
            background: #f3f6fa;
            color: #172033;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: radial-gradient(circle at 18% 0%, #dce8ff 0, transparent 38%), #f3f6fa;
        }

        main {
            display: grid;
            min-height: 100vh;
            place-items: center;
            padding: 32px 20px;
        }

        article {
            background: #fff;
            border: 1px solid #dce3f0;
            border-radius: 22px;
            box-shadow: 0 20px 45px rgba(42, 61, 101, .09);
            max-width: 680px;
            padding: 48px;
            text-align: center;
            width: 100%;
        }

        .status {
            color: #3154b8;
            font-size: 13px;
            font-weight: 800;
            letter-spacing: .12em;
            margin: 0 0 14px;
            text-transform: uppercase;
        }

        h1 {
            font-size: clamp(30px, 6vw, 48px);
            letter-spacing: -.04em;
            line-height: 1.05;
            margin: 0 0 16px;
        }

        p {
            color: #59677d;
            font-size: 17px;
            line-height: 1.65;
            margin: 0 auto 28px;
            max-width: 520px;
        }

        a {
            color: #3154b8;
            font-weight: 700;
        }
    </style>
</head>
<body>
    <main>
        <article>
            <p class="status">{{ __('capell-url-manager::generic.gone_page_status') }}</p>
            <h1>{{ __('capell-url-manager::generic.gone_page_heading') }}</h1>
            <p>{{ __('capell-url-manager::generic.gone_page_body') }}</p>
            <a
                href="/"
                >{{ __('capell-url-manager::generic.gone_page_home') }}</a
            >
        </article>
    </main>
</body>
</html>
