# station-hourly

Reads the **Hourly** table from every station datalogger listed in
[chnwxproduct/stationIP.csv](https://github.com/ngsmetadvisor/chnwxproduct/blob/main/stationIP.csv)
and saves it as daily files in the master.csv column layout. `station_hourly.html` runs it with one button,
checks and fixes the data (same rules as `acis_goesdata_go.bat`), shows a station × hour availability grid,
and exports `master.csv`.

## Files

| File | What it does |
|---|---|
| `.github/workflows/station_hourly.yml` | Workflow "Station hourly tables" (started by the page, or every hour if you turn the schedule on) |
| `fetch_hourly_tables.py` | Calls each logger: `http://IP:PORT/command=TableDisplay&table=Hourly&records=N` |
| `data/YYYY-MM-DD.csv` | One file per day, header + rows `Stn,Mon,Day,Year,Time,F..O` (written by the workflow) |
| `data/status.json` | Per-logger result of the last fetch (answered / error / records / missing fields) |
| `station_hourly.html` | The page: GO button, timeline, report, Export master.csv |
| `station_hourly.php` | Put on orangecore.net: the page calls it once per station to read the logger directly (no GitHub token). Set `PHP_URL` in the page to "" to use the GitHub workflow instead |

## Logger field -> master.csv column

| Column | Logger field (first found) |
|---|---|
| F temperature | `AirTempC`, `AirTempC_Avg` |
| G RH | `RH`, `RH_Avg` |
| H wind direction | `WD_Hrly`, `WindDir` |
| I wind speed (km/h) | `WS_kph_Hrly`, `WindSpd_Kph` |
| J gust | `WindSpd_Kph_Max` |
| K precip (mm) | `Rain_mmHourlyTot` |
| L / M hourly max / min T | `AirTempC_Max` / `AirTempC_Min` |
| N / O hourly max / min RH | `RH_Max` / `RH_Min` |

Change `FIELD_MAP` at the top of `fetch_hourly_tables.py` to use different fields.

## Setup (once)

1. Create the repo: https://github.com/new — owner `ngsmetadvisor`, name `station-hourly`, **Public**.
2. Upload these files (keep the `.github/workflows/` folder path).
3. Allow the workflow to commit: https://github.com/ngsmetadvisor/station-hourly/settings/actions
   → Workflow permissions → **Read and write permissions** → Save.
4. Make a token for the page: https://github.com/settings/personal-access-tokens/new
   → Resource owner `ngsmetadvisor` → Only select repositories: `station-hourly`
   → Repository permissions: **Actions: Read and write** → Generate.
5. Optional, to host the page: https://github.com/ngsmetadvisor/station-hourly/settings/pages
   → Deploy from branch `main` / root. The page is then at
   https://ngsmetadvisor.github.io/station-hourly/station_hourly.html

## PHP on orangecore.net

Upload `station_hourly.php` and `station_hourly.html` to the same folder on orangecore.net, then test it:

- https://orangecore.net/YOUR-FOLDER/station_hourly.php?action=stations  - should list the stations
- https://orangecore.net/YOUR-FOLDER/station_hourly.php?action=test&id=EAA  - should show `"ok":true` and 3 records

If the test says it can't connect, the hosting is blocking outgoing connections to port 8000 - use the GitHub workflow instead.

## Start the workflow without a token in the browser (trigger_action.php)

GoDaddy blocks the loggers' port 8000, so `station_hourly.php` cannot call the loggers. Instead,
`trigger_action.php` on orangecore.net keeps the GitHub token on the server and starts the workflow for the page.

1. Upload `station_hourly.html` and `trigger_action.php` to the same folder (e.g. /met/wxchart/).
2. Copy `trigger_config.example.php` to `trigger_config.php` in that folder and paste the token into it
   (token: https://github.com/settings/personal-access-tokens/new - only `station-hourly`, Actions: Read and write).
   Never commit `trigger_config.php` (it is in .gitignore).
3. On the page, switch on **Start workflow through PHP (no token needed)** (on by default) and press GO.

`trigger_action.php` only forwards: start this workflow, list its runs, show a run's steps, and read files in `data/`.
It refuses to start a new run while one is still running.
