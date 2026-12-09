#!/usr/bin/env python3
"""Read the Hourly table from every station datalogger listed in stationIP.csv and save
the records as daily files in the master.csv column layout (data/YYYY-MM-DD.csv).

Run by .github/workflows/station_hourly.yml. Standard library only.

  RECORDS       env var, number of hourly records to read from each logger (default 48)
  BGAN          env var, BGAN (satellite) station IDs, separated by spaces or commas
  INCLUDE_BGAN  env var, "true" to call the BGAN stations too (default: they are skipped)
  BGAN_WINDOW   env var, "true" (default) = only call BGAN stations at :05, :20, :35, :50 past the hour
  ONLY_BGAN     env var, "true" = call only the BGAN stations (the page's Fetch BGAN button); other
                stations keep their entries from the previous status.json
"""
import csv
import io
import json
import os
import re
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timezone, timedelta
from html.parser import HTMLParser
from time import monotonic, sleep
from urllib.error import HTTPError
from urllib.request import Request, urlopen

STATIONS_URL = "https://raw.githubusercontent.com/ngsmetadvisor/chnwxproduct/refs/heads/main/stationIP.csv"
RECORDS = max(1, min(1000, int(os.environ.get("RECORDS", "48") or 48)))
TIMEOUT = 25          # seconds to wait for each logger
RETRIES = 1           # loggers that fail are tried again this many times (after all the others) - (2026-12-09, CN: was 2, for a faster run)
RETRY_WAIT = 3        # seconds to wait before each retry round (2026-12-09, CN: was 10)
BGAN_TIMEOUT = 45     # seconds to wait for a BGAN (satellite) logger
BGAN_RETRIES = 0      # BGAN is paid per MB: never retried in the same run
BGAN_RECORDS = 26     # BGAN: read at most this many hourly records (about one day) to keep the satellite data small
DEFAULT_BGAN = "AWA BHA C1 F1 F3 GFA HRA L3 LGA MPA PDA POA R2 S2 SEA WAA"
BGAN = {x.strip().upper() for x in re.split(r"[\s,;]+", os.environ.get("BGAN") or DEFAULT_BGAN) if x.strip()}
INCLUDE_BGAN = (os.environ.get("INCLUDE_BGAN", "") or "").lower() in ("1", "true", "yes")
BGAN_WINDOW = (os.environ.get("BGAN_WINDOW", "true") or "true").lower() in ("1", "true", "yes")
ONLY_BGAN = (os.environ.get("ONLY_BGAN", "") or "").lower() in ("1", "true", "yes")
ONLY_IDS = {x.strip().upper() for x in re.split(r"[\s,;]+", os.environ.get("ONLY") or "") if x.strip()}   # "Retry failed" button
BGAN_MINUTES = (5, 20, 35, 50)   # BGAN stations may only be called in these minutes...
BGAN_WINDOW_LEN = 2              # ...and this many minutes after (05-06, 20-21, 35-36, 50-51)


def in_bgan_window(now=None):
    m = (now or datetime.now(timezone.utc)).minute
    return any(x <= m < x + BGAN_WINDOW_LEN for x in BGAN_MINUTES)
WORKERS = 128         # loggers read at the same time - all of them at once (2026-12-09, CN: was 24; the run waits on the network, not the CPU)
DEFAULT_PORT = "8000"
DATA_DIR = "data"
KEEP_DAYS = 3         # daily files older than this are deleted (2026-12-09, CN: was 62)
IP_RE = re.compile(r"^(?:\d{1,3}\.){3}\d{1,3}$")
MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"]

