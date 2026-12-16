#!/usr/bin/env python3
"""Render docs/development/dashboard/index.html from progress.json (repo root).

Static output: every fact is in the HTML, no JS rendering (readable on a phone).
Usage: python3 docs/development/dashboard/build.py
"""
import html
import json
import pathlib

ROOT = pathlib.Path(__file__).resolve().parents[3]
DATA = json.loads((ROOT / "progress.json").read_text())
OUT = ROOT / "docs/development/dashboard/index.html"

E = html.escape
CAT_EMOJI = {
    "security": "🔒", "bug": "🐛", "feature": "✨", "test": "🧪", "docs": "📝",
    "perf": "⚡", "ux": "🎨", "dx": "🛠️", "release": "📦", "compat": "🧩",
}
SEV_CLASS = {"P0": "p0", "P1": "p1", "P2": "p2", "P3": "p3"}
STATUS_EMOJI = {"done": "✅", "merged": "✅", "running": "🔄", "queued": "⏳", "blocked": "⛔",
                "picked": "👉", "proposed": "💡", "failed": "❌"}


def chip(text, cls=""):
    return f'<span class="chip {cls}">{E(str(text))}</span>'


ROADMAP_STATUS = {"queued": "⏳", "running": "🏃", "pr-open": "🔍", "merged": "✅",
                  "blocked": "⛔", "needs-tyler": "🔒"}


def roadmap_section(items):
    if not items:
        return ""
    counts = {}
    areas = {}  # insertion order = order of first appearance in progress.json
    for i in items:
        st = i.get("status", "queued")
        counts[st] = counts.get(st, 0) + 1
        areas.setdefault(i.get("area", "Other"), []).append(i)
    chips = " ".join(chip(f"{emoji} {st} {counts.get(st, 0)}") for st, emoji in ROADMAP_STATUS.items())
    body = []
    for area, group in areas.items():
        body.append(f'<tr class="grp"><th colspan="5">{E(str(area))} ({len(group)})</th></tr>')
        for i in group:
            st = i.get("status", "queued")
            body.append(
                "<tr>"
                f'<td class="id"><b>{E(str(i["id"]))}</b></td>'
                f'<td class="star">{"⭐" if i.get("star") else ""}</td>'
                f'<td class="title">{E(str(i["title"]))}</td>'
                f'<td class="ev">{E(str(i.get("lane", "")))}</td>'
                f'<td>{chip(ROADMAP_STATUS.get(st, "•") + " " + st)}</td>'
                "</tr>"
            )
    starred = sum(1 for i in items if i.get("star"))
    return (
        "<h2>Roadmap</h2>"
        f'<p class="why">{len(items)} items · ⭐ {starred} starred</p>'
        f'<p class="chips">{chips}</p>'
        '<div class="panel scroll"><table class="road"><thead><tr><th>ID</th><th>⭐</th><th>Title</th>'
        f'<th>Lane</th><th>Status</th></tr></thead><tbody>{"".join(body)}</tbody></table></div>'
    )


def rows_backlog(items):
    out = []
    for i in items:
        star = "⭐" if i.get("star") else ""
        st = i.get("status", "proposed")
        out.append(
            "<tr>"
            f'<td class="n">{E(str(i.get("rank", "")))}</td>'
            f"<td>{star}</td>"
            f'<td><b>{E(i["id"])}</b> {E(i["title"])}'
            f'<div class="why">{E(i.get("why", ""))}</div>'
            f'<div class="ev">{E(i.get("evidence", ""))}</div></td>'
            f'<td>{CAT_EMOJI.get(i.get("category"), "•")} {E(i.get("category", ""))}</td>'
            f'<td>{chip(i.get("severity", ""), SEV_CLASS.get(i.get("severity"), ""))}</td>'
            f'<td class="n">{E(i.get("effort", ""))}</td>'
            f'<td class="n">{E(str(i.get("value", "")))}</td>'
            f"<td>{STATUS_EMOJI.get(st, '')} {E(st)}</td>"
            "</tr>"
        )
    return "".join(out)


d = DATA
items = d.get("backlog", [])
stars = [i for i in items if i.get("star")]
by_status = {}
for i in items:
    by_status[i.get("status", "proposed")] = by_status.get(i.get("status", "proposed"), 0) + 1
done_n = sum(1 for i in stars if i.get("status") in ("done", "merged"))  # same set as the denominator
pct = round(100 * done_n / len(stars)) if stars else 0

cats = {}
for i in stars:
    cats[i.get("category", "other")] = cats.get(i.get("category", "other"), 0) + 1
