@echo off
cd /d "%~dp0"
title face:worker
:loop
php think face:worker
echo worker 退出，3 秒后自动重启…
timeout /t 3 /nobreak >nul
goto loop