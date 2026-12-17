@echo off
rem CEYSTEM low-cost scraper. Usage: run.bat "path\to\template.xlsx" [options]
rem Example: run.bat "C:\data\CEYSTEM.xlsx" --sheets Location --limit 20
cd /d "%~dp0"
python -m pip install --quiet -r requirements.txt
python ceystem_scraper.py %*
pause
