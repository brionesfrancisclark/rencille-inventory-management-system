@echo off
rem RENCILLE Inventory - make a backup without logging in (only on this computer).
rem Start MySQL in the XAMPP Control Panel first, then double-click this file.
rem The backup is saved in storage\backups. Copy it to a flash drive or another computer.
setlocal
cd /d "%~dp0.."

set "PHP=%~dp0..\..\..\php\php.exe"
if not exist "%PHP%" set "PHP=C:\xampp\php\php.exe"
if not exist "%PHP%" (
    echo PHP was not found. Is XAMPP installed in C:\xampp ?
    set "RC=1"
    goto end
)

"%PHP%" tools\backup.php
set "RC=%ERRORLEVEL%"

:end
echo.
if not defined RENCILLE_NO_PAUSE pause
exit /b %RC%
