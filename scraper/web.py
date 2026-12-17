"""Local web page for the CEYSTEM low-cost scraper.

    python web.py            → opens http://127.0.0.1:8790

One record: type a name (and district), see the description, facts and 2 images.
Excel file: upload a filled template, watch progress, download the result.
Listens on this computer only (127.0.0.1).
"""
import datetime as dt
import json
import mimetypes
import os
import re
import sys
import threading
import time
import urllib.parse
import uuid
import webbrowser
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import ceystem_scraper as core
import deepseek
import workbook

HERE = os.path.dirname(os.path.abspath(__file__))
STATIC = os.path.join(HERE, "static")
OUT = os.path.join(HERE, "output")
WEB_OUT = os.path.join(OUT, "web")
UPLOADS = os.path.join(OUT, "uploads")
TEMPLATE = os.path.join(HERE, "template", "CEYSTEM_template.xlsx")
HOST, PORT = "127.0.0.1", int(os.environ.get("CEYSTEM_PORT", "8790"))
MAX_UPLOAD = 200 * 1024 * 1024
SESSION_BUDGET = float(os.environ.get("CEYSTEM_WEB_BUDGET", "2.0"))

RECORD_FIELDS = ["CEYSTEM_ID", "CEYSTEM_CODE", "Name_EN", "Name_SI", "Name_TA", "Classification_Code",
                 "Classification_Path", "Geography_Code", "Search_Query", "Province", "District",
                 "DS_Division", "GN_Division", "Address_or_Area"]

_settings = {}          # ai mode → Settings for one-record searches (shares one DeepSeek budget)
_settings_lock = threading.Lock()
_ds = None              # the web session's DeepSeek client: one budget for all one-record searches
jobs = {}


def template_wb():
    if not os.path.exists(TEMPLATE):
        raise RuntimeError(f"Template not found: {TEMPLATE}")
    wb = workbook.load(TEMPLATE)
    for s in workbook.COMPONENTS:
        workbook.ensure_extra_columns(wb[s])
    return wb


def single_settings(ai):
    global _ds
    with _settings_lock:
        if ai not in _settings:
            opt = core.make_settings(template_wb(), WEB_OUT, ai=ai, budget=SESSION_BUDGET,
                                     download=False, log=lambda *_: None)
            if opt.ds:
                _ds = _ds or opt.ds
                opt.ds = _ds
            _settings[ai] = opt
        return _settings[ai]


# ---------------------------------------------------------------- batch jobs

def start_job(path, name, sheets, limit, ai, images, download):
    jid = uuid.uuid4().hex[:10]
    job = {"id": jid, "name": name, "status": "running", "log": [], "done": 0, "total": 0, "cost": 0.0,
           "out": None, "error": None, "stop": threading.Event(), "started": time.time()}
    jobs[jid] = job

    def log(line):
        job["log"].append(f"{dt.datetime.now():%H:%M:%S}  {line}")
        del job["log"][:-400]

    def progress(done, total, cost):
        job.update(done=done, total=total, cost=cost)

    def run():
        try:
            out = os.path.splitext(path)[0] + "_scraped.xlsx"
            job["out"] = core.run_workbook(path, out, sheets, limit, ai, images=images, download=download,
                                           log=log, progress=progress, stop=job["stop"])
            job["status"] = "stopped" if job["stop"].is_set() else "done"
        except Exception as e:  # shown on the page
            job.update(status="error", error=str(e))
            log("ERROR: " + str(e))

    threading.Thread(target=run, daemon=True).start()
    return job


def job_view(job):
    return {k: job[k] for k in ("id", "name", "status", "done", "total", "cost", "error")} | {
        "log": job["log"][-200:], "has_file": bool(job["out"] and os.path.exists(job["out"]))}


def export_rows(rows):
    wb = template_wb()
    next_row = {}
    for item in rows:
        comp = item.get("component")
        if comp not in workbook.COMPONENTS:
            continue
        ws = wb[comp]
        r = next_row.get(comp, workbook.FIRST_DATA_ROW)
        workbook.write(ws, r, item.get("values") or {})
        next_row[comp] = r + 1
    os.makedirs(WEB_OUT, exist_ok=True)
    path = os.path.join(WEB_OUT, f"CEYSTEM_web_{dt.datetime.now():%Y%m%d_%H%M%S}.xlsx")
    wb.save(path)
    return path


