@echo off
setlocal enabledelayedexpansion

echo ========================================================
echo   EasyEMS: Deploy to Local XAMPP htdocs Directory
echo ========================================================
echo.

set "SRC_DIR=%~dp0"
set "HTDOCS_DIR="

if exist "C:\xamppp\htdocs" (
    set "HTDOCS_DIR=C:\xamppp\htdocs\easyems"
) else if exist "C:\xampp\htdocs" (
    set "HTDOCS_DIR=C:\xampp\htdocs\easyems"
) else if exist "D:\xampp\htdocs" (
    set "HTDOCS_DIR=D:\xampp\htdocs\easyems"
) else (
    set /p "CUSTOM_DIR=Enter your XAMPP htdocs folder path: "
    set "HTDOCS_DIR=!CUSTOM_DIR!\easyems"
)

echo Source Directory: %SRC_DIR%
echo Target Directory: %HTDOCS_DIR%
echo.

echo [1/3] Creating target directory...
if not exist "%HTDOCS_DIR%" mkdir "%HTDOCS_DIR%"

echo [2/3] Copying files (Backend, Frontend, Config, Uploads)...
robocopy "%SRC_DIR%" "%HTDOCS_DIR%" /E /XD .git /XF copy_to_htdocs.bat copy_to_htdocs.ps1 /NFL /NDL /NJH /NJS

echo [3/3] Deployment complete!
echo.
echo ========================================================
echo   EasyEMS is ready on your local XAMPP Apache server!
echo   Open in browser: http://localhost/easyems/
echo   Default Admin:   admin@easyems.com / Admin@123456
echo ========================================================
echo.
pause
