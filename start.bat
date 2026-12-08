@echo off
rem Starts SIS Module 4: Course Syllabus and Resource Management using PHP's built-in server.
rem No MySQL or XAMPP control panel needed.
title SIS Module 4 - Course Syllabus and Resource Management
cd /d "%~dp0"
set "PORT=8080"

rem Find PHP: XAMPP's php.exe if installed, otherwise php on PATH
set "PHP="
if exist "C:\xampp\php\php.exe" set "PHP=C:\xampp\php\php.exe"
if not defined PHP for %%P in (php.exe) do if not "%%~$PATH:P"=="" set "PHP=%%~$PATH:P"
if not defined PHP (
  echo PHP was not found.
  echo Install PHP 8.1 or newer from https://windows.php.net/download/ and add it to PATH, then run this again.
  pause
  exit /b 1
)

rem Enable required PHP extensions if not already loaded
for %%D in ("%PHP%") do set "PHPDIR=%%~dpD"
set "EXT="
"%PHP%" -m 2>nul | findstr /i /x "pdo_sqlite" >nul || set "EXT=%EXT% -d extension=pdo_sqlite"
"%PHP%" -m 2>nul | findstr /i /x "mbstring" >nul || set "EXT=%EXT% -d extension=mbstring"
"%PHP%" -m 2>nul | findstr /i /x "fileinfo" >nul || set "EXT=%EXT% -d extension=fileinfo"
"%PHP%" -m 2>nul | findstr /i /x "openssl" >nul || set "EXT=%EXT% -d extension=openssl"
if defined EXT set EXT=-d extension_dir="%PHPDIR%ext"%EXT%

echo.
echo   SIS Module 4: Course Syllabus and Resource Management
echo   Running at http://localhost:%PORT%
echo   Keep this window open while you use the app. Close it to stop.
echo.
start "" cmd /c "timeout /t 2 >nul & start http://localhost:%PORT%/"
"%PHP%" %EXT% -d upload_max_filesize=24M -d post_max_size=26M -S localhost:%PORT% -t "%~dp0." "%~dp0router.php"
pause
