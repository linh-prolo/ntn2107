@echo off
setlocal
cd /d "%~dp0"
echo ============================================
echo   NTN Nhan su - dong goi file APK cho Android
echo ============================================
echo.
if not exist app\package.json (
  echo Chua cai dat. Hay chay setup.bat truoc.
  pause
  exit /b 1
)

echo [1/5] Kiem tra thu vien...
set NEED_LIBS=
if not exist app\node_modules\expo-print set NEED_LIBS=1
if not exist app\node_modules\react-native-webview set NEED_LIBS=1
if not exist app\node_modules\expo-build-properties set NEED_LIBS=1
if defined NEED_LIBS (
  pushd app
  call npx expo install expo-print react-native-webview expo-build-properties
  popd
)

echo [2/5] Dong bo ma nguon...
node sync.js
if errorlevel 1 (
  pause
  exit /b 1
)

cd app

echo [3/5] Dang nhap Expo (bo qua neu da dang nhap)...
call npx --yes eas-cli@latest whoami >nul 2>nul
if errorlevel 1 (
  call npx --yes eas-cli@latest login
  if errorlevel 1 (
    echo [LOI] Chua dang nhap duoc tai khoan Expo.
    pause
    exit /b 1
  )
)

echo [4/5] Lien ket du an voi tai khoan Expo...
echo       Neu duoc hoi "Would you like to create a project", tra loi Y.
call npx --yes eas-cli@latest init
if errorlevel 1 (
  echo [LOI] Khong lien ket duoc du an. Chup man hinh loi va gui lai.
  pause
  exit /b 1
)

echo [5/5] Gui len may chu Expo de dong goi (khoang 10-20 phut)...
echo       Neu duoc hoi "Generate a new Android Keystore", tra loi Y.
echo       Neu duoc hoi "Install and run the Android build on an emulator", tra loi N.
call npx --yes eas-cli@latest build --platform android --profile preview
if errorlevel 1 (
  echo.
  echo Neu o tren da hien duong link "Open this link on your Android devices" thi ban build DA XONG,
  echo chi la buoc cai len may ao bi bo qua. Mo link do tren dien thoai de cai app.
  echo Neu khong co link thi dong goi chua thanh cong: chup man hinh loi va gui lai.
  pause
  exit /b 1
)

echo.
echo XONG. Mo duong link hoac quet ma QR o tren bang dien thoai Android de tai file APK va cai dat.
pause
