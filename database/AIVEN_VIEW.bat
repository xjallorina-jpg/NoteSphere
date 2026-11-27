@echo off
chcp 65001 >nul
setlocal enabledelayedexpansion

set "ROOT=%~dp0.."
set "ENVFILE=%ROOT%\.env"
set "MYSQL=C:\xampp\mysql\bin\mysql.exe"

if not exist "%ENVFILE%" (
    echo Cannot find .env at: %ENVFILE%
    pause
    exit /b
)

for /f "usebackq tokens=1,* delims==" %%A in (`findstr /b /v "#" "%ENVFILE%"`) do (
    set "KEY=%%A"
    set "VAL=%%B"
    if "!KEY!"=="DB_HOST" set "DB_HOST=!VAL!"
    if "!KEY!"=="DB_PORT" set "DB_PORT=!VAL!"
    if "!KEY!"=="DB_NAME" set "DB_NAME=!VAL!"
    if "!KEY!"=="DB_USER" set "DB_USER=!VAL!"
    if "!KEY!"=="DB_PASS" set "DB_PASS=!VAL!"
)

echo.
echo ============================================
echo   WHO IS REGISTERED IN YOUR AIVEN DATABASE
echo ============================================
echo.

"%MYSQL%" --host=%DB_HOST% --port=%DB_PORT% --user=%DB_USER% --password="%DB_PASS%" --ssl --execute="SELECT user_id, full_name, email, role, account_status, created_at FROM users ORDER BY user_id;" %DB_NAME%

echo.
echo ============================================
echo   ALL TABLES IN AIVEN
echo ============================================
echo.

"%MYSQL%" --host=%DB_HOST% --port=%DB_PORT% --user=%DB_USER% --password="%DB_PASS%" --ssl --execute="SHOW TABLES;" %DB_NAME%

echo.
pause
