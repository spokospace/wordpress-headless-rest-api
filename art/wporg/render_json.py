"""Render the REST JSON screenshots (3-5) for WordPress.org from a running site.

    python art/wporg/render_json.py [base-url]

Fetches each route below from the site (default http://blog-main.test, a local copy of
blog.polo.blue with this plugin active), pretty-prints the real response with syntax colours in a
browser-like frame and saves it as a 1280x800 PNG next to this script. The local host name in the
response and in the address bar is shown as blog.polo.blue, the site the data comes from; nothing
else in the response is changed. Needs Pillow and Edge or Chrome.
"""

import html
import json
import os
import re
import subprocess
import sys
import tempfile
import urllib.request
from pathlib import Path

from PIL import Image

CANDIDATES = [
    r"C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe",
    r"C:\Program Files\Microsoft\Edge\Application\msedge.exe",
    r"C:\Program Files\Google\Chrome\Application\chrome.exe",
    "/usr/bin/google-chrome",
]
# Browser lookup and the headless screenshot mirror render.py, a verbatim copy of the reference repo's.
browser = os.environ.get("EDGE") or next(p for p in CANDIDATES if Path(p).exists())
here = Path(__file__).resolve().parent
base = (sys.argv[1] if len(sys.argv) > 1 else "http://blog-main.test").rstrip("/")
shown_host = "https://blog.polo.blue"

POST_ID = 29673
# author_data reads `author`, so it must be in _fields too.
POST_FIELDS = "id,slug,author,link,relative_link,read_time,author_data,translations_data,featured_image_urls"
JOBS = [
    (f"/wp-json/wp/v2/posts/{POST_ID}?_fields={POST_FIELDS}", "screenshot-3.png"),
    ("/wp-json/spoko/v1/navbar/en", "screenshot-4.png"),
    (f"/wp-json/spoko/v1/posts/{POST_ID}/toc", "screenshot-5.png"),
]
W, H = 1280, 800

TOKEN = re.compile(r'("(?:\\.|[^"\\])*")(\s*:)?|\b(true|false|null)\b|(-?\d+(?:\.\d+)?)')


def highlight(text: str) -> str:
    out, pos = [], 0
    for m in TOKEN.finditer(text):
        out.append(html.escape(text[pos:m.start()]))
        string, colon, literal, number = m.groups()
        if string is not None:
            cls = "k" if colon else "s"
            out.append(f'<span class="{cls}">{html.escape(string)}</span>{colon or ""}')
        elif literal is not None:
            out.append(f'<span class="l">{literal}</span>')
        else:
            out.append(f'<span class="n">{number}</span>')
        pos = m.end()
    out.append(html.escape(text[pos:]))
    return "".join(out)


PAGE = """<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><style>
* {{ box-sizing: border-box; margin: 0; }}
html, body {{ width: {w}px; height: {h}px; overflow: hidden; background: #0b1230; }}
body {{ font-family: "Segoe UI", system-ui, sans-serif; padding: 28px; }}
.win {{ height: 100%; border-radius: 12px; overflow: hidden; background: rgb(3 6 32); box-shadow: 0 18px 40px rgb(0 0 0 / 50%); display: flex; flex-direction: column; }}
.bar {{ display: flex; align-items: center; gap: 14px; padding: 12px 16px; background: #141c3f; }}
.dots i {{ display: inline-block; width: 12px; height: 12px; border-radius: 50%; margin-right: 6px; background: #3a4570; }}
.url {{ flex: 1; padding: 7px 14px; border-radius: 8px; background: rgb(3 6 32); color: #c9d3ea; font-size: 15px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }}
.url b {{ color: #7dd3fc; font-weight: 600; }}
pre {{ flex: 1; padding: 18px 24px; font: 15.5px/1.5 "Cascadia Mono", Consolas, monospace; color: #c9d3ea; overflow: hidden; white-space: pre-wrap; word-break: break-all; }}
.k {{ color: #7dd3fc; }} .s {{ color: #b8e986; }} .n {{ color: #f5b36b; }} .l {{ color: #f39bd0; }}
</style></head><body><div class="win"><div class="bar"><span class="dots"><i></i><i></i><i></i></span>
<div class="url">{host}<b>{path}</b></div></div><pre>{body}</pre></div></body></html>"""

for path, out in JOBS:
    with urllib.request.urlopen(base + path) as res:
        raw = res.read().decode("utf-8")
    # json.dumps does not escape "/", so one replace on the output covers every URL.
    pretty = json.dumps(json.loads(raw), indent=2, ensure_ascii=False).replace(base, shown_host)
    page = PAGE.format(w=W, h=H, host=html.escape(shown_host), path=html.escape(path), body=highlight(pretty))
    with tempfile.TemporaryDirectory() as tmp:
        tmp_html, tmp_png = Path(tmp) / "page.html", Path(tmp) / "shot.png"
        tmp_html.write_text(page, encoding="utf-8")
        subprocess.run(
            [browser, "--headless", "--hide-scrollbars", f"--window-size={W},{H}",
             "--force-device-scale-factor=1", f"--screenshot={tmp_png}", tmp_html.as_uri()],
            check=True, capture_output=True,
        )
        with Image.open(tmp_png) as shot:
            img = shot.convert("RGB").crop((0, 0, W, H))
    img.save(here / out, optimize=True)
    print(f"wrote {out} {img.size}")