cat_bars = "".join(
    f'<div class="bar"><span>{CAT_EMOJI.get(k, "•")} {E(k)}</span>'
    f'<i style="width:{round(100 * v / max(cats.values()))}%"></i><b>{v}</b></div>'
    for k, v in sorted(cats.items(), key=lambda kv: -kv[1])
)

def _account_label(v):
    """Never render a raw email address (public repo): mask anything with an @."""
    v = str(v or "")
    return "worker (redacted)" if "@" in v else v


lanes = "".join(
    "<tr>"
    f'<td>{STATUS_EMOJI.get(l.get("status"), "")} {E(l.get("status", ""))}</td>'
    f'<td><b>{E(l["id"])}</b></td><td>{E(l.get("what", ""))}</td>'
    f'<td>{E(_account_label(l.get("account", "")))}</td><td>{E(l.get("result", ""))}</td>'
    "</tr>"
    for l in d.get("lanes", [])
)
done_log = "".join(
    f'<li><b>{E(x.get("when", ""))}</b> {E(x["what"])}'
    f'{" — " + E(x["evidence"]) if x.get("evidence") else ""}</li>'
    for x in d.get("done", [])
)
questions = "".join(
    f'<li><b>{E(q["id"])}</b> {E(q["q"])}'
    f'<div class="why">Suggested: {E(q.get("suggest", ""))}</div></li>'
    for q in d.get("questions", [])
)
summaries = "".join(
    f'<div class="sum"><h3>{E(k)}</h3><p>{E(v)}</p></div>'
    for k, v in d.get("review_summaries", {}).items()
)

