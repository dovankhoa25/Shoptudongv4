# Giá bán Carot và biên nhận TOPUP

## Cấu hình và thanh toán

Vào Admin → Nạp Carot, mở bảng giá phía trên danh sách. Người sửa cần quyền carot-recharges.manage; migration cấp mặc định cho role admin/super-admin hiện có. Giá được lưu tại key carot.prices.v1 trong bảng settings hiện có và dùng cache settings của hệ thống (Redis trên production). Lưu giá sẽ xóa cache nhóm tương ứng.

GET /api/carot/pricing trả data.prices gồm amount (mệnh giá game), price (giá trừ ví shop) và data.version. Client gửi pricing_version khi tạo yêu cầu. Phiên bản cũ hoặc thiếu phiên bản khi mua giá tùy chỉnh sẽ nhận 409 pricing_changed để tải lại bảng giá và xác nhận lại; không tự gửi lại một đơn với giá mới.

Ví dụ mệnh giá 10.000đ bán 9.000đ: tool vẫn gửi mệnh giá 10.000đ, ví khách trừ 9.000đ. Giá đã trả lưu riêng tại carot_recharges.charge_amount; đổi bảng giá sau đó không đổi đơn cũ. Đơn thất bại hoàn đúng giá đã trả. Đơn cũ không có charge_amount lấy amount như luồng trước.

## Biên nhận

- transaction_code: mã đơn của shop, giữ nguyên.
- provider_topup_id: ID TOPUP do bên nạp xác nhận; khách có thể dùng mã này để yêu cầu hỗ trợ.
- provider_balance_after: số dư tài khoản đại lý sau đơn, chỉ dành cho admin và tool.
- Trường chưa xác định giữ null; số dư 0 là dữ liệu hợp lệ, khác với chưa xác định.

Tool lấy ID/số dư từ phản hồi nạp hoặc dòng lịch sử khớp tài khoản, server, mệnh giá, số lượng và thời điểm/lượt nạp. Không lấy số dư hiện tại từ một lần GET khác làm số dư của đơn cũ, không suy số dư bằng cách lấy số trước trừ mệnh giá.

Kết quả đã nạp thành công được giữ bền vững trước khi bổ sung biên nhận. Thiếu ID, lỗi đọc lịch sử hoặc lỗi gửi kết quả lên shop không được tạo thêm giao dịch nạp. Bổ sung biên nhận chỉ đọc lịch sử và gửi lại callback thành công để điền phần còn thiếu. Dữ liệu đã xác nhận không được ghi đè bằng ID/số dư khác.

API lịch sử của khách không trả HTML/API response chứa dữ liệu đại lý. Bảng admin và bảng Carot trong web_auto hiển thị riêng mệnh giá, giá bán, ID TOPUP và số dư sau nạp.

## Triển khai

Triển khai source backend/admin rồi chạy:

```sh
php artisan migrate --path=database/migrations/2026_12_17_000002_add_carot_pricing_and_receipts.php --force
php artisan optimize:clear
npm run build
```

Migration chỉ thêm ba cột vào carot_recharges cùng quyền mới, không thêm bảng giá riêng. Không thay APP_KEY, NRO_CREDENTIAL_KEY hay HMAC.

Triển khai ba client với source/bản build và ảnh public/images/carot-price-board-shops-v2.png đi kèm. Ảnh chỉ là bảng mệnh giá/mức nhận trong game; giá thanh toán lấy từ API. Prompt và nguồn ảnh được lưu tại deliverables/carot trong 123nick.com v4.

Dùng web_auto 1.9.9 để nhận đầy đủ dữ liệu mới. Tắt tool cũ trước khi chuyển bản, giữ nguyên cấu hình, data, suite-data và nhật ký nạp.