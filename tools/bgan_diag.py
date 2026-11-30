"""BGAN diagnosis: can GitHub reach the BGAN loggers at all? Tests TCP on 8000 (web) and 6785 (LoggerNet/PakBus),
then an HTTP request on 8000. Run in a :05/:20/:35/:50 slot."""
import socket, time, urllib.request
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timezone
ST = {"AWA": "8.34.42.54", "BHA": "8.34.42.73", "C1": "8.34.42.26", "F1": "8.34.42.127", "F1web": "8.34.42.128",
      "F3": "8.34.42.126", "GFA": "8.34.42.51", "L3": "8.34.42.134", "MPA": "8.34.42.52", "POA": "8.34.42.30",
      "R2": "8.34.42.125", "SEA": "8.34.42.135", "WAA": "8.34.42.118",
      "LGA(cell)": "8.34.42.172", "PDA(firenet)": "76.70.216.223", "S2(cell)": "96.1.99.158", "NOA(control)": "96.1.98.227", "EAA(control)": "96.1.97.133"}
def tcp(ip, port, to=30):
    t0 = time.time()
    try:
        s = socket.create_connection((ip, port), timeout=to); s.close(); return "OPEN %.1fs" % (time.time() - t0)
    except socket.timeout: return "timeout %ds" % to
    except Exception as e: return "%s %.1fs" % (e.__class__.__name__ + ":" + str(e)[:40], time.time() - t0)
def http(ip, to=60):
    t0 = time.time()
    try:
        r = urllib.request.urlopen("http://%s:8000/command=TableDisplay&table=Hourly&records=1" % ip, timeout=to)
        b = r.read(4000).decode("utf-8", "replace"); return "HTTP %s %.1fs %d bytes" % (r.status, time.time() - t0, len(b))
    except Exception as e: return "%s %.1fs" % (str(getattr(e, "reason", "") or e)[:50], time.time() - t0)
def one(k):
    ip = ST[k]; return "%-13s %-15s 8000:%-28s 6785:%-28s %s" % (k, ip, tcp(ip, 8000), tcp(ip, 6785), http(ip))
print("start", datetime.now(timezone.utc).strftime("%H:%M:%S UTC"))
with ThreadPoolExecutor(16) as ex:
    for line in ex.map(one, ST): print(line)
print("end", datetime.now(timezone.utc).strftime("%H:%M:%S UTC"))