page = f"""<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>AI Site Connector Dev</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter+Tight:wght@600;800&family=Inter:wght@400;600&display=swap" rel="stylesheet">
<style>
/* VOICE: control-room status board, terse and factual
   IDEA: a plant operator's panel for one plugin's development
   PICTURE: big starred-progress readout beside category strips
   COLOUR and TYPE: steel panel, black, white, alarm red; Inter Tight + Inter
   LAYOUT: readout left 40%, thin strips right; tables below */
:root{{color-scheme:light dark;--bg:light-dark(#d5dbe0,#16191c);--panel:light-dark(#fff,#20252a);--ink:light-dark(#0b0d0f,#eef1f3);--mute:light-dark(#4d5761,#9aa5af);--red:#e8251a;--line:light-dark(#b9c1c8,#2f363c)}}
:root[data-theme=light]{{color-scheme:light}}:root[data-theme=dark]{{color-scheme:dark}}
*{{box-sizing:border-box;min-width:0}}
body{{margin:0;background:var(--bg);color:var(--ink);font:16px/1.55 Inter,system-ui,sans-serif;overflow-x:clip}}
h1,h2,h3{{font-family:"Inter Tight",Inter,sans-serif;line-height:1.05;text-wrap:balance;margin:0 0 .5em}}
h1{{font-size:clamp(32px,5vw,48px);font-weight:800}}h2{{font-size:24px;margin-top:1.2em}}h3{{font-size:17px}}
.band{{padding:clamp(20px,4vw,48px) max(5vw,16px);max-width:1240px;margin:auto}}
.top{{display:grid;grid-template-columns:minmax(0,2fr) minmax(0,3fr);gap:20px}}
.read{{background:#0b0d0f;color:#fff;padding:24px;border-radius:6px}}
.read .big{{font:800 clamp(56px,9vw,96px)/1 "Inter Tight",sans-serif}}
.read .big small{{font-size:.35em;color:#9aa5af}}
.meter{{height:10px;background:#2f363c;border-radius:5px;margin:14px 0}}.meter i{{display:block;height:100%;background:var(--red);border-radius:5px}}
.strips{{background:var(--panel);padding:18px;border-radius:6px}}
.bar{{display:grid;grid-template-columns:9em minmax(0,1fr) 2.5em;gap:8px;align-items:center;font-size:14px;margin:4px 0}}
.bar i{{height:8px;background:var(--ink);border-radius:4px}}.bar b{{text-align:right}}
.kpis{{display:flex;flex-wrap:wrap;gap:16px;margin-top:10px;font-size:14px;color:#c9d1d8}}
.panel{{background:var(--panel);border-radius:6px;padding:16px;margin-top:16px}}
table{{width:100%;border-collapse:collapse;font-size:14px}}th,td{{text-align:left;padding:7px 6px;border-bottom:1px solid var(--line);vertical-align:top}}
th{{font-weight:600;color:var(--mute)}}td.n{{text-align:right;white-space:nowrap}}
.why{{color:var(--mute);font-size:13px}}.ev{{font:12px/1.4 ui-monospace,Menlo,monospace;color:var(--mute);overflow-wrap:anywhere}}
.chip{{display:inline-block;padding:1px 7px;border-radius:9px;font-size:12px;font-weight:600;border:1px solid var(--line)}}
.p0{{background:var(--red);color:#fff;border-color:var(--red)}}.p1{{border-color:var(--red);color:var(--red)}}
.sums{{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px}}.sum{{background:var(--panel);padding:14px;border-radius:6px;font-size:14px}}
ul{{padding-left:1.2em}}li{{margin:6px 0}}
.scroll{{overflow-x:auto}}
.chips{{display:flex;flex-wrap:wrap;gap:6px}}.road td .chip{{white-space:nowrap}}.road .grp th{{color:var(--ink);font-size:15px;padding-top:16px}}
.q li{{background:var(--panel);list-style:none;padding:10px 12px;border-left:4px solid var(--red);border-radius:4px}}.q{{padding:0}}
@media(max-width:600px){{.road thead{{display:none}}.road tbody,.road .grp,.road .grp th{{display:block}}.road tr:not(.grp){{display:flex;flex-wrap:wrap;gap:2px 8px;align-items:center;padding-block:8px;border-bottom:1px solid var(--line)}}.road td{{border:0;padding:0}}.road td.title{{order:1;flex-basis:100%}}.road td:empty{{display:none}}}}
@media(max-width:700px){{.top{{grid-template-columns:1fr}}}}
@media(max-width:600px){{table{{font-size:13px}}.stack thead{{display:none}}.stack tr{{display:grid;padding-block:10px}}.stack td{{display:flow-root;border:0;padding:3px 0;padding-inline-start:6.5em;text-align:start}}.stack td::before{{content:attr(data-l);float:inline-start;width:6em;margin-inline-start:-6.5em;color:var(--mute)}}.stack td:empty{{display:none}}}}
</style></head><body>
<div class="band">
<h1>{E(d.get("headline", "AI Site Connector development"))}</h1>
<p class="why">Updated {E(d.get("updated", ""))} · {E(d.get("state", ""))}</p>
{roadmap_section(d.get("roadmap", []))}
<div class="top">
 <div class="read">
  <div>⭐ starred items done</div>
  <div class="big">{done_n}<small> / {len(stars)}</small></div>
  <div class="meter"><i style="width:{pct}%"></i></div>
  <div class="kpis"><span>📋 {len(items)} candidates</span><span>⭐ {len(stars)} starred</span><span>👉 {by_status.get("picked", 0)} picked</span><span>🔄 {by_status.get("running", 0)} running</span><span>❓ {len(d.get("questions", []))} questions</span></div>
 </div>
 <div class="strips"><h3>Starred items by category</h3>{cat_bars or '<p class="why">Review lanes still running.</p>'}</div>
</div>

<h2>❓ Questions for Tyler</h2>
<ul class="q">{questions or "<li>None open.</li>"}</ul>

<h2>🔄 Worker lanes</h2>
<div class="panel scroll"><table class="stack"><thead><tr><th>Status</th><th>Lane</th><th>What</th><th>Account</th><th>Result</th></tr></thead><tbody>{lanes}</tbody></table></div>

<h2>🔍 Review findings</h2>
<div class="sums">{summaries or '<p class="why">Pending.</p>'}</div>

<h2>🗺️ Roadmap backlog (⭐ = top 100)</h2>
<p class="why">Ranked by value ÷ effort with severity first. Pick items by ID; picked items move to 👉 then ✅.</p>
<div class="panel scroll"><table class="stack"><thead><tr><th>#</th><th>⭐</th><th>Item</th><th>Type</th><th>Sev</th><th>Effort</th><th>Value</th><th>Status</th></tr></thead><tbody>{rows_backlog(items)}</tbody></table></div>

<h2>✅ Done log</h2>
<div class="panel"><ul>{done_log}</ul></div>
<p class="why">Source: progress.json in tyhallcsu/ai-site-connector. Rendered by docs/development/dashboard/build.py.</p>
</div>
<script>new MutationObserver(()=>{{for(const c of document.querySelectorAll('.stack td:not([data-l])')){{let i=0,p=c;while(p=p.previousElementSibling)i+=p.colSpan;c.dataset.l=c.closest('table').rows[0].cells[i]?.textContent||''}}}}).observe(document,{{childList:true,subtree:true}})</script>
</body></html>
"""
OUT.write_text(page)
print(OUT)
