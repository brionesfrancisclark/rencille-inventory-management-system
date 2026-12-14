@echo off
rem RENCILLE Inventory - set up (or check) the database on this computer.
rem Start MySQL in the XAMPP Control Panel first, then double-click this file.
rem Safe to run again at any time: a second run changes nothing.
setlocal
cd /d "%~dp0.."

set "PHP=%~dp0..\..\..\php\php.exe"
if not exist "%PHP%" set "PHP=C:\xampp\php\php.exe"
if not exist "%PHP%" (
    echo PHP was not found. Is XAMPP installed in C:\xampp ?
    set "RC=1"
    goto end
)

"%PHP%" tools\install-db.php
set "RC=%ERRORLEVEL%"

echo.
if "%RC%"=="0" (echo Setup finished successfully.) else (echo Setup did NOT finish. Read the messages above.)

:end
if not defined RENCILLE_NO_PAUSE pause
exit /b %RC%
