@echo off
rem Start ChatMind (server, WhatsApp bridge, background worker) and open it in the browser.
rem First time? Run: powershell -ExecutionPolicy Bypass -File scripts\install-windows.ps1
cd /d "%~dp0"
where php >nul 2>nul || (echo PHP not found. Run scripts\install-windows.ps1 first. & pause & exit /b 1)
title ChatMind
php bin\chatmind serve 127.0.0.1:8000 --open
if errorlevel 1 pause
