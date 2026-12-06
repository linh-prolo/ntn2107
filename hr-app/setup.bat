@echo off
setlocal
cd /d "%~dp0"
echo ============================================
echo   NTN Nhan su - cai dat ung dung (chay 1 lan)
echo ============================================
echo.

where node >nul 2>nul
if errorlevel 1 (
  echo [LOI] Chua cai Node.js. Tai tai https://nodejs.org roi chay lai file nay.
  pause
  exit /b 1
)

if exist app\package.json goto deps

echo [1/3] Tao du an Expo moi (mat vai phut)...
call npx --yes create-expo-app@latest app --template blank
if errorlevel 1 (
  echo [LOI] Khong tao duoc du an Expo. Chup man hinh loi va gui lai.
  pause
  exit /b 1
)

:deps
echo.
echo [2/3] Cai cac thu vien can thiet...
pushd app
call npx expo install expo-secure-store expo-location expo-image-picker expo-notifications expo-device expo-constants expo-status-bar expo-print expo-build-properties react-native-webview react-native-safe-area-context
if errorlevel 1 (
  popd
  echo [LOI] Khong cai duoc thu vien. Chup man hinh loi va gui lai.
  pause
  exit /b 1
)
popd

echo.
echo [3/3] Chep ma nguon ung dung...
node sync.js
if errorlevel 1 (
  echo [LOI] Khong chep duoc ma nguon.
  pause
  exit /b 1
)

echo.
echo XONG. Chay run.bat de thu bang Expo Go, hoac build-android.bat de dong goi file APK.
pause
