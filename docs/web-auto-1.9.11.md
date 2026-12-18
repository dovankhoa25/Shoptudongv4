# web_auto 1.9.11: chặn ảnh game trống và chụp lại ảnh tin cũ

## Triển khai backend và admin

1. Dừng tool cũ. Giữ nguyên cấu hình, dữ liệu, ảnh và nhật ký đang có. Sao lưu database và bản backend hiện tại trước khi triển khai.
2. Cập nhật các file backend, tài nguyên admin và toàn bộ `public/build` trong gói 1.9.11. Không thay `.env`, `APP_KEY`, `NRO_CREDENTIAL_KEY`, HMAC hoặc `storage`.
3. Trong thư mục backend, chạy:

   ```sh
   php artisan migrate --force
   php artisan optimize:clear
   ```

   Migration mới của bản này là `2026_12_18_000001_add_account_auto_image_refresh.php`: bổ sung `image_refresh_nick_id` và `expected_character_id` vào `account_auto_jobs`. Chưa chạy migration thì chưa bật UI chụp lại. Nếu nâng từ trước 1.9.10, đọc thêm hướng dẫn `web-auto-1.9.10.md` và áp dụng đủ các migration nền đang thiếu.
4. Nếu triển khai từ source thay vì dùng `public/build` đã đóng gói, chạy `npm run build`. Không cần build lại ba storefront cho chức năng admin này.
5. Khởi động lại queue worker/PHP worker đang giữ code cũ nếu hệ thống đang dùng chúng, rồi mở tool 1.9.11. Cập nhật đủ desktop, CMD và client chụp trong cùng gói.

Các lệnh trên là hướng dẫn triển khai; kiểm thử của bản này chỉ dùng SQLite trong RAM, không chạy migration trên database local MySQL hoặc production.

## Chụp lại ảnh đã đăng

Vào **Admin → Nick → Thêm nick → Đăng acc tự động → Theo dõi đăng acc tự động**.

- Một tin: ở dòng đã đăng, bấm **Chụp lại ảnh** rồi **Kiểm tra ID tin**.
- Nhiều tin: bấm **Chụp lại ảnh theo ID tin**. Nhập danh sách như `54347, 54345, 54344` hoặc một khoảng như `53639-53838`. Mỗi lượt tối đa 200 ID tin. Đây là ID tin bán, không phải ID job.
- Xem bản kiểm tra. Mỗi tin có kết quả được chụp hoặc lý do bị bỏ qua. Bấm **Chụp lại … tin hợp lệ** để xếp hàng cho các tin hợp lệ.
- Tool tạo bộ ảnh mới, xác minh ID nhân vật và chất lượng khung hình, rồi thay bộ ảnh vào **đúng ID tin cũ**. Ảnh đầu tiên tiếp tục là ảnh đại diện. Giá, mô tả, trạng thái, mật khẩu, thuộc tính, snapshot gốc và dữ liệu đơn mua được giữ nguyên.

Ảnh cũ vẫn được phục vụ cho đến khi toàn bộ bộ ảnh mới được xác nhận và transaction cập nhật thành công. Sau đó, bộ ảnh cũ ẩn khỏi gallery nhưng file/URL được giữ ít nhất 15 phút để các trang còn cache ảnh cũ không bị lỗi. Job dọn dùng Redis connection/queue `nick-media` đang có; cần chạy worker `php artisan queue:work nick-media --queue=nick-media` hoặc Cron `php artisan nick-media:run` như luồng ảnh hiện tại. Nếu queue không hoạt động, cập nhật ảnh vẫn thành công và file cũ được giữ lại; không tự xóa sớm. Không cần thêm bảng/cột DB cho việc dọn này. Lỗi chụp, sai nhân vật, thiếu ảnh, thiếu bằng chứng kiểm tra chất lượng hoặc lỗi lưu không thay ảnh cũ. Gửi lặp cùng mã yêu cầu không tạo thêm job. Khi mất phản hồi, dùng **Gửi lại cùng yêu cầu** để nhận kết quả trước đó.

Chỉ tin chưa bán, chưa có đơn mua/bàn giao và có job đăng tự động gốc cùng ID nhân vật xác nhận mới được chụp lại. Không áp dụng cho tin đăng thủ công hoặc job cũ thiếu dữ liệu nhận diện. Nếu đã bán sau khi xếp hàng, backend ngừng cấp lượt đó và từ chối cập nhật ảnh khi hoàn tất. CTV chỉ thao tác trong phạm vi tin của mình; cần quyền đăng của danh mục gốc. Nhiều ID dùng thêm quyền `nicks.auto.bulk` như đăng hàng loạt. Admin có phạm vi xem toàn bộ vẫn phải đáp ứng quyền của người sở hữu danh mục/mã mật khẩu.

Mật khẩu thường được lấy từ bản mã đang lưu của tin. Mã `null`–`null5` dùng bản mã mật khẩu bàn giao của job gốc và phải khớp quyền/cấu hình mã hiện tại. API admin không trả mật khẩu. Thiếu hoặc không đọc được bản mã thì bản kiểm tra báo rõ và không xếp hàng. Chụp lại không cấp thêm quyền tiêu ngọc tăng tốc qua tương lai. Nếu lượt chụp lại báo sai mật khẩu thường, sửa mật khẩu trên chính tin bán hiện tại rồi bấm **Đăng lại** ở lượt chụp lại đó; backend đọc lại bản mã mới, giữ nguyên tin đích và ID nhân vật. Không tạo thêm tin/job mới. Với mã `null`–`null5`, mật khẩu mã hóa của job gốc và cấu hình mã vẫn phải khớp trước khi thử lại.

## Tự phục hồi ảnh xám còn chờ upload

Với tool mới có `captureRetryVersion: 1`, backend chỉ đưa một lỗi upload cũ về chụp lại khi thông báo bắt đầu đúng bằng `Ảnh game trống hoặc chưa vẽ được nội dung.`, đã đợi ít nhất 120 giây, job chưa đăng và dấu xác nhận tài khoản/cấu hình/quyền vẫn hợp lệ. Lỗi upload khác, job đã đăng, mất quyền hoặc bị sửa cấu hình không được tự chuyển về chụp. Đây là cơ chế cho journal cũ; các tin đã đăng dùng nút chụp lại ở trên.

Bộ ảnh chụp lại bắt buộc có `frameQualityVersion: 1` và `frameQualityVerified: true`; tool cũ thiếu bằng chứng này không thể ghi đè bộ ảnh tin cũ.

## Kiểm chứng local

- Bộ test account-auto chạy trên SQLite trong RAM và có chặn trước khi migration nếu cấu hình không đúng.
- Có kiểm tra giữ nguyên ID và dữ liệu tin, thiếu bằng chứng ảnh, sai nhân vật, đua với đơn mua/trạng thái đã bán, idempotency, mã mật khẩu mã hóa, rollback sau khi đã copy ảnh, và phục hồi riêng lỗi ảnh xám.
- TypeScript và Vite build của admin được chạy trước đóng gói.

Các kiểm thử local không chứng minh đã triển khai trên production hoặc đã chạy lại các tài khoản thật. Không tự xếp hàng chụp lại hay sửa tin production trong quá trình kiểm thử.