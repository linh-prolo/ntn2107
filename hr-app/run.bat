@echo off
setlocal
cd /d "%~dp0"
if not exist app\package.json (
  echo Chua cai dat. Hay chay setup.bat truoc.
  pause
  exit /b 1
)

rem Cai thu vien moi neu ban cap nhat can them
set NEED_LIBS=
if not exist app\node_modules\expo-print set NEED_LIBS=1
if not exist app\node_modules\react-native-webview set NEED_LIBS=1
if not exist app\node_modules\expo-build-properties set NEED_LIBS=1
if defined NEED_LIBS (
  echo Dang cai thu vien moi, vui long doi...
  pushd app
  call npx expo install expo-print react-native-webview expo-build-properties
  popd
)

rem Luon dong bo ma nguon moi nhat truoc khi chay
node sync.js
if errorlevel 1 (
  pause
  exit /b 1
)

echo ============================================
echo  Dia chi IP cua may tinh nay (dung de nhap
echo  "Dia chi may chu" trong ung dung):
echo ============================================
ipconfig | findstr /C:"IPv4"
echo.
echo  Vi du nhap trong app:  192.168.x.x:8080/erp
echo  Dien thoai va may tinh phai cung mang Wi-Fi.
echo  Mo app Expo Go tren dien thoai va quet ma QR ben duoi.
echo ============================================
echo.
cd app
call npx expo start
pause