# master.csv column  <-  logger field (first one found in the table is used)
FIELD_MAP = [
    ("F", "temperature",  ["AirTempC", "AirTempC_Avg"]),
    ("G", "RH",           ["RH", "RH_Avg"]),
    ("H", "wind dir",     ["WD_Hrly", "WindDir"]),
    ("I", "wind speed",   ["WS_kph_Hrly", "WindSpd_Kph"]),
    ("J", "gust",         ["WindSpd_Kph_Max"]),
    ("K", "precip",       ["Rain_mmHourlyTot"]),
    ("L", "hourly max T", ["AirTempC_Max"]),
    ("M", "hourly min T", ["AirTempC_Min"]),
    ("N", "hourly max RH", ["RH_Max"]),
    ("O", "hourly min RH", ["RH_Min"]),
]
HEADER = ["Stn", "Mon", "Day", "Year", "Time"] + [c for c, _, _ in FIELD_MAP]

# Times: the loggers keep MST (UTC-7) and everything saved here is in MST too (2026-12-02, CN: all incoming data is MST).
# Files saved earlier in GMT-6 are moved back 1 hour once by migrate_tz().
DATA_TZ = "MST"
LOGGER_TO_DATA_HOURS = 0
TZ_HOURS = {"MST": 0, "GMT-6": 1}      # hours ahead of MST; files with no "tz" in status.json were saved in MST


# ---------------- stations ----------------
def web_port(web_url):
    m = re.search(r"\d+\.\d+\.\d+\.\d+:(\d+)", web_url or "")
    return m.group(1) if m and len(m.group(1)) >= 4 else DEFAULT_PORT


def load_stations():
    req = Request(STATIONS_URL, headers={"User-Agent": "station-hourly/1.0"})
    text = urlopen(req, timeout=30).read().decode("utf-8-sig", errors="replace")
    rows = list(csv.reader(io.StringIO(text)))
    header = [h.strip() for h in rows[0]]

    def col(name, prefix=False):
        for i, h in enumerate(header):
            if (h.startswith(name) if prefix else h == name):
                return i
        return -1

    ix = {"id": col("Stn. ID"), "name": col("Station Name"), "ip": col("IP Address"),
          "web": col("Web Access", True), "tel": col("Telemetry")}
    out = []
    for r in rows[1:]:
        def get(k):
            i = ix[k]
            return r[i].strip() if 0 <= i < len(r) else ""
        if not get("id") or not IP_RE.match(get("ip")):
            continue
        flags = []
        m = re.search(r"((?:\d{1,3}\.){3}\d{1,3})", get("web"))
        if m and m.group(1) != get("ip"):
            flags.append("Web Access link uses %s but IP Address column says %s (using %s)" % (m.group(1), get("ip"), get("ip")))
        out.append({"id": get("id").upper(), "name": get("name"), "ip": get("ip"),
                    "port": web_port(get("web")), "flags": flags})
    by_ip = {}
    for st in out:
        by_ip.setdefault(st["ip"], []).append(st["id"])
    for st in out:
        others = [x for x in by_ip[st["ip"]] if x != st["id"]]
        if others:
            st["flags"].append("same IP (%s) as %s" % (st["ip"], ", ".join(others)))
    return out


# ---------------- logger table ----------------
class TableParser(HTMLParser):
    """Collects every <tr> as a list of cell texts (copes with unclosed td/tr tags)."""
    def __init__(self):
        super().__init__()
        self.rows, self.row, self.cell = [], None, None

    def _end_cell(self):
        if self.cell is not None and self.row is not None:
            self.row.append("".join(self.cell).strip())
        self.cell = None

    def _end_row(self):
        self._end_cell()
        if self.row:
            self.rows.append(self.row)
        self.row = None

    def handle_starttag(self, tag, attrs):
        if tag == "tr":
            self._end_row()
            self.row = []
        elif tag in ("td", "th"):
            self._end_cell()
            if self.row is None:
                self.row = []
            self.cell = []

    def handle_endtag(self, tag):
        if tag in ("td", "th"):
            self._end_cell()
        elif tag in ("tr", "table"):
            self._end_row()

    def handle_data(self, data):
        if self.cell is not None:
            self.cell.append(data)


