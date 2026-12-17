@echo off
powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File "%~dp0dev.ps1" -Action Start
if errorlevel 1 (
    pause
    exit /b 1
)
pause
