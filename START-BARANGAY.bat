@echo off
setlocal
title Barangay Tambongan Portal
cd /d "%~dp0"

set "PHP_EXE=C:\xampp\php\php.exe"
set "MOBILE_IP="

if not exist "%PHP_EXE%" (
    echo ERROR: XAMPP PHP was not found at %PHP_EXE%
    echo Edit PHP_EXE in this file if XAMPP is installed elsewhere.
    pause
    exit /b 1
)

for /f "tokens=2 delims=:" %%A in ('ipconfig ^| findstr /C:"IPv4 Address"') do if not defined MOBILE_IP set "MOBILE_IP=%%A"
set "MOBILE_IP=%MOBILE_IP: =%"

echo ==================================================
echo Barangay Tambongan is starting
echo ==================================================
echo.
echo On this PC: http://localhost:8000
if defined MOBILE_IP echo On Android Chrome or iPhone Safari: http://%MOBILE_IP%:8000
if not defined MOBILE_IP echo Run ipconfig and use the Wi-Fi IPv4 address with :8000.
echo.
echo Keep this window open and connect your phone to the same Wi-Fi.
echo Android: open the phone address above in Chrome.
echo iPhone: open it in Safari, then Share ^> Add to Home Screen.
echo On Android Chrome, use the menu to choose Install app or Add to Home screen.
echo Press Ctrl+C in this window when you want to stop the portal.
echo ==================================================
echo.

"%PHP_EXE%" artisan serve --host=0.0.0.0 --port=8000
pause
