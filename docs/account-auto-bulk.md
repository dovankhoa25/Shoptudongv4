# Đăng acc tự động hàng loạt

Trong **Admin → Đăng nick → Đăng tự động**, người có quyền **Đăng acc tự động hàng loạt** (`nicks.auto.bulk`) chọn chế độ hàng loạt. Mỗi dòng không trống là một tài khoản, tối đa 200 tài khoản mỗi lượt.

## Định dạng

| Lựa chọn | Các cột |
| --- | --- |
| Đầy đủ | `tk\|mk\|sv\|id danh mục\|giá\|mô tả` |
| Server trước, có giá | `tk\|sv\|mk\|giá` |
| Server trước | `tk\|sv\|mk` |
| Mật khẩu trước, có giá | `tk\|mk\|sv\|giá` |
| Mật khẩu trước | `tk\|mk\|sv` |

`sv` là ID trong **server_game_login**, không phải ID server hiển thị. Các định dạng không có danh mục dùng danh mục chung đã chọn. Giá riêng được ưu tiên; thiếu giá hoặc để cột giá trống thì dùng giá chung. Giá là số nguyên dương, không nhập dấu chấm/phẩy phân cách hàng nghìn.

Ở định dạng đầy đủ, có thể bỏ mô tả. Dòng có 4 cột dùng giá chung và mô tả trống. Dòng có 5 cột: nếu cột cuối là số thì đó là giá, nếu là chữ thì dùng làm mô tả với giá chung. Để mô tả bắt đầu bằng một giá trị số, dùng đủ 6 cột và để trống cột giá nếu cần.

Mã `null` đến `null5` dùng đúng cài đặt riêng của người tạo job và quyền mã mật khẩu hiện có; chỉ dùng cho danh mục #1. Chọn chụp rương tương lai áp dụng cho các dòng danh mục #1. Các danh mục khác tiếp tục dùng kiểu chụp tương ứng.

## Xem trước và chống trùng

Bấm xem trước để kiểm tra tài khoản, server, danh mục, giá và mô tả. Bảng xem trước không trả mật khẩu. Lỗi có số dòng để sửa đúng vị trí.

Mỗi lượt tạo được lưu trong một giao dịch: dòng lỗi làm cả lượt chưa được tạo. Một biên nhận trong `account_auto_batches` gắn UUID với toàn bộ nội dung đã tách bằng HMAC và danh sách ID job, không chứa mật khẩu thô. Gửi lại cùng UUID/nội dung trả lại các job cũ; đổi nội dung, thêm hoặc bớt tài khoản với UUID đã dùng sẽ bị từ chối.

Dưới tài khoản trong **Theo dõi đăng acc tự động** có dòng **User: username** của người tạo job. Phạm vi xem của CTV giữ theo quyền hiện có.

## Triển khai

Triển khai PHP, routes, bootstrap và admin assets cùng phiên bản:

```sh
php artisan migrate --path=database/migrations/2026_12_17_000001_add_bulk_auto_accounts.php --force
php artisan optimize:clear
npm run build
```

Migration thêm bảng biên nhận và quyền mới, cấp mặc định cho các role admin/super-admin hiện có. Cấp quyền này cho role hoặc user cần sử dụng qua màn hình phân quyền. Quyền đăng nick/quản lý nick thông thường không tự cấp quyền hàng loạt; quyền danh mục và quyền mã mật khẩu vẫn được kiểm tra riêng.

Tool nhận các job hiện có như luồng đăng một tài khoản, không cần build lại tool cho phần nhập hàng loạt.
