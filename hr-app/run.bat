@echo off
setlocal
cd /d "%~dp0"
if not exist app\package.json (
  echo Chua cai dat. Hay chay setup.bat truoc.
  pause
  exit /b 1
)

rem Cai thu vien moi neu ban cap nhat can them
if not exist app\node_modules\expo-print (
  echo Dang cai thu vien in phieu luong...
  pushd app
  call npx expo install expo-print
  popd
)

rem Luon dong bo ma nguon moi nhat truoc khi chay
xcopy /E /Y /I /Q "source\*" "app" >nul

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
