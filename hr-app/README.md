# NTN Nhân sự – app di động (iOS / Android)

App React Native + Expo cho nhân viên: chấm công (GPS + ảnh), xin nghỉ phép, đăng ký tăng ca,
xem phiếu lương, nhận thông báo; quản lý có thêm màn hình duyệt đơn.

App gọi API JSON của ERP tại `/erp/api/mobile/`.

## Cấu trúc

| Đường dẫn | Nội dung |
|---|---|
| `source/` | Mã nguồn app (App.js, app.json, src/). Chỉ sửa ở đây. |
| `setup.bat` | Chạy một lần: tạo dự án Expo trong `app/`, cài thư viện, chép `source/` vào. |
| `run.bat` | Đồng bộ `source/` vào `app/` rồi chạy `npx expo start`. |
| `app/` | Dự án Expo sinh ra (không đưa lên Git). |

## Chạy thử trên điện thoại

1. Cài app **Expo Go** trên điện thoại.
2. Chạy `setup.bat` (một lần), sau đó `run.bat`.
3. Quét mã QR bằng camera (iPhone) hoặc Expo Go (Android). Điện thoại và máy tính phải cùng Wi-Fi.
4. Ở màn hình đăng nhập, nhập địa chỉ máy chủ, ví dụ `192.168.1.10:8080/erp`.

## Thông báo đẩy

Expo Go không hỗ trợ thông báo đẩy. Cần bản cài đặt riêng:

```
npm install -g eas-cli
cd app
eas login
eas init
eas build --profile development --platform ios
```

Bản iOS cần tài khoản Apple Developer. Phía máy chủ, thêm cron chạy mỗi phút:

```
* * * * * /usr/bin/php /đường-dẫn/erp/cron/push_notifications.php
```

## Lưu ý khi phát hành

- iOS chỉ cho phép kết nối HTTPS trong bản phát hành, nên máy chủ thật phải có HTTPS.
- Đặt địa chỉ máy chủ mặc định trong `source/src/config.js`.