# ---------------------------------------------------------------- HTTP

class Handler(BaseHTTPRequestHandler):
    server_version = "CeystemScraper/1.0"

    def log_message(self, fmt, *args):
        pass  # keep the console quiet; jobs log on the page

    # --- helpers
    def _host_ok(self):
        host = (self.headers.get("Host") or "").split(":")[0]
        return host in ("127.0.0.1", "localhost")

    def _send(self, code, body, ctype="application/json; charset=utf-8", extra=None):
        data = body if isinstance(body, bytes) else json.dumps(body, ensure_ascii=False).encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(data)))
        self.send_header("Cache-Control", "no-store")
        self.send_header("X-Content-Type-Options", "nosniff")
        for k, v in (extra or {}).items():
            self.send_header(k, v)
        self.end_headers()
        self.wfile.write(data)

    def _file(self, path, download_name=None):
        ctype = mimetypes.guess_type(path)[0] or "application/octet-stream"
        extra = {}
        if download_name:
            extra["Content-Disposition"] = "attachment; filename*=UTF-8''" + urllib.parse.quote(download_name)
        with open(path, "rb") as f:
            self._send(200, f.read(), ctype, extra)

    def _json_body(self):
        n = int(self.headers.get("Content-Length") or 0)
        return json.loads(self.rfile.read(n).decode("utf-8") or "{}") if n else {}

    # --- routes
    def do_GET(self):
        if not self._host_ok():
            return self._send(403, {"error": "Forbidden host"})
        url = urllib.parse.urlparse(self.path)
        q = dict(urllib.parse.parse_qsl(url.query))
        if url.path in ("/", "/index.html"):
            return self._file(os.path.join(STATIC, "index.html"))
        if url.path.startswith("/static/"):
            path = os.path.normpath(os.path.join(STATIC, url.path[len("/static/"):]))
            if path.startswith(STATIC + os.sep) and os.path.isfile(path):
                return self._file(path)
            return self._send(404, {"error": "Not found"})
        if url.path == "/api/info":
            info = {"components": workbook.COMPONENTS, "budget": SESSION_BUDGET,
                    "spent": _ds.cost if _ds else 0.0, "balance": None, "key": False}
            try:
                wb = template_wb()
                info["specific"] = {s: workbook.specific_columns(wb[s]) for s in workbook.COMPONENTS}
            except RuntimeError as e:
                info["error"] = str(e)
            key = deepseek.load_key(HERE)
            if key:
                info["key"] = True
                try:
                    info["balance"], _ = deepseek.balance(key)
                except Exception as e:
                    info["key_error"] = str(e)
            return self._send(200, info)
        if url.path == "/api/job":
            job = jobs.get(q.get("id", ""))
            return self._send(200, job_view(job)) if job else self._send(404, {"error": "No such job"})
        if url.path == "/api/jobs":
            return self._send(200, [job_view(j) for j in sorted(jobs.values(), key=lambda j: -j["started"])])
        if url.path == "/api/download":
            job = jobs.get(q.get("id", ""))
            if job and job["out"] and os.path.exists(job["out"]):
                return self._file(job["out"], os.path.splitext(job["name"])[0] + "_scraped.xlsx")
            return self._send(404, {"error": "No file yet"})
        if url.path == "/api/export-file":
            name = os.path.basename(q.get("name", ""))
            path = os.path.join(WEB_OUT, name)
            if re.fullmatch(r"CEYSTEM_web_\d{8}_\d{6}\.xlsx", name) and os.path.exists(path):
                return self._file(path, name)
            return self._send(404, {"error": "Not found"})
        return self._send(404, {"error": "Not found"})

    def do_POST(self):
        # A custom header makes browsers send a CORS preflight, which this server never allows:
        # other websites cannot start scrapes (and DeepSeek spending) on this computer.
        if not self._host_ok() or self.headers.get("X-Ceystem") != "1":
            return self._send(403, {"error": "Forbidden"})
        url = urllib.parse.urlparse(self.path)
        q = dict(urllib.parse.parse_qsl(url.query))
        try:
            if url.path == "/api/scrape":
                body = self._json_body()
                comp = body.get("component")
                if comp not in workbook.COMPONENTS:
                    return self._send(400, {"error": "Choose a component"})
                rec = {k: str(body[k]).strip() for k in RECORD_FIELDS if body.get(k) and str(body[k]).strip()}
                if not any(rec.get(k) for k in ("Name_EN", "Name_SI", "Name_TA")):
                    return self._send(400, {"error": "Type a name"})
                ai = body.get("ai") if body.get("ai") in ("always", "exceptions", "off") else "exceptions"
                opt = single_settings(ai)
                opt.images = 2
                t0 = time.time()
                values, _ = core.process(rec, comp, 0, opt)
                values = {**rec, **{k: v for k, v in values.items() if v not in (None, "", [])}}
                return self._send(200, {"component": comp, "values": values,
                                        "specific": opt.specific.get(comp, []),
                                        "seconds": round(time.time() - t0, 1),
                                        "spent": opt.ds.cost if opt.ds else 0.0})
            if url.path == "/api/export":
                path = export_rows((self._json_body() or {}).get("rows") or [])
                return self._send(200, {"file": os.path.basename(path)})
            if url.path == "/api/upload":
                n = int(self.headers.get("Content-Length") or 0)
                name = urllib.parse.unquote(self.headers.get("X-File-Name") or "upload.xlsx")
                if not name.lower().endswith(".xlsx"):
                    return self._send(400, {"error": "Choose an .xlsx file"})
                if not 0 < n <= MAX_UPLOAD:
                    return self._send(400, {"error": "The file is empty or larger than 200 MB"})
                os.makedirs(UPLOADS, exist_ok=True)
                safe = re.sub(r"[^\w.-]+", "_", os.path.basename(name))
                path = os.path.join(UPLOADS, f"{dt.datetime.now():%Y%m%d_%H%M%S}_{safe}")
                with open(path, "wb") as f:
                    remaining = n
                    while remaining:
                        chunk = self.rfile.read(min(remaining, 1 << 20))
                        if not chunk:
                            break
                        f.write(chunk)
                        remaining -= len(chunk)
                sheets = [s for s in q.get("sheets", "").split(",") if s in workbook.COMPONENTS] or None
                limit = int(q["limit"]) if q.get("limit", "").isdigit() else None
                ai = q.get("ai") if q.get("ai") in ("always", "exceptions", "off") else None
                images = int(q.get("images", "2")) if q.get("images") in ("0", "1", "2") else 2
                job = start_job(path, name, sheets, limit, ai, images, q.get("download", "1") == "1")
                return self._send(200, job_view(job))
            if url.path == "/api/stop":
                job = jobs.get(q.get("id", ""))
                if not job:
                    return self._send(404, {"error": "No such job"})
                job["stop"].set()
                return self._send(200, job_view(job))
        except RuntimeError as e:
            return self._send(400, {"error": str(e)})
        except deepseek.DeepSeekFatal as e:
            return self._send(402, {"error": str(e)})
        except Exception as e:
            return self._send(500, {"error": f"{type(e).__name__}: {e}"})
        return self._send(404, {"error": "Not found"})


def main():
    for stream in (sys.stdout, sys.stderr):
        stream.reconfigure(encoding="utf-8", errors="replace")
    os.makedirs(WEB_OUT, exist_ok=True)
    httpd = ThreadingHTTPServer((HOST, PORT), Handler)
    url = f"http://{HOST}:{PORT}/"
    print(f"CEYSTEM scraper page: {url}  (Ctrl+C to stop)")
    if "--no-browser" not in sys.argv:
        threading.Timer(0.8, lambda: webbrowser.open(url)).start()
    try:
        httpd.serve_forever()
    except KeyboardInterrupt:
        print("Stopped.")


if __name__ == "__main__":
    main()
