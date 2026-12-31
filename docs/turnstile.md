# Cloudflare Turnstile cho ba shop

## Tạo widget

1. Mở [Turnstile trong Cloudflare Dashboard](https://dash.cloudflare.com/?to=/:account/turnstile), chọn tài khoản và bấm **Add widget**.
2. Đặt tên, ví dụ `Shop - Dang ky va nap the`. Nếu có mục **Region**, chọn **Rest of World** cho khách ở Việt Nam.
3. Trong **Hostname Management**, thêm lần lượt `123nick.com`, `shophhp.net` và `vanghhp.vn`. Chỉ điền tên miền. Cloudflare cho phép cả tên miền con. Laravel vẫn kiểm tra đúng tên miền của shop theo cấu hình origin.
4. Chọn **Managed**, để **Pre-clearance** tắt và bấm **Create**. Lưu Site Key và Secret Key của cùng widget.

Xem [hướng dẫn tạo widget](https://developers.cloudflare.com/turnstile/get-started/widget-management/dashboard/) và [quy tắc tên miền](https://developers.cloudflare.com/turnstile/additional-configuration/hostname-management/) của Cloudflare.

## Triển khai

Điền hai biến vào `.env` đang dùng trên máy chủ Laravel. Giữ Secret Key trên backend.

```dotenv
TURNSTILE_SITE_KEY=
TURNSTILE_SECRET_KEY=
```

Triển khai backend và ba bản Next.js mới trong cùng đợt. Kiểm tra `NEXT_PUBLIC_API_BASE_URL` của từng shop trỏ tới đúng API khi build. Tại thư mục Laravel, chạy các lệnh sau để cập nhật cấu hình và bỏ cache route cũ.

```sh
php artisan config:cache
php artisan route:clear
```

Nếu quy trình triển khai dùng cache route, chạy thêm `php artisan route:cache`. Khởi động lại các tiến trình phục vụ ứng dụng theo cách triển khai hiện tại. Khi chỉ thay khóa, cập nhật cấu hình Laravel là đủ. Ba shop lấy Site Key qua `GET /api/turnstile` mỗi lần tạo widget.

Nếu máy chủ dùng Content Security Policy, cho phép `https://challenges.cloudflare.com` trong `script-src` và `frame-src` theo [hướng dẫn CSP](https://developers.cloudflare.com/turnstile/reference/content-security-policy/). Backend cần gọi được [Siteverify](https://developers.cloudflare.com/turnstile/get-started/server-side-validation/).

## Kiểm tra

- Mở `GET /api/turnstile` trên API. Khi có cấu hình, kết quả chỉ có trường `site_key`. Mã 503 có thể do thiếu khóa hoặc hai giá trị bị điền trùng nhau.
- Mở trang và cửa sổ đăng ký trên từng shop. Cả hai gửi `captcha` với thao tác `register` tới API đăng ký. Đăng nhập qua Google và Facebook vẫn dùng quy trình riêng.
- Chọn thẻ cào, chọn nhà mạng rồi kiểm tra widget xuất hiện. Đổi nhà mạng sẽ lấy mã mới. Chuyển sang ngân hàng sẽ ẩn widget. Không cần gửi thẻ thật để kiểm tra giao diện.
- Cả `/api/recharge/card` và `/api/charge` chỉ chuyển thẻ cho đối tác sau khi xác thực `recharge_card`. Mã sai, đã dùng, hết hạn, sai thao tác hoặc sai tên miền bị từ chối. Nếu Cloudflare không phản hồi, API báo 503. Không gửi lại thẻ khi chưa rõ trạng thái của lần nạp trước.