def parse_table(body):
    """Returns (header list, list of row lists) from a TableDisplay page."""
    p = TableParser()
    p.feed(body)
    p.close()
    rows = p.rows
    if not any(r and r[0].strip().lower() == "timestamp" for r in rows):
        # fall back to plain text with tabs (as the page looks when copied)
        text = re.sub(r"<[^>]+>", "\n", body)
        rows = [ln.split("\t") for ln in text.splitlines() if "\t" in ln]
    for i, r in enumerate(rows):
        if r and r[0].strip().lower() == "timestamp":
            return [h.strip() for h in r], rows[i + 1:]
    return None, []


def fmt_num(s):
    s = (s or "").strip()
    try:
        v = float(s)
    except ValueError:
        return ""
    if v != v or v in (float("inf"), float("-inf")):      # NAN / INF from the logger
        return ""
    return "%.1f" % v


def to_master_rows(stn, header, rows):
    """Converts logger rows to master.csv rows: [stn, Mon, Day, Year, HH:00, F..O]."""
    pos = {h: i for i, h in enumerate(header)}
    use, missing = [], []
    for letter, label, names in FIELD_MAP:
        hit = next((n for n in names if n in pos), None)
        use.append(pos[hit] if hit else None)
        if not hit:
            missing.append("%s (%s)" % (letter, label))
    out = {}
    for r in rows:
        if not r:
            continue
        try:
            t = datetime.strptime(r[0].strip()[:19], "%Y-%m-%d %H:%M:%S") + timedelta(hours=LOGGER_TO_DATA_HOURS)
        except ValueError:
            continue
        if t.minute or t.second:          # hourly table should be on the hour; skip anything else
            continue
        vals = [fmt_num(r[i]) if i is not None and i < len(r) else "" for i in use]
        out[t] = [stn, MONTHS[t.month - 1], str(t.day), str(t.year), t.strftime("%H:00")] + vals
    return out, missing


def fetch(st):
    if st["id"] in BGAN and (not INCLUDE_BGAN or (BGAN_WINDOW and not in_bgan_window())):
        why = "BGAN - not called" if not INCLUDE_BGAN else "BGAN - outside the :05/:20/:35/:50 call window"
        return ({"id": st["id"], "name": st["name"], "ok": False, "skipped": True, "bgan": True,
                 "error": why, "ms": None, "records": 0, "first": "", "last": "",
                 "missingFields": [], "flags": st.get("flags", [])}, {})
    n = min(RECORDS, BGAN_RECORDS) if st["id"] in BGAN else RECORDS
    url = "http://%s:%s/command=TableDisplay&table=Hourly&records=%d" % (st["ip"], st["port"], n)
    rec = {"id": st["id"], "name": st["name"], "ip": st["ip"], "port": st["port"], "url": url,
           "bgan": st["id"] in BGAN, "flags": st.get("flags", []),
           "ok": False, "error": "", "ms": None, "records": 0, "first": "", "last": "",
           "missingFields": []}
    t0 = monotonic()
    rows = {}
    try:
        req = Request(url, headers={"User-Agent": "station-hourly/1.0"})
        try:
            resp = urlopen(req, timeout=BGAN_TIMEOUT if st["id"] in BGAN else TIMEOUT)
        except HTTPError as e:
            resp = e
        body = resp.read(3_000_000).decode("utf-8", errors="replace")
        rec["ms"] = int((monotonic() - t0) * 1000)
        header, raw = parse_table(body)
        if not header:
            rec["error"] = "Answered, but no Hourly table found"
            return rec, rows
        rows, missing = to_master_rows(st["id"], header, raw)
        rec["missingFields"] = missing
        rec["records"] = len(rows)
        if rows:
            rec["ok"] = True
            rec["first"] = min(rows).strftime("%Y-%m-%d %H:00")
            rec["last"] = max(rows).strftime("%Y-%m-%d %H:00")
        else:
            rec["error"] = "Hourly table is empty"
    except Exception as e:                # timeout, refused, reset, unreachable...
        rec["error"] = (str(getattr(e, "reason", "") or e) or e.__class__.__name__)[:120]
    return rec, rows


# ---------------- daily files ----------------
def day_path(d):
    return os.path.join(DATA_DIR, d.strftime("%Y-%m-%d") + ".csv")


