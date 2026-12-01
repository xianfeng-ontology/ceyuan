@echo off
setlocal EnableDelayedExpansion
REM ============================================================
REM  Ceyuan DEV one-click update from Gitea
REM  Site: http://127.0.0.1:8080 / https://127.0.0.1:8443
REM  DB:   SQLite at D:/wnmp/www/ceyuan_dev/data/ceyuan.db
REM  Rule: never overwrite uncommitted local changes
REM ============================================================
set PATH=D:\Program Files\WorkBuddy\resources\vendor\PortableGit\mingw64\bin;%PATH%
set PHP=D:\wnmp\php\php.exe

cd /d D:\wnmp\www\ceyuan_dev
if errorlevel 1 (echo ERROR: dev directory not found & exit /b 1)

echo [1/4] Checking working tree ...
for /f "delims=" %%i in ('git status --porcelain') do (
    echo ERROR: uncommitted local change detected: %%i
    echo Update aborted. Commit or stash first.
    exit /b 1
)

echo [2/4] Pulling from Gitea (main) ...
git pull --ff-only origin main
if errorlevel 1 (echo ERROR: git pull failed & exit /b 1)

echo [3/4] PHP syntax check ...
set LINT_FAIL=0
set LINT_N=0
for /f "delims=" %%f in ('git ls-files "*.php"') do (
    "%PHP%" -l "%%f" >nul 2>nul
    if errorlevel 1 (
        echo LINT FAIL: %%f
        set LINT_FAIL=1
    )
    set /a LINT_N+=1
)
echo Checked !LINT_N! PHP files.
if "!LINT_FAIL!"=="1" (echo ERROR: syntax check failed & exit /b 1)

echo [4/4] Current version:
git log -1 --format="%%h  %%ad  %%s" --date=iso
echo Done. DEV is up to date.
endlocal
