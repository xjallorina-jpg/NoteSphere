@echo off
chcp 65001 >nul

echo.
echo ============================================
echo   PUSH LOCALHOST UPDATES UP TO AIVEN
echo ============================================
echo.

"C:\xampp\php\php.exe" "%~dp0sync_aiven_from_local.php"

echo.
pause
