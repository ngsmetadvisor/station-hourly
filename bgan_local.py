#!/usr/bin/env python3
"""Local BGAN fetch - runs on a company computer (the BGAN terminals only answer the company IP).

Put this file in the root of your clone of ngsmetadvisor/station-hourly (next to fetch_hourly_tables.py)
and leave it running:

    python bgan_local.py

The Station Validation page (Fetch BGAN button / Auto fetch BGAN toggle) calls
http://localhost:8765/bgan. For each call this script:
  1. git pull            (gets the latest data/status.json, so other stations keep their entries)
  2. reads the BGAN stations with fetch_hourly_tables.py (30 s timeout, 3 tries, all stations at the same time)
  3. git commit + push   (the page then loads the data from GitHub like before)

Options:   --force     ignore the :05/:20/:35/:50 window check (testing)
           --no-git    do not pull/commit/push (testing; files are only written to data/)
Standard library only. Needs git installed and able to push (Git Credential Manager / token).
"""
import io
import json
import os
import re
import subprocess
import sys
import threading
from contextlib import redirect_stdout
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

HERE = os.path.dirname(os.path.abspath(__file__))
os.chdir(HERE)
sys.path.insert(0, HERE)

PORT = 8765
# Pages allowed to start a fetch (every call costs satellite data). Add the address of your page if it is different.
ALLOWED_ORIGINS = {"https://orangecore.net", "https://www.orangecore.net",
                   "http://orangecore.net", "http://www.orangecore.net", "null"}   # "null" = page opened from a file
TIMEOUT = 30        # seconds to wait for each BGAN terminal
TRIES = 3           # 1 try + 2 more for the stations that did not answer
TRY_WAIT = 3        # seconds between tries
RECORDS = 26        # hourly records per station (about one day, keeps the satellite bill small)

FORCE = "--force" in sys.argv
NO_GIT = "--no-git" in sys.argv

# same settings the GitHub workflow used for "Fetch BGAN" - set BEFORE the module is imported (it reads them at import)
os.environ.update(RECORDS=str(RECORDS), INCLUDE_BGAN="true", ONLY_BGAN="true", BGAN_WINDOW="false", ONLY="")
import fetch_hourly_tables as F   # noqa: E402  (reuses its station list, table parser, merge and status.json code)

F.BGAN_TIMEOUT = TIMEOUT
F.BGAN_RETRIES = TRIES - 1
F.RETRIES = TRIES - 1
F.RETRY_WAIT = TRY_WAIT
DEFAULT_BGAN = set(F.BGAN)

lock = threading.Lock()


def git(*args):
    r = subprocess.run(["git", *args], cwd=HERE, capture_output=True, text=True)
    return r.returncode, (r.stdout + r.stderr).strip()


def run_fetch(bgan_ids):
    """Returns (ok, log text)."""
    log = []
    def say(m):
        log.append(m)
        print(m, flush=True)

    if not NO_GIT:
        code, out = git("pull", "--rebase", "--autostash")
        say("git pull: " + (out.splitlines()[-1] if out else "ok"))
        if code:
            return False, "\n".join(log + ["git pull failed: " + out])

    F.BGAN = set(bgan_ids) or set(DEFAULT_BGAN)
    buf = io.StringIO()
    try:
        with redirect_stdout(buf):
            F.main()
    except Exception as e:      # noqa: BLE001
        log += buf.getvalue().splitlines()
        return False, "\n".join(log + ["fetch failed: %s" % e])
    log += [ln for ln in buf.getvalue().splitlines() if ln.strip()]
    print(buf.getvalue(), flush=True)

    if not NO_GIT:
        git("add", "-A", "data")
        code, out = git("commit", "-m", "Update BGAN station data (local)")
        if code and "nothing to commit" not in out and "no changes added" not in out:
            return False, "\n".join(log + ["git commit failed: " + out])
        for attempt in (1, 2, 3):
            git("pull", "--rebase", "--autostash")
            code, out = git("push")
            if not code:
                say("git push: ok")
                break
            say("git push failed (try %d): %s" % (attempt, out.splitlines()[-1] if out else ""))
        else:
            return False, "\n".join(log)
    return True, "\n".join(log)


class Handler(BaseHTTPRequestHandler):
    server_version = "bgan-local/1.0"

    def log_message(self, fmt, *args):
        print("%s - %s" % (self.address_string(), fmt % args), flush=True)

    def _send(self, code, obj=None):
        body = b"" if obj is None else json.dumps(obj).encode("utf-8")
        self.send_response(code)
        origin = self.headers.get("Origin", "")
        if origin in ALLOWED_ORIGINS:
            self.send_header("Access-Control-Allow-Origin", origin)
            self.send_header("Access-Control-Allow-Private-Network", "true")
            self.send_header("Access-Control-Allow-Methods", "POST, GET, OPTIONS")
            self.send_header("Access-Control-Allow-Headers", "Content-Type")
            self.send_header("Vary", "Origin")
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        if body:
            self.wfile.write(body)

    def do_OPTIONS(self):
        self._send(204)

    def do_GET(self):
        if self.path.split("?")[0] == "/ping":
            self._send(200, {"ok": True, "busy": lock.locked(), "in_window": F.in_bgan_window()})
        else:
            self._send(404, {"ok": False, "error": "not found"})

    def do_POST(self):
        if self.path.split("?")[0] != "/bgan":
            return self._send(404, {"ok": False, "error": "not found"})
        origin = self.headers.get("Origin", "")
        if origin and origin not in ALLOWED_ORIGINS:
            return self._send(403, {"ok": False, "error": "origin not allowed: " + origin})
        n = int(self.headers.get("Content-Length") or 0)
        try:
            body = json.loads(self.rfile.read(n) or b"{}")
        except ValueError:
            body = {}
        ids = [x.strip().upper() for x in re.split(r"[\s,;]+", str(body.get("bgan", ""))) if re.fullmatch(r"[A-Za-z0-9_-]+", x.strip())]
        if not FORCE and not F.in_bgan_window():
            return self._send(409, {"ok": False, "error": "outside the :05/:20/:35/:50 BGAN window - not called"})
        if not lock.acquire(blocking=False):
            return self._send(409, {"ok": False, "error": "a BGAN fetch is already running"})
        try:
            ok, log = run_fetch(ids)
        finally:
            lock.release()
        self._send(200 if ok else 500, {"ok": ok, "log": log, "error": "" if ok else log.splitlines()[-1]})


if __name__ == "__main__":
    print("BGAN local fetch listening on http://localhost:%d  (%s)" % (PORT, "window check OFF" if FORCE else "only in the :05/:20/:35/:50 windows"))
    ThreadingHTTPServer(("127.0.0.1", PORT), Handler).serve_forever()
