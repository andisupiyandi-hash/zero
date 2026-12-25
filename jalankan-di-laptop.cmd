@echo off
rem Khusus laptop ini: menyalakan database lokal lalu menjalankan Zero.
cd /d "%~dp0"
set "DB=%USERPROFILE%\zero-dev"
netstat -an | findstr /c:"127.0.0.1:3306" | findstr LISTENING >nul
if errorlevel 1 (
  echo Menyalakan database...
  start "Database Zero" /min "%DB%\mariadb-11.4.14-winx64\bin\mariadbd.exe" "--defaults-file=%DB%\data\my.ini" --console
  ping -n 6 127.0.0.1 >nul
)
php -c dev\php.ini dev\init-db.php
if errorlevel 1 (
  echo Database belum siap. Tunggu sebentar, lalu jalankan lagi.
  pause
  exit /b 1
)
echo.
echo Buka http://127.0.0.1:8080 di browser.
echo Isian database saat pemasangan pertama:
echo   Host 127.0.0.1   Port 3306
echo   Nama zero_lokal  Pengguna zero   Kata sandi zero-local-only
echo Tutup jendela ini untuk berhenti.
echo.
php -c dev\php.ini -S 127.0.0.1:8080 router.php
pause