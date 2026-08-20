@echo off
REM Launches all three processes the tool needs, each in its own window.
REM Close the windows to stop them.

set PHP_DIR=C:\Users\karan\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe
set PG_DIR=C:\Program Files\PostgreSQL\17\bin
set PATH=%PHP_DIR%;%PG_DIR%;%PATH%
set ROOT=%~dp0

echo Starting Domain Checker...
echo.

start "Domain Checker API"    cmd /k "cd /d "%ROOT%backend"  && php artisan serve --port=8000"
start "Domain Checker Queue"  cmd /k "cd /d "%ROOT%backend"  && php artisan queue:work --tries=3"
start "Domain Checker UI"     cmd /k "cd /d "%ROOT%frontend" && npm run dev"

echo Three windows opened:
echo   API    http://localhost:8000
echo   UI     http://localhost:3000   <-- open this one
echo   Queue  (no URL - processes domain checks)
echo.
echo Login: admin@example.com / password
echo.
echo Give it ~10 seconds, then open http://localhost:3000
pause
