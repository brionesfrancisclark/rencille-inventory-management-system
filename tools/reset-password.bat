@echo off
rem RENCILLE Inventory - forgotten administrator password (only on this computer).
rem Start MySQL in the XAMPP Control Panel first, then double-click this file.
rem It prints a temporary password; after logging in with it you must choose a new one.
setlocal
cd /d "%~dp0.."

set "PHP=%~dp0..\..\..\php\php.exe"
if not exist "%PHP%" set "PHP=C:\xampp\php\php.exe"
if not exist "%PHP%" (
    echo PHP was not found. Is XAMPP installed in C:\xampp ?
    set "RC=1"
    goto end
)

"%PHP%" tools\reset-password.php
set "RC=%ERRORLEVEL%"

:end
echo.
if not defined RENCILLE_NO_PAUSE pause
exit /b %RC%
