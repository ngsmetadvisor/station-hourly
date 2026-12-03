"""wget_via_php.py - run by the "Wget (ACIS) fetch" workflow on GitHub.

GitHub never sees the ACIS username, password or link: it only asks acis_fetch.php on the server
to download each day. The PHP holds everything (login in acis_config.php, link in the PHP),
downloads from ACIS and keeps the files on the server (wget_data/), where the page reads them.

One call per day (oldest first), so no single request runs past Cloudflare's 100 s limit.
Env: DAYS (default 1), ACIS_PHP (the acis_fetch.php address - a repository secret, so it is not in the public repo).
"""
import json, os, sys, time, urllib.error, urllib.request
from datetime import datetime, timedelta, timezone

PHP = (os.environ.get("ACIS_PHP") or "").strip()
if not PHP:
    sys.exit("::error::the ACIS_PHP secret is not set (Settings > Secrets and variables > Actions)")
try:
    DAYS = max(1, min(62, int(os.environ.get("DAYS") or "1")))
except ValueError:
    DAYS = 1
today = datetime.now(timezone(timedelta(hours=-7))).date()          # MST, like the page and the PHP
dates = [(today - timedelta(days=i)).isoformat() for i in range(DAYS - 1, -1, -1)]

print(f"Asking the server for {DAYS} day(s): {', '.join(dates)}  (MST today {today})")
ok = fail = 0
for d in dates:
    url = f"{PHP}?date={d}&json=1"
    t0 = time.time()
    try:
        req = urllib.request.Request(url, headers={"User-Agent": "station-hourly-github-wget/1.0", "Accept": "application/json"})
        with urllib.request.urlopen(req, timeout=120) as r:
            body = r.read().decode("utf-8", "replace")
        code = 200
    except urllib.error.HTTPError as e:
        code, body = e.code, e.read().decode("utf-8", "replace")
    except Exception as e:
        code, body = 0, str(e)
    secs = round(time.time() - t0, 1)
    try:
        day = (json.loads(body).get("days") or [{}])[0]
    except ValueError:
        hint = " (Cloudflare may be blocking GitHub - allow it in Cloudflare > Security)" if "cloudflare" in body.lower() or code in (403, 503) else ""
        print(f"::error::{d}: HTTP {code} from the server, not JSON{hint}: {body[:200]!r}")
        fail += 1
        continue
    if not day:
        print(f"::warning::{d}: the server answered (HTTP {code}, {secs} s) but with no day in it: {body[:300]!r}")
        fail += 1
        continue
    if day.get("ok"):
        how = "new from ACIS" if day.get("from") == "acis" else "kept copy on the server"
        print(f"{d}: OK  {day.get('rows')} rows, {day.get('stations')} stations - {how}"
              f"{', final' if day.get('final') else ''}  ({secs} s)" + (f"  note: {day['error']}" if day.get("error") else ""))
        ok += 1
    else:
        print(f"::warning::{d}: failed - ACIS HTTP {day.get('code')} {day.get('error') or ''}")
        fail += 1
        if day.get("code") == 401:
            print("::error::wrong ACIS username or password - check acis_config.php on the server")
            break

print(f"Done: {ok} day(s) OK, {fail} failed")
sys.exit(1 if ok == 0 else 0)
