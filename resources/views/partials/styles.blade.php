<style @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
@if ($embedded)
    /* Inside your layout: your site's colours through the --ruvelo-* variables, the rest worked out from them. */
    :where(.ruvelo-errors) {
        --errors-bg: var(--ruvelo-bg, #ffffff);
        --errors-ink: var(--ruvelo-ink, #16162a);
        --errors-line: var(--ruvelo-line, color-mix(in srgb, var(--errors-ink) 12%, var(--errors-bg)));
        --errors-accent: var(--ruvelo-accent, #3d4eff);
        --errors-on-accent: var(--ruvelo-on-accent, #ffffff);
        --errors-subtle: color-mix(in srgb, var(--errors-ink) 3%, var(--errors-bg));
        --errors-muted: color-mix(in srgb, var(--errors-ink) 6%, var(--errors-bg));
        --errors-text-2: var(--ruvelo-muted, color-mix(in srgb, var(--errors-ink) 72%, var(--errors-bg)));
        --errors-text-3: color-mix(in srgb, var(--errors-text-2) 75%, var(--errors-bg));
        --errors-accent-2: var(--ruvelo-accent-2, var(--errors-accent));
        --errors-accent-soft: color-mix(in srgb, var(--errors-accent) 12%, var(--errors-bg));
        --errors-bad: color-mix(in srgb, #e5384f 80%, var(--errors-ink));
        --errors-bad-soft: color-mix(in srgb, #e5384f 14%, var(--errors-bg));
        --errors-ok: color-mix(in srgb, #1fa463 75%, var(--errors-ink));
        --errors-ok-soft: color-mix(in srgb, #1fa463 14%, var(--errors-bg));
        --errors-radius: var(--ruvelo-radius, 8px);
        --errors-radius-lg: calc(var(--errors-radius) * 1.6);
        /* Pills, like the tabs, unless the site says otherwise. */
        --errors-button-radius: var(--ruvelo-button-radius, var(--ruvelo-radius, 999px));
        --errors-sans: var(--ruvelo-font, ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif);
        --errors-mono: var(--ruvelo-mono, ui-monospace, "SF Mono", "Cascadia Code", Menlo, Consolas, monospace);
    }
@else
    /* Ruvelo house style. Override any --errors-* variable to re-theme. */
    :root {
        --errors-bg: #ffffff; --errors-subtle: #f8f8fc; --errors-muted: #f0f0f7; --errors-line: #e4e4ef;
        --errors-ink: #16162a; --errors-text-2: #4b4b63; --errors-text-3: #74748b;
        --errors-accent: #3d4eff; --errors-accent-2: #a78bfa; --errors-accent-soft: #eef0ff; --errors-on-accent: #ffffff;
        --errors-bad: #c4283f; --errors-bad-soft: #fdecef; --errors-ok: #167a4a; --errors-ok-soft: #e8f8ef;
        --errors-radius: 8px; --errors-radius-lg: 14px; --errors-button-radius: 999px;
        --errors-sans: "Geist", ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
        --errors-mono: "Geist Mono", ui-monospace, "SF Mono", "Cascadia Code", Menlo, Consolas, monospace;
        color-scheme: light;
    }
    @media (prefers-color-scheme: dark) {
        :root {
            --errors-bg: #11111c; --errors-subtle: #171725; --errors-muted: #1f1f30; --errors-line: #2a2a3f;
            --errors-ink: #f1f1f8; --errors-text-2: #b6b6cc; --errors-text-3: #8787a3;
            --errors-accent: #8f9bff; --errors-accent-2: #c4b5fd; --errors-accent-soft: #1e2150; --errors-on-accent: #0b0b1a;
            --errors-bad: #ff9cab; --errors-bad-soft: #331520; --errors-ok: #74d6a2; --errors-ok-soft: #0f2b1f;
            color-scheme: dark;
        }
    }
@endif
    /* Every rule is inside .ruvelo-errors at no extra weight, so it never reaches the rest of your page and any rule of yours wins. */
    :where(.ruvelo-errors) {
        &, & *, & *::before, & *::after { box-sizing: border-box; }
        @unless ($embedded)
        &::before { content: ""; position: fixed; inset: 0 0 auto; height: 3px; z-index: 20; background: linear-gradient(90deg, var(--errors-accent), var(--errors-accent-2)); }
        @endunless
        & { margin: 0; background: var(--errors-bg); color: var(--errors-ink); font: 15px/1.6 var(--errors-sans); -webkit-font-smoothing: antialiased; }
        a { color: var(--errors-accent); text-decoration: none; }
        a:hover { text-decoration: underline; text-underline-offset: 3px; }
        :focus-visible { outline: 2px solid var(--errors-accent); outline-offset: 2px; border-radius: 4px; }
        code, pre, .errors-mono { font-family: var(--errors-mono); font-size: 13px; }
        .errors-wrap { max-width: 1120px; margin: 0 auto; padding: 28px 24px 64px; }
        header.errors-top { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 24px; }
        header.errors-top .errors-brand { font-weight: 650; color: var(--errors-ink); font-size: 17px; }
        header.errors-top .errors-brand span { color: var(--errors-text-3); font-weight: 450; }
        h1 { font-size: 22px; line-height: 1.3; margin: 0 0 6px; overflow-wrap: anywhere; }
        h1.errors-title { font-size: 24px; font-weight: 600; margin: 2px 0 6px; }
        .errors-eyebrow { margin: 14px 0 0; color: var(--errors-text-2); }
        .errors-eyebrow code { font-family: var(--errors-mono); font-size: 13px; color: var(--errors-ink); }
        .errors-type { display: inline-block; font-size: 12px; font-weight: 600; line-height: 1.6; padding: 0 8px; border-radius: 999px; background: var(--errors-bad-soft); color: var(--errors-bad); }
        .errors-status { margin: 14px 0 0; padding: 9px 14px; border-radius: var(--errors-radius); }
        .errors-status.errors-resolved { background: var(--errors-ok-soft); color: var(--errors-ok); }
        .errors-status.errors-regressed { background: var(--errors-bad-soft); color: var(--errors-bad); }
        .errors-status.errors-ignored { background: var(--errors-muted); color: var(--errors-text-2); }
        .errors-context { margin: -4px 0 10px; color: var(--errors-text-2); overflow-wrap: anywhere; }
        h2 { font-size: 15px; margin: 32px 0 10px; }
        .errors-muted { color: var(--errors-text-3); }
        .errors-notice { background: var(--errors-accent-soft); border-radius: var(--errors-radius); padding: 10px 14px; margin: 0 0 18px; }
        .errors-notice.errors-bad { background: var(--errors-bad-soft); color: var(--errors-bad); }
        .errors-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 14px; padding: 0; list-style: none; }
        .errors-tabs a { display: inline-block; padding: 5px 12px; border-radius: 999px; color: var(--errors-text-2); background: var(--errors-subtle); border: 1px solid var(--errors-line); font-size: 14px; }
        .errors-tabs a[aria-current="page"] { background: var(--errors-accent); color: var(--errors-on-accent); border-color: var(--errors-accent); }
        .errors-tabs a[aria-current="page"] .errors-muted { color: inherit; opacity: .75; }
        .errors-tabs a:hover { text-decoration: none; }
        .errors-toolbar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; margin-bottom: 14px; }
        input[type=search] { font: inherit; padding: 7px 12px; border: 1px solid var(--errors-line); border-radius: var(--errors-radius); background: var(--errors-bg); color: var(--errors-ink); min-width: 260px; }
        button, .errors-button { font: inherit; font-size: 14px; padding: 7px 16px; border-radius: var(--errors-button-radius); border: 1px solid var(--errors-line); background: var(--errors-subtle); color: var(--errors-ink); cursor: pointer; }
        button.errors-primary { background: var(--errors-accent); border-color: var(--errors-accent); color: var(--errors-on-accent); }
        .errors-list { border: 1px solid var(--errors-line); border-radius: var(--errors-radius-lg); overflow: hidden; }
        .errors-row { display: grid; grid-template-columns: minmax(0, 1fr) 120px 84px 110px; gap: 16px; align-items: center; padding: 12px 16px; border-top: 1px solid var(--errors-line); color: inherit; }
        .errors-row:first-child { border-top: 0; }
        a.errors-row:hover { background: var(--errors-subtle); text-decoration: none; }
        .errors-row .errors-what { min-width: 0; }
        .errors-row .errors-what strong { display: block; font-weight: 600; }
        .errors-row .errors-what .errors-message { display: block; color: var(--errors-text-2); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .errors-row .errors-what .errors-where { display: block; color: var(--errors-text-3); font-family: var(--errors-mono); font-size: 12.5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .errors-row .errors-count { text-align: right; font-variant-numeric: tabular-nums; font-weight: 600; }
        .errors-item { display: flex; align-items: stretch; border-top: 1px solid var(--errors-line); }
        .errors-item:first-of-type { border-top: 0; }
        .errors-item > input { margin: 0 0 0 14px; align-self: center; width: 16px; height: 16px; accent-color: var(--errors-accent); }
        .errors-item > .errors-row { flex: 1; min-width: 0; border-top: 0; }
        .errors-list:has(.errors-item > input) .errors-row.errors-head { padding-left: 46px; }
        .errors-assignee { font-size: 12px; font-weight: 500; margin-left: 8px; padding: 1px 8px; border-radius: 999px; background: var(--errors-muted); color: var(--errors-text-2); }
        .errors-bulk { display: none; position: sticky; bottom: 12px; margin-top: 12px; padding: 10px 14px; gap: 8px; align-items: center; background: var(--errors-bg); border: 1px solid var(--errors-line); border-radius: var(--errors-radius-lg); box-shadow: 0 6px 24px rgba(20, 20, 40, .12); }
        &:has(.errors-item > input:checked) .errors-bulk { display: flex; }
        .errors-state { display: flex; flex-wrap: wrap; gap: 6px 18px; margin: 10px 0 0; }
        .errors-snooze { display: flex; gap: 0; }
        .errors-snooze select { border-radius: var(--errors-button-radius) 0 0 var(--errors-button-radius); padding-left: 14px; border-right: 0; }
        .errors-snooze button { border-radius: 0 var(--errors-button-radius) var(--errors-button-radius) 0; }
        .errors-activity { list-style: none; margin: 0; padding: 0 0 0 18px; border-left: 2px solid var(--errors-line); }
        .errors-activity li { position: relative; padding: 0 0 16px 4px; font-size: 14px; }
        .errors-activity li::before { content: ''; position: absolute; left: -25px; top: 5px; width: 10px; height: 10px; border-radius: 50%; background: var(--errors-line); border: 2px solid var(--errors-bg); }
        .errors-activity li.errors-comment::before { background: var(--errors-accent); }
        .errors-activity .errors-who { font-weight: 600; margin-right: 8px; }
        .errors-activity .errors-body { margin-top: 6px; padding: 10px 12px; background: var(--errors-subtle); border: 1px solid var(--errors-line); border-radius: var(--errors-radius); white-space: pre-wrap; overflow-wrap: anywhere; }
        .errors-activity .errors-what { color: var(--errors-text-2); }
        .errors-comment-form, .errors-merge-form { display: flex; gap: 8px; align-items: flex-start; margin-top: 12px; }
        .errors-comment-form textarea { flex: 1; font: inherit; font-size: 14px; padding: 9px 12px; border-radius: var(--errors-radius); border: 1px solid var(--errors-line); background: var(--errors-bg); color: var(--errors-ink); resize: vertical; }
        .errors-merge-form { align-items: center; font-size: 14px; }
        .errors-merge-form input { width: 90px; font: inherit; font-size: 14px; padding: 6px 10px; margin-left: 6px; border-radius: var(--errors-radius); border: 1px solid var(--errors-line); background: var(--errors-bg); color: var(--errors-ink); }
        .errors-row .errors-count small { display: block; font-weight: 400; font-size: 12px; color: var(--errors-text-3); }
        .errors-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        select { font: inherit; font-size: 14px; padding: 7px 10px; border-radius: var(--errors-radius); border: 1px solid var(--errors-line); background: var(--errors-bg); color: var(--errors-ink); }
        .errors-chip { font-size: 13px; padding: 4px 10px; border-radius: 999px; background: var(--errors-accent-soft); color: var(--errors-accent); }
        .errors-breakdown { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 12px 24px; }
        .errors-breakdown h3 { font-size: 13px; font-weight: 600; color: var(--errors-text-3); text-transform: capitalize; margin: 0 0 6px; }
        .errors-breakdown a { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 8px; font-size: 13.5px; color: var(--errors-ink); padding: 3px 0; position: relative; }
        .errors-breakdown a span:first-child { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .errors-breakdown a i { position: absolute; left: 0; bottom: 0; height: 2px; background: var(--errors-accent); border-radius: 1px; }
        .errors-breakdown a .errors-pct { color: var(--errors-text-3); font-variant-numeric: tabular-nums; }
        .errors-crumbs { width: 100%; border-collapse: collapse; font-size: 13px; }
        .errors-crumbs td { padding: 5px 10px 5px 0; border-top: 1px solid var(--errors-line); vertical-align: top; }
        .errors-crumbs td.errors-t { color: var(--errors-text-3); font-variant-numeric: tabular-nums; white-space: nowrap; width: 80px; }
        .errors-crumbs td.errors-c { width: 70px; } .errors-crumbs td.errors-c span { font-size: 11.5px; padding: 1px 7px; border-radius: 999px; background: var(--errors-muted); color: var(--errors-text-2); }
        .errors-crumbs td.errors-m { font-family: var(--errors-mono); font-size: 12.5px; overflow-wrap: anywhere; }
        .errors-crumbs td.errors-m .errors-d { color: var(--errors-text-3); }
        .errors-crumbs tr.errors-warning td.errors-m, .errors-crumbs tr.errors-error td.errors-m, .errors-crumbs tr.errors-critical td.errors-m { color: var(--errors-bad); }
        .errors-row .errors-seen { text-align: right; color: var(--errors-text-3); font-size: 13.5px; }
        .errors-row.errors-head { font-size: 12.5px; color: var(--errors-text-3); background: var(--errors-subtle); padding-top: 8px; padding-bottom: 8px; }
        .errors-spark { display: flex; align-items: flex-end; gap: 2px; height: 26px; }
        .errors-spark i { flex: 1; background: var(--errors-accent); opacity: .85; border-radius: 1px; min-height: 1px; }
        .errors-spark i.errors-zero { background: var(--errors-line); }
        .errors-badge { display: inline-block; font-size: 12px; font-weight: 600; padding: 1px 8px; border-radius: 999px; vertical-align: 2px; margin-left: 6px; }
        .errors-badge.errors-regressed { background: var(--errors-bad-soft); color: var(--errors-bad); }
        .errors-badge.errors-resolved { background: var(--errors-ok-soft); color: var(--errors-ok); }
        .errors-badge.errors-ignored { background: var(--errors-muted); color: var(--errors-text-3); }
        .errors-empty { padding: 48px 16px; text-align: center; color: var(--errors-text-3); }
        .errors-facts { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 12px; margin: 18px 0; }
        .errors-facts div { background: var(--errors-subtle); border: 1px solid var(--errors-line); border-radius: var(--errors-radius-lg); padding: 14px 16px; }
        .errors-facts dt { font-size: 13px; color: var(--errors-text-3); }
        .errors-facts dd { margin: 4px 0 0; font-size: 22px; line-height: 1.25; font-weight: 600; overflow-wrap: anywhere; font-variant-numeric: tabular-nums; }
        .errors-facts dd.errors-mono { font-size: 20px; }
        .errors-facts small { display: block; margin-top: 2px; font-size: 13px; font-weight: 400; color: var(--errors-text-3); }
        .errors-actions { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 14px; }
        .errors-actions form { margin: 0; }
        .errors-message-box { background: var(--errors-subtle); border: 1px solid var(--errors-line); border-radius: var(--errors-radius); padding: 12px 14px; white-space: pre-wrap; overflow-wrap: anywhere; margin: 10px 0 0; }
        .errors-frame .errors-loc + .errors-frame-links, .errors-frame .errors-frame-links { flex: none; } .errors-frame .errors-loc { margin-left: auto; }
        .errors-frame-links { display: inline-flex; gap: 10px; font-size: 12px; font-family: var(--errors-sans); }
        .errors-frame-links a { color: var(--errors-text-3); }
        .errors-frame-links a:hover { color: var(--errors-accent); }
        .errors-visually-hidden { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0 0 0 0); border: 0; }
        .errors-chain { list-style: none; margin: 0; padding: 0; } .errors-chain li { margin: 0 0 14px; } .errors-chain .errors-message-box { margin-top: 6px; }
        .errors-frames { border: 1px solid var(--errors-line); border-radius: var(--errors-radius-lg); overflow: hidden; }
        .errors-frame { border-top: 1px solid var(--errors-line); }
        .errors-frame:first-child { border-top: 0; }
        .errors-frame summary, .errors-frame .errors-line { display: flex; gap: 12px; justify-content: space-between; padding: 8px 14px; cursor: default; list-style: none; }
        .errors-frame summary { cursor: pointer; }
        .errors-frame summary::-webkit-details-marker { display: none; }
        .errors-frame .errors-fn { font-family: var(--errors-mono); font-size: 13px; overflow-wrap: anywhere; }
        .errors-frame .errors-loc { font-family: var(--errors-mono); font-size: 12.5px; color: var(--errors-text-3); text-align: right; overflow-wrap: anywhere; }
        .errors-frame.errors-app .errors-fn { font-weight: 600; }
        .errors-frame.errors-vendor { background: var(--errors-subtle); }
        .errors-vendor-group summary { padding: 6px 14px; font-size: 13px; color: var(--errors-text-3); cursor: pointer; border-top: 1px solid var(--errors-line); background: var(--errors-subtle); }
        pre.errors-code { margin: 0; padding: 8px 0; background: var(--errors-subtle); border-top: 1px solid var(--errors-line); overflow-x: auto; }
        pre.errors-code span { display: block; padding: 0 14px; }
        pre.errors-code span.errors-hit { background: var(--errors-bad-soft); }
        pre.errors-code b { display: inline-block; width: 4ch; color: var(--errors-text-3); font-weight: 400; text-align: right; margin-right: 1.5ch; user-select: none; }
        table.errors-kv { width: 100%; border-collapse: collapse; font-size: 14px; }
        table.errors-kv th { text-align: left; font-weight: 500; color: var(--errors-text-3); padding: 6px 12px 6px 0; vertical-align: top; width: 160px; }
        table.errors-kv td { padding: 6px 0; font-family: var(--errors-mono); font-size: 13px; overflow-wrap: anywhere; }
        table.errors-kv tr { border-top: 1px solid var(--errors-line); }
        .errors-occurrences { display: flex; flex-wrap: wrap; gap: 6px; }
        .errors-occurrences a { font-size: 13px; padding: 3px 10px; border-radius: 999px; border: 1px solid var(--errors-line); color: var(--errors-text-2); }
        .errors-occurrences a[aria-current="true"] { background: var(--errors-accent-soft); border-color: var(--errors-accent); color: var(--errors-accent); }
        .errors-trend { display: flex; align-items: flex-end; gap: 3px; height: 54px; margin-top: 8px; }
        .errors-trend i { flex: 1; background: var(--errors-accent); border-radius: 2px; min-height: 2px; }
        .errors-trend i.errors-zero { background: var(--errors-line); }
        .errors-spark i, .errors-trend i { height: var(--p, 4%); } .errors-breakdown a i { width: var(--p, 0%); }
        @for ($p = 0; $p <= 100; $p++).errors-p-{{ $p }} { --p: {{ $p }}%; } @endfor

        .errors-runs { display: flex; gap: 3px; align-items: center; }
        .errors-runs i { display: inline-block; width: 7px; height: 16px; border-radius: 2px; background: var(--errors-ok); opacity: .8; }
        .errors-runs i.errors-failed, .errors-runs i.errors-missed, .errors-runs i.errors-stuck { background: var(--errors-bad); opacity: 1; }
        .errors-runs i.errors-skipped { background: var(--errors-line); }
        .errors-row.errors-cron { grid-template-columns: minmax(0, 1fr) 230px 90px 160px; }
        .errors-badge.errors-browser { background: var(--errors-accent-soft); color: var(--errors-accent); }
        .errors-badge.errors-ok { background: var(--errors-ok-soft); color: var(--errors-ok); }
        .errors-badge.errors-bad { background: var(--errors-bad-soft); color: var(--errors-bad); }
        nav.errors-pages { display: flex; justify-content: space-between; margin-top: 14px; }
        @media (max-width: 760px) {
            .errors-row { grid-template-columns: minmax(0, 1fr) 64px; }
            .errors-row .errors-trendcell, .errors-row .errors-seen { display: none; }
            input[type=search] { min-width: 0; width: 100%; }
}        
}    
</style>