def read_day(d):
    out = {}
    p = day_path(d)
    if os.path.exists(p):
        with open(p, newline="", encoding="utf-8") as f:
            for r in csv.reader(f):
                if len(r) < 5 or r[0] == "Stn":
                    continue
                out[(r[0], r[4])] = r
    return out


def write_day(d, rows):
    os.makedirs(DATA_DIR, exist_ok=True)
    with open(day_path(d), "w", newline="", encoding="utf-8") as f:
        w = csv.writer(f, lineterminator="\r\n")
        w.writerow(HEADER)
        for k in sorted(rows):
            w.writerow(rows[k])


def migrate_tz():
    """One-off: move saved day files from the time zone in status.json ("tz") to DATA_TZ (e.g. GMT-6 -> MST = -1 hour)."""
    sp = os.path.join(DATA_DIR, "status.json")
    if not os.path.exists(sp):
        return
    try:
        with open(sp, encoding="utf-8") as f:
            st = json.load(f)
    except Exception:
        return
    if st.get("tz") == DATA_TZ:
        return
    was = st.get("tz") or "MST"
    shift = TZ_HOURS[DATA_TZ] - TZ_HOURS.get(was, 0)
    names = [n for n in os.listdir(DATA_DIR) if re.match(r"^\d{4}-\d{2}-\d{2}\.csv$", n)]
    moved = {}
    for n in names:
        with open(os.path.join(DATA_DIR, n), newline="", encoding="utf-8") as f:
            for r in csv.reader(f):
                if len(r) < 5 or r[0] == "Stn":
                    continue
                try:
                    t = datetime.strptime("%s %s %s %s" % (r[1], r[2], r[3], r[4][:2]), "%b %d %Y %H")
                except ValueError:
                    continue
                t += timedelta(hours=shift)
                r[1], r[2], r[3], r[4] = MONTHS[t.month - 1], str(t.day), str(t.year), t.strftime("%H:00")
                moved.setdefault(t.date(), {})[(r[0], r[4])] = r
        os.remove(os.path.join(DATA_DIR, n))
    for d, rows in moved.items():
        write_day(d, rows)
    st["tz"] = DATA_TZ
    with open(sp, "w", encoding="utf-8") as f:
        json.dump(st, f, indent=1)
    print("Moved %d saved day file(s) from %s to %s (%+d h)" % (len(names), was, DATA_TZ, shift))


