@echo off
setlocal
title WNMP Ceyuan Services - Stop
rem 2026-11-11: RunHiddenConsole /r respawns workers on exit.
rem The supervisors MUST be killed before the php-cgi workers.
echo [1/3] Stopping RunHiddenConsole supervisors ...
taskkill /F /IM RunHiddenConsole.exe >nul 2>&1
echo [2/3] Stopping php-cgi workers ...
taskkill /F /IM php-cgi.exe >nul 2>&1
echo [3/3] Stopping nginx ...
cd /d "D:\wnmp\nginx"
if exist logs\nginx.pid (
  nginx.exe -s quit
) else (
  taskkill /F /IM nginx.exe >nul 2>&1
)
echo Stopped. nginx\logs\pids\*.pid are stale; rewritten on next start.
endlocal
