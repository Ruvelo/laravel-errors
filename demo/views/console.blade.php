<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>The console · Laravel Errors demo</title>
    <style>
        :root { --bg: #ffffff; --ink: #16162a; --text-3: #74748b; --line: #e4e4ef; --accent: #3d4eff; --term: #11111c; --term-ink: #e6e6f2; color-scheme: light; }
        @media (prefers-color-scheme: dark) { :root { --bg: #11111c; --ink: #f1f1f8; --text-3: #8787a3; --line: #2a2a3f; --accent: #8f9bff; --term: #0b0b14; color-scheme: dark; } }
        body { margin: 0; background: var(--bg); color: var(--ink); font: 15px/1.6 "Geist", ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; -webkit-font-smoothing: antialiased; }
        a { color: var(--accent); text-decoration: none; }
        a:hover { text-decoration: underline; text-underline-offset: 3px; }
        .wrap { max-width: 1120px; margin: 0 auto; padding: 28px 24px 64px; }
        h1 { font-size: 22px; margin: 0 0 6px; }
        p.lede { color: var(--text-3); margin: 0 0 28px; }
        figure { margin: 0 0 28px; }
        figcaption { font: 13px/1.4 "Geist Mono", ui-monospace, Menlo, Consolas, monospace; color: var(--text-3); margin-bottom: 8px; }
        pre { margin: 0; background: var(--term); color: var(--term-ink); border-radius: 14px; padding: 18px 20px; overflow-x: auto; font: 13px/1.55 "Geist Mono", ui-monospace, "SF Mono", Menlo, Consolas, monospace; }
        .b { font-weight: 700; } .dim, .gray { color: #8787a3; } .red { color: #ff8a9b; } .green { color: #74d6a2; } .yellow { color: #f5d06f; } .blue { color: #8f9bff; } .cyan { color: #7dd3fc; } .white { color: #fff; }
        .bg-red { background: #c4283f; color: #fff; } .bg-green { background: #167a4a; color: #fff; } .bg-yellow { background: #b58105; color: #fff; } .bg-blue { background: #3d4eff; color: #fff; }
    </style>
</head>
<body>
    <main class="wrap">
        <p><a href="/{{ $path }}/">← The error pages</a></p>
        <h1>The console</h1>
        <p class="lede">The same errors from the command line, as the package's own commands print them.</p>
        @foreach ($blocks as [$command, $output])
            <figure>
                <figcaption>$ {{ $command }}</figcaption>
                <pre>{!! $output !!}</pre>
            </figure>
        @endforeach
    </main>
</body>
</html>
