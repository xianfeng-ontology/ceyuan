@echo off
setlocal
title WNMP Ceyuan Services - RunHiddenConsole supervised workers
rem ------------------------------------------------------------------
rem 2026-11-11 runtime upgrade (xxfpm / RunHiddenConsole)
rem   * RunHiddenConsole /r supervises every php-cgi worker: hidden window,
rem     detached console, auto-restart on crash (/r), pidfile (/p).
rem     Verified: kill worker PID -> new PID listens within 2s, pidfile updated.
rem   * Supervisors MUST be stopped first on restart, else /r respawns workers.
rem   * NO_PROXY is mandatory: PHP server-side curl to 127.0.0.1:8083 must
rem     bypass the machine-wide http_proxy=127.0.0.1:51222 (else 502 / 8s hangs).
rem   * xxfpm.exe (Xiaoxia.org 2011, 32-bit, pthreadGC2.dll) was tested here
rem     and fails CreateProcessA for ANY path, even cmd.exe -> NOT used.
rem   * Pool layout in nginx.conf: php_backend 9000-9003 (main entry),
rem     php_internal 9004-9005 (8083 server-side loopback only).
rem ------------------------------------------------------------------
set "PHP_HOME=D:\wnmp\php"
set "NGINX_HOME=D:\wnmp\nginx"
set "RHC=%NGINX_HOME%\RunHiddenConsole\RunHiddenConsole.exe"
set "PHPRC=D:\wnmp\php"
set "PHP_FCGI_MAX_REQUESTS=0"
set "NO_PROXY=127.0.0.1,localhost,::1,10.2.64.55,10.2.16.55,10.2.0.55"
set "no_proxy=%NO_PROXY%"
set "PIDDIR=%NGINX_HOME%\logs\pids"
if not exist "%PIDDIR%" mkdir "%PIDDIR%" >nul 2>&1

echo [1/4] Stopping old supervisors and workers ...
rem NOTE: kills ALL RunHiddenConsole instances on this host (only WNMP uses it here).
taskkill /F /IM RunHiddenConsole.exe >nul 2>&1
taskkill /F /IM php-cgi.exe >nul 2>&1
ping -n 2 127.0.0.1 >nul

echo [2/4] Starting 6 supervised php-cgi workers ...
for %%P in (9000 9001 9002 9003 9004 9005) do (
  "%RHC%" /l /r /p "%PIDDIR%\php-cgi-%%P.pid" "%PHP_HOME%\php-cgi.exe" -b 127.0.0.1:%%P -c "%PHP_HOME%\php.ini"
)
ping -n 3 127.0.0.1 >nul

echo [3/4] Checking listeners ...
for %%P in (9000 9001 9002 9003 9004 9005) do (
  netstat -ano | findstr "LISTENING" | findstr ":%%P " >nul
  if errorlevel 1 (echo       WARNING: 127.0.0.1:%%P NOT listening) else (echo       OK 127.0.0.1:%%P)
)

echo [4/4] Validating / (re)starting nginx ...
cd /d "%NGINX_HOME%"
nginx.exe -t
if errorlevel 1 (
  echo       nginx -t FAILED. Aborted.
  exit /b 1
)
netstat -ano | findstr "LISTENING" | findstr ":443 " >nul
if errorlevel 1 (
  start "WNMP-nginx" /MIN nginx.exe
) else (
  echo       nginx already running, reloading ...
  nginx.exe -s reload
)
echo.
echo Done. Open https://127.0.0.1/
echo Supervisor: RunHiddenConsole /r (auto-restart). Stop with stop-ceyuan.bat.
echo Root CA trusted on this machine; other PCs must import wnmp-root-ca.crt.
endlocal