def main():
    migrate_tz()
    stations = load_stations()
    if ONLY_BGAN:
        stations = [s for s in stations if s["id"] in BGAN]
    if ONLY_IDS:
        stations = [s for s in stations if s["id"] in ONLY_IDS]
        print("Retrying only: " + " ".join(s["id"] for s in stations))
    print("Reading %d records from %d loggers (BGAN stations %s)..." % (RECORDS, len(stations), "included" if INCLUDE_BGAN else "skipped"))
    with ThreadPoolExecutor(max_workers=WORKERS) as ex:
        results = list(ex.map(fetch, stations))
        # retry the loggers that failed (timed out, refused, no table...), a few times, after a short pause
        for attempt in range(1, RETRIES + 1):
            failed = [i for i, (rec, _) in enumerate(results) if not rec["ok"] and not rec.get("skipped")
                      and not (stations[i]["id"] in BGAN and attempt > BGAN_RETRIES)]
            if not failed:
                break
            print("Retry %d of %d: %d logger(s) - %s" % (attempt, RETRIES, len(failed),
                  " ".join(results[i][0]["id"] for i in failed)))
            sleep(RETRY_WAIT)
            again = list(ex.map(fetch, [stations[i] for i in failed]))
            for i, (rec, rows) in zip(failed, again):
                rec["attempts"] = attempt + 1
                if not rec["ok"]:
                    rec["error"] = "%s (after %d tries)" % (rec["error"], attempt + 1)
                else:
                    print("  %s answered on try %d" % (rec["id"], attempt + 1))
                results[i] = (rec, rows)

    # merge new records into the daily files.
    # - a station that did not answer brings no rows, so its saved rows are left exactly as they were
    # - for a row that is fetched again, a new value replaces the old one, but an EMPTY new value never
    #   replaces a saved value (a logger that comes back with blanks cannot wipe good data)
    by_day = {}
    for rec, rows in results:
        for t, row in rows.items():
            by_day.setdefault(t.date(), {})[(row[0], row[4])] = row
    kept_cells = 0
    for d, new in sorted(by_day.items()):
        cur = read_day(d)
        for k, row in new.items():
            old_row = cur.get(k)
            if old_row:
                merged_row = []
                for i in range(max(len(row), len(old_row))):
                    nv = row[i] if i < len(row) else ""
                    ov = old_row[i] if i < len(old_row) else ""
                    if nv.strip() == "" and ov.strip() != "":
                        merged_row.append(ov)
                        kept_cells += 1
                    else:
                        merged_row.append(nv)
                cur[k] = merged_row
            else:
                cur[k] = row
        write_day(d, cur)
        print("  %s: %d new/updated rows, %d total" % (d, len(new), len(cur)))
    if kept_cells:
        print("  %d saved values kept where the logger now returned blanks" % kept_cells)

    # drop old files, list what is kept
    cutoff = datetime.now(timezone.utc).date() - timedelta(days=KEEP_DAYS)
    days = []
    os.makedirs(DATA_DIR, exist_ok=True)
    for name in sorted(os.listdir(DATA_DIR)):
        m = re.match(r"^(\d{4}-\d{2}-\d{2})\.csv$", name)
        if not m:
            continue
        if datetime.strptime(m.group(1), "%Y-%m-%d").date() < cutoff:
            os.remove(os.path.join(DATA_DIR, name))
        else:
            days.append(m.group(1))

    old = {}
    if os.path.exists(os.path.join(DATA_DIR, "status.json")):
        try:
            with open(os.path.join(DATA_DIR, "status.json"), encoding="utf-8") as f:
                old = json.load(f)
        except Exception:
            old = {}
    old_st = old.get("stations", {})
    partial = ONLY_BGAN or bool(ONLY_IDS)          # only some stations called: keep everyone else's entry
    merged = dict(old_st) if partial else {}
    for rec, _ in results:
        prev = old_st.get(rec["id"])
        if rec.get("skipped") and prev and prev.get("ok"):
            merged[rec["id"]] = prev          # BGAN station skipped this time: keep its last successful fetch
        else:
            if not rec.get("ok") and prev:
                # did not answer this time: its saved data is untouched; remember how far that data goes
                rec["lastGood"] = prev.get("last") if prev.get("ok") else prev.get("lastGood", "")
            merged[rec["id"]] = rec
    status = {
        "fetched_at": old.get("fetched_at", "") if partial and old.get("fetched_at") else datetime.now(timezone.utc).isoformat(timespec="seconds"),
        "retry_at": datetime.now(timezone.utc).isoformat(timespec="seconds") if ONLY_IDS else old.get("retry_at", ""),
        "bgan_fetched_at": datetime.now(timezone.utc).isoformat(timespec="seconds") if ONLY_BGAN else old.get("bgan_fetched_at", ""),
        "records": RECORDS,
        "tz": DATA_TZ,
        "bgan": sorted(BGAN),
        "includeBgan": INCLUDE_BGAN,
        "fieldMap": {c: names for c, _, names in FIELD_MAP},
        "days": days,
        "stations": merged,
        "keptCells": kept_cells,
    }
    with open(os.path.join(DATA_DIR, "status.json"), "w", encoding="utf-8") as f:
        json.dump(status, f, indent=1)

    ok = sum(1 for rec, _ in results if rec["ok"])
    print("Done: %d of %d loggers gave hourly records." % (ok, len(results)))
    for rec, _ in results:
        if not rec["ok"] and not rec.get("skipped"):
            print("  no data  %-5s %s" % (rec["id"], rec["error"]))


if __name__ == "__main__":
    main()
