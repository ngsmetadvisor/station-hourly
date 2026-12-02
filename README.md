# station-hourly

Reads the **Hourly** table from every station datalogger listed in
[chnwxproduct/stationIP.csv](https://github.com/ngsmetadvisor/chnwxproduct/blob/main/stationIP.csv)
and saves it as daily files in the master.csv column layout. `stationvalidation.html` runs it with one button,
checks and fixes the data (same rules as `acis_goesdata_go.bat`), shows a station × hour availability grid,
and exports `master.csv`.

## Files

| File | What it does |
|---|---|
| `.github/workflows/station_hourly.yml` | Workflow "Station hourly tables" (started by the page, or every hour if you turn the schedule on) |
| `fetch_hourly_tables.py` | Calls each logger: `http://IP:PORT/command=TableDisplay&table=Hourly&records=N` |
| `data/YYYY-MM-DD.csv` | One file per day, header + rows `Stn,Mon,Day,Year,Time,F..O` (written by the workflow) |
| `data/status.json` | Per-logger result of the last fetch (answered / error / records / missing fields) |
| `stationvalidation.html` | The page: GO button, timeline, report, Export master.csv |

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
   https://ngsmetadvisor.github.io/station-hourly/stationvalidation.html


## Token on the server (trigger_action.php)

The page sends its GitHub calls (start the workflow, follow the run, read `data/`) through `trigger_action.php`,
which adds the token from `trigger_config.php`. The loggers are still read by the GitHub workflow.

1. Upload `stationvalidation.html` and `trigger_action.php` to the same folder on orangecore.net (e.g. /met/wxchart/).
2. Copy `trigger_config.example.php` to `trigger_config.php` there and paste the token into it
   (https://github.com/settings/personal-access-tokens/new - only `station-hourly`, Actions: Read and write).
   Never commit `trigger_config.php` (it is in .gitignore).

## Wget (ACIS) data - acis_fetch.php
Put `acis_fetch.php` and `acis_config.php` (ACIS login, **not on GitHub**) next to stationvalidation.html.
The page's **Fetch Wget** button downloads one day per call and the files are kept on the server in `wget_data/`
(62 days). Finished days (saved 3 h after the day ended) are never downloaded again; today is re-downloaded after 5 min.
Opening the page loads the kept files (`acis_fetch.php?saved=1&days=N`) without calling ACIS.
Test: `acis_fetch.php?test=1&days=3`.

## Timeline "seen" log - avail_log.php
Put `avail_log.php` next to the page. After every check the page sends the station-hours that have real data
(one letter per hour: i = IP, b = BGAN, w = Wget, f = FTS, c = other CSV) and gets the merged log back
(`avail_log.json`, 62 days, shared by all computers). The timeline lists every station and shows
loaded-now hours in solid green and seen-before hours in light green.

## FTS data - fts_fetch.php
Put `fts_fetch.php` next to the page. **Fetch FTS** (and FETCH ALL) downloads
https://abwildfire.elements360.aem.eco/public/output/Ftsfile.csv on the server and keeps it in `fts_data/`
(latest + one copy per day, 62 days). Opening the page loads the kept copy. Test: `fts_fetch.php?test=1`.

## Dropped files kept on the server - drop_store.php
Put `drop_store.php` next to the page. Every CSV dropped on the page is saved in `drop_store/` (62 days) and loaded
on every computer. The same name can be uploaded many times (each kept with its upload time; newest wins on the
same station + hour). Delete single files with the Delete button in the source table, or all with "Delete all dropped files".
